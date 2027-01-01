<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Actions;

use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Mozex\Campaigns\Addresses\BounceRates;
use Mozex\Campaigns\Addresses\Risk;
use Mozex\Campaigns\Addresses\Risks;
use Mozex\Campaigns\Audiences\CampaignAudience;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Content\ContentRules;
use Mozex\Campaigns\Content\EmailContent;
use Mozex\Campaigns\Content\UtmTags;
use Mozex\Campaigns\Enums\CampaignStatus;
use Mozex\Campaigns\Enums\EngagementTier;
use Mozex\Campaigns\Enums\MailboxProvider;
use Mozex\Campaigns\Enums\MessageStatus;
use Mozex\Campaigns\Enums\SendOrder;
use Mozex\Campaigns\Events\CampaignStartedEvent;
use Mozex\Campaigns\Models\Campaign;
use Mozex\Campaigns\Models\CampaignLink;
use Mozex\Campaigns\Models\CampaignMessage;
use Mozex\Campaigns\Models\Revision;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Sending\OrderPlan;
use Mozex\Campaigns\Support\AfterCommit;
use Mozex\Campaigns\Support\DatabaseErrors;
use Mozex\Campaigns\Support\Engagement;
use Mozex\Campaigns\Support\Stubs;
use PDOException;
use Throwable;

/**
 * Freezes a campaign a start claimed (status starting): its email, with UTM
 * tags added to links to the app's own sites and a row for each address its
 * links lead to (CampaignLink, which click tracking redirects through), and
 * its audience, one message per recipient with the target lists it qualified
 * through, its address and locale at that moment, its engagement tier, and
 * its place in the send order. All of it is one transaction with the move
 * to sending or scheduled, so a recipient count that differs from the one
 * confirmed leaves nothing behind, and the campaign goes back to being a
 * draft with start_error saying why.
 *
 * The verified order (OrderPlan) places people by how many go in each
 * stream, so its freeze reads the audience twice: once as plain rows, as
 * the preview does, to plan, then as models to write, each person taking
 * the place in their stream that their rank by id gives (OrderPlan::places()),
 * so both reads go by id. Whoever the second read finds past a stream's
 * count in the first (READ COMMITTED lets a row change between them) goes
 * after the last, or waits where their stream was cut. The approved count is of
 * everyone before a hold back's cut, so both reads are held to it; the
 * messages written are recipient_count and those held back waiting_count.
 */
class FreezeCampaignAction
{
    /**
     * The positions a tier spans in the engagement order: the engaged go
     * first, then the active, then the silent. Within a tier, recipients
     * take turns by mailbox provider, so no provider sees a burst.
     */
    public const TIER_STEP = 1_000_000_000_000;

    protected const CHUNK = 500;

    /**
     * How a start a freeze never finished is handed back, then what to do.
     * One transaction writes every message within the job's 300 seconds, so
     * an audience of about a million or more can't be frozen at once.
     */
    public const STOPPED = 'Its start stopped before the audience was frozen';

    public const TOO_LARGE = 'Start it again; an audience of about 700,000 or more may be too large to freeze at once, so split it across campaigns (by list, or by a filter such as the date people were created).';

    public function __construct(protected ContentRules $rules) {}

    /**
     * @param  string  $run  the start this freeze belongs to (campaigns.start_run)
     *
     * @throws Throwable for an error that isn't a refusal, after returning the campaign to a draft
     */
    public function execute(Campaign $campaign, int $expectedRecipients, string $run): Campaign
    {
        // The rates are read before the transaction: what stops them from
        // being read only makes the estimates the configured ones, and inside
        // it a failed query or a cache kept in the database would undo it.
        $rates = BounceRates::current();
        $risks = new Risks($rates);

        try {
            $frozen = $campaign->getConnection()->transaction(fn (): ?Campaign => $this->freeze($campaign, $expectedRecipients, $run, $risks, $rates));
        } catch (CampaignsException|ValidationException $exception) {
            static::refuse($campaign, static::reason($exception), $run);

            return $campaign->refresh();
        } catch (PDOException $exception) {
            // Its message lists the inserts' values, recipients' addresses
            // among them, so only its SQLSTATE goes on, never the original.
            // A deadlock is a PDOException but no QueryException.
            $sanitized = CampaignsException::freezeFailed(DatabaseErrors::sqlState($exception));
            static::refuse($campaign, $sanitized->getMessage(), $run);

            throw $sanitized;
        } catch (Throwable $exception) {
            static::refuse($campaign, 'It couldn\'t be started: an error happened on the server, and it was reported. Start it again, or ask the app\'s developer.', $run);

            throw $exception;
        }

        if ($frozen === null) {
            return $campaign->refresh();
        }

        if ($frozen->status === CampaignStatus::Sending) {
            AfterCommit::dispatch($frozen->getConnection(), new CampaignStartedEvent($frozen));
        }

        return $frozen;
    }

    /**
     * The campaign's email with its UTM tags on the links to the app's own
     * sites, or null when there is nothing to tag.
     *
     * @return ?list<EmailContent>
     */
    public static function taggedContents(Campaign $campaign, Revision $revision): ?array
    {
        $tags = new UtmTags($campaign->utmTags(), UtmTags::configuredHosts());
        $changed = false;
        $contents = [];

        foreach ($revision->contentsToCopy() as $content) {
            $html = $tags->html($content->html);
            $text = $content->text === null ? null : $tags->text($content->text);
            $changed = $changed || $html !== $content->html || $text !== $content->text;

            $contents[] = new EmailContent(
                locale: $content->locale,
                subject: $content->subject,
                html: $html,
                text: $text,
                preheader: $content->preheader,
            );
        }

        return $changed ? $contents : null;
    }

    /**
     * Moves a campaign still being started by this run back to a draft,
     * saying why. Returns whether it did.
     */
    public static function refuse(Campaign $campaign, string $reason, string $run): bool
    {
        return Campaign::query()
            ->whereKey($campaign->getKey())
            ->where('status', CampaignStatus::Starting)
            ->where('start_run', $run)
            ->update([
                'status' => CampaignStatus::Draft,
                'start_error' => $reason,
                'scheduled_at' => null,
                'updated_at' => now(),
            ]) === 1;
    }

    protected function freeze(Campaign $campaign, int $expected, string $run, Risks $risks, ?BounceRates $rates = null): ?Campaign
    {
        $locked = Campaign::query()->whereKey($campaign->getKey())->lockForUpdate()->first();

        // Cancelled while it waited, already frozen, or started again since.
        if ($locked === null || $locked->status !== CampaignStatus::Starting || $locked->start_run !== $run) {
            return null;
        }

        $revision = $this->revision($locked);
        CampaignLink::writeFor($revision);
        $plan = $this->plan($locked, $expected, $rates);
        $waiting = 0;
        $groups = [];
        $count = $this->messages($locked, $risks, $plan, $waiting, $groups);

        if ($count !== $expected) {
            throw CampaignsException::recipientCountChanged($expected, $count);
        }

        $scheduled = $locked->scheduled_at !== null && $locked->scheduled_at->isFuture();

        $locked->forceFill([
            'status' => $scheduled ? CampaignStatus::Scheduled : CampaignStatus::Sending,
            'frozen_revision_id' => $revision->id,
            'recipient_count' => $count - $waiting,
            ...Stubs::ran('1.2', $locked->getConnection()) ? ['waiting_count' => $waiting, 'risk_groups' => static::estimates($groups, $rates)] : [],
            'start_error' => null,
            'started_at' => $scheduled ? null : now(),
            'pace_started_at' => $scheduled ? null : now(),
        ])->save();

        return $locked;
    }

    /**
     * The revision that goes out: the current one, or a copy of it with UTM
     * tags, which carries its check results, since only the tags differ.
     */
    protected function revision(Campaign $campaign): Revision
    {
        $current = $campaign->currentRevision()->with('contents')->first() ?? throw CampaignsException::noRevision();
        $tagged = static::taggedContents($campaign, $current);

        if ($tagged === null) {
            return $current;
        }

        $contents = $this->rules->prepare($tagged);

        $revision = Revision::create([
            'revisable_type' => $campaign->getMorphClass(),
            'revisable_id' => $campaign->id,
            'number' => $current->number + 1,
            'note' => 'The email as it was sent, with UTM tags added to the links',
            'author' => $current->author,
            'check_results' => $current->check_results,
            'checked_at' => $current->checked_at,
            'frozen_from_id' => $current->id,
        ]);

        $revision->contents()->createMany(array_map(fn (EmailContent $content): array => [
            'locale' => $content->locale,
            'subject' => $content->subject,
            'preheader' => $content->preheader,
            'html' => $content->html,
            'text' => (string) $content->text,
            'text_generated' => $content->textGenerated,
        ], $contents));

        return $revision;
    }

    /**
     * The verified order's places, from a first read of everyone as plain
     * rows by the rates the second read takes, or null for the engagement
     * order, which places each person as it reads them.
     *
     * @return ?array{positions: array<string, string>, counts: array<string, int>, kept: array<string, int>, hold_back: bool}
     *
     * @throws CampaignsException when the first read already counts other than the approved
     */
    protected function plan(Campaign $campaign, int $expected, ?BounceRates $rates): ?array
    {
        $audience = CampaignAudience::for($campaign);
        [$order, , $holdBack] = $audience->order();

        if ($order !== SendOrder::Verified) {
            return null;
        }

        $forecaster = $audience->forecaster(rates: $rates);

        if ($forecaster->people() !== $expected) {
            throw CampaignsException::recipientCountChanged($expected, $forecaster->people());
        }

        return [...$forecaster->positions(), 'hold_back' => $holdBack !== null];
    }

    /**
     * Writes one pending message per recipient a hold back doesn't leave
     * waiting, with what the email was taken to risk, and returns how many
     * recipients there were, those waiting included, whom it counts.
     *
     * @param  ?array{positions: array<string, string>, counts: array<string, int>, kept: array<string, int>, hold_back: bool}  $plan
     * @param  array<string, Risk>  $groups  filled with the risk of each group a message was written for
     */
    protected function messages(Campaign $campaign, Risks $risks, ?array $plan = null, int &$waiting = 0, array &$groups = []): int
    {
        $tiers = EngagementTier::cases();
        $providers = count(MailboxProvider::cases());
        $ranks = [];
        $places = [];
        $rows = [];
        $now = now();
        $tierOf = Engagement::tiers();
        $migrated = Stubs::ran('1.1', $campaign->getConnection());
        $keepsTier = Stubs::ran('1.2', $campaign->getConnection());
        // After the last place the plan gives, for whoever it didn't count.
        $after = $plan === null ? 0 : array_sum($plan['kept']);

        $count = CampaignAudience::for($campaign)->each(function (Subscriber $subscriber, array $lists, Risk $risk, MailboxProvider $turn) use ($campaign, $tiers, $providers, $plan, &$ranks, &$places, &$rows, &$waiting, &$after, &$groups, $now, $tierOf, $migrated, $keepsTier): void {
            $tier = $tierOf($subscriber);

            if ($plan === null) {
                $provider = $risk->provider;
                $rank = $ranks[$tier->value][$provider->value] ?? 0;
                $ranks[$tier->value][$provider->value] = $rank + 1;
                $position = (int) array_search($tier, $tiers, true) * static::TIER_STEP + $rank * $providers + $provider->index();
            } else {
                $stream = OrderPlan::stream($tier, $risk, $turn);
                $rank = $ranks[$stream] = ($ranks[$stream] ?? -1) + 1;
                $counted = $plan['counts'][$stream] ?? 0;
                $kept = $plan['kept'][$stream] ?? null;
                $cut = $kept === null ? $plan['hold_back'] && $stream[0] === 'r' : $kept < $counted;
                // Past the first read's count there is no place to take.
                $place = $rank < $counted ? ($places[$stream] ??= OrderPlan::places($counted))($rank) : null;

                if ($place !== null && $place < $kept) {
                    $position = (int) unpack('V', $plan['positions'][$stream], $place * 4)[1];
                } elseif ($cut) {
                    $waiting++;

                    return;
                } else {
                    $position = $after++;
                }
            }

            $groups[$risk->group()] ??= $risk;

            $rows[] = [
                'uuid' => (string) Str::orderedUuid(),
                'campaign_id' => $campaign->id,
                'subscriber_id' => $subscriber->id,
                'list_ids' => json_encode($lists, JSON_THROW_ON_ERROR),
                'email' => $subscriber->email,
                'locale' => $subscriber->locale,
                'position' => $position,
                'status' => MessageStatus::Pending->value,
                ...$migrated ? ['risk_group' => $risk->group(), 'bounce_risk' => $risk->chance] : [],
                ...$keepsTier ? ['tier' => $tier->value] : [],
                'created_at' => $now,
                'updated_at' => $now,
            ];

            if (count($rows) >= static::CHUNK) {
                CampaignMessage::query()->insert($rows);
                $rows = [];
            }
        }, static::CHUNK, $risks);

        if ($rows !== []) {
            CampaignMessage::query()->insert($rows);
        }

        return $count;
    }

    /**
     * Each group the campaign's messages were written for, with the chance
     * they keep and the top of its range as the rates the freeze read gave
     * it, both in hundredths of a percent: what a group bouncing well above
     * its estimate is held against (HoldGroupsAction), since the rates read
     * later take in the campaign's own bounces. A group nobody could give a
     * chance has no entry, so it is never held.
     *
     * @param  array<string, Risk>  $groups
     * @return ?array<string, array{rate: int, top: int}>
     */
    protected static function estimates(array $groups, ?BounceRates $rates): ?array
    {
        $estimates = [];

        foreach ($rates === null ? [] : $groups as $group => $risk) {
            $range = $risk->chance === null ? null : $rates->of($risk);

            if ($range !== null) {
                $estimates[$group] = ['rate' => $risk->chance, 'top' => (int) round(100 * $range['high'])];
            }
        }

        ksort($estimates);

        return $estimates === [] ? null : $estimates;
    }

    protected static function reason(CampaignsException|ValidationException $exception): string
    {
        if ($exception instanceof CampaignsException) {
            return $exception->getMessage();
        }

        return 'The named audience refused its parameters: '.implode(' ', Arr::flatten($exception->errors()));
    }
}

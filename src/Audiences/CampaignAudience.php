<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Audiences;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Mozex\Campaigns\Addresses\BounceRates;
use Mozex\Campaigns\Addresses\Forecaster;
use Mozex\Campaigns\Addresses\GmailInboxes;
use Mozex\Campaigns\Addresses\Risk;
use Mozex\Campaigns\Addresses\Risks;
use Mozex\Campaigns\Addresses\Verdicts;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Content\Locales;
use Mozex\Campaigns\Enums\AddressVerdict;
use Mozex\Campaigns\Enums\CampaignStatus;
use Mozex\Campaigns\Enums\EngagementTier;
use Mozex\Campaigns\Enums\MailboxProvider;
use Mozex\Campaigns\Enums\SendOrder;
use Mozex\Campaigns\Enums\SubscriptionStatus;
use Mozex\Campaigns\Enums\SunsetReason;
use Mozex\Campaigns\Models\Campaign;
use Mozex\Campaigns\Models\CampaignList;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Models\Subscription;
use Mozex\Campaigns\Sending\Allowance;
use Mozex\Campaigns\Sending\Drivers\DriverManager;
use Mozex\Campaigns\Sending\Pace;
use Mozex\Campaigns\Sending\StopLoss;
use Mozex\Campaigns\Support\CampaignSettings;
use Mozex\Campaigns\Support\Engagement;
use Mozex\Campaigns\Support\Sender;
use Mozex\Campaigns\Support\Stubs;

/**
 * The one query behind a campaign's audience, shared by the preview, the
 * start's count and the freeze, so the number an agent confirms is the
 * number frozen. Subscribers are selected through subqueries, never a join
 * to their subscriptions, so a person on two target lists is one row, and
 * of several rows reaching one Gmail inbox the first by id is mailed
 * (GmailInboxes).
 *
 * The preview and the forecast read everyone targeted who isn't opted out,
 * blocked or sunset once, and sort out in PHP whom recipients() leaves out
 * besides, so they can say how many: asking the database for each number
 * apart would work out who is sunset again every time. The two must agree,
 * or every start would be refused.
 */
class CampaignAudience
{
    /**
     * The columns each recipient is read with: what a message records and
     * what places it in the send order.
     */
    protected const COLUMNS = ['id', 'email', 'locale', ...Engagement::SIGNALS];

    /**
     * Recipients the preview reads at a time.
     */
    protected const ROW_CHUNK = 5000;

    /**
     * @param  list<int>  $listIds  the target lists
     * @param  ?Campaign  $campaign  the one whose audience it is, whose limits and pace its forecast goes by
     */
    public function __construct(public array $listIds, public AudienceDefinition $definition, protected ?Campaign $campaign = null) {}

    public static function for(Campaign $campaign): self
    {
        return new self(
            array_map('intval', $campaign->target_lists ?? []),
            AudienceDefinition::fromStored($campaign->audience),
            $campaign,
        );
    }

    /**
     * Everyone the campaign targets: subscribed on a target list (a pending
     * double opt-in, or a record that can't be on its dynamic list now,
     * isn't) and in the audience, whether or not they may be mailed.
     *
     * @return Builder<Subscriber>
     *
     * @throws CampaignsException when it has no target lists, or a part of the audience no longer exists
     */
    public function targeted(): Builder
    {
        if ($this->listIds === []) {
            throw CampaignsException::noTargetLists();
        }

        $query = Subscriber::query()->whereHas('subscriptions', fn (Builder $query): Builder => $query
            ->whereIn('list_id', $this->listIds)
            ->where('status', SubscriptionStatus::Subscribed));

        return $this->definition->apply($query);
    }

    /**
     * The targeted subscribers who may be mailed (Subscriber::isMailable()).
     * A campaign mails each of them but the repeats of one Gmail inbox,
     * which each() and the preview leave out as they go.
     *
     * @return Builder<Subscriber>
     */
    public function recipients(): Builder
    {
        return $this->targeted()->mailable();
    }

    /**
     * Calls the callback with each recipient, in id order, the target lists
     * it is subscribed on and, given a reader of them, what an email to it
     * risks and the provider whose servers take its mail: the first row of
     * each Gmail inbox only. A chunk is read at a time. Returns how many
     * there were.
     *
     * @param  Closure(Subscriber, list<int>, ?Risk, ?MailboxProvider): void  $callback
     */
    public function each(Closure $callback, int $chunk = 500, ?Risks $risks = null): int
    {
        $count = $last = 0;
        // As the database gave it: through the model, each fact would be
        // cast before the risk reads it.
        $row = fn (Subscriber $subscriber): object => (object) $subscriber->getAttributes();
        $isFirst = GmailInboxes::firstOf();

        $this->recipients()
            ->select([...static::COLUMNS, ...static::inboxColumn(), ...$risks?->columns() ?? []])
            ->with(['subscriptions' => fn (Relation $query): Relation => $query
                ->select(['id', 'subscriber_id', 'list_id'])
                ->whereIn('list_id', $this->listIds)
                ->where('status', SubscriptionStatus::Subscribed)])
            ->chunkById($chunk, function (Collection $subscribers) use ($callback, $risks, $row, $isFirst, &$count, &$last): void {
                $risks?->load($subscribers->map($row));

                foreach ($subscribers as $subscriber) {
                    // Whatever an audience's own conditions make of the
                    // query, nobody is mailed twice (Subqueries).
                    if ($subscriber->id === $last) {
                        continue;
                    }

                    $last = $subscriber->id;
                    $lists = $subscriber->subscriptions->map(fn (Subscription $subscription): int => $subscription->list_id)->sort()->values()->all();

                    // Taken off the lists between reading the chunk and its
                    // subscriptions (READ COMMITTED on PostgreSQL): not a
                    // recipient.
                    if ($lists === []) {
                        continue;
                    }

                    // Asked last, so a row not mailed never counts as its
                    // inbox's first.
                    if (! $isFirst($subscriber->getAttributes()['inbox'] ?? null)) {
                        continue;
                    }

                    $risk = $risks?->of($row($subscriber));
                    $callback($subscriber, $lists, $risk, $risk === null ? null : $risks->turn($row($subscriber), $risk));
                    $count++;
                }
            });

        return $count;
    }

    /**
     * How many the campaign would reach and who they are, in counts only,
     * with how many of them may bounce and whether that would pause it.
     * The recipients are read once, as plain rows, and every breakdown is
     * counted from that pass, with those left out for their address: reading
     * each as a model, as the freeze does, or asking the database for each
     * number apart, which works out who may be mailed again every time,
     * outlasts a request's time limit once an audience reaches hundreds of
     * thousands.
     *
     * A campaign that has started has no forecast: its own deliveries have
     * proven its people since, so it would read as safe.
     */
    public function preview(): AudiencePreview
    {
        $keys = CampaignList::query()->whereIn('id', $this->listIds)->pluck('key', 'id')->map(fn (mixed $key): string => (string) $key)->all();
        $lists = array_fill_keys($keys, 0);

        // Languages are counted here rather than grouped in the database,
        // whose case-insensitive collation on MySQL would merge pt_BR and
        // pt_br, which the report keeps apart.
        $locales = [];
        $providers = array_fill_keys(array_column(MailboxProvider::cases(), 'value'), 0);
        $tiers = array_fill_keys(array_column(EngagementTier::cases(), 'value'), 0);
        $leftOut = ['undeliverable' => 0, 'shared_inbox' => 0];

        $forecaster = $this->read(function (object $row, EngagementTier $tier, Risk $risk) use (&$locales, &$providers, &$tiers): void {
            $locale = $row->locale ?? 'none';
            $locales[$locale] = ($locales[$locale] ?? 0) + 1;
            $providers[$risk->provider->value]++;
            $tiers[$tier->value]++;
        }, function (array $ids) use ($keys, &$lists): void {
            $onEach = Subscription::query()
                ->whereIn('list_id', array_keys($keys))
                ->where('status', SubscriptionStatus::Subscribed)
                ->whereIntegerInRaw('subscriber_id', $ids)
                ->groupBy('list_id')
                ->selectRaw('list_id, count(*) as total')
                ->toBase()
                ->pluck('total', 'list_id');

            foreach ($onEach as $id => $total) {
                $lists[$keys[$id]] += (int) $total;
            }
        }, $leftOut);

        ksort($lists);
        ksort($locales);

        $sunset = fn (SunsetReason $reason): int => Engagement::whereSunsetFor($this->targeted()->whereNull('blocked_at')->whereNull('opted_out_at'), $reason)->count();
        $sunsetBy = [
            'time' => $sunset(SunsetReason::Time),
            'ignored_emails' => Engagement::sunsetEmails() === null ? 0 : $sunset(SunsetReason::IgnoredEmails),
        ];

        // In one pass, since every pass works out the audience's filters
        // again.
        $targeted = $this->targeted();
        $grammar = $targeted->getQuery()->getGrammar();
        $blocked = $grammar->wrap($targeted->qualifyColumn('blocked_at'));
        $optedOut = $grammar->wrap($targeted->qualifyColumn('opted_out_at'));
        $totals = $targeted->toBase()->selectRaw(
            "count(*) as targeted, coalesce(sum(case when {$blocked} is not null then 1 else 0 end), 0) as blocked, "
            ."coalesce(sum(case when {$blocked} is null and {$optedOut} is not null then 1 else 0 end), 0) as opted_out",
        )->first();

        return new AudiencePreview(
            recipients: array_sum($providers),
            targeted: (int) ($totals->targeted ?? 0),
            dropped: [
                'blocked' => (int) ($totals->blocked ?? 0),
                'opted_out' => (int) ($totals->opted_out ?? 0),
                'sunset' => array_sum($sunsetBy),
                ...$leftOut,
            ],
            byList: $lists,
            byLocale: $locales,
            byTier: $tiers,
            byProvider: $providers,
            unmatchedEmails: $this->definition->unmatchedEmails,
            sunsetBy: $sunsetBy,
            byVerdict: $forecaster->byVerdict(),
            forecast: $this->hasStarted() ? null : $forecaster->forecast(),
            waiting: $this->hasStarted() ? 0 : $forecaster->waiting(),
        );
    }

    /**
     * Whether it is a campaign's that is no longer a draft.
     */
    public function hasStarted(): bool
    {
        return $this->campaign !== null && $this->campaign->status !== CampaignStatus::Draft;
    }

    /**
     * The recipients read for their forecast alone, or null when that took
     * longer than the seconds given; by the rates given, so a freeze reads
     * its people's risks again by the same ones.
     *
     * @return ($seconds is null ? Forecaster : ?Forecaster)
     */
    public function forecaster(?int $seconds = null, ?BounceRates $rates = null): ?Forecaster
    {
        $until = $seconds === null ? null : microtime(true) + $seconds;
        $inTime = true;

        $forecaster = $this->read(chunk: function () use ($until, &$inTime): bool {
            return $inTime = $until === null || microtime(true) < $until;
        }, rates: $rates);

        return $inTime ? $forecaster : null;
    }

    /**
     * The languages the recipients read, for the pre-send checks: those with
     * none set get the default language.
     *
     * @return list<string>
     */
    public function locales(): array
    {
        return $this->recipients()
            ->whereNotNull('locale')
            ->distinct()
            ->pluck('locale')
            ->filter(fn (mixed $locale): bool => is_string($locale) && Locales::isValid($locale))
            ->sort()
            ->values()
            ->all();
    }

    /**
     * Reads the recipients once, as plain rows in id order, into a
     * forecaster that goes by the campaign's limits and pace, or by the
     * default ones without a campaign. Whom their address or its Gmail
     * inbox leaves out is told here rather than by recipients(), and
     * counted.
     *
     * @param  ?Closure(object, EngagementTier, Risk): void  $each
     * @param  ?Closure(list<int>): (bool|void)  $chunk  called with the recipients' ids of each chunk once read; false stops there
     * @param  array{undeliverable: int, shared_inbox: int}  $leftOut  added to
     */
    protected function read(?Closure $each = null, ?Closure $chunk = null, array &$leftOut = ['undeliverable' => 0, 'shared_inbox' => 0], ?BounceRates $rates = null): Forecaster
    {
        $campaign = $this->campaign ?? (new Campaign)->forceFill(['status' => CampaignStatus::Draft]);
        $drivers = app(DriverManager::class);
        $rates ??= BounceRates::current();
        [$order, $budget, $holdBack] = $this->order();
        $risks = new Risks($rates);
        $tierOf = Engagement::rowTiers();
        $leavesOut = Verdicts::leavesOut();
        $isFirst = GmailInboxes::firstOf();
        $last = 0;

        $forecaster = new Forecaster(
            $rates,
            StopLoss::thresholds($campaign),
            StopLoss::thresholds(),
            $this->pace($campaign),
            $drivers->readsBack($drivers->getDefaultDriver()),
            $order,
            $budget,
            $holdBack,
        );

        $this->targeted()->notStopped()->toBase()->select([...static::COLUMNS, ...static::inboxColumn(), ...$risks->columns()])->chunkById(static::ROW_CHUNK, function (Collection $rows) use ($forecaster, $risks, $tierOf, $leavesOut, $isFirst, $each, $chunk, &$leftOut, &$last): mixed {
            $risks->load($rows);
            $ids = [];

            foreach ($rows as $row) {
                // As each() has it.
                if ((int) $row->id === $last) {
                    continue;
                }

                $last = (int) $row->id;
                $risk = $risks->of($row);

                if ($leavesOut && $risk->verdict === AddressVerdict::Undeliverable) {
                    $leftOut['undeliverable']++;

                    continue;
                }

                // After the undeliverable, so one of them is never its
                // inbox's first, as recipients() has it.
                if (! $isFirst($row->inbox ?? null)) {
                    $leftOut['shared_inbox']++;

                    continue;
                }

                $ids[] = (int) $row->id;
                $tier = $tierOf($row);
                $forecaster->add($tier, $risk, $risks->turn($row, $risk));

                if ($each !== null) {
                    $each($row, $tier, $risk);
                }
            }

            return $chunk === null ? null : $chunk($ids);
        }, 'id');

        $forecaster->domainsDue($risks->domainsDue());

        return $forecaster;
    }

    /**
     * The order the campaign's emails go in, with its risk budget and hold
     * back: its own, over the stored defaults for a setting it lacks; the
     * stored defaults without a campaign, as one made now takes them; the
     * engagement order for one made before 1.2 or before its migration ran.
     *
     * @return array{0: SendOrder, 1: float, 2: int|float|null}
     */
    public function order(): array
    {
        if (! Stubs::ran('1.2')) {
            return [SendOrder::Engagement, 0.5, null];
        }

        $defaults = CampaignSettings::orderDefaults();
        $settings = [...$defaults['order_settings'] ?? [], ...$this->campaign->order_settings ?? []];
        $order = $this->campaign === null ? $defaults['send_order'] ?? SendOrder::Engagement : $this->campaign->send_order ?? SendOrder::Engagement;
        $budget = $settings['risk_budget'] ?? null;
        $holdBack = $settings['hold_back'] ?? null;

        return [
            $order,
            is_int($budget) || is_float($budget) ? (float) $budget : 0.5,
            is_int($holdBack) || is_float($holdBack) ? $holdBack : null,
        ];
    }

    /**
     * The inbox beside the address, which an app that hasn't run the 1.1
     * migration has no column for.
     *
     * @return list<string>
     */
    protected static function inboxColumn(): array
    {
        return GmailInboxes::known() ? ['inbox'] : [];
    }

    /**
     * The campaign's pace as its sending domain's own cap leaves it
     * (campaigns.domain_daily_caps), which the pump holds it to.
     *
     * @return array{first_day: int, daily_growth: int|float, daily_cap: ?int, per_minute: int, sending_hours: ?array{0: string, 1: string}, timezone: string}
     */
    protected function pace(Campaign $campaign): array
    {
        $pace = Pace::resolve($campaign);

        try {
            $cap = Allowance::configuredCap($this->campaign?->sendingDomain() ?? Sender::domain());
        } catch (CampaignsException) {
            // No sender set up yet, so no domain to have a cap.
            $cap = null;
        }

        return $cap === null ? $pace : [...$pace, 'daily_cap' => min($pace['daily_cap'] ?? $cap, $cap)];
    }
}

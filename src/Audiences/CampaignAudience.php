<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Audiences;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Mozex\Campaigns\Addresses\BounceRates;
use Mozex\Campaigns\Addresses\Forecaster;
use Mozex\Campaigns\Addresses\Risk;
use Mozex\Campaigns\Addresses\Risks;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Content\Locales;
use Mozex\Campaigns\Enums\CampaignStatus;
use Mozex\Campaigns\Enums\EngagementTier;
use Mozex\Campaigns\Enums\MailboxProvider;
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
use Mozex\Campaigns\Support\Engagement;
use Mozex\Campaigns\Support\Sender;

/**
 * The one query behind a campaign's audience, shared by the preview, the
 * start's count and the freeze, so the number an agent confirms is the
 * number frozen. Subscribers are selected through subqueries, never a join
 * to their subscriptions, so a person on two target lists is one row.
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
     * The targeted subscribers who may be mailed: not opted out, blocked or
     * sunset.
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
     * risks. A chunk is read at a time. Returns how many there were.
     *
     * @param  Closure(Subscriber, list<int>, ?Risk): void  $callback
     */
    public function each(Closure $callback, int $chunk = 500, ?Risks $risks = null): int
    {
        $count = 0;
        // As the database gave it: through the model, each fact would be
        // cast before the risk reads it.
        $row = fn (Subscriber $subscriber): object => (object) $subscriber->getAttributes();

        $this->recipients()
            ->select([...static::COLUMNS, ...$risks?->columns() ?? []])
            ->with(['subscriptions' => fn (Relation $query): Relation => $query
                ->select(['id', 'subscriber_id', 'list_id'])
                ->whereIn('list_id', $this->listIds)
                ->where('status', SubscriptionStatus::Subscribed)])
            ->chunkById($chunk, function (Collection $subscribers) use ($callback, $risks, $row, &$count): void {
                $risks?->load($subscribers->map($row));

                foreach ($subscribers as $subscriber) {
                    $lists = $subscriber->subscriptions->map(fn (Subscription $subscription): int => $subscription->list_id)->sort()->values()->all();

                    // Taken off the lists between reading the chunk and its
                    // subscriptions (READ COMMITTED on PostgreSQL): not a
                    // recipient.
                    if ($lists === []) {
                        continue;
                    }

                    $callback($subscriber, $lists, $risks?->of($row($subscriber)));
                    $count++;
                }
            });

        return $count;
    }

    /**
     * How many the campaign would reach and who they are, in counts only,
     * with how many of them may bounce and whether that would pause it.
     * The recipients are read once, as plain rows, and every breakdown is
     * counted from that pass: reading each as a model, as the freeze does,
     * or asking the database for each breakdown apart, which works out who
     * may be mailed again every time, outlasts a request's time limit once an
     * audience reaches hundreds of thousands.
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

        $forecaster = $this->read(function (object $row, EngagementTier $tier, Risk $risk) use (&$locales, &$providers, &$tiers): void {
            $locale = $row->locale ?? 'none';
            $locales[$locale] = ($locales[$locale] ?? 0) + 1;
            $providers[$risk->provider->value]++;
            $tiers[$tier->value]++;
        }, function (Collection $rows) use ($keys, &$lists): void {
            $onEach = Subscription::query()
                ->whereIn('list_id', array_keys($keys))
                ->where('status', SubscriptionStatus::Subscribed)
                ->whereIntegerInRaw('subscriber_id', $rows->pluck('id')->all())
                ->groupBy('list_id')
                ->selectRaw('list_id, count(*) as total')
                ->toBase()
                ->pluck('total', 'list_id');

            foreach ($onEach as $id => $total) {
                $lists[$keys[$id]] += (int) $total;
            }
        });

        ksort($lists);
        ksort($locales);

        $sunset = fn (SunsetReason $reason): int => Engagement::whereSunsetFor($this->targeted()->whereNull('blocked_at')->whereNull('opted_out_at'), $reason)->count();
        $sunsetBy = [
            'time' => $sunset(SunsetReason::Time),
            'ignored_emails' => Engagement::sunsetEmails() === null ? 0 : $sunset(SunsetReason::IgnoredEmails),
        ];

        return new AudiencePreview(
            recipients: array_sum($providers),
            targeted: $this->targeted()->count(),
            dropped: [
                'blocked' => $this->targeted()->whereNotNull('blocked_at')->count(),
                'opted_out' => $this->targeted()->whereNull('blocked_at')->whereNotNull('opted_out_at')->count(),
                'sunset' => array_sum($sunsetBy),
            ],
            byList: $lists,
            byLocale: $locales,
            byTier: $tiers,
            byProvider: $providers,
            unmatchedEmails: $this->definition->unmatchedEmails,
            sunsetBy: $sunsetBy,
            byVerdict: $forecaster->byVerdict(),
            forecast: $this->hasStarted() ? null : $forecaster->forecast(),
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
     * longer than the seconds given.
     *
     * @return ($seconds is null ? Forecaster : ?Forecaster)
     */
    public function forecaster(?int $seconds = null): ?Forecaster
    {
        $until = $seconds === null ? null : microtime(true) + $seconds;
        $inTime = true;

        $forecaster = $this->read(chunk: function () use ($until, &$inTime): bool {
            return $inTime = $until === null || microtime(true) < $until;
        });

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
     * default ones without a campaign.
     *
     * @param  ?Closure(object, EngagementTier, Risk): void  $each
     * @param  ?Closure(Collection<int, \stdClass>): (bool|void)  $chunk  called with each chunk once read; false stops there
     */
    protected function read(?Closure $each = null, ?Closure $chunk = null): Forecaster
    {
        $campaign = $this->campaign ?? (new Campaign)->forceFill(['status' => CampaignStatus::Draft]);
        $drivers = app(DriverManager::class);
        $rates = BounceRates::current();
        $risks = new Risks($rates);
        $tierOf = Engagement::rowTiers();

        $forecaster = new Forecaster(
            $rates,
            StopLoss::thresholds($campaign),
            StopLoss::thresholds(),
            $this->pace($campaign),
            $drivers->readsBack($drivers->getDefaultDriver()),
        );

        $this->recipients()->toBase()->select([...static::COLUMNS, ...$risks->columns()])->chunkById(static::ROW_CHUNK, function (Collection $rows) use ($forecaster, $risks, $tierOf, $each, $chunk): mixed {
            $risks->load($rows);

            foreach ($rows as $row) {
                $tier = $tierOf($row);
                $risk = $risks->of($row);
                $forecaster->add($tier, $risk);

                if ($each !== null) {
                    $each($row, $tier, $risk);
                }
            }

            return $chunk === null ? null : $chunk($rows);
        }, 'id');

        $forecaster->domainsDue($risks->domainsDue());

        return $forecaster;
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

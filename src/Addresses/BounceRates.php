<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Addresses;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Mozex\Campaigns\Enums\AddressVerdict;
use Mozex\Campaigns\Enums\DeliveryFailure;
use Mozex\Campaigns\Enums\MailboxProvider;
use Mozex\Campaigns\Models\Campaign;
use Mozex\Campaigns\Models\CampaignMessage;
use Mozex\Campaigns\Support\DatabaseErrors;
use Mozex\Campaigns\Support\Engagement;
use Mozex\Campaigns\Support\Stubs;
use PDOException;
use Throwable;

/**
 * How often an email to an address bounces hard, as an estimate by group
 * (Risk): the rate in campaigns.addresses.rates, blended with what this
 * app's own campaigns showed of the group.
 *
 * The app's own count only emails whose outcome says something about the
 * address: delivered, or bounced at the mailbox. One whose feedback never
 * came says nothing, so a webhook that broke doesn't read as a list that
 * never bounces, and a refusal of the sender says nothing about who was
 * written to. The configured rate stands for PRIOR emails, so ten sends
 * don't swing it and thousands outweigh it. Every campaign counts, whatever
 * became of it, since one its bounces paused tells the most.
 *
 * The unchecked learn nothing: people mailed for years and people never
 * mailed are in that group together, and the first would make a list just
 * brought in read as safe.
 *
 * They are counted once a day, as they stood when the app's day began, so a
 * preview and the freeze after it estimate alike. Only the counts are kept
 * (campaigns.cache_store); a rate changed in the config shows at once.
 */
class BounceRates
{
    /**
     * How many emails the configured rate counts for beside the app's own.
     */
    public const PRIOR = 200;

    /**
     * The newest campaigns are counted until they gave this many emails to
     * learn from, so the count stays short however many the app has sent,
     * and rests on what the providers do now.
     */
    public const ENOUGH = 200_000;

    /**
     * The most emails read for them, since an app may have sent any number
     * that teach nothing (to the unchecked, or through a driver that reads
     * nothing back) and a request waits for the day's first count.
     */
    protected const MOST_READ = 1_000_000;

    /** The most campaigns counted, however small. */
    protected const CAMPAIGNS = 500;

    /** The normal distribution's bound that holds 90% between its two sides. */
    protected const Z = 1.645;

    /** Rates when the config gives none, in percent. */
    protected const PROVIDER_RATE = 8.0;

    protected const PROVEN_RATE = 2.0;

    protected const LIKELY_SHARE = 50.0;

    protected const UNDELIVERABLE_RATE = 100.0;

    /** @var array<string, array{rate: float, low: float, high: float, own_emails: int}> */
    protected array $rates = [];

    /** @var ?array<string, float> */
    protected ?array $reasons = null;

    /**
     * @param  array<string, array{emails: int, hard: int}>  $results  the app's own, by group
     */
    public function __construct(protected array $results = []) {}

    /**
     * The rates as they stand today. The app's own results only sharpen
     * them, so whatever keeps those from being read is reported, without
     * what the query held, and the configured rates answer alone.
     */
    public static function current(): self
    {
        try {
            return new self(static::results());
        } catch (PDOException $exception) {
            report(DatabaseErrors::scrub('counting how earlier campaigns bounced', $exception));
        } catch (Throwable $exception) {
            report($exception);
        }

        return new self;
    }

    /**
     * What an email to an address risks.
     *
     * @param  list<string>  $reasons  what is against it, as Verdicts::reasons() gives them
     * @param  ?string  $noMail  its domain's state, when that says it takes no mail
     */
    public function risk(MailboxProvider $provider, AddressVerdict $verdict, array $reasons = [], ?string $noMail = null): Risk
    {
        if ($noMail !== null) {
            return new Risk($provider, $verdict, $noMail, null);
        }

        $highest = $this->rate($provider, $verdict)['rate'];
        $sets = null;

        // Only a risky address has something against it that counts: mail
        // that arrived outweighs it on a proven one, and nothing is known
        // about one no check has read.
        foreach ($verdict === AddressVerdict::Risky ? $reasons : [] as $reason) {
            $rate = $this->reasonRate($reason)['rate'] ?? 0.0;

            if ($rate > $highest) {
                $highest = $rate;
                $sets = $reason;
            }
        }

        return new Risk($provider, $verdict, $sets, (int) round(100 * $highest));
    }

    /**
     * The rate a risk's group goes by, in percent, the range it lies in with
     * 90% confidence, and how many of the app's own emails it rests on
     * beside the configured rate; null where nobody can say.
     *
     * @return ?array{rate: float, low: float, high: float, own_emails: int}
     */
    public function of(Risk $risk): ?array
    {
        return match (true) {
            $risk->chance === null => null,
            $risk->reason === null => $this->rate($risk->provider, $risk->verdict),
            default => $this->reasonRate($risk->reason),
        };
    }

    /**
     * The configured rate of the proven never starts above what an unproven
     * address at the provider is rated now, the app's own results included:
     * otherwise people whose list hardly bounced would be rated worse once
     * their mail arrived. What the proven themselves showed counts whole.
     *
     * @return array{rate: float, low: float, high: float, own_emails: int}
     */
    protected function rate(MailboxProvider $provider, AddressVerdict $verdict): array
    {
        $group = "{$provider->value}:{$verdict->value}";

        if (isset($this->rates[$group])) {
            return $this->rates[$group];
        }

        $configured = static::configured($provider, $verdict);

        if ($verdict === AddressVerdict::Proven) {
            $configured = min($configured, $this->rate($provider, AddressVerdict::Unknown)['rate']);
        }

        return $this->rates[$group] = $this->blend($configured, $this->results[$group] ?? null);
    }

    /**
     * @return ?array{rate: float, low: float, high: float, own_emails: int} null for a reason the config gives no rate
     */
    protected function reasonRate(string $reason): ?array
    {
        $this->reasons ??= static::reasonRates();
        $group = AddressVerdict::Risky->value.':'.$reason;

        return isset($this->reasons[$reason])
            ? $this->rates[$group] ??= $this->blend($this->reasons[$reason], $this->results[$group] ?? null)
            : null;
    }

    /**
     * The configured rate and the app's results as one share, with Wilson's
     * interval around it, which stays within 0 and 100 and is honest about a
     * handful of emails.
     *
     * @param  ?array{emails: int, hard: int}  $own
     * @return array{rate: float, low: float, high: float, own_emails: int}
     */
    protected function blend(float $configured, ?array $own): array
    {
        $own ??= ['emails' => 0, 'hard' => 0];
        $of = static::PRIOR + $own['emails'];
        $share = ($configured / 100 * static::PRIOR + $own['hard']) / $of;
        $square = static::Z ** 2;
        $middle = ($share + $square / (2 * $of)) / (1 + $square / $of);
        $side = static::Z / (1 + $square / $of) * sqrt($share * (1 - $share) / $of + $square / (4 * $of ** 2));

        return [
            'rate' => 100 * $share,
            'low' => 100 * max(0.0, $middle - $side),
            'high' => 100 * min(1.0, $middle + $side),
            'own_emails' => $own['emails'],
        ];
    }

    protected static function configured(MailboxProvider $provider, AddressVerdict $verdict): float
    {
        $rates = (array) config('campaigns.addresses.rates');

        if ($verdict === AddressVerdict::Proven) {
            return static::byProvider($rates['proven'] ?? null, $provider) ?? static::PROVEN_RATE;
        }

        if ($verdict === AddressVerdict::Undeliverable) {
            return static::percent($rates['undeliverable'] ?? null) ?? static::UNDELIVERABLE_RATE;
        }

        $rate = static::byProvider((array) ($rates['providers'] ?? []), $provider) ?? static::PROVIDER_RATE;

        return $verdict === AddressVerdict::Likely
            ? $rate * (static::percent($rates['likely_share'] ?? null) ?? static::LIKELY_SHARE) / 100
            : $rate;
    }

    /**
     * A provider's rate in a map of them, "other" standing for any it
     * doesn't name, or the one number given for every provider.
     */
    protected static function byProvider(mixed $rates, MailboxProvider $provider): ?float
    {
        return is_array($rates)
            ? static::percent($rates[$provider->value] ?? null) ?? static::percent($rates[MailboxProvider::Other->value] ?? null)
            : static::percent($rates);
    }

    /**
     * The reasons that go with bounces of their own, in percent.
     *
     * @return array<string, float>
     */
    protected static function reasonRates(): array
    {
        $rates = [];

        foreach ((array) config('campaigns.addresses.rates.reasons') as $reason => $rate) {
            $rate = static::percent($rate);

            if ($rate !== null) {
                $rates[(string) $reason] = $rate;
            }
        }

        return $rates;
    }

    protected static function percent(mixed $value): ?float
    {
        return is_numeric($value) ? min(100.0, max(0.0, (float) $value)) : null;
    }

    /**
     * What the app's campaigns showed, by group, as counted once today.
     *
     * @return array<string, array{emails: int, hard: int}>
     */
    protected static function results(): array
    {
        $connection = (new CampaignMessage)->getConnection();

        if (! Stubs::ran('1.1', $connection)) {
            return [];
        }

        $key = 'campaigns:bounce-results:'.sha1(Stubs::tables($connection)).':'.Engagement::today()->toDateString();
        $kept = rescue(fn (): mixed => static::cache()->get($key));

        if (is_array($kept)) {
            /** @var array<string, array{emails: int, hard: int}> */
            return $kept;
        }

        $results = static::count();
        rescue(fn (): bool => static::cache()->put($key, $results, now()->addDay()));

        return $results;
    }

    /**
     * @return array<string, array{emails: int, hard: int}>
     */
    protected static function count(): array
    {
        $today = Engagement::today()->format('Y-m-d H:i:s');
        $results = [];
        $emails = $read = 0;

        $campaigns = Campaign::query()
            ->where('started_at', '<', $today)
            ->orderByDesc('started_at')
            ->orderByDesc('id')
            ->limit(static::CAMPAIGNS)
            ->pluck('id');

        foreach ($campaigns as $campaign) {
            $messages = CampaignMessage::query()->where('campaign_id', $campaign);

            // The freeze groups all of a campaign's emails or, before the
            // 1.1 migration, none.
            if (! (clone $messages)->whereNotNull('risk_group')->exists()) {
                continue;
            }

            $groups = $messages
                ->whereNotNull('sent_at')
                ->whereNotNull('risk_group')
                ->toBase()
                ->groupBy('risk_group', 'reads_back')
                ->select(['risk_group', 'reads_back'])
                ->selectRaw('count(*) as emails')
                ->selectRaw('sum(case when failure_reason is null and delivered_at < ? then 1 else 0 end) as delivered', [$today])
                ->selectRaw('sum(case when failure_reason = ? and failed_at < ? then 1 else 0 end) as hard', [DeliveryFailure::HardBounce->value, $today])
                ->selectRaw('sum(case when failure_reason = ? and failed_at < ? then 1 else 0 end) as soft', [DeliveryFailure::SoftBounce->value, $today])
                ->get();

            foreach ($groups as $group) {
                $read += (int) $group->emails;
                $name = (string) $group->risk_group;

                if (! (bool) $group->reads_back || Risk::named($name)['verdict'] === AddressVerdict::Unchecked->value) {
                    continue;
                }

                $known = (int) $group->delivered + (int) $group->hard + (int) $group->soft;
                $results[$name] = [
                    'emails' => ($results[$name]['emails'] ?? 0) + $known,
                    'hard' => ($results[$name]['hard'] ?? 0) + (int) $group->hard,
                ];
                $emails += $known;
            }

            if ($emails >= static::ENOUGH || $read >= static::MOST_READ) {
                break;
            }
        }

        return $results;
    }

    protected static function cache(): Repository
    {
        $store = config('campaigns.cache_store');

        return Cache::store(is_string($store) && $store !== '' ? $store : null);
    }
}

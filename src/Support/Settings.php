<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Support;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Enums\SendOrder;
use Mozex\Campaigns\Models\StoredSetting;
use Mozex\Campaigns\Sending\Pace;
use Mozex\Campaigns\Sending\StopLoss;

/**
 * The settings a person changes while the app runs, read in one place: a
 * stored value (UpdateSettingsAction) wins over the config's, which wins
 * over the package's own. Each key is its config path under campaigns.;
 * nothing else can be stored. Beside them, the app's house rules for
 * agents (SetHouseRulesAction), which only the database holds.
 *
 * Bound scoped, so it lasts no longer than a request or a job: it reads
 * every key's newest row in one query at first use, and a write forgets
 * it. A read that fails (the table missing before the migration ran) is
 * thrown and never kept, so the next read tries again.
 */
class Settings
{
    public const HOUSE_RULES = 'house_rules';

    /**
     * Every key that can be stored, with the value the package ships. The
     * alert and reply-to addresses ship with none, since the package's
     * config file reads them from the environment.
     */
    public const DEFAULTS = [
        'pace.first_day' => 100,
        'pace.daily_growth' => 20,
        'pace.daily_cap' => null,
        'pace.per_minute' => 10,
        'pace.sending_hours' => null,
        'pace.timezone' => 'UTC',
        'engagement.sunset_months' => 12,
        'engagement.sunset_emails' => null,
        'addresses.leave_out_undeliverable' => true,
        'send_order.default' => 'verified',
        'send_order.risk_budget' => 0.5,
        'send_order.hold_back' => null,
        'send_order.hold_groups' => true,
        'alert_address' => null,
        'mail.reply_to' => null,
        'stop_loss.early_until' => 200,
        'stop_loss.early_hard_bounces' => 10,
        'stop_loss.early_hard_bounce_rate' => 5.0,
        'stop_loss.early_min_sends' => 50,
        'stop_loss.hard_bounce_rate' => 2.0,
        'stop_loss.hard_bounce_window' => 500,
        'stop_loss.complaints_until' => 2500,
        'stop_loss.complaints' => 2,
        'stop_loss.complaint_rate' => 0.08,
        'stop_loss.unsubscribe_rate' => 1.4,
        'stop_loss.unsubscribe_min_sends' => 500,
    ];

    /**
     * The longest sunset limits.
     */
    public const MAX_SUNSET_MONTHS = 1200;

    public const MAX_SUNSET_EMAILS = 1000;

    /**
     * The largest stop-loss count.
     */
    public const MAX_COUNT = 100_000_000;

    /**
     * The most expected hard bounces a campaign may hold back for.
     */
    public const MAX_HOLD_BACK = 1_000_000;

    /**
     * Each key's newest row, by key, once read.
     *
     * @var ?array<string, StoredSetting>
     */
    protected ?array $rows = null;

    /**
     * The request's or job's instance.
     */
    public static function current(): static
    {
        return app(static::class);
    }

    /**
     * What holds for a key: its stored value, else the config's.
     */
    public static function value(string $key): mixed
    {
        return static::current()->get($key);
    }

    /**
     * The keys that can be stored, the house rules aside.
     *
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_keys(static::DEFAULTS);
    }

    public static function isKey(string $key): bool
    {
        return array_key_exists($key, static::DEFAULTS);
    }

    public function get(string $key): mixed
    {
        $row = $this->row($key);

        return $row !== null && ! $row->isReset() ? ($row->value['value'] ?? null) : static::config($key);
    }

    /**
     * Where a key's value comes from: stored, the config, or the package's
     * own default, which the config holds as shipped.
     *
     * @return 'stored'|'config'|'default'
     */
    public function source(string $key): string
    {
        $row = $this->row($key);

        if ($row !== null && ! $row->isReset()) {
            return 'stored';
        }

        return static::same($key, static::config($key), static::DEFAULTS[$key]) ? 'default' : 'config';
    }

    /**
     * The key's newest row, a reset included, or null when it was never
     * stored. The house rules' too.
     */
    public function row(string $key): ?StoredSetting
    {
        return $this->rows()[$key] ?? null;
    }

    /**
     * The house rules' text, or null when there are none.
     */
    public function houseRules(): ?string
    {
        $value = $this->row(static::HOUSE_RULES)?->value['value'] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * Reads every key's newest row now, so a read that fails fails here.
     */
    public function load(): void
    {
        $this->rows();
    }

    /**
     * Drops what was read, so the next read sees a write.
     */
    public function forget(): void
    {
        $this->rows = null;
    }

    /**
     * @return array<string, StoredSetting>
     */
    protected function rows(): array
    {
        return $this->rows ??= static::newest()->keyBy('key')->all();
    }

    /**
     * Each key's newest row, read now: a write reads these inside its own
     * transaction, never what the request read before.
     *
     * @return Collection<int, StoredSetting>
     */
    public static function newest(): Collection
    {
        $table = (new StoredSetting)->getTable();

        // The write host, so a replica behind it never hides a change.
        return StoredSetting::query()
            ->useWritePdo()
            ->whereNotExists(fn (Builder $query): Builder => $query
                ->from($table, 'newer')
                ->whereColumn('newer.key', $table.'.key')
                ->whereColumn('newer.version', '>', $table.'.version'))
            ->get();
    }

    /**
     * The config's value for a key, as the package reads it: whole numbers
     * where it counts, addresses trimmed, a sunset_emails that isn't a whole
     * number above 0 as none, and a stop-loss limit that isn't a number, a
     * switch that is neither on nor off or a pace value left null as the
     * package's own.
     */
    public static function config(string $key): mixed
    {
        $value = config('campaigns.'.$key);
        $default = static::DEFAULTS[$key];

        return match ($key) {
            'pace.first_day', 'pace.per_minute' => $value === null ? $default : (int) $value,
            'pace.daily_growth' => match (true) {
                $value === null => $default,
                is_int($value) => $value,
                default => static::number($value) ?? $default,
            },
            'pace.daily_cap' => $value === null ? null : (int) $value,
            'pace.sending_hours' => $value,
            'pace.timezone' => $value === null ? $default : (string) $value,
            'engagement.sunset_months' => $value === null ? null : (int) $value,
            // filter_var() reads true as 1, which would stop people after one.
            'engagement.sunset_emails' => is_bool($value) ? null : (filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null),
            // An environment's "false" reads as false, a blank one as unset.
            'addresses.leave_out_undeliverable', 'send_order.hold_groups' => is_bool($value) ? $value : (is_scalar($value) && trim((string) $value) !== '' ? filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) : null) ?? $default,
            'alert_address', 'mail.reply_to' => is_string($value) && trim($value) !== '' ? trim($value) : null,
            'send_order.default' => (is_string($value) ? SendOrder::tryFrom(strtolower(trim($value))) : null)->value ?? $default,
            'send_order.risk_budget' => static::share(static::number($value)) ?? $default,
            'send_order.hold_back' => static::holdBack(static::number($value)),
            default => static::number($value) ?? $default,
        };
    }

    /**
     * A value given for a key, checked and cleaned as it is stored.
     *
     * @throws CampaignsException naming what the key takes
     */
    public static function clean(string $key, mixed $value): mixed
    {
        if (! static::isKey($key)) {
            throw CampaignsException::unknownSetting($key, static::keys());
        }

        if (str_starts_with($key, 'pace.')) {
            return Pace::validate([substr($key, 5) => $value])[substr($key, 5)];
        }

        if (str_starts_with($key, 'stop_loss.')) {
            $limit = substr($key, 10);

            if (! is_int($value) && ! is_float($value) || $value < 0) {
                throw CampaignsException::invalidStoredSetting($key, 'it is a number of at least 0');
            }

            if (in_array($limit, StopLoss::RATES, true) && $value > 100) {
                throw CampaignsException::invalidStoredSetting($key, 'it is a percentage from 0 to 100');
            }

            if (! in_array($limit, StopLoss::RATES, true) && (! is_int($value) || $value > static::MAX_COUNT)) {
                throw CampaignsException::invalidStoredSetting($key, 'it is a whole number from 0 to '.number_format(static::MAX_COUNT));
            }

            return $value;
        }

        return match ($key) {
            'engagement.sunset_months' => static::wholeOrNull($key, $value, static::MAX_SUNSET_MONTHS, 'null never sunsets anyone by time'),
            'engagement.sunset_emails' => static::wholeOrNull($key, $value, static::MAX_SUNSET_EMAILS, 'null sunsets nobody by the emails they ignore'),
            'addresses.leave_out_undeliverable', 'send_order.hold_groups' => is_bool($value) ? $value : throw CampaignsException::invalidStoredSetting($key, 'it is true or false'),
            'send_order.default' => (is_string($value) ? SendOrder::tryFrom($value) : null)->value
                ?? throw CampaignsException::invalidStoredSetting($key, 'it is "verified" or "engagement"'),
            'send_order.risk_budget' => static::share(is_int($value) || is_float($value) ? $value : null)
                ?? throw CampaignsException::invalidStoredSetting($key, 'it is a share of the stop-loss\'s limit above 0, up to 1'),
            'send_order.hold_back' => $value === null ? null : (static::holdBack(is_int($value) || is_float($value) ? $value : null)
                ?? throw CampaignsException::invalidStoredSetting($key, 'it is a number of expected hard bounces from 0 to '.number_format(static::MAX_HOLD_BACK).', or null (nobody held back)')),
            'alert_address' => static::address($key, $value) ?? throw CampaignsException::invalidStoredSetting($key, 'it is an address; it can\'t be cleared, which would silence the alerts'),
            default => static::address($key, $value),
        };
    }

    /**
     * Whether two values of a key are the same: numbers by value (the
     * config's 2.0 is a stored 2, an environment's "3" a 3), text trimmed,
     * addresses without case.
     */
    public static function same(string $key, mixed $one, mixed $other): bool
    {
        if (is_string($one) && is_string($other)) {
            return in_array($key, ['alert_address', 'mail.reply_to'], true)
                ? EmailAddress::clean($one) === EmailAddress::clean($other)
                : trim($one) === trim($other);
        }

        $first = static::number($one);
        $second = static::number($other);

        if ($first !== null && $second !== null) {
            return (float) $first === (float) $second;
        }

        return $one === $other;
    }

    /**
     * A number, or a string that holds one, as a number; else null.
     */
    protected static function number(mixed $value): int|float|null
    {
        if (is_int($value) || is_float($value)) {
            return $value;
        }

        return is_string($value) && is_numeric(trim($value)) ? trim($value) + 0 : null;
    }

    /**
     * A share above 0 and up to 1, or null.
     */
    public static function share(int|float|null $value): int|float|null
    {
        return $value !== null && $value > 0 && $value <= 1 ? $value : null;
    }

    /**
     * Expected hard bounces from 0 to MAX_HOLD_BACK, or null.
     */
    public static function holdBack(int|float|null $value): int|float|null
    {
        return $value !== null && $value >= 0 && $value <= static::MAX_HOLD_BACK ? $value : null;
    }

    /**
     * @throws CampaignsException
     */
    protected static function wholeOrNull(string $key, mixed $value, int $max, string $null): ?int
    {
        if ($value !== null && (! is_int($value) || $value < 1 || $value > $max)) {
            throw CampaignsException::invalidStoredSetting($key, "it is a whole number from 1 to {$max}, or null ({$null})");
        }

        return $value;
    }

    /**
     * @throws CampaignsException
     */
    protected static function address(string $key, mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value) || ($address = EmailAddress::normalize($value)) === null) {
            throw CampaignsException::invalidStoredSetting($key, 'it is an email address that can be mailed');
        }

        return $address;
    }
}

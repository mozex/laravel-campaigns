<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Mcp\Tools\Concerns;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Enums\SendOrder;
use Mozex\Campaigns\Models\StoredSetting;
use Mozex\Campaigns\Support\Settings;
use Mozex\Campaigns\Support\ShownText;

/**
 * The stored settings as the tools and the overview take and answer them:
 * nested as the config nests them (pace.first_day is pace, then first_day),
 * each value typed as its key holds it (a whole number, a number, text, true
 * or false, a pair of times, or null where the key takes one), so a client checking a
 * call or an answer against its schema reads each one right. Nested rather
 * than keyed by the dotted name, since some clients refuse a dot in a
 * property's name and would drop every tool with it.
 */
trait DescribesSettings
{
    /**
     * How much of who changed a setting an answer shows.
     */
    protected const CHANGED_BY_LENGTH = 100;

    /**
     * What each setting is, for the person reading a change.
     */
    protected const SETTING_DESCRIPTIONS = [
        'pace.first_day' => 'Emails on a campaign\'s first day, 1 to 10,000,000.',
        'pace.daily_growth' => 'Percent more each later day, 0 to 1,000.',
        'pace.daily_cap' => 'The most a day; null for no cap beyond the growth.',
        'pace.per_minute' => 'The most handed out a minute, 1 to 10,000.',
        'pace.sending_hours' => 'A daily window in pace.timezone, such as ["09:00", "18:00"]; null for any hour.',
        'pace.timezone' => 'The sending hours\' timezone, such as Europe/Paris.',
        'engagement.sunset_months' => 'Months a silent person is mailed before their sunset, 1 to 1,200; null for never by time.',
        'engagement.sunset_emails' => 'Campaign emails a silent person may ignore before their sunset, 1 to 1,000; null for never by ignored emails.',
        'addresses.leave_out_undeliverable' => 'Whether campaigns leave out the people no mail can reach (the verdict undeliverable); false mails them like the rest.',
        'send_order.default' => 'The order campaigns created from now on send in: verified (people mail has reached lately first, the rest spread evenly after the first day) or engagement (the engaged first).',
        'send_order.risk_budget' => 'The share of what pauses a stretch of emails its expected hard bounces may reach, which the forecast holds the verified order to, above 0 up to 1.',
        'send_order.hold_back' => 'Expected hard bounces of the people neither proven nor likely a campaign may carry, the lowest chances first, the rest waiting for a later campaign; null holds nobody back.',
        'send_order.hold_groups' => 'Whether campaigns created from now on hold the rest of a group of addresses bouncing well above its estimate while they send, until someone releases it (release_held); false leaves it to the stop-loss.',
        'alert_address' => 'Who is mailed when the stop-loss pauses a campaign, when one holds a group of addresses, at a first spam report, when the queue stalls, or when an address check finds many people no mail can reach. It can\'t be cleared.',
        'mail.reply_to' => 'Where replies to campaigns created from now on go; null for the From address.',
        'stop_loss.early_until' => 'The sends the early bounce limits cover.',
        'stop_loss.early_hard_bounces' => 'Hard bounces that pause a campaign within early_until.',
        'stop_loss.early_hard_bounce_rate' => 'Percent hard bounces that pause it within early_until, once it sent early_min_sends.',
        'stop_loss.early_min_sends' => 'Sends before early_hard_bounce_rate counts.',
        'stop_loss.hard_bounce_rate' => 'Percent hard bounces among its last hard_bounce_window sends that pause it after early_until.',
        'stop_loss.hard_bounce_window' => 'The last sends hard_bounce_rate is read over.',
        'stop_loss.complaints_until' => 'The sends the complaints count covers.',
        'stop_loss.complaints' => 'Spam reports that pause it within complaints_until.',
        'stop_loss.complaint_rate' => 'Percent spam reports that pause it after complaints_until.',
        'stop_loss.unsubscribe_rate' => 'Percent unsubscribes that pause it, once it sent unsubscribe_min_sends.',
        'stop_loss.unsubscribe_min_sends' => 'Sends before unsubscribe_rate counts.',
    ];

    /**
     * The type of a setting's value.
     */
    protected static function settingType(JsonSchema $schema, string $key): Type
    {
        return match ($key) {
            'pace.first_day', 'pace.per_minute' => $schema->integer(),
            'pace.daily_cap', 'engagement.sunset_months', 'engagement.sunset_emails' => $schema->integer()->nullable(),
            'pace.daily_growth' => $schema->number(),
            'pace.sending_hours' => $schema->array()->items($schema->string())->nullable(),
            'pace.timezone' => $schema->string(),
            'addresses.leave_out_undeliverable', 'send_order.hold_groups' => $schema->boolean(),
            'send_order.default' => $schema->string()->enum(array_column(SendOrder::cases(), 'value')),
            'send_order.hold_back' => $schema->number()->nullable(),
            'alert_address', 'mail.reply_to' => $schema->string()->nullable(),
            default => $schema->number(),
        };
    }

    /**
     * One property per setting, each from the given builder, nested as the
     * config nests them.
     *
     * @param  callable(string): Type  $property  given the setting's dotted name
     * @param  bool  $required  whether every group and setting is there
     * @return array<string, Type>
     */
    protected static function perSetting(JsonSchema $schema, callable $property, bool $required = false): array
    {
        $groups = [];

        foreach (Settings::keys() as $key) {
            $type = $property($key);

            if (! str_contains($key, '.')) {
                $groups[$key] = $required ? $type->required() : $type;

                continue;
            }

            [$group, $name] = explode('.', $key, 2);
            $groups[$group][$name] = $required ? $type->required() : $type;
        }

        return array_map(function (Type|array $group) use ($schema, $required): Type {
            if ($group instanceof Type) {
                return $group;
            }

            $object = $schema->object($group);

            return $required ? $object->required() : $object;
        }, $groups);
    }

    /**
     * Values by dotted setting name, nested as the schema nests them.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    protected static function nested(array $values): array
    {
        $nested = [];

        foreach ($values as $key => $value) {
            if (str_contains($key, '.')) {
                [$group, $name] = explode('.', $key, 2);
                $nested[$group][$name] = $value;
            } else {
                $nested[$key] = $value;
            }
        }

        return $nested;
    }

    /**
     * Nested values by dotted setting name again. A dotted name at the top
     * passes as it is; one named twice is refused, since the person approving
     * would read two values for one setting, and so is a group that isn't an
     * object of settings.
     *
     * @param  array<array-key, mixed>  $nested
     * @return array<string, mixed>
     *
     * @throws CampaignsException
     */
    protected static function flattened(array $nested): array
    {
        $values = [];
        $put = function (string $name, mixed $value) use (&$values): void {
            if (array_key_exists($name, $values)) {
                throw CampaignsException::invalidStoredSetting($name, 'it is named twice in this call');
            }

            $values[$name] = $value;
        };

        foreach ($nested as $group => $value) {
            $group = (string) $group;

            if (Settings::isKey($group)) {
                $put($group, $value);

                continue;
            }

            if (! in_array($group, static::groups(), true)) {
                $put($group, $value);

                continue;
            }

            if (! is_array($value) || $value === [] || array_is_list($value)) {
                throw CampaignsException::invalidValue("changes' {$group}", 'is an object of its settings, such as {"'.$group.'": {"'.static::firstOf($group).'": {"value": ..., "current": ...}}}');
            }

            foreach ($value as $name => $setting) {
                $put($group.'.'.$name, $setting);
            }
        }

        return $values;
    }

    /**
     * The groups the settings nest under.
     *
     * @return list<string>
     */
    protected static function groups(): array
    {
        $groups = [];

        foreach (Settings::keys() as $key) {
            if (str_contains($key, '.')) {
                $groups[] = strstr($key, '.', true);
            }
        }

        return array_values(array_unique($groups));
    }

    protected static function firstOf(string $group): string
    {
        foreach (Settings::keys() as $key) {
            if (str_starts_with($key, $group.'.')) {
                return substr($key, strlen($group) + 1);
            }
        }

        return $group;
    }

    /**
     * Who changed a stored version, cut.
     */
    protected static function changedBy(?StoredSetting $row): ?string
    {
        return ShownText::of($row?->changed_by, static::CHANGED_BY_LENGTH);
    }
}

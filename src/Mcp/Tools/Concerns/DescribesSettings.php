<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Mcp\Tools\Concerns;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Mozex\Campaigns\Models\StoredSetting;
use Mozex\Campaigns\Support\Settings;
use Mozex\Campaigns\Support\ShownText;

/**
 * The stored settings as the tools and the overview take and answer them:
 * keyed by name, each value typed as its key holds it (a whole number, a
 * number, text, a pair of times, or null where the key takes one), so a
 * client checking a call or an answer against its schema reads each one
 * right.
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
        'alert_address' => 'Who is mailed when the stop-loss pauses a campaign, at a first spam report, or when the queue stalls. It can\'t be cleared.',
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
            'alert_address', 'mail.reply_to' => $schema->string()->nullable(),
            default => $schema->number(),
        };
    }

    /**
     * One property per setting, each from the given builder.
     *
     * @param  callable(string): Type  $property
     * @return array<string, Type>
     */
    protected static function perSetting(callable $property): array
    {
        $properties = [];

        foreach (Settings::keys() as $key) {
            $properties[$key] = $property($key);
        }

        return $properties;
    }

    /**
     * Who changed a stored version, cut.
     */
    protected static function changedBy(?StoredSetting $row): ?string
    {
        return ShownText::of($row?->changed_by, static::CHANGED_BY_LENGTH);
    }
}

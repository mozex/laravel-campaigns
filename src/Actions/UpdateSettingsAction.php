<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Actions;

use Illuminate\Database\DeadlockException;
use Illuminate\Database\UniqueConstraintViolationException;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Events\SettingsChangedEvent;
use Mozex\Campaigns\Models\StoredSetting;
use Mozex\Campaigns\Support\AfterCommit;
use Mozex\Campaigns\Support\DatabaseErrors;
use Mozex\Campaigns\Support\Settings;
use PDOException;

/**
 * Changes settings while the app runs (Support\Settings), all or none. Each
 * change names the value it was written against (current), and for a reset
 * or a stop-loss limit the config's value (default): the person approving
 * the call reads the old value, the new one and the default in it, so a
 * change made meanwhile, or a config that moved, is refused with the right
 * values rather than overwritten.
 *
 * A change adds a row of the key's next version: nothing is locked, and two
 * changes of one key at once clash on the unique version, the second
 * refused, and so is one the database stops as two writers meeting. Rows
 * go in key order, so two changes of several keys can't deadlock each
 * other. Once committed, SettingsChangedEvent tells the alert of it, since
 * only some clients ask the person before a call.
 */
class UpdateSettingsAction
{
    /**
     * What a change to each group of keys reaches.
     */
    public const REACHES = [
        'pace' => 'drafts only: a campaign started or scheduled keeps the default pace it started with (speed_up_campaign and slow_down_campaign change its own)',
        'engagement' => 'every count from now on, and the people still waiting in a running campaign, each checked again before its email (one skipped stays skipped)',
        'addresses' => 'every count from now on, and the people still waiting in a running campaign, each checked again before its email (one skipped stays skipped); nobody left out when a campaign started joins it',
        'send_order' => 'campaigns created from now on; a campaign keeps the order and settings it was created with, which update_campaign changes while it is a draft',
        'alert_address' => 'the next alert',
        'mail' => 'campaigns created from now on, test emails of templates and double opt-in emails; a campaign already made keeps its own reply_to',
        'stop_loss' => 'running campaigns and their sending domain\'s last 24 hours, at the next check; a campaign\'s own thresholds still win for it',
    ];

    /**
     * What a change may hold.
     */
    protected const FIELDS = ['value', 'reset', 'current', 'default'];

    /**
     * @param  array<array-key, mixed>  $changes  by setting: ['value' => ..., 'current' => ...] or ['reset' => true, 'current' => ...], with 'default' for a reset and every stop_loss key
     * @param  ?string  $by  who changed them, kept with each version
     * @return array<string, array{from: mixed, to: mixed, reset: bool}> by setting, in key order
     *
     * @throws CampaignsException naming every change that can't be made
     */
    public function execute(array $changes, ?string $by = null): array
    {
        if ($changes === []) {
            throw CampaignsException::invalidValue('changes', 'name at least one setting');
        }

        $by = $by === null ? null : mb_substr($by, 0, 255);
        $given = [];

        foreach ($changes as $key => $change) {
            $key = (string) $key;
            $given[$key] = $this->given($key, $change);
        }

        ksort($given, SORT_STRING);

        $connection = (new StoredSetting)->getConnection();

        try {
            $applied = $connection->transaction(fn (): array => $this->apply($given, $by), 3);
        } catch (UniqueConstraintViolationException) {
            throw CampaignsException::settingsChangedMeanwhile();
        } catch (PDOException $exception) {
            // An outer transaction retries a deadlock itself.
            if ($exception instanceof DeadlockException && $connection->transactionLevel() > 0 || ! DatabaseErrors::isConcurrency($exception)) {
                throw $exception;
            }

            throw CampaignsException::settingsChangedMeanwhile();
        }

        Settings::current()->forget();
        AfterCommit::dispatch($connection, new SettingsChangedEvent(
            array_map(fn (array $change): array => ['from' => $change['from'], 'to' => $change['to']], $applied),
            $by,
        ));

        return $applied;
    }

    /**
     * A change as given, checked before anything is read.
     *
     * @return array{reset: bool, value: mixed, current: mixed, default: mixed, has_default: bool}
     *
     * @throws CampaignsException
     */
    protected function given(string $key, mixed $change): array
    {
        if (! Settings::isKey($key)) {
            throw CampaignsException::unknownSetting($key, Settings::keys());
        }

        if (! is_array($change) || array_is_list($change) && $change !== []) {
            throw CampaignsException::invalidStoredSetting($key, 'its change is an object: {"value": ..., "current": ...} or {"reset": true, "current": ...}');
        }

        $unknown = array_diff(array_map(strval(...), array_keys($change)), static::FIELDS);

        if ($unknown !== []) {
            throw CampaignsException::invalidStoredSetting($key, 'its change holds only '.implode(', ', static::FIELDS).', not '.implode(', ', array_map(fn (string $field): string => mb_strimwidth($field, 0, 40, '...'), $unknown)));
        }

        $reset = ($change['reset'] ?? false) === true;

        if (array_key_exists('reset', $change) && ! is_bool($change['reset'])) {
            throw CampaignsException::invalidStoredSetting($key, 'reset is true or false');
        }

        if ($reset === array_key_exists('value', $change)) {
            throw CampaignsException::invalidStoredSetting($key, $reset ? 'a reset gives no value' : 'its change gives a value, or reset: true to give it back to the config');
        }

        if (! array_key_exists('current', $change)) {
            throw CampaignsException::invalidStoredSetting($key, 'its change needs current, the value that holds now (get_settings), so the person sees what it replaces');
        }

        $needsDefault = $reset || str_starts_with($key, 'stop_loss.');

        if ($needsDefault && ! array_key_exists('default', $change)) {
            throw CampaignsException::invalidStoredSetting($key, 'its change needs default, the config\'s value (get_settings), so the person sees what the package would use');
        }

        return [
            'reset' => $reset,
            'value' => $reset ? null : Settings::clean($key, $change['value']),
            'current' => $change['current'],
            'default' => $change['default'] ?? null,
            'has_default' => $needsDefault,
        ];
    }

    /**
     * @param  array<string, array{reset: bool, value: mixed, current: mixed, default: mixed, has_default: bool}>  $given
     * @return array<string, array{from: mixed, to: mixed, reset: bool}>
     *
     * @throws CampaignsException
     */
    protected function apply(array $given, ?string $by): array
    {
        // Read again here, never what the request read before.
        $rows = Settings::newest()->keyBy('key');
        $wrong = [];
        $applied = [];

        foreach ($given as $key => $change) {
            /** @var ?StoredSetting $row */
            $row = $rows->get($key);
            $config = Settings::config($key);
            $holds = $row !== null && ! $row->isReset() ? ($row->value['value'] ?? null) : $config;

            if (! Settings::same($key, $change['current'], $holds) || $change['has_default'] && ! Settings::same($key, $change['default'], $config)) {
                $wrong[] = $key.' holds '.static::shown($holds).($change['has_default'] ? ' and the config\'s value is '.static::shown($config) : '');

                continue;
            }

            if ($change['reset'] && $key === 'alert_address' && $config === null) {
                throw CampaignsException::invalidStoredSetting($key, 'the config has none to give back, so a reset would silence the alerts');
            }

            $applied[$key] = ['from' => $holds, 'to' => $change['reset'] ? $config : $change['value'], 'reset' => $change['reset']];
        }

        if ($wrong !== []) {
            throw CampaignsException::settingsNotAsRead($wrong);
        }

        foreach ($applied as $key => $change) {
            /** @var ?StoredSetting $row */
            $row = $rows->get($key);

            StoredSetting::query()->create([
                'key' => $key,
                'value' => $change['reset'] ? null : ['value' => $change['to']],
                'version' => ($row->version ?? 0) + 1,
                'changed_by' => $by,
            ]);
        }

        return $applied;
    }

    /**
     * What a change to a setting reaches.
     */
    public static function reaches(string $key): string
    {
        return static::REACHES[str_contains($key, '.') ? strstr($key, '.', true) : $key];
    }

    protected static function shown(mixed $value): string
    {
        return mb_strimwidth((string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 0, 300, '...');
    }
}

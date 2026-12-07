<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Support;

use Illuminate\Contracts\Config\Repository;

/**
 * Gives the campaigns queue a Horizon supervisor when the app runs Horizon
 * and none works that queue yet: a "campaigns" supervisor in
 * horizon.defaults, which Horizon merges into every environment, and the
 * queue's long-wait threshold. Horizon builds its supervisors from config
 * each time it starts, after every provider booted, so one added here runs
 * with the app's own, and a cached config keeps it.
 *
 * Supervisors are read as Horizon builds them (ProvisioningPlan): the
 * defaults merged under each environment's own, a queue given as a list,
 * a comma-separated string or not at all (the connection's own queue), a
 * supervisor without a connection working the default one. A supervisor
 * that already works the queue on that connection, or one named
 * "campaigns", means the app set it up, and nothing is added: a second
 * supervisor would start more workers than the queue's pace wants.
 *
 * Only on a Redis connection, which is all Horizon runs, and only when the
 * connection's retry_after leaves room for the longest jobs; below that the
 * overview names the setting instead (CampaignsQueue::note()).
 */
class HorizonSupervisor
{
    public const NAME = 'campaigns';

    /**
     * The supervisor's settings, beyond its connection and queue.
     */
    public const SETTINGS = [
        'maxProcesses' => 2,
        'timeout' => CampaignsQueue::TIMEOUT,
        'tries' => 1,
    ];

    /**
     * Adds the supervisor and the wait threshold when they are missing.
     * Returns whether the supervisor was added.
     */
    public static function add(Repository $config): bool
    {
        $connection = CampaignsQueue::connection($config);
        $queue = CampaignsQueue::name($config);
        $settings = CampaignsQueue::settings($config);
        $retryAfter = CampaignsQueue::retryAfter($config);

        if ($queue === '' || ($settings['driver'] ?? null) !== 'redis' || $retryAfter === null || $retryAfter < CampaignsQueue::RETRY_AFTER) {
            return false;
        }

        if (static::supervised($config, $connection, $queue)) {
            return false;
        }

        $config->set('horizon.defaults.'.static::NAME, [
            'connection' => $connection,
            'queue' => [$queue],
            ...static::SETTINGS,
        ]);

        // By the whole map: the key holds a colon and the connection's name,
        // which may hold a dot.
        /** @var array<string, mixed> $waits */
        $waits = (array) $config->get('horizon.waits', []);

        if (! array_key_exists("{$connection}:{$queue}", $waits)) {
            $waits["{$connection}:{$queue}"] = CampaignsQueue::RETRY_AFTER;
            $config->set('horizon.waits', $waits);
        }

        return true;
    }

    /**
     * Whether a supervisor Horizon would build works the queue on the
     * connection, or one is named "campaigns".
     */
    public static function supervised(Repository $config, string $connection, string $queue): bool
    {
        foreach (static::supervisors($config) as $name => $options) {
            if ($name === static::NAME) {
                return true;
            }

            $own = $options['connection'] ?? null;
            $own = is_string($own) && trim($own) !== '' ? trim($own) : (string) $config->get('queue.default');

            if ($own === $connection && in_array($queue, static::queues($config, $own, $options['queue'] ?? null), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every supervisor of every environment, the defaults merged in, and the
     * defaults on their own (what an environment added later would get).
     *
     * @return iterable<string, array<string, mixed>>
     */
    protected static function supervisors(Repository $config): iterable
    {
        $defaults = $config->get('horizon.defaults', []);
        $defaults = is_array($defaults) ? $defaults : [];

        foreach ($defaults as $name => $options) {
            if (is_array($options)) {
                yield (string) $name => $options;
            }
        }

        $environments = $config->get('horizon.environments', []);

        foreach (is_array($environments) ? $environments : [] as $plan) {
            if (! is_array($plan)) {
                continue;
            }

            foreach (array_replace_recursive($defaults, $plan) as $name => $options) {
                if (is_array($options)) {
                    yield (string) $name => $options;
                }
            }
        }
    }

    /**
     * A supervisor's queues, as Horizon reads its queue setting.
     *
     * @return list<string>
     */
    protected static function queues(Repository $config, string $connection, mixed $queue): array
    {
        if (is_array($queue)) {
            $queue = implode(',', array_filter($queue, 'is_string'));
        }

        // By the whole map, since a connection's name may hold a dot.
        if (! is_string($queue) || trim($queue) === '') {
            $connections = (array) $config->get('queue.connections', []);
            $settings = $connections[$connection] ?? null;
            $queue = is_array($settings) ? ($settings['queue'] ?? null) : null;
        }

        return is_string($queue) ? array_values(array_filter(array_map('trim', explode(',', $queue)), fn (string $name): bool => $name !== '')) : [];
    }
}

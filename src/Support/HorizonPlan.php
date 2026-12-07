<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Support;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Str;

/**
 * The supervisors Horizon would start on this server, read from config the
 * way `php artisan horizon` reads it (its ProvisioningPlan): the
 * environment is horizon.env, else app.env; the first key of
 * horizon.environments matching it as a Str::is() pattern is the one
 * deployed, horizon.defaults merged under it; a supervisor whose
 * maxProcesses is 0 isn't started. Read from plain config rather than
 * through Horizon's classes, which an app without Horizon lacks.
 *
 * HorizonSupervisor asks whether any environment works the queue, to know
 * whether to add a supervisor; this asks what this server would run.
 */
class HorizonPlan
{
    /**
     * A worker's timeout when its supervisor sets none, as Horizon has it.
     */
    public const DEFAULT_TIMEOUT = 60;

    /**
     * The environment Horizon starts in here.
     */
    public static function environment(?Repository $config = null): string
    {
        $config ??= config();
        $environment = $config->get('horizon.env') ?? $config->get('app.env');

        return is_string($environment) ? $environment : '';
    }

    /**
     * The key of horizon.environments Horizon deploys here, or null when
     * none matches, which starts no supervisor at all.
     */
    public static function deployed(?Repository $config = null): ?string
    {
        $config ??= config();
        $environments = $config->get('horizon.environments', []);
        $environment = static::environment($config);

        foreach (is_array($environments) ? $environments : [] as $key => $plan) {
            if (Str::is((string) $key, $environment)) {
                return (string) $key;
            }
        }

        return null;
    }

    /**
     * The supervisors Horizon starts here that work the queue on the
     * connection, by name, each with its workers' timeout in seconds.
     *
     * @return array<string, int>
     */
    public static function working(string $connection, string $queue, ?Repository $config = null): array
    {
        $config ??= config();
        $key = static::deployed($config);

        if ($key === null) {
            return [];
        }

        $defaults = $config->get('horizon.defaults', []);
        $plan = ((array) $config->get('horizon.environments', []))[$key] ?? [];
        $working = [];

        foreach (array_replace_recursive(is_array($defaults) ? $defaults : [], is_array($plan) ? $plan : []) as $name => $options) {
            if (! is_array($options) || static::setting($options, ['processes', 'max_processes', 'maxProcesses'], 1) <= 0) {
                continue;
            }

            $own = $options['connection'] ?? null;
            $own = is_string($own) && trim($own) !== '' ? trim($own) : (string) $config->get('queue.default');

            if ($own === $connection && in_array($queue, static::queues($config, $own, $options['queue'] ?? null), true)) {
                $working[(string) $name] = static::setting($options, ['timeout'], static::DEFAULT_TIMEOUT);
            }
        }

        return $working;
    }

    /**
     * A numeric setting under any of its names, the last given winning, as
     * Horizon renames them to one key in order.
     *
     * @param  array<mixed>  $options
     * @param  list<string>  $names
     */
    protected static function setting(array $options, array $names, int $default): int
    {
        $value = $default;

        foreach ($options as $name => $given) {
            if (in_array($name, $names, true) && is_numeric($given)) {
                $value = (int) $given;
            }
        }

        return $value;
    }

    /**
     * A supervisor's queues: a list, a comma-separated string, or the
     * connection's own queue when it names none.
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
            $settings = ((array) $config->get('queue.connections', []))[$connection] ?? null;
            $queue = is_array($settings) ? ($settings['queue'] ?? null) : null;
        }

        return is_string($queue) ? array_values(array_filter(array_map('trim', explode(',', $queue)), fn (string $name): bool => $name !== '')) : [];
    }
}

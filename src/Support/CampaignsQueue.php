<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Support;

use Illuminate\Contracts\Config\Repository;

/**
 * The queue the package's jobs run on (campaigns.queue), and what its
 * connection must allow: the longest jobs (a large freeze, the checks) run
 * up to 300 seconds, a worker's timeout sits above that, and the
 * connection's retry_after above the timeout, or a second worker takes a
 * job the first is still running.
 */
class CampaignsQueue
{
    /**
     * The least retry_after the connection may have, in seconds.
     */
    public const RETRY_AFTER = 360;

    /**
     * A worker's timeout for the queue, in seconds.
     */
    public const TIMEOUT = 330;

    /**
     * The connection's name: campaigns.queue.connection, else the app's
     * default connection, as a job given a null or blank one uses.
     */
    public static function connection(?Repository $config = null): string
    {
        $config ??= config();
        $name = $config->get('campaigns.queue.connection');

        return is_string($name) && trim($name) !== '' ? trim($name) : (string) $config->get('queue.default');
    }

    /**
     * The queue's name (campaigns.queue.name).
     */
    public static function name(?Repository $config = null): string
    {
        $config ??= config();

        return trim((string) $config->get('campaigns.queue.name'));
    }

    /**
     * The connection's settings, or null for a connection the app doesn't
     * define.
     *
     * @return ?array<string, mixed>
     */
    public static function settings(?Repository $config = null): ?array
    {
        $config ??= config();

        /** @var array<string, mixed> $connections */
        $connections = (array) $config->get('queue.connections', []);
        $settings = $connections[static::connection($config)] ?? null;

        /** @var ?array<string, mixed> $settings */
        return is_array($settings) ? $settings : null;
    }

    /**
     * After how many seconds the connection hands a running job to another
     * worker, for the drivers that have the setting (Redis and the
     * database); null for one without it (sync, SQS, whose visibility
     * timeout is set in AWS). Unset, it is Laravel's default of 60.
     */
    public static function retryAfter(?Repository $config = null): ?int
    {
        $settings = static::settings($config);
        $driver = $settings['driver'] ?? null;

        if (! in_array($driver, ['redis', 'database'], true)) {
            return null;
        }

        $value = $settings['retry_after'] ?? null;

        return is_numeric($value) ? (int) $value : 60;
    }

    /**
     * The overview's note while the connection hands jobs over sooner than
     * the longest jobs run; null when it doesn't.
     */
    public static function note(?Repository $config = null): ?string
    {
        $retryAfter = static::retryAfter($config);

        if ($retryAfter === null || $retryAfter >= static::RETRY_AFTER) {
            return null;
        }

        $connection = static::connection($config);

        return "The campaigns queue's connection ({$connection}) hands a job to another worker after {$retryAfter} seconds (retry_after in config/queue.php), under the ".static::RETRY_AFTER.' a large start or the pre-send checks may need: another worker can run the same job while the first still does. Set it to '.static::RETRY_AFTER.' or more.'.Docs::see(Docs::INSTALLATION);
    }
}

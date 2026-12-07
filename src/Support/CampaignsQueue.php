<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Support;

use Carbon\CarbonInterface;
use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Facades\Queue;
use Throwable;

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
     * The drivers that never hold a job: sync runs it as it is pushed,
     * deferred after the response, background in a process of its own, and
     * null drops it. Nothing waits on them, so there is no age to read and
     * nothing to say about it.
     */
    public const UNQUEUED_DRIVERS = ['sync', 'deferred', 'background', 'null'];

    /**
     * The drivers whose queue tells when its oldest waiting job was queued.
     * SQS and beanstalkd answer null whatever waits, which would read as an
     * empty queue, so they and every other driver count as unable to say.
     */
    public const DATED_DRIVERS = ['redis', 'database'];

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
     * The connection the queue's jobs go to: the campaigns connection, or a
     * failover connection's first, which takes its jobs while it works;
     * '' for a failover that lists none.
     */
    public static function through(?Repository $config = null): string
    {
        $config ??= config();
        $settings = static::settings($config);

        if (($settings['driver'] ?? null) !== 'failover') {
            return static::connection($config);
        }

        $first = ((array) ($settings['connections'] ?? []))[0] ?? null;

        return is_string($first) ? $first : '';
    }

    /**
     * After how many seconds the connection hands a running job to another
     * worker, for the drivers that have the setting (Redis and the
     * database); null for one without it (sync, SQS, whose visibility
     * timeout is set in AWS). Unset, it is Laravel's default of 60.
     */
    public static function retryAfter(?Repository $config = null): ?int
    {
        $config ??= config();

        // A failover connection's jobs go to its first connection while it
        // works, whose setting is the one that counts.
        $settings = ((array) $config->get('queue.connections', []))[static::through($config)] ?? null;
        $settings = is_array($settings) ? $settings : null;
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
        $through = static::through($config);
        $named = $through === $connection ? $connection : "{$connection}, through {$through}";

        return "The campaigns queue's connection ({$named}) hands a job to another worker after {$retryAfter} seconds (retry_after in config/queue.php), under the ".static::RETRY_AFTER.' a large start or the pre-send checks may need: another worker can run the same job while the first still does. Set it to '.static::RETRY_AFTER.' or more.'.Docs::see(Docs::INSTALLATION);
    }

    /**
     * How long the queue's jobs wait: when its oldest waiting job was
     * queued (on the database, when it came due, so a delayed job counts
     * from then), null when none waits; and, when the connection can't
     * tell, the overview's note saying why (unread), with the time null.
     *
     * Only Redis and the database are asked, a failover connection through
     * its first connection, which takes its jobs while it works; a driver
     * that holds no jobs gives nothing and no note. The answer is checked
     * with is_numeric() (a database may hand the column back as a string),
     * and a read that throws (Redis down, no jobs table) is caught and never
     * reported, since the pump reads it every minute; it is a note instead.
     * Only a null answer is an empty queue: anything that can't answer is
     * never read as one, or a stopped worker would go unnoticed.
     *
     * @return array{oldest: ?CarbonInterface, unread: ?string}
     */
    public static function oldestJob(?Repository $config = null): array
    {
        $config ??= config();
        $connection = static::connection($config);
        $read = $connection;
        $settings = static::settings($config);

        if (($settings['driver'] ?? null) === 'failover') {
            /** @var array<string, mixed> $connections */
            $connections = (array) $config->get('queue.connections', []);
            $first = ((array) ($settings['connections'] ?? []))[0] ?? null;
            $read = is_string($first) ? $first : '';
            $settings = is_array($connections[$read] ?? null) ? $connections[$read] : null;
        }

        $driver = $settings['driver'] ?? null;
        $shown = ShownText::of($connection, 50).($read === $connection ? '' : ', through '.ShownText::of($read, 50));

        if (in_array($driver, static::UNQUEUED_DRIVERS, true)) {
            return ['oldest' => null, 'unread' => null];
        }

        if (! in_array($driver, static::DATED_DRIVERS, true)) {
            $why = is_string($driver) ? 'its driver, '.ShownText::of($driver, 50).', keeps no such time' : 'config/queue.php doesn\'t define it';

            return ['oldest' => null, 'unread' => static::unread($shown, $why, ': a Redis or database connection can')];
        }

        try {
            $ask = static::asker(Queue::connection($read));

            if ($ask === null) {
                return ['oldest' => null, 'unread' => static::unread($shown, 'its queue class has no creationTimeOfOldestPendingJob()')];
            }

            $time = $ask(static::name($config));
        } catch (Throwable) {
            return ['oldest' => null, 'unread' => static::unread($shown, 'reading it failed')];
        }

        if ($time !== null && ! is_numeric($time)) {
            return ['oldest' => null, 'unread' => static::unread($shown, 'its answer wasn\'t a time')];
        }

        // In the app's timezone, as the alert mail shows it.
        return ['oldest' => $time === null ? null : now()->setTimestamp((int) $time), 'unread' => null];
    }

    /**
     * The queue's own read, or null for a queue class without it: Laravel
     * 12 has it on every queue it ships but not on the contract, so a queue
     * class an app registers may lack it. Its answer is untyped, whatever
     * the contract's docblock says: the database hands its column back as
     * a string on some drivers.
     *
     * @return ?Closure(string): mixed
     */
    protected static function asker(object $queue): ?Closure
    {
        return method_exists($queue, 'creationTimeOfOldestPendingJob')
            ? fn (string $name): mixed => $queue->creationTimeOfOldestPendingJob($name)
            : null;
    }

    protected static function unread(string $connection, string $why, string $fix = ''): string
    {
        return "The campaigns queue's connection ({$connection}) can't say how long its jobs wait ({$why}), so sending.oldest_job_at is null and nobody is alerted when no worker takes them{$fix}.";
    }
}

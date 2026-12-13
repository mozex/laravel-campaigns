<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Support;

use Carbon\CarbonInterface;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Mozex\Campaigns\Actions\PumpCampaignsAction;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\CampaignsServiceProvider;
use Mozex\Campaigns\Contracts\CampaignDriver;
use Mozex\Campaigns\Contracts\Drivers\ChecksMailer;
use Mozex\Campaigns\Sending\Drivers\DriverManager;
use Mozex\Campaigns\Sending\Drivers\FakesDriver;
use Mozex\Campaigns\Sending\SendFailed;
use Throwable;

/**
 * What campaigns:check reads from the app's config and database: the
 * driver and its mailer, the queue and Horizon, the cache store, the
 * scheduler, the migrations and the pages' settings. Each answers lines;
 * a failed one is a piece a campaign needs, which the command exits 1 on.
 */
class SetupChecks
{
    /**
     * How old the pump's mark may be, in seconds: it runs every minute.
     */
    public const PUMP_STALE_AFTER = 300;

    /**
     * The cache drivers that keep nothing another process can read.
     */
    public const UNKEPT_CACHE_DRIVERS = ['array', 'null'];

    /**
     * The active driver, or the failed line saying why it can't be built.
     * A creator's own exception is named by its class alone, since its
     * message is the app's and may quote a setting.
     */
    public static function build(DriverManager $drivers): CampaignDriver|SetupCheck
    {
        try {
            return $drivers->active();
        } catch (CampaignsException $exception) {
            return SetupCheck::fail('driver', $exception->getMessage());
        } catch (Throwable $exception) {
            return SetupCheck::fail('driver', 'The "'.$drivers->getDefaultDriver().'" driver (campaigns.driver) can\'t be built: its creator threw '.class_basename($exception).'.');
        }
    }

    /**
     * The driver and its mailer: the fake never sends in production, and a
     * mailer the next send would refuse fails, in the driver's own words.
     *
     * @return list<SetupCheck>
     */
    public static function driver(CampaignDriver $driver, string $name): array
    {
        if (app()->isProduction() && in_array(FakesDriver::class, class_uses_recursive($driver), true)) {
            return [SetupCheck::fail('driver', "\"{$name}\" sends nothing, which production never sends through: set campaigns.driver (CAMPAIGNS_DRIVER) to a driver that delivers.")];
        }

        $lines = [SetupCheck::ok('driver', "\"{$name}\" builds.")];
        $checks = DriverManager::ability($driver, ChecksMailer::class);

        if ($checks === null) {
            $lines[] = SetupCheck::warn('mailer', "not checked: the \"{$name}\" driver has no way to check the mailer it sends through before a send.");

            return $lines;
        }

        try {
            $checks->checkMailer();
        } catch (SendFailed $exception) {
            $lines[] = SetupCheck::fail('mailer', $exception->getMessage());

            return $lines;
        } catch (Throwable $exception) {
            $lines[] = SetupCheck::fail('mailer', 'checking it threw '.class_basename($exception).'.');

            return $lines;
        }

        $lines[] = SetupCheck::ok('mailer', 'the campaigns mailer "'.trim(Sender::mailer())."\" is one the \"{$name}\" driver sends through.");

        return $lines;
    }

    /**
     * The campaigns queue's connection, its retry_after, and the Horizon
     * supervisors working it while Horizon's provider is loaded (never
     * autoloaded, so an app without Horizon loads nothing).
     *
     * @return list<SetupCheck>
     */
    public static function queue(): array
    {
        $connection = CampaignsQueue::connection();
        $queue = CampaignsQueue::name();
        $settings = CampaignsQueue::settings();

        if ($settings === null) {
            return [SetupCheck::fail('queue', "the campaigns queue's connection \"{$connection}\" isn't one of config/queue.php's connections: set campaigns.queue.connection (CAMPAIGNS_QUEUE_CONNECTION), or leave it unset for the app's default connection.")];
        }

        $driver = $settings['driver'] ?? null;
        $driver = is_string($driver) ? $driver : '';

        // A failover connection's jobs go to its first connection while it
        // works, so that one's driver, retry_after and workers are judged.
        $through = CampaignsQueue::through();

        if ($driver === 'failover') {
            $firstSettings = ((array) config('queue.connections', []))[$through] ?? null;

            if (! is_array($firstSettings)) {
                return [SetupCheck::fail('queue', $through === ''
                    ? "the campaigns queue's connection \"{$connection}\" is a failover connection that lists no connections: list them in its connections in config/queue.php."
                    : "the campaigns queue's connection \"{$connection}\" is a failover connection whose first connection, \"{$through}\", isn't one of config/queue.php's connections: define it, or list one that is first.")];
            }

            $driver = is_string($firstSettings['driver'] ?? null) ? $firstSettings['driver'] : '';
        }

        if (in_array($driver, CampaignsQueue::UNQUEUED_DRIVERS, true)) {
            $text = "\"{$through}\" uses the {$driver} driver, which keeps no queue: each send, start and feedback job runs inside the request or command that queued it, or not at all. Point campaigns.queue.connection (CAMPAIGNS_QUEUE_CONNECTION) at a redis or database connection with a worker.";

            return [app()->isProduction() ? SetupCheck::fail('queue', $text) : SetupCheck::warn('queue', $text.' Fine for a local try.')];
        }

        $lines = [SetupCheck::ok('queue', "jobs go to \"{$queue}\" on \"{$connection}\"".($through === $connection ? " ({$driver})." : ", through \"{$through}\" ({$driver}) while it works."))];
        $retryAfter = CampaignsQueue::retryAfter();

        if ($retryAfter !== null) {
            $lines[] = $retryAfter < CampaignsQueue::RETRY_AFTER
                ? SetupCheck::fail('retry_after', "\"{$through}\" hands a job to another worker after {$retryAfter} seconds, under the ".CampaignsQueue::RETRY_AFTER.' a large start or the pre-send checks may need, so a second worker can run a job the first still runs: set its retry_after in config/queue.php to '.CampaignsQueue::RETRY_AFTER.' or more.')
                : SetupCheck::ok('retry_after', "{$retryAfter} seconds.");
        }

        if ($driver === 'redis' && class_exists('Laravel\Horizon\HorizonServiceProvider', false)) {
            $lines = [...$lines, ...static::horizon($through, $queue, $retryAfter)];
        }

        return $lines;
    }

    /**
     * The cache store the package keeps its locks and marks in, and the
     * pump's mark read from it: unset warns, since the app's default store
     * is often one a deploy flushes; a name config/cache.php lacks, a store
     * that keeps nothing between processes, or one that can't be read
     * fails. Read here rather than through PumpCampaignsAction::lastRun(),
     * which reports a failed read: the check changes nothing, the error
     * tracker included.
     *
     * @return array{0: SetupCheck, 1: ?CarbonInterface}
     */
    public static function cache(): array
    {
        $store = config('campaigns.cache_store');
        $store = is_string($store) && trim($store) !== '' ? $store : null;

        if ($store !== null) {
            // By the whole map, since a store's name may hold a dot.
            $stores = (array) config('cache.stores', []);

            if (! array_key_exists($store, $stores) || ! is_array($stores[$store])) {
                return [SetupCheck::fail('cache store', "campaigns.cache_store names \"{$store}\", which isn't one of config/cache.php's stores."), null];
            }

            $driver = $stores[$store]['driver'] ?? null;
            $driver = is_string($driver) ? $driver : '';

            if (in_array($driver, static::UNKEPT_CACHE_DRIVERS, true)) {
                return [SetupCheck::fail('cache store', "campaigns.cache_store names \"{$store}\", whose {$driver} driver keeps nothing another process reads: the scheduler's locks and the pump's mark never reach it."), null];
            }
        }

        try {
            $mark = Cache::store($store)->get(PumpCampaignsAction::LAST_RUN);
        } catch (Throwable $exception) {
            return [SetupCheck::fail('cache store', ($store === null ? 'the app\'s default store' : 'campaigns.cache_store').' can\'t be read ('.class_basename($exception).').'), null];
        }

        // Redis keeps a number unserialized and gives it back as a string.
        $lastRun = is_numeric($mark) ? Carbon::createFromTimestamp((int) $mark) : null;

        if ($store === null) {
            $default = config('cache.default');

            return [SetupCheck::warn('cache store', 'campaigns.cache_store is unset, so the app\'s default store'.(is_string($default) ? " (\"{$default}\")" : '').' holds the scheduler\'s locks and the pump\'s mark, and a deploy that clears the cache drops them: point it at a store your deploys keep (CAMPAIGNS_CACHE_STORE).'), $lastRun];
        }

        return [SetupCheck::ok('cache store', "\"{$store}\" ({$driver})."), $lastRun];
    }

    /**
     * Whether the scheduler runs, by the mark the pump leaves each minute in
     * the cache store, as the cache line read it; skipped when that line
     * failed.
     */
    public static function scheduler(SetupCheck $cache, ?CarbonInterface $last): SetupCheck
    {
        if ($cache->failed()) {
            return SetupCheck::skip('scheduler', 'not read, since campaigns.cache_store can\'t hold or give back the pump\'s mark.');
        }

        $named = $cache->status === SetupCheck::OK;
        $run = 'php artisan schedule:run every minute (or schedule:work)';

        if ($last === null) {
            return $named
                ? SetupCheck::fail('scheduler', "the pump has left no mark in campaigns.cache_store: run {$run}. After a first deploy, give it two minutes and check again.")
                : SetupCheck::warn('scheduler', "the pump has left no mark in the app's default store: the scheduler isn't running ({$run}), or a deploy cleared the store.");
        }

        $seconds = (int) max(0, $last->diffInSeconds(now(), false));

        if ($seconds > static::PUMP_STALE_AFTER) {
            return SetupCheck::fail('scheduler', 'the pump last ran '.intdiv($seconds, 60)." minutes ago: run {$run}.");
        }

        return SetupCheck::ok('scheduler', "the pump ran {$seconds} seconds ago.");
    }

    /**
     * Whether every migration stub has run, by the migrator's list: a
     * published file is named with a date before the stub's name.
     */
    public static function migrations(): SetupCheck
    {
        /** @var Migrator $migrator */
        $migrator = app('migrator');

        try {
            $ran = $migrator->repositoryExists() ? array_map('strval', $migrator->getRepository()->getRan()) : [];
        } catch (Throwable $exception) {
            return SetupCheck::fail('migrations', 'the database can\'t be read ('.class_basename($exception).').');
        }

        $missing = array_values(array_filter(CampaignsServiceProvider::MIGRATIONS, function (string $stub) use ($ran): bool {
            foreach ($ran as $migration) {
                if ($migration === $stub || str_ends_with($migration, "_{$stub}")) {
                    return false;
                }
            }

            return true;
        }));

        return $missing === []
            ? SetupCheck::ok('migrations', 'every one has run.')
            : SetupCheck::fail('migrations', 'not run: '.implode(', ', $missing).'. Run php artisan campaigns:install, then php artisan migrate.');
    }

    /**
     * The pages' settings the pages leave out, since they can't use them.
     */
    public static function pageLook(): SetupCheck
    {
        $invalid = PageLook::invalid();

        if ($invalid === []) {
            return SetupCheck::ok('page look', 'every setting given is used.');
        }

        $named = [];

        foreach ($invalid as $key => $takes) {
            $named[] = "campaigns.pages.{$key} isn't {$takes}";
        }

        return SetupCheck::warn('page look', implode('; ', $named).', so the pages leave it out.');
    }

    /**
     * The supervisors Horizon would start here for the queue: none warns,
     * since a worker may run outside Horizon; one whose timeout reaches the
     * connection's retry_after fails.
     *
     * @return list<SetupCheck>
     */
    protected static function horizon(string $connection, string $queue, ?int $retryAfter): array
    {
        $environment = HorizonPlan::environment();
        $deployed = HorizonPlan::deployed();

        if ($deployed === null) {
            return [SetupCheck::warn('horizon', "no key of horizon.environments matches \"{$environment}\", so Horizon starts no supervisor here, none for \"{$queue}\" on \"{$connection}\" either.")];
        }

        $working = HorizonPlan::working($connection, $queue);

        if ($working === []) {
            return [SetupCheck::warn('horizon', "Horizon's \"{$deployed}\" environment starts no supervisor working \"{$queue}\" on \"{$connection}\": add one to config/horizon.php, or leave campaigns.queue.horizon on for the package's own.")];
        }

        $lines = [];

        foreach ($working as $name => $timeout) {
            if ($retryAfter !== null && $timeout >= $retryAfter) {
                $lines[] = SetupCheck::fail('horizon', "the supervisor \"{$name}\" works \"{$queue}\" with a {$timeout}-second timeout, at or past the connection's retry_after ({$retryAfter}), so another worker can take a job the first still runs: give it a timeout under retry_after (".CampaignsQueue::TIMEOUT.' under '.CampaignsQueue::RETRY_AFTER.').');
            }
        }

        return $lines !== [] ? $lines : [SetupCheck::ok('horizon', "Horizon's \"{$deployed}\" environment works \"{$queue}\" with ".implode(', ', array_map(fn (int|string $name): string => "\"{$name}\"", array_keys($working))).'.')];
    }
}

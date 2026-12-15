<?php

declare(strict_types=1);

use Illuminate\Cache\ArrayStore;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Laravel\Horizon\HorizonServiceProvider;
use Laravel\Horizon\ProvisioningPlan;
use Mozex\Campaigns\Actions\PumpCampaignsAction;
use Mozex\Campaigns\Addresses\Dns\Resolver;
use Mozex\Campaigns\Addresses\Dns\StaticResolver;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\CampaignsServiceProvider;
use Mozex\Campaigns\Contracts\CampaignDriver;
use Mozex\Campaigns\Contracts\Drivers\SetsUpWebhooks;
use Mozex\Campaigns\Enums\SendFailure;
use Mozex\Campaigns\Facades\Campaigns;
use Mozex\Campaigns\Http\Controllers\WebhookController;
use Mozex\Campaigns\Http\Middleware\PageHeaders;
use Mozex\Campaigns\Sending\OutgoingMessage;
use Mozex\Campaigns\Sending\SendFailed;
use Mozex\Campaigns\Sending\SendReceipt;
use Mozex\Campaigns\Support\HorizonPlan;
use Mozex\Campaigns\Support\NetworkProbes;
use Mozex\Campaigns\Support\RouteProbes;
use Symfony\Component\HttpFoundation\Response;

/**
 * Answers every request whose path matches $path with $status itself, as
 * a middleware an app put in front of its routes would; when $changes is
 * set, it changes what a request may change in a process instead (the
 * default guard, the locale) and lets the request through.
 */
class CheckCommandAnswers
{
    public static string $path = '*';

    public static int $status = 200;

    public static bool $changes = false;

    public static ?string $policy = null;

    public function handle(Request $request, Closure $next): Response
    {
        if (static::$policy !== null) {
            $response = $next($request);
            $response->headers->set('Content-Security-Policy', static::$policy);

            return $response;
        }

        if (static::$changes) {
            Auth::shouldUse('campaigns');
            app()->setLocale('de');

            return $next($request);
        }

        if (! $request->is(static::$path)) {
            return $next($request);
        }

        return response('', static::$status, static::$status >= 300 && static::$status < 400 ? ['Location' => 'https://app.example.com/login'] : []);
    }
}

/**
 * A driver whose service's webhooks are listed through it: the events it
 * was given, or the refusal it was told to throw.
 */
class CheckCommandWebhookLister implements CampaignDriver, SetsUpWebhooks
{
    public ?string $asked = null;

    /**
     * @param  array<string, bool>  $events
     */
    public function __construct(public array $events = [], public ?CampaignsException $refusal = null) {}

    public function send(OutgoingMessage $message): SendReceipt
    {
        throw new SendFailed(SendFailure::DomainRefused, 'Never sends.');
    }

    public function webhooks(string $url, #[SensitiveParameter] ?string $key = null): array
    {
        $this->asked = $url;

        if ($this->refusal !== null) {
            throw $this->refusal;
        }

        return $this->events;
    }

    public function webhookKey(): string
    {
        return 'any key';
    }

    public function createWebhooks(string $url, #[SensitiveParameter] string $key): array
    {
        return [];
    }
}

/**
 * An app set up as the package needs: a driver whose mailer it can check
 * (SMTP, never connected), a database queue, a cache store that keeps its
 * values (in memory, but not an array store by name), the pump's mark a
 * minute old, and every migration in the migrator's list. Each test turns
 * one thing off.
 */
function healthySetup(): void
{
    Cache::extend('kept', fn (): Repository => Cache::repository(new ArrayStore));

    config([
        'campaigns.driver' => 'smtp',
        'mail.mailers.campaigns' => ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 2525],
        'campaigns.queue.connection' => 'database',
        'queue.connections.database' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 400],
        'cache.stores.kept' => ['driver' => 'kept'],
        'campaigns.cache_store' => 'kept',
    ]);

    Cache::store('kept')->forever(PumpCampaignsAction::LAST_RUN, now()->subMinute()->getTimestamp());
    migrationsRan();
}

/**
 * The stubs in the migrator's list, as a published file names them, but
 * those left out.
 *
 * @param  list<string>  $except
 */
function migrationsRan(array $except = []): void
{
    $repository = app('migrator')->getRepository();

    if (! $repository->repositoryExists()) {
        $repository->createRepository();
    }

    foreach (CampaignsServiceProvider::MIGRATIONS as $index => $stub) {
        if (! in_array($stub, $except, true)) {
            $repository->log("2026_01_01_00000{$index}_{$stub}", 1);
        }
    }
}

/**
 * @param  array<string, mixed>  $options
 * @return array{0: int, 1: string}
 */
function checkSetup(array $options = []): array
{
    $status = Artisan::call('campaigns:check', $options);

    return [$status, str_replace("\r\n", "\n", Artisan::output())];
}

function answering(int $status, string $path = '*'): void
{
    CheckCommandAnswers::$status = $status;
    CheckCommandAnswers::$path = $path;
    app(Kernel::class)->prependMiddleware(CheckCommandAnswers::class);
}

/**
 * The package's answers from outside: the pixel, a refused webhook and the
 * MCP server's 401, unless a test answers otherwise first.
 *
 * @param  array<string, mixed>  $answers
 */
function publicApp(array $answers = []): void
{
    config(['campaigns.url' => 'https://app.example.com']);
    resolveHosts(['app.example.com' => ['93.184.216.34']]);
    Http::preventStrayRequests();
    Sleep::fake();

    $policy = ['Content-Security-Policy' => PageHeaders::POLICY];

    Http::fake([
        'app.example.com/campaigns/o/*' => Http::response('GIF', 200, [...$policy, 'Content-Type' => 'image/gif', 'Cache-Control' => 'no-store, no-cache, private, max-age=0']),
        'app.example.com/campaigns/webhooks/*' => Http::response('', 406, $policy),
        'app.example.com/mcp/campaigns' => Http::response('{"message":"Unauthenticated."}', 401),
        'app.example.com/.well-known/*' => Http::response('{"resource":"https://app.example.com/mcp/campaigns"}', 200, ['Content-Type' => 'application/json']),
        'app.example.com/mcp/campaigns/oauth/token' => Http::response('{"error":"invalid_request","error_description":"..."}', 400, ['Content-Type' => 'application/json']),
        // An answer a test gives replaces the default for its address.
        ...$answers,
    ]);
}

/**
 * A Redis campaigns queue under Horizon's loaded provider.
 *
 * @param  array<string, mixed>  $horizon
 */
function horizonApp(array $horizon): void
{
    healthySetup();
    class_exists(HorizonServiceProvider::class);

    config([
        'campaigns.queue.connection' => 'campaigns-redis',
        'queue.connections.campaigns-redis' => ['driver' => 'redis', 'connection' => 'default', 'queue' => 'campaigns', 'retry_after' => 360],
        'horizon.env' => 'production',
        'horizon.defaults' => [],
        ...$horizon,
    ]);
}

afterEach(function (): void {
    CheckCommandAnswers::$path = '*';
    CheckCommandAnswers::$status = 200;
    CheckCommandAnswers::$changes = false;
    CheckCommandAnswers::$policy = null;
});

it('passes an app set up as the package needs, every check ok', function (): void {
    $this->freezeSecond();
    healthySetup();

    [$status, $output] = checkSetup();

    expect($status)->toBe(0)
        ->and($output)->toContain('ok    driver: "smtp" builds.')
        ->toContain('ok    mailer: the campaigns mailer "campaigns" is one the "smtp" driver sends through.')
        ->toContain('ok    queue: jobs go to "campaigns" on "database" (database).')
        ->toContain('ok    retry_after: 400 seconds.')
        ->toContain('ok    cache store: "kept" (kept).')
        ->toContain('ok    scheduler: the pump ran 60 seconds ago.')
        ->toContain('ok    migrations: every one has run.')
        ->toContain('ok    pages: a mail app\'s one-click unsubscribe reaches the package\'s pages.')
        ->toContain('ok    page policy: the pages answer under their own Content-Security-Policy.')
        ->toContain('ok    page look: every setting given is used.')
        ->toContain('ok    MCP server: /mcp/campaigns answers 401 to a request without a token.')
        ->toContain('skip  sign-in: off:')
        ->toContain('0 failed, 0 warnings, 11 ok, 1 skipped. Nothing a campaign needs is missing.')
        ->not->toContain('open pixel');
});

describe('the driver', function (): void {
    it('fails a driver that can\'t be built, naming a creator\'s exception by its class alone', function (): void {
        healthySetup();
        Campaigns::extend('broken', fn (): CampaignDriver => throw new RuntimeException('The key sk-123 was refused.'));
        config(['campaigns.driver' => 'broken']);

        [$status, $output] = checkSetup();

        expect($status)->toBe(1)
            ->and($output)->toContain('fail  driver: The "broken" driver (campaigns.driver) can\'t be built: its creator threw RuntimeException.')
            ->not->toContain('sk-123')
            ->not->toContain('mailer:');

        config(['campaigns.driver' => 'postmark']);

        expect(checkSetup()[1])->toContain('fail  driver: No campaigns driver is called "postmark"');
    });

    it('fails the fake driver in production', function (): void {
        healthySetup();
        config(['campaigns.driver' => 'fake']);
        app()->detectEnvironment(fn (): string => 'production');

        [$status, $output] = checkSetup();

        expect($status)->toBe(1)
            ->and($output)->toContain('fail  driver: "fake" sends nothing, which production never sends through: set campaigns.driver (CAMPAIGNS_DRIVER) to a driver that delivers.');
    });

    it('warns that a driver with no mailer check leaves the mailer unchecked', function (): void {
        healthySetup();
        config(['campaigns.driver' => 'fake']);

        [$status, $output] = checkSetup();

        expect($status)->toBe(0)
            ->and($output)->toContain('ok    driver: "fake" builds.')
            ->toContain('warn  mailer: not checked: the "fake" driver has no way to check the mailer it sends through before a send.');
    });

    it('fails a mailer the next send would refuse, in the driver\'s own words', function (string $driver, array $mailer, string $words): void {
        healthySetup();
        config(['campaigns.driver' => $driver, 'mail.mailers.campaigns' => $mailer]);

        [$status, $output] = checkSetup();

        expect($status)->toBe(1)
            ->and($output)->toContain("fail  mailer: {$words}");
    })->with([
        'SMTP through another transport' => ['smtp', ['transport' => 'sendmail'], 'The campaigns mailer "campaigns" must send through SMTP: give it the smtp transport'],
        // The reading key is unset under the test runner, which the mailer's
        // check never needs.
        'the mailgun driver with an empty secret' => ['mailgun', ['transport' => 'mailgun', 'domain' => 'news.example.com', 'secret' => ''], 'The campaigns mailer "campaigns" has an empty secret'],
    ]);
});

describe('the queue', function (): void {
    it('fails a connection config/queue.php doesn\'t define', function (): void {
        healthySetup();
        config(['campaigns.queue.connection' => 'campaigns-redis']);

        [$status, $output] = checkSetup();

        expect($status)->toBe(1)
            ->and($output)->toContain('fail  queue: the campaigns queue\'s connection "campaigns-redis" isn\'t one of config/queue.php\'s connections')
            ->not->toContain('retry_after:');
    });

    it('warns of a connection that keeps no queue, and fails it in production', function (string $driver): void {
        healthySetup();
        config(['queue.connections.database' => ['driver' => $driver]]);

        [$status, $output] = checkSetup();

        expect($status)->toBe(0)
            ->and($output)->toContain("warn  queue: \"database\" uses the {$driver} driver, which keeps no queue")
            ->toContain('Fine for a local try.');

        app()->detectEnvironment(fn (): string => 'production');

        [$status, $output] = checkSetup();

        expect($status)->toBe(1)
            ->and($output)->toContain("fail  queue: \"database\" uses the {$driver} driver");
    })->with(['sync', 'deferred', 'background', 'null']);

    it('fails a failover connection whose first connection isn\'t defined', function (array $connections, string $words): void {
        healthySetup();
        config([
            'campaigns.queue.connection' => 'failover',
            'queue.connections.failover' => ['driver' => 'failover', 'connections' => $connections],
        ]);

        [$status, $output] = checkSetup();

        expect($status)->toBe(1)
            ->and($output)->toContain("fail  queue: the campaigns queue's connection \"failover\" is a failover connection {$words}")
            ->not->toContain('retry_after:');
    })->with([
        'its first undefined' => [['campaigns-redis', 'database'], 'whose first connection, "campaigns-redis", isn\'t one of config/queue.php\'s connections'],
        'none listed' => [[], 'that lists no connections'],
    ]);

    it('fails a retry_after under what the longest jobs need', function (): void {
        healthySetup();
        config(['queue.connections.database.retry_after' => 90]);

        [$status, $output] = checkSetup();

        expect($status)->toBe(1)
            ->and($output)->toContain('fail  retry_after: "database" hands a job to another worker after 90 seconds, under the 360');
    });
});

describe('Horizon', function (): void {
    it('names the supervisors Horizon would start here for the queue', function (): void {
        horizonApp(['horizon.environments' => ['production' => ['campaigns' => ['connection' => 'campaigns-redis', 'queue' => ['campaigns'], 'timeout' => 330]]]]);

        [$status, $output] = checkSetup();

        expect($status)->toBe(0)
            ->and($output)->toContain('ok    horizon: Horizon\'s "production" environment works "campaigns" with "campaigns".');
    });

    it('fails a supervisor whose timeout reaches the connection\'s retry_after', function (int $timeout): void {
        horizonApp(['horizon.environments' => ['prod*' => ['mail' => ['connection' => 'campaigns-redis', 'queue' => 'default,campaigns', 'timeout' => $timeout]]]]);

        [$status, $output] = checkSetup();

        expect($status)->toBe(1)
            ->and($output)->toContain("fail  horizon: the supervisor \"mail\" works \"campaigns\" with a {$timeout}-second timeout, at or past the connection's retry_after (360)");
    })->with([360, 600]);

    it('warns when the environment Horizon starts here works nothing on the queue', function (array $environments, string $words): void {
        horizonApp(['horizon.environments' => $environments]);

        [$status, $output] = checkSetup();

        expect($status)->toBe(0)
            ->and($output)->toContain("warn  horizon: {$words}");
    })->with([
        'no environment matches' => [['local' => ['campaigns' => ['connection' => 'campaigns-redis', 'queue' => ['campaigns']]]], 'no key of horizon.environments matches "production"'],
        'its supervisor starts no process' => [['production' => ['campaigns' => ['connection' => 'campaigns-redis', 'queue' => ['campaigns'], 'maxProcesses' => 0]]], 'Horizon\'s "production" environment starts no supervisor working "campaigns" on "campaigns-redis"'],
        'only another environment works it' => [['production' => ['default' => ['connection' => 'campaigns-redis', 'queue' => ['default']]], '*' => ['campaigns' => ['connection' => 'campaigns-redis', 'queue' => ['campaigns']]]], 'Horizon\'s "production" environment starts no supervisor'],
    ]);

    it('judges a failover connection by its first connection', function (): void {
        horizonApp(['horizon.environments' => ['production' => ['campaigns' => ['connection' => 'campaigns-redis', 'queue' => ['campaigns'], 'timeout' => 400]]]]);
        config([
            'campaigns.queue.connection' => 'failover',
            'queue.connections.failover' => ['driver' => 'failover', 'connections' => ['campaigns-redis', 'database']],
            'queue.connections.campaigns-redis.retry_after' => 90,
        ]);

        [$status, $output] = checkSetup();

        expect($status)->toBe(1)
            ->and($output)->toContain('ok    queue: jobs go to "campaigns" on "failover", through "campaigns-redis" (redis) while it works.')
            ->toContain('fail  retry_after: "campaigns-redis" hands a job to another worker after 90 seconds')
            ->toContain('fail  horizon: the supervisor "campaigns" works "campaigns" with a 400-second timeout, at or past the connection\'s retry_after (90)');
    });

    it('reads the supervisors Horizon itself would start', function (): void {
        horizonApp([
            'horizon.defaults' => ['campaigns' => ['connection' => 'campaigns-redis', 'queue' => ['campaigns'], 'maxProcesses' => 2, 'timeout' => 330]],
            'horizon.environments' => [
                'staging' => ['campaigns' => ['maxProcesses' => 1]],
                'prod*' => [
                    'campaigns' => ['processes' => 0],
                    'second' => ['connection' => 'campaigns-redis', 'queue' => 'campaigns, mail', 'max_processes' => 3],
                    'own-queue' => ['connection' => 'campaigns-redis'],
                    'elsewhere' => ['connection' => 'redis', 'queue' => ['campaigns']],
                ],
            ],
        ]);

        $plan = ProvisioningPlan::get('host')->parsed['prod*'];
        $started = $plan->filter(fn ($options): bool => $options->maxProcesses > 0 && $options->connection === 'campaigns-redis' && in_array('campaigns', array_map('trim', explode(',', (string) $options->queue)), true))
            ->map(fn ($options): int => $options->timeout)
            ->all();

        expect(HorizonPlan::deployed())->toBe('prod*')
            ->and(HorizonPlan::working('campaigns-redis', 'campaigns'))->toBe($started)
            ->and($started)->toBe(['second' => 60, 'own-queue' => 60]);
    });
});

describe('the cache store and the scheduler', function (): void {
    it('warns while the app\'s default store holds the package\'s marks', function (): void {
        healthySetup();
        config(['campaigns.cache_store' => null]);

        [$status, $output] = checkSetup();

        expect($status)->toBe(0)
            ->and($output)->toContain('warn  cache store: campaigns.cache_store is unset, so the app\'s default store ("array") holds the scheduler\'s locks and the pump\'s mark')
            ->toContain('warn  scheduler: the pump has left no mark in the app\'s default store');
    });

    it('fails a store that isn\'t defined or keeps nothing, and leaves the scheduler unread', function (string $store, string $words): void {
        healthySetup();
        config(['campaigns.cache_store' => $store]);

        [$status, $output] = checkSetup();

        expect($status)->toBe(1)
            ->and($output)->toContain("fail  cache store: campaigns.cache_store names \"{$store}\", {$words}")
            ->toContain('skip  scheduler: not read, since campaigns.cache_store can\'t hold or give back the pump\'s mark.');
    })->with([
        ['state', 'which isn\'t one of config/cache.php\'s stores.'],
        ['array', 'whose array driver keeps nothing another process reads'],
    ]);

    it('fails a store that can\'t be read, reporting nothing', function (): void {
        healthySetup();
        Exceptions::fake();
        Cache::extend('down', fn (): Repository => Cache::repository(new class extends ArrayStore
        {
            public function get($key): mixed
            {
                throw new RuntimeException('Connection refused.');
            }
        }));
        config(['cache.stores.down' => ['driver' => 'down'], 'campaigns.cache_store' => 'down']);

        [$status, $output] = checkSetup();

        expect($status)->toBe(1)
            ->and($output)->toContain('fail  cache store: campaigns.cache_store can\'t be read (RuntimeException).')
            ->toContain('skip  scheduler: not read');

        Exceptions::assertNothingReported();
    });

    it('fails a pump that left no mark, or one older than five minutes', function (?int $minutes, string $words): void {
        healthySetup();
        Cache::store('kept')->forget(PumpCampaignsAction::LAST_RUN);

        if ($minutes !== null) {
            Cache::store('kept')->forever(PumpCampaignsAction::LAST_RUN, now()->subMinutes($minutes)->getTimestamp());
        }

        [$status, $output] = checkSetup();

        expect($status)->toBe(1)
            ->and($output)->toContain("fail  scheduler: {$words}: run php artisan schedule:run every minute (or schedule:work).");
    })->with([
        'no mark' => [null, 'the pump has left no mark in campaigns.cache_store'],
        'an old mark' => [6, 'the pump last ran 6 minutes ago'],
    ]);
});

describe('the migrations and the pages', function (): void {
    it('fails a stub the migrator hasn\'t run, skipping the pages, which read its tables', function (): void {
        healthySetup();
        app('migrator')->getRepository()->deleteRepository();
        migrationsRan(except: ['upgrade_campaigns_tables_to_0_6']);

        [$status, $output] = checkSetup();

        expect($status)->toBe(1)
            ->and($output)->toContain('fail  migrations: not run: upgrade_campaigns_tables_to_0_6. Run php artisan campaigns:install, then php artisan migrate.')
            ->toContain('skip  pages: not checked until the migrations have run.');
    });

    it('fails a one-click unsubscribe the app answers instead of the package', function (int $answer, string $words): void {
        healthySetup();
        answering($answer, 'campaigns/*');

        [$status, $output] = checkSetup();

        expect($status)->toBe(1)
            ->and($output)->toContain("fail  pages: a one-click unsubscribe posted to /campaigns/u/... {$words}")
            ->toContain('ok    MCP server:');
    })->with([
        'a redirect' => [302, 'is redirected (302 to https://app.example.com/login), which RFC 8058 allows no mail app to follow'],
        // Laravel skips its CSRF check under the test runner, so a 419 there
        // is another middleware's.
        'a 419 under the test runner' => [419, 'is answered 419 rather than the package\'s 404.'],
        'a maintenance page' => [503, 'is answered 503'],
        'another 404' => [404, 'is answered by a 404 that isn\'t the package\'s'],
        'an error' => [500, 'is answered 500 rather than the package\'s 404.'],
    ]);

    it('tells a policy the app\'s own middleware set apart from a route not reached', function (): void {
        healthySetup();
        CheckCommandAnswers::$policy = "default-src 'self'";
        app(Kernel::class)->prependMiddleware(CheckCommandAnswers::class);

        [$status, $output] = checkSetup();

        expect($status)->toBe(0)
            ->and($output)->toContain('ok    pages: a mail app\'s one-click unsubscribe reaches the package\'s pages.')
            ->toContain('warn  page policy: the app replaced the pages\' Content-Security-Policy (a global middleware of its own setting another), so scripts may run on pages whose address carries a person\'s token');
    });

    it('names a 419 as the app\'s CSRF check outside the test runner', function (): void {
        healthySetup();
        answering(419, 'campaigns/*');
        app()->detectEnvironment(fn (): string => 'local');

        [$status, $output] = checkSetup();

        expect($status)->toBe(1)
            ->and($output)->toContain('fail  pages: a one-click unsubscribe posted to /campaigns/u/... is refused by a CSRF check (419): /campaigns/* must stay outside the app\'s web middleware and its CSRF check.');
    });

    it('drops every session a request started', function (): void {
        healthySetup();
        app(Kernel::class)->prependMiddleware(StartSession::class);

        [$status] = checkSetup();

        expect($status)->toBe(0)
            ->and(app('session')->getDrivers())->toBe([]);
    });

    it('puts back the request, the default guard and the locale a request changed', function (): void {
        healthySetup();
        config(['campaigns.url' => 'https://news.example.com']);
        CheckCommandAnswers::$changes = true;
        app(Kernel::class)->prependMiddleware(CheckCommandAnswers::class);
        $request = app('request');
        $guard = Auth::getDefaultDriver();
        $locale = app()->getLocale();

        [$status] = checkSetup();

        expect($status)->toBe(0)
            ->and(app('request'))->toBe($request)
            ->and(request())->toBe($request)
            ->and(url()->to('/'))->toBe('http://localhost')
            ->and(Auth::getDefaultDriver())->toBe($guard)
            ->and($guard)->not->toBe('campaigns')
            ->and(app()->getLocale())->toBe($locale);
    });

    it('warns of a page setting the pages leave out', function (): void {
        healthySetup();
        config(['campaigns.pages.accent' => 'red', 'campaigns.pages.logo' => 'http://cdn.example.com/logo.png']);

        [$status, $output] = checkSetup();

        expect($status)->toBe(0)
            ->and($output)->toContain('warn  page look: campaigns.pages.logo isn\'t an https address or a path on the app starting with /; campaigns.pages.accent isn\'t a colour written as #rgb or #rrggbb, so the pages leave it out.');
    });
});

describe('the MCP server and its sign-in', function (): void {
    it('fails a server that doesn\'t answer 401 without a token', function (): void {
        healthySetup();
        answering(302, 'mcp/*');

        [$status, $output] = checkSetup();

        expect($status)->toBe(1)
            ->and($output)->toContain('fail  MCP server: /mcp/campaigns answers 302 to https://app.example.com/login to a request without a token, rather than 401: a middleware sends agents to a page')
            ->toContain('ok    pages:');
    });

    it('skips a server switched off, and while the app is down for maintenance', function (): void {
        healthySetup();
        config(['campaigns.mcp.enabled' => false]);

        expect(checkSetup()[1])->toContain('skip  MCP server: switched off (campaigns.mcp.enabled).');

        config(['campaigns.mcp.enabled' => true]);
        $this->app->maintenanceMode()->activate([]);

        try {
            [$status, $output] = checkSetup();
        } finally {
            $this->app->maintenanceMode()->deactivate();
        }

        expect($status)->toBe(0)
            ->and($output)->toContain('skip  MCP server: not checked while the app is down for maintenance')
            ->toContain('ok    pages:')
            ->not->toContain('sign-in');
    });

    it('checks the sign-in\'s documents while it answers', function (): void {
        bootSignIn();
        healthySetup();

        [$status, $output] = checkSetup();

        expect($status)->toBe(0)
            ->and($output)->toContain('ok    sign-in: both of its documents answer.');

        answering(500, '.well-known/*');

        [$status, $output] = checkSetup();

        expect($status)->toBe(1)
            ->and($output)->toContain('fail  sign-in: /.well-known/oauth-protected-resource/mcp/campaigns answers 500; /.well-known/oauth-authorization-server/mcp/campaigns/oauth answers 500, rather than 200.');
    });

    it('warns of a sign-in with no login page to send a person to', function (): void {
        bootSignIn(after: []);
        healthySetup();

        [$status, $output] = checkSetup();

        expect($status)->toBe(0)
            ->and($output)->toContain('warn  sign-in: chat apps find no sign-in here, since the app has no login page to send a person to: set campaigns.oauth.login (CAMPAIGNS_OAUTH_LOGIN)');
    });
});

describe('--network', function (): void {
    it('finds the package\'s own answers from outside, as a server asks', function (): void {
        bootSignIn();
        healthySetup();
        config(['campaigns.driver' => 'fake']);
        publicApp();

        [$status, $output] = checkSetup(['--network' => true]);

        expect($status)->toBe(0)
            ->and($output)->toContain('ok    open pixel: fetched twice from outside, uncached both times.')
            ->toContain('ok    webhook route: https://app.example.com/campaigns/webhooks/fake reaches the package, which refused an unsigned post as it should.')
            ->toContain('ok    public MCP server: https://app.example.com/mcp/campaigns answers 401 to a request without a token.')
            ->toContain('ok    public sign-in: its documents and token endpoint answer from outside.');

        Http::assertSent(fn (Illuminate\Http\Client\Request $request): bool => $request->header('User-Agent') === [NetworkProbes::USER_AGENT]);
        Http::assertSentCount(7);
    });

    it('says it can\'t check from here for a host that isn\'t public, and asks nothing', function (): void {
        healthySetup();
        config(['campaigns.url' => 'https://app.test']);
        resolveHosts(['app.test' => ['127.0.0.1']]);
        Http::preventStrayRequests();
        Http::fake();

        [$status, $output] = checkSetup(['--network' => true]);

        expect($status)->toBe(0)
            ->and($output)->toContain('skip  public routes: can\'t check from here: "https://app.test/" leads into a private or reserved network');

        Http::assertNothingSent();
    });

    it('tries the resolver the address checks use, and only warns', function (array $mx, array $addresses, string $line): void {
        healthySetup();
        config(['campaigns.url' => 'https://app.test']);
        resolveHosts(['app.test' => ['127.0.0.1']]);
        Http::preventStrayRequests();
        app()->instance(Resolver::class, new class($mx, $addresses) extends StaticResolver
        {
            public function mx(array $domains): array
            {
                // The name nobody registered is another one each time.
                return count($domains) === 1 && str_starts_with($domains[0], 'campaigns-check-')
                    ? [$domains[0] => parent::mx(['unregistered'])['unregistered']]
                    : parent::mx($domains);
            }
        });

        [$status, $output] = checkSetup(['--network' => true]);

        expect($status)->toBe(0)->and($output)->toContain($line);
    })->with([
        'one to be trusted' => [
            ['gmail.com' => 'mx.google.com', 'unregistered' => []], ['dnssec-failed.org' => null],
            'ok    domain lookups: gmail.com answers with its mail servers, a name nobody registered with none, and a lookup that fails isn\'t read as none.',
        ],
        'one that doesn\'t check DNSSEC' => [
            ['gmail.com' => 'mx.google.com', 'unregistered' => []], ['dnssec-failed.org' => '96.99.227.255'],
            'ok    domain lookups: gmail.com answers with its mail servers and a name nobody registered with none. This resolver doesn\'t check DNSSEC',
        ],
        'one that calls a failed lookup none' => [
            ['gmail.com' => 'mx.google.com', 'unregistered' => []], ['dnssec-failed.org' => []],
            'warn  domain lookups: the resolver answers "no such records" where the lookup failed (dnssec-failed.org',
        ],
        'one that answers for names that don\'t exist' => [
            ['gmail.com' => 'mx.google.com', 'unregistered' => 'mx.isp.net'], ['dnssec-failed.org' => null],
            'warn  domain lookups: the resolver gives mail servers for a name nobody registered',
        ],
        'one that can\'t tell a name is gone' => [
            ['gmail.com' => 'mx.google.com', 'unregistered' => null], ['dnssec-failed.org' => null],
            'warn  domain lookups: the resolver couldn\'t tell that a name nobody registered doesn\'t exist',
        ],
        'one that is down' => [
            [], [],
            'warn  domain lookups: no mail servers came back for gmail.com, which has some, so the address checks judge no domain from here',
        ],
    ]);

    it('names a resolver setting it can\'t use', function (): void {
        healthySetup();
        config(['campaigns.url' => 'https://app.test', 'campaigns.addresses.resolver' => 'cloudflare']);
        resolveHosts(['app.test' => ['127.0.0.1']]);
        (new CampaignsServiceProvider(app()))->packageRegistered();

        [$status, $output] = checkSetup(['--network' => true]);

        expect($status)->toBe(0)->and($output)->toContain('warn  domain lookups: campaigns.addresses.resolver (CAMPAIGNS_ADDRESSES_RESOLVER) names "cloudflare"');
    });

    it('names a challenge or a cached answer, and only warns', function (array $answers, string $words): void {
        healthySetup();
        config(['campaigns.driver' => 'fake']);
        publicApp($answers);

        [$status, $output] = checkSetup(['--network' => true]);

        expect($status)->toBe(0)
            ->and($output)->toContain($words);
    })->with([
        'a challenged pixel' => [
            fn (): array => ['app.example.com/campaigns/o/*' => Http::response('<html>', 403, ['cf-mitigated' => 'challenge', 'Content-Type' => 'text/html'])],
            'warn  open pixel: fetch 1 of https://app.example.com/campaigns/o/',
        ],
        'a pixel the CDN keeps' => [
            fn (): array => ['app.example.com/campaigns/o/*' => Http::sequence()
                ->push('GIF', 200, ['Content-Security-Policy' => PageHeaders::POLICY, 'Content-Type' => 'image/gif', 'Cache-Control' => 'no-store'])
                ->push('GIF', 200, ['Content-Security-Policy' => PageHeaders::POLICY, 'Content-Type' => 'image/gif', 'Cache-Control' => 'no-store', 'cf-cache-status' => 'HIT', 'Age' => '12'])],
            'came from a cache (cf-cache-status: HIT): let /campaigns/* through your CDN or firewall uncached and unchallenged.',
        ],
        'a pixel another cache keeps' => [
            fn (): array => ['app.example.com/campaigns/o/*' => Http::sequence()
                ->push('GIF', 200, ['Content-Security-Policy' => PageHeaders::POLICY, 'Content-Type' => 'image/gif', 'Cache-Control' => 'no-store'])
                ->push('GIF', 200, ['Content-Security-Policy' => PageHeaders::POLICY, 'Content-Type' => 'image/gif', 'Cache-Control' => 'no-store', 'Age' => '12'])],
            'came from a cache (Age: 12)',
        ],
        'a pixel stored' => [
            fn (): array => ['app.example.com/campaigns/o/*' => Http::response('GIF', 200, ['Content-Security-Policy' => PageHeaders::POLICY, 'Content-Type' => 'image/gif', 'Cache-Control' => 'public, max-age=3600'])],
            'lost the package\'s Cache-Control: no-store',
        ],
        'a challenged webhook route' => [
            fn (): array => ['app.example.com/campaigns/webhooks/*' => Http::response('<html>', 403, ['cf-mitigated' => 'challenge'])],
            'warn  webhook route: an empty post to https://app.example.com/campaigns/webhooks/fake answered 403 (cf-mitigated: challenge), not the package\'s 406',
        ],
        'a webhook route the web server can\'t verify' => [
            fn (): array => ['app.example.com/campaigns/webhooks/*' => Http::response('', 500, ['Content-Security-Policy' => PageHeaders::POLICY])],
            'warn  webhook route: https://app.example.com/campaigns/webhooks/fake: the app answered 500 to an empty post: the web server can\'t verify the driver\'s webhooks (its key unset there, or the driver failing); compare its config with this one\'s.',
        ],
        'a webhook route under another policy' => [
            fn (): array => ['app.example.com/campaigns/webhooks/*' => Http::response('', 406, ['Content-Security-Policy' => "default-src 'self'"])],
            'warn  webhook route: an empty post to https://app.example.com/campaigns/webhooks/fake answered 406 but carries another Content-Security-Policy than the package\'s pages send, which may be the app\'s own middleware replacing it.',
        ],
        'a pixel under another policy' => [
            fn (): array => ['app.example.com/campaigns/o/*' => Http::response('GIF', 200, ['Content-Security-Policy' => "default-src 'self'", 'Content-Type' => 'image/gif', 'Cache-Control' => 'no-store'])],
            'carries another Content-Security-Policy than the package\'s pages send, which may be the app\'s own middleware replacing it: leave the header alone under /campaigns/*.',
        ],
        'a challenged server' => [
            fn (): array => ['app.example.com/mcp/campaigns' => Http::response('<html>', 403, ['cf-mitigated' => 'challenge'])],
            'warn  public MCP server: https://app.example.com/mcp/campaigns answered 403 (cf-mitigated: challenge) to a request without a token, rather than 401',
        ],
    ]);

    it('waits a second between the pixel\'s fetches, and reads an Age of 0 as no cache', function (): void {
        healthySetup();
        publicApp(['app.example.com/campaigns/o/*' => Http::sequence()
            ->push('GIF', 200, ['Content-Security-Policy' => PageHeaders::POLICY, 'Content-Type' => 'image/gif', 'Cache-Control' => 'no-store', 'Age' => '0'])
            ->push('GIF', 200, ['Content-Security-Policy' => PageHeaders::POLICY, 'Content-Type' => 'image/gif', 'Cache-Control' => 'no-store', 'Age' => '0'])]);

        expect(checkSetup(['--network' => true])[1])->toContain('ok    open pixel: fetched twice from outside, uncached both times.');

        Sleep::assertSequence([Sleep::for(1)->second()]);
    });

    it('warns of a route it couldn\'t reach', function (): void {
        healthySetup();
        $unreachable = fn () => throw new ConnectionException('Timed out.');
        publicApp(['app.example.com/campaigns/o/*' => $unreachable, 'app.example.com/mcp/campaigns' => $unreachable]);

        [$status, $output] = checkSetup(['--network' => true]);

        expect($status)->toBe(0)
            ->and($output)->toContain('warn  open pixel: https://app.example.com/campaigns/o/')
            ->toContain('couldn\'t be reached.');
    });

    it('posts nothing to the webhook route while the driver\'s webhook key is unset, leaving the overview\'s refused mark alone', function (): void {
        healthySetup();
        config(['campaigns.driver' => 'mailgun', 'campaigns.drivers.mailgun.webhook_signing_key' => null]);
        // The public address reaches this app, as on a server.
        publicApp(['app.example.com/campaigns/webhooks/*' => function (Illuminate\Http\Client\Request $request) {
            $answer = RouteProbes::request('POST', (string) parse_url($request->url(), PHP_URL_PATH));

            return Http::response((string) $answer->getContent(), $answer->getStatusCode(), ['Content-Security-Policy' => (string) $answer->headers->get('Content-Security-Policy')]);
        }]);

        [, $output] = checkSetup(['--network' => true]);

        expect($output)->toContain('skip  webhook route: not checked until campaigns.drivers.mailgun.webhook_signing_key (MAILGUN_WEBHOOK_SIGNING_KEY) holds the webhook signing key')
            ->and(Cache::store('kept')->has(WebhookController::refusedMark('mailgun')))->toBeFalse();

        Http::assertNotSent(fn (Illuminate\Http\Client\Request $request): bool => str_contains($request->url(), '/campaigns/webhooks/'));
    });

    it('skips the webhook route of a driver that takes no webhooks', function (): void {
        healthySetup();
        publicApp();

        expect(checkSetup(['--network' => true])[1])->toContain('skip  webhook route: the "smtp" driver takes no webhooks.')
            ->toContain('skip  webhooks: the "smtp" driver can\'t list its service\'s webhooks.');
    });

    it('names the events the service doesn\'t post to the app, or its refusal to list them', function (CheckCommandWebhookLister $driver, string $words): void {
        healthySetup();
        Campaigns::extend('relay', fn (): CampaignDriver => $driver);
        config(['campaigns.driver' => 'relay']);
        publicApp();

        [$status, $output] = checkSetup(['--network' => true]);

        expect($status)->toBe(0)
            ->and($output)->toContain($words)
            ->and($driver->asked)->toBe('https://app.example.com/campaigns/webhooks/relay');
    })->with([
        'all there' => [fn (): CheckCommandWebhookLister => new CheckCommandWebhookLister(['delivered' => true, 'failed' => true]), 'ok    webhooks: every event the package needs posts to https://app.example.com/campaigns/webhooks/relay.'],
        'some missing' => [fn (): CheckCommandWebhookLister => new CheckCommandWebhookLister(['delivered' => true, 'failed' => false, 'complained' => false]), 'warn  webhooks: failed, complained don\'t post to https://app.example.com/campaigns/webhooks/relay: add them with php artisan campaigns:webhooks --create.'],
        'its key unset' => [fn (): CheckCommandWebhookLister => new CheckCommandWebhookLister(refusal: new CampaignsException('Set campaigns.drivers.relay.api_key (RELAY_API_KEY) to list the webhooks.')), 'warn  webhooks: not read: Set campaigns.drivers.relay.api_key (RELAY_API_KEY) to list the webhooks.'],
    ]);
});

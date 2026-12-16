<?php

declare(strict_types=1);

namespace Mozex\Campaigns;

use Illuminate\Auth\AuthManager;
use Illuminate\Auth\Events\Login;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Config\Repository;
use Illuminate\Console\Scheduling\CacheEventMutex;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Foundation\CachesConfiguration;
use Illuminate\Contracts\Foundation\CachesRoutes;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\RateLimiter;
use Mozex\Campaigns\Actions\CheckAddressesAction;
use Mozex\Campaigns\Addresses\Dns\HttpsResolver;
use Mozex\Campaigns\Addresses\Dns\Resolver;
use Mozex\Campaigns\Addresses\Dns\SystemResolver;
use Mozex\Campaigns\Commands\CheckAddressesCommand;
use Mozex\Campaigns\Commands\CheckCommand;
use Mozex\Campaigns\Commands\ConnectionsCommand;
use Mozex\Campaigns\Commands\ImportCommand;
use Mozex\Campaigns\Commands\ImportProviderSuppressionsCommand;
use Mozex\Campaigns\Commands\PruneCommand;
use Mozex\Campaigns\Commands\PumpCommand;
use Mozex\Campaigns\Commands\ReadDeliveriesCommand;
use Mozex\Campaigns\Commands\ReconcileCommand;
use Mozex\Campaigns\Commands\RefreshThrowawayDomainsCommand;
use Mozex\Campaigns\Commands\SyncListCommand;
use Mozex\Campaigns\Commands\TokenCommand;
use Mozex\Campaigns\Commands\ValidateAddressesCommand;
use Mozex\Campaigns\Commands\WebhooksCommand;
use Mozex\Campaigns\Contracts\CampaignDriver;
use Mozex\Campaigns\Events\AddressesUndeliverableEvent;
use Mozex\Campaigns\Events\CampaignFirstComplaintEvent;
use Mozex\Campaigns\Events\CampaignGroupHeldEvent;
use Mozex\Campaigns\Events\CampaignPausedEvent;
use Mozex\Campaigns\Events\CampaignQueueStalledEvent;
use Mozex\Campaigns\Events\QueueStalledEvent;
use Mozex\Campaigns\Events\SettingsChangedEvent;
use Mozex\Campaigns\Listeners\RecordSignInActivity;
use Mozex\Campaigns\Listeners\RevokeDeletedPersonConnections;
use Mozex\Campaigns\Listeners\SendCampaignAlert;
use Mozex\Campaigns\Models\AddressRun;
use Mozex\Campaigns\Models\ApiToken;
use Mozex\Campaigns\Models\Asset;
use Mozex\Campaigns\Models\BlockBatch;
use Mozex\Campaigns\Models\Campaign;
use Mozex\Campaigns\Models\CampaignLink;
use Mozex\Campaigns\Models\CampaignList;
use Mozex\Campaigns\Models\CampaignMessage;
use Mozex\Campaigns\Models\CampaignPause;
use Mozex\Campaigns\Models\ConsentRecord;
use Mozex\Campaigns\Models\DeliveryRead;
use Mozex\Campaigns\Models\Domain;
use Mozex\Campaigns\Models\KeptConsent;
use Mozex\Campaigns\Models\OAuthClient;
use Mozex\Campaigns\Models\OAuthCode;
use Mozex\Campaigns\Models\OAuthConnection;
use Mozex\Campaigns\Models\OAuthToken;
use Mozex\Campaigns\Models\ProviderEvent;
use Mozex\Campaigns\Models\Revision;
use Mozex\Campaigns\Models\RevisionContent;
use Mozex\Campaigns\Models\SavedAudience;
use Mozex\Campaigns\Models\StoredSetting;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Models\Subscription;
use Mozex\Campaigns\Models\Template;
use Mozex\Campaigns\Models\TestAddress;
use Mozex\Campaigns\Models\TestSend;
use Mozex\Campaigns\Models\Upload;
use Mozex\Campaigns\Models\ValidationRun;
use Mozex\Campaigns\Models\WebhookToken;
use Mozex\Campaigns\OAuth\Connections;
use Mozex\Campaigns\OAuth\SignIn;
use Mozex\Campaigns\Sending\Drivers\DriverManager;
use Mozex\Campaigns\Support\HorizonSupervisor;
use Mozex\Campaigns\Support\Install;
use Mozex\Campaigns\Support\Settings;
use Mozex\Campaigns\Support\Stubs;
use Mozex\Campaigns\Support\Token;
use Spatie\LaravelPackageTools\Commands\InstallCommand;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;
use Symfony\Component\Console\Input\InputOption;
use Throwable;

class CampaignsServiceProvider extends PackageServiceProvider
{
    /**
     * The migration stubs, oldest first. A published migration has already
     * run, so a change to the tables after a release is a new stub here.
     */
    public const MIGRATIONS = ['create_campaigns_tables', 'upgrade_campaigns_tables_to_0_2', 'upgrade_campaigns_tables_to_0_3', 'upgrade_campaigns_tables_to_0_4', 'upgrade_campaigns_tables_to_0_6', 'upgrade_campaigns_tables_to_0_7', 'upgrade_campaigns_tables_to_1_0', 'upgrade_campaigns_tables_to_1_1', 'upgrade_campaigns_tables_to_1_2'];

    protected string $repository = 'https://github.com/mozex/laravel-campaigns';

    public function configurePackage(Package $package): void
    {
        // No hasConfigFile(): the package reads its own config itself
        // (mergePublishedConfig()) and publishes a short one of its own.
        $package
            ->name('laravel-campaigns')
            ->hasViews()
            ->hasTranslations()
            ->hasRoutes(['campaigns', 'mcp'])
            ->hasMigrations(static::MIGRATIONS)
            ->hasCommands([
                SyncListCommand::class,
                PumpCommand::class,
                ReconcileCommand::class,
                PruneCommand::class,
                CheckAddressesCommand::class,
                ReadDeliveriesCommand::class,
                RefreshThrowawayDomainsCommand::class,
                ImportProviderSuppressionsCommand::class,
                TokenCommand::class,
                ConnectionsCommand::class,
                CheckCommand::class,
                WebhooksCommand::class,
                ImportCommand::class,
                ValidateAddressesCommand::class,
            ])
            ->hasInstallCommand(function (InstallCommand $command): void {
                $command->addOption('path', null, InputOption::VALUE_REQUIRED, 'Where a first install puts the migrations, from the app root (default: database/migrations)');

                // The migrations by the package's own step, not spatie's,
                // which sees only database/migrations and would publish a
                // second copy into an app that keeps them elsewhere.
                $command
                    ->publishConfigFile()
                    ->endWith(function (InstallCommand $command): void {
                        $path = $command->option('path');

                        Install::migrations($command, is_string($path) ? $path : null);
                        Install::envExample($command);
                        Install::boost($command);

                        $this->askToStar($command);
                    });
            });
    }

    /**
     * Aliases keep the package's class names out of polymorphic columns and
     * let apps that enforce a morph map use the package. They carry a prefix
     * so they can't collide with an app's own aliases.
     */
    public function packageBooted(): void
    {
        Relation::morphMap([
            'campaigns.list' => CampaignList::class,
            'campaigns.subscriber' => Subscriber::class,
            'campaigns.subscription' => Subscription::class,
            'campaigns.consent_record' => ConsentRecord::class,
            'campaigns.campaign' => Campaign::class,
            'campaigns.message' => CampaignMessage::class,
            'campaigns.pause' => CampaignPause::class,
            'campaigns.test_send' => TestSend::class,
            'campaigns.test_address' => TestAddress::class,
            'campaigns.provider_event' => ProviderEvent::class,
            'campaigns.api_token' => ApiToken::class,
            'campaigns.template' => Template::class,
            'campaigns.revision' => Revision::class,
            'campaigns.revision_content' => RevisionContent::class,
            'campaigns.link' => CampaignLink::class,
            'campaigns.asset' => Asset::class,
            'campaigns.upload' => Upload::class,
            'campaigns.saved_audience' => SavedAudience::class,
            'campaigns.webhook_token' => WebhookToken::class,
            'campaigns.oauth_client' => OAuthClient::class,
            'campaigns.oauth_connection' => OAuthConnection::class,
            'campaigns.oauth_token' => OAuthToken::class,
            'campaigns.oauth_code' => OAuthCode::class,
            'campaigns.kept_consent' => KeptConsent::class,
            'campaigns.stored_setting' => StoredSetting::class,
            'campaigns.domain' => Domain::class,
            'campaigns.address_run' => AddressRun::class,
            'campaigns.delivery_read' => DeliveryRead::class,
            'campaigns.block_batch' => BlockBatch::class,
            'campaigns.validation_run' => ValidationRun::class,
        ]);

        // The config file campaigns:install publishes: the settings apps
        // usually change, every other key keeping its default.
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../resources/stubs/config.php.stub' => $this->app->configPath('campaigns.php')], 'campaigns-config');
        }

        // A deploy's maintenance never refuses an unsubscribe, a mail app's
        // one-click POST, the pixel, a tracked link or a webhook: delivered
        // mail and the sending service can't wait. The MCP server answers
        // 503 as the rest of the app does.
        PreventRequestsDuringMaintenance::except(['campaigns/*']);

        // The MCP server's default throttle (campaigns.mcp.middleware), per
        // principal: by class and id, since Laravel's own throttle keys by
        // id alone and token 1 would share a bucket with user 1.
        RateLimiter::for('campaigns.mcp', function (Request $request): Limit {
            $user = $request->user();

            return Limit::perMinute(120)->by('campaigns.mcp:'.($user === null ? 'ip:'.$request->ip() : $user::class.':'.$user->getAuthIdentifier()));
        });

        if (config('campaigns.activity.sign_ins')) {
            Event::listen(Login::class, [RecordSignInActivity::class, 'handle']);
        }

        // Horizon reads its supervisors after every provider booted, so one
        // added here starts with the app's own, and a cached config keeps it.
        // Its provider is loaded once registered; asked without autoloading,
        // so an app without Horizon loads nothing for it.
        if (config('campaigns.queue.horizon') && class_exists('Laravel\Horizon\HorizonServiceProvider', false)) {
            /** @var Repository $config */
            $config = $this->app->make('config');

            HorizonSupervisor::add($config);
        }

        // The package's own alert mail; an app adds its own listeners beside
        // it, and no alert address (stored or configured) switches it off.
        Event::listen(CampaignPausedEvent::class, [SendCampaignAlert::class, 'paused']);
        Event::listen(CampaignFirstComplaintEvent::class, [SendCampaignAlert::class, 'firstComplaint']);
        Event::listen(CampaignGroupHeldEvent::class, [SendCampaignAlert::class, 'groupHeld']);
        Event::listen(CampaignQueueStalledEvent::class, [SendCampaignAlert::class, 'stalled']);
        Event::listen(QueueStalledEvent::class, [SendCampaignAlert::class, 'queueStalled']);
        Event::listen(SettingsChangedEvent::class, [SendCampaignAlert::class, 'settingsChanged']);
        Event::listen(AddressesUndeliverableEvent::class, [SendCampaignAlert::class, 'undeliverable']);

        // A link's POSTs, counted per link: enough for a person and their
        // mail app, too few to hammer one address's consent records.
        RateLimiter::for('campaigns.links', fn (Request $request): Limit => Limit::perMinute(10)
            ->by('campaigns.links:'.Token::hash((string) $request->route('token'))));

        $this->callAfterResolving(Schedule::class, fn (Schedule $schedule) => $this->schedule($schedule));

        // The MCP server's bearer tokens: an access token from the sign-in
        // (its prefix tells it apart) signs in the person who connected,
        // anything else is looked up as one of the package's own tokens.
        $this->callAfterResolving('auth', fn (AuthManager $auth) => $auth->viaRequest(
            'campaigns',
            function (Request $request): ?Authenticatable {
                $token = $request->bearerToken();

                return is_string($token) && str_starts_with($token, Connections::ACCESS_PREFIX)
                    ? $this->app->make(Connections::class)->user($token, $request)
                    : ApiToken::findByToken($token);
            },
        ));

        // A person the app deletes loses their chat apps' connections. By
        // the event's name, so the user model isn't booted for it.
        $model = SignIn::missing() === null ? SignIn::model() : null;

        if ($model !== null) {
            Event::listen("eloquent.deleted: {$model}", [RevokeDeletedPersonConnections::class, 'handle']);
        }
    }

    /**
     * The pump every minute, the reconciler every 15 minutes, pruning, the
     * address check and the deliveries read daily, an address check an agent
     * asked for within 5 minutes and the throwaway domains' list weekly,
     * unless the app
     * schedules them itself. Each overlap lock lives on
     * campaigns.cache_store, a store the app's deploys don't flush, through a
     * mutex of its own so the app's other scheduled commands keep theirs; each
     * expires a little after the command's longest run. All but the pump
     * run in the background, so the app's tasks due in the same
     * minute don't wait minutes behind them.
     */
    protected function schedule(Schedule $schedule): void
    {
        if (! config('campaigns.schedule')) {
            return;
        }

        $store = config('campaigns.cache_store');

        $events = [
            $schedule->command(PumpCommand::class)->everyMinute()->withoutOverlapping(5),
            $schedule->command(ReconcileCommand::class)->everyFifteenMinutes()->withoutOverlapping(20)->runInBackground(),
            $schedule->command(PruneCommand::class)->daily()->withoutOverlapping(120)->runInBackground(),
            $schedule->command(CheckAddressesCommand::class, ['--force', '--scheduled'])->daily()->withoutOverlapping(CheckAddressesAction::minutes() + 10)->runInBackground(),
            $schedule->command(CheckAddressesCommand::class, ['--requested'])->everyFiveMinutes()->withoutOverlapping(CheckAddressesAction::minutes() + 10)->runInBackground(),
            $schedule->command(RefreshThrowawayDomainsCommand::class, ['--force'])->weekly()->withoutOverlapping(10)->runInBackground(),
            $schedule->command(ReadDeliveriesCommand::class, ['--force', '--scheduled'])->daily()->withoutOverlapping(30)->runInBackground(),
        ];

        // Only for an app that asks one, since most never will.
        if (config('campaigns.addresses.validation.driver')) {
            $events[] = $schedule->command(ValidateAddressesCommand::class)->everyMinute()->withoutOverlapping(10)->runInBackground();
        }

        if (is_string($store) && $store !== '') {
            foreach ($events as $event) {
                $event->preventOverlapsUsing($this->app->make(CacheEventMutex::class)->useStore($store));
            }
        }
    }

    public function packageRegistered(): void
    {
        // Scoped, so a consent context can never carry over to the next
        // request or queued job in a long-running worker.
        $this->app->scoped(Campaigns::class);
        $this->app->scoped(Settings::class);

        // A singleton, since it keeps the drivers it built and the ones apps
        // register; the active driver resolved afresh each time, so a switch
        // reaches what is resolved after it.
        $this->app->singleton(DriverManager::class);

        // Kept for the process, so a migration that ran is asked for once.
        $this->app->singleton(Stubs::class);

        // What looks domains up for the address checks, read when asked for.
        $this->app->bind(Resolver::class, fn (Application $app): Resolver => match ($name = config('campaigns.addresses.resolver')) {
            'system', null, '' => $app->make(SystemResolver::class),
            'https' => $app->make(HttpsResolver::class),
            default => throw CampaignsException::unknownResolver(is_string($name) ? $name : get_debug_type($name)),
        });

        $this->app->bind(CampaignDriver::class, fn (Application $app): CampaignDriver => $app->make(DriverManager::class)->active());

        /** @var Repository $config */
        $config = $this->app->make('config');

        $this->mergePublishedConfig($config);

        // The campaigns mailer when the app defines none, read before the
        // test runner's defaults switch the driver, so tests see the mailer
        // production gets.
        DriverManager::writeMailer($config);

        // The token guard the MCP route signs in with; an app's own entry
        // under that name wins.
        $config->set('auth.guards.campaigns', [
            'driver' => 'campaigns',
            'provider' => null,
            ...(array) $config->get('auth.guards.campaigns', []),
        ]);
        DriverManager::boundMailer($config);

        // Under the test runner, the fake driver and no credential that
        // reads a real account back.
        if ($this->app->runningUnitTests() && $config->get('campaigns.testing_defaults')) {
            DriverManager::testingDefaults($config);
            $config->set('campaigns.postmaster.credentials', null);
        }

        // The language every email holds, read before any middleware runs:
        // App::setLocale() writes app.locale, so reading it later would give
        // the current visitor's language instead of the app's.
        if (! $config->get('campaigns.locale')) {
            $config->set('campaigns.locale', $config->get('app.locale'));
        }

        // The guard people sign in to chat apps with, read before any
        // middleware runs: AuthenticateAgent's shouldUse() rewrites the
        // default guard to campaigns later in a request.
        if (! $config->get('campaigns.oauth.guard')) {
            $config->set('campaigns.oauth.guard', $config->get('auth.defaults.guard'));
        }

        // The accounts list's own guard, read the same way, so pointing the
        // sign-in at another guard (an admin panel's) leaves the list alone.
        if (! $config->get('campaigns.accounts.guard')) {
            $config->set('campaigns.accounts.guard', $config->get('auth.defaults.guard'));
        }

        // The sign-in's routes, ahead of every provider's own: an app's
        // routes/ai.php that calls Mcp::oauthRoutes() loads in laravel/mcp's
        // boot, and its catch-all discovery routes would otherwise answer
        // the package's addresses with the app's root issuer. Matching takes
        // the first route registered, cached or not. A cached route list
        // already holds them.
        $this->app->booting(function (): void {
            if (! ($this->app instanceof CachesRoutes && $this->app->routesAreCached())) {
                SignIn::routes();
            }
        });
    }

    /**
     * Laravel merges a published config with a shallow array_merge, so a
     * published file that predates a key we add to a nested group (pace,
     * stop_loss) would lose that key. Re-merge after the shallow pass.
     */
    protected function mergePublishedConfig(Repository $config): void
    {
        if ($this->app instanceof CachesConfiguration && $this->app->configurationIsCached()) {
            return;
        }

        /** @var array<string, mixed> $defaults */
        $defaults = require __DIR__.'/../config/campaigns.php';

        /** @var array<string, mixed> $published */
        $published = $config->get('campaigns', []);

        $config->set('campaigns', $this->mergeConfig($defaults, $published));
    }

    /**
     * Maps merge recursively and lists are replaced, so a published group
     * fills in from the defaults while a published list stands as written.
     *
     * @param  array<string, mixed>  $defaults
     * @param  array<string, mixed>  $published
     * @return array<string, mixed>
     */
    protected function mergeConfig(array $defaults, array $published): array
    {
        foreach ($published as $key => $value) {
            $recurse = is_array($value) && ! array_is_list($value)
                && isset($defaults[$key]) && is_array($defaults[$key]) && ! array_is_list($defaults[$key]);

            /** @var array<string, mixed> $default */
            $default = $recurse ? $defaults[$key] : [];

            /** @var array<string, mixed> $override */
            $override = $recurse ? $value : [];

            $defaults[$key] = $recurse ? $this->mergeConfig($default, $override) : $value;
        }

        return $defaults;
    }

    /**
     * A person gets the question, defaulting to yes. A run nobody can answer
     * (--no-interaction, or no terminal on stdin, as with CI and AI agents)
     * takes that default without asking, so it gets a note explaining the
     * browser tab instead.
     */
    protected function askToStar(InstallCommand $command): void
    {
        if (! $this->isInteractive($command)) {
            $command->info('If laravel-campaigns saves you time, please consider starring it on GitHub: '.$this->repository);

            $this->openInBrowser();

            return;
        }

        if (! $command->confirm('Would you like to show some love by starring laravel-campaigns on GitHub?', true)) {
            return;
        }

        if ($this->openInBrowser()) {
            return;
        }

        $command->info("You'll find laravel-campaigns at ".$this->repository);
    }

    /**
     * Laravel's own rule for prompts (stdin must be a terminal, except under
     * unit tests, where the console output is faked), except that
     * --no-interaction always wins, which keeps that path testable.
     */
    protected function isInteractive(InstallCommand $command): bool
    {
        if ($command->option('no-interaction') === true) {
            return false;
        }

        if ($this->app->runningUnitTests()) {
            return true;
        }

        return defined('STDIN') && stream_isatty(STDIN);
    }

    /**
     * Best effort: any failure returns false. On Linux the opener runs in the
     * background, because xdg-open without a detected desktop runs the browser
     * in the foreground and would hold the command until the browser closes.
     */
    protected function openInBrowser(): bool
    {
        $command = match (PHP_OS_FAMILY) {
            'Darwin' => ['open', $this->repository],
            'Windows' => ['cmd', '/c', 'start', '', $this->repository],
            default => ['sh', '-c', 'command -v xdg-open > /dev/null && (xdg-open "$1" > /dev/null 2>&1 &)', 'sh', $this->repository],
        };

        try {
            return Process::run($command)->successful();
        } catch (Throwable) {
            return false;
        }
    }
}

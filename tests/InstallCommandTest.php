<?php

declare(strict_types=1);

use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\ServiceProvider;
use Mozex\Campaigns\CampaignsServiceProvider;

const STAR_QUESTION = 'Would you like to show some love by starring laravel-campaigns on GitHub?';

const MODULE_MIGRATIONS = 'modules/Newsletter/Migrations';

beforeEach(function (): void {
    Process::fake();

    $this->envExample = File::get(base_path('.env.example'));
    removePublishedFiles();
});

afterEach(function (): void {
    removePublishedFiles();
    File::put(base_path('.env.example'), $this->envExample);
});

/**
 * Puts Testbench's app back as it ships: the install writes into its
 * config, migrations, .env.example and boost.json.
 */
function removePublishedFiles(): void
{
    @unlink(app()->configPath('campaigns.php'));
    @unlink(base_path('boost.json'));
    File::deleteDirectory(base_path('modules'));

    foreach (CampaignsServiceProvider::MIGRATIONS as $name) {
        foreach (glob(app()->databasePath("migrations/*_{$name}.php")) ?: [] as $migration) {
            unlink($migration);
        }
    }
}

/**
 * The migrations of the package in a folder, by name.
 *
 * @return list<string>
 */
function campaignMigrationsIn(string $folder): array
{
    return array_values(array_map(
        fn (string $file): string => (string) preg_replace('/^\d{4}_\d{2}_\d{2}_\d{6}_/', '', basename($file, '.php')),
        array_filter(glob($folder.'/*.php') ?: [], fn (string $file): bool => str_contains($file, 'campaigns_tables')),
    ));
}

function assertOpenedRepository(): void
{
    Process::assertRan(
        fn (PendingProcess $process): bool => in_array('https://github.com/mozex/laravel-campaigns', (array) $process->command, true)
    );
}

it('publishes the config file', function (): void {
    $this->artisan('campaigns:install')
        ->expectsConfirmation(STAR_QUESTION, 'no')
        ->assertSuccessful();

    expect(file_get_contents($this->app->configPath('campaigns.php')))
        ->toBe(file_get_contents(__DIR__.'/../resources/stubs/config.php.stub'));
});

it('publishes a short config whose every value is the package\'s own default', function (): void {
    $defaults = require __DIR__.'/../config/campaigns.php';
    $published = require __DIR__.'/../resources/stubs/config.php.stub';

    expect(array_replace_recursive($defaults, $published))->toEqual($defaults)
        ->and($published)->toHaveKeys(['enabled', 'url', 'mail', 'driver', 'list_sources', 'mcp', 'cache_store'])
        ->and($published['mcp'])->not->toHaveKey('middleware');
});

it('publishes each migration once, in the order they run', function (): void {
    $this->artisan('campaigns:install')->expectsConfirmation(STAR_QUESTION, 'no')->assertSuccessful();
    $this->artisan('campaigns:install')->expectsConfirmation(STAR_QUESTION, 'no')->assertSuccessful();

    $published = array_map(
        fn (string $name): array => glob($this->app->databasePath("migrations/*_{$name}.php")) ?: [],
        CampaignsServiceProvider::MIGRATIONS,
    );

    expect(CampaignsServiceProvider::MIGRATIONS)->toBe(['create_campaigns_tables', 'upgrade_campaigns_tables_to_0_2', 'upgrade_campaigns_tables_to_0_3', 'upgrade_campaigns_tables_to_0_4', 'upgrade_campaigns_tables_to_0_6', 'upgrade_campaigns_tables_to_0_7', 'upgrade_campaigns_tables_to_1_0', 'upgrade_campaigns_tables_to_1_1', 'upgrade_campaigns_tables_to_1_2']);

    foreach (CampaignsServiceProvider::MIGRATIONS as $index => $name) {
        expect($published[$index])->toHaveCount(1)
            ->and(file_get_contents($published[$index][0]))
            ->toBe(file_get_contents(__DIR__."/../database/migrations/{$name}.php.stub"));
    }

    // The timestamp prefix sets the order an app's migrator runs them in.
    foreach (array_slice($published, 1) as $index => $later) {
        expect(strcmp(basename($published[$index][0]), basename($later[0])))->toBeLessThan(0);
    }
});

it('publishes only the new migration beside the ones an earlier version published', function (): void {
    $earlier = app()->databasePath('migrations/2026_01_01_000000_create_campaigns_tables.php');
    $previous = app()->databasePath('migrations/2026_02_01_000000_upgrade_campaigns_tables_to_0_2.php');
    file_put_contents($earlier, '<?php // published by an earlier version');
    file_put_contents($previous, '<?php // published by the version before');

    // The provider reads the app's migrations when it boots.
    $this->refreshApplication();
    $this->artisan('campaigns:install')->expectsConfirmation(STAR_QUESTION, 'no')->assertSuccessful();

    $upgrade = glob($this->app->databasePath('migrations/*_upgrade_campaigns_tables_to_0_3.php')) ?: [];

    expect(glob($this->app->databasePath('migrations/*_create_campaigns_tables.php')))->toBe([$earlier])
        ->and(glob($this->app->databasePath('migrations/*_upgrade_campaigns_tables_to_0_2.php')))->toBe([$previous])
        ->and(file_get_contents($previous))->toBe('<?php // published by the version before')
        ->and($upgrade)->toHaveCount(1)
        ->and(strcmp(basename($previous), basename($upgrade[0])))->toBeLessThan(0);
});

it('publishes a new migration beside the first wherever the app keeps it, and none it ran or holds', function (): void {
    $module = base_path(MODULE_MIGRATIONS);
    File::ensureDirectoryExists($module);
    File::put($module.'/2026_01_01_000000_create_campaigns_tables.php', '<?php // the app moved it here');
    app('migrator')->path($module);
    app('migrator')->getRepository()->createRepository();
    app('migrator')->getRepository()->log('2026_02_01_000000_upgrade_campaigns_tables_to_0_2', 1);

    $this->artisan('campaigns:install')->expectsConfirmation(STAR_QUESTION, 'no')->assertSuccessful();
    $this->artisan('campaigns:install')
        ->expectsOutputToContain('Every migration is already published.')
        ->expectsConfirmation(STAR_QUESTION, 'no')
        ->assertSuccessful();

    expect(campaignMigrationsIn($module))->toBe(['create_campaigns_tables', 'upgrade_campaigns_tables_to_0_3', 'upgrade_campaigns_tables_to_0_4', 'upgrade_campaigns_tables_to_0_6', 'upgrade_campaigns_tables_to_0_7', 'upgrade_campaigns_tables_to_1_0', 'upgrade_campaigns_tables_to_1_1', 'upgrade_campaigns_tables_to_1_2'])
        ->and(campaignMigrationsIn($this->app->databasePath('migrations')))->toBe([]);
});

it('puts a first install\'s migrations where --path says', function (): void {
    $this->artisan('campaigns:install', ['--path' => MODULE_MIGRATIONS])->expectsConfirmation(STAR_QUESTION, 'no')->assertSuccessful();

    expect(campaignMigrationsIn(base_path(MODULE_MIGRATIONS)))->toBe(CampaignsServiceProvider::MIGRATIONS)
        ->and(campaignMigrationsIn($this->app->databasePath('migrations')))->toBe([]);
});

it('adds the package\'s settings to .env.example once, sending off and on the fake driver', function (): void {
    $this->artisan('campaigns:install')->expectsConfirmation(STAR_QUESTION, 'no')->assertSuccessful();
    $this->artisan('campaigns:install')->expectsConfirmation(STAR_QUESTION, 'no')->assertSuccessful();

    $added = substr(File::get(base_path('.env.example')), strlen(rtrim($this->envExample)));

    expect(substr_count($added, 'CAMPAIGNS_ENABLED=false'))->toBe(1)
        ->and($added)->toStartWith("\n\n# Email campaigns (mozex/laravel-campaigns).")
        ->toContain("\nCAMPAIGNS_DRIVER=fake\n# CAMPAIGNS_DRIVER=mailgun\n")
        ->toContain("\n# CAMPAIGNS_MAILGUN_DOMAIN=\n# CAMPAIGNS_MAILGUN_SECRET=\n")
        ->toEndWith("# CAMPAIGNS_MAILGUN_API_KEY=\n");
});

it('leaves an .env.example that already names a setting alone', function (): void {
    File::put(base_path('.env.example'), "APP_NAME=Laravel\n# CAMPAIGNS_ENABLED=true\n");

    $this->artisan('campaigns:install')->expectsConfirmation(STAR_QUESTION, 'no')->assertSuccessful();

    expect(File::get(base_path('.env.example')))->toBe("APP_NAME=Laravel\n# CAMPAIGNS_ENABLED=true\n");
});

it('adds the package to an existing boost.json', function (): void {
    File::put(base_path('boost.json'), json_encode(['agents' => ['claude_code'], 'packages' => ['vendor/other']], JSON_PRETTY_PRINT));

    $this->artisan('campaigns:install')
        ->expectsOutputToContain('Run php artisan boost:update')
        ->expectsConfirmation(STAR_QUESTION, 'no')
        ->assertSuccessful();
    $once = File::get(base_path('boost.json'));
    $this->artisan('campaigns:install')->expectsConfirmation(STAR_QUESTION, 'no')->assertSuccessful();

    expect(json_decode($once, true))->toBe(['agents' => ['claude_code'], 'packages' => ['vendor/other', 'mozex/laravel-campaigns']])
        ->and(File::get(base_path('boost.json')))->toBe($once);
});

it('says so when boost.json can\'t be read, and writes none where there was none', function (): void {
    $this->artisan('campaigns:install')->expectsConfirmation(STAR_QUESTION, 'no')->assertSuccessful();
    $none = File::exists(base_path('boost.json'));

    File::put(base_path('boost.json'), '{not json');

    $this->artisan('campaigns:install')
        ->expectsOutputToContain('boost.json can\'t be read')
        ->expectsConfirmation(STAR_QUESTION, 'no')
        ->assertSuccessful();

    expect($none)->toBeFalse()
        ->and(File::get(base_path('boost.json')))->toBe('{not json');
});

it('leaves an existing config file alone', function (): void {
    file_put_contents($this->app->configPath('campaigns.php'), '<?php return [];');

    $this->artisan('campaigns:install')
        ->expectsConfirmation(STAR_QUESTION, 'no')
        ->assertSuccessful();

    expect(file_get_contents($this->app->configPath('campaigns.php')))->toBe('<?php return [];');
});

it('opens the repository when the user agrees to star it', function (): void {
    $this->artisan('campaigns:install')
        ->expectsConfirmation(STAR_QUESTION, 'yes')
        ->doesntExpectOutputToContain('please consider starring')
        ->doesntExpectOutputToContain("You'll find")
        ->assertSuccessful();

    assertOpenedRepository();
});

it('opens nothing when the user declines', function (): void {
    $this->artisan('campaigns:install')
        ->expectsConfirmation(STAR_QUESTION, 'no')
        ->assertSuccessful();

    Process::assertNothingRan();
});

it('prints the repository link when the browser cannot be opened', function (): void {
    Process::fake(['*' => Process::result(exitCode: 1)]);

    $this->artisan('campaigns:install')
        ->expectsConfirmation(STAR_QUESTION, 'yes')
        ->expectsOutputToContain("You'll find laravel-campaigns at https://github.com/mozex/laravel-campaigns")
        ->assertSuccessful();
});

it('prints the repository link when opening the browser throws', function (): void {
    Process::fake(fn () => throw new RuntimeException('No opener.'));

    $this->artisan('campaigns:install')
        ->expectsConfirmation(STAR_QUESTION, 'yes')
        ->expectsOutputToContain("You'll find laravel-campaigns at https://github.com/mozex/laravel-campaigns")
        ->assertSuccessful();
});

it('opens the repository with a note instead of asking when nobody can answer', function (): void {
    $this->artisan('campaigns:install', ['--no-interaction' => true])
        ->expectsOutputToContain('If laravel-campaigns saves you time, please consider starring it on GitHub: https://github.com/mozex/laravel-campaigns')
        ->assertSuccessful();

    assertOpenedRepository();

    expect($this->app->configPath('campaigns.php'))->toBeFile();
});

it('lets an app publish the pages\' views and strings, to restyle and translate them', function (): void {
    $published = fn (string $tag): array => array_values(array_map(
        fn (string $path): string => str_replace('\\', '/', $path),
        ServiceProvider::pathsToPublish(CampaignsServiceProvider::class, $tag),
    ));

    expect($published('campaigns-views'))->toHaveCount(1)
        ->and($published('campaigns-views')[0])->toEndWith('views/vendor/campaigns')
        ->and($published('campaigns-translations')[0])->toEndWith('lang/vendor/campaigns');
});

it('publishes nothing twice into a --path folder the app doesn\'t load migrations from yet', function (): void {
    $this->artisan('campaigns:install', ['--path' => MODULE_MIGRATIONS])->expectsConfirmation(STAR_QUESTION, 'no')->assertSuccessful();
    $this->artisan('campaigns:install', ['--path' => MODULE_MIGRATIONS])
        ->expectsOutputToContain('Every migration is already published.')
        ->expectsConfirmation(STAR_QUESTION, 'no')
        ->assertSuccessful();

    expect(campaignMigrationsIn(base_path(MODULE_MIGRATIONS)))->toBe(CampaignsServiceProvider::MIGRATIONS);
});

it('says so when the database can\'t be read, and looks for migration files alone', function (): void {
    $migrator = Mockery::mock(app('migrator'))->makePartial();
    $migrator->shouldReceive('repositoryExists')->andThrow(new RuntimeException('No database.'));
    app()->instance('migrator', $migrator);

    $this->artisan('campaigns:install')
        ->expectsOutputToContain('The database couldn\'t be read')
        ->expectsConfirmation(STAR_QUESTION, 'no')
        ->assertSuccessful();

    expect(campaignMigrationsIn($this->app->databasePath('migrations')))->toBe(CampaignsServiceProvider::MIGRATIONS);
});

it('runs Boost\'s update without discovery, on a Boost whose update has no such option too', function (bool $option): void {
    File::put(base_path('boost.json'), json_encode(['agents' => ['claude_code'], 'packages' => []]));
    Artisan::command('boost:update'.($option ? ' {--no-discover}' : ''), function () use ($option): void {
        $this->line('Boost updated'.($option && $this->option('no-discover') ? ' without discovering' : '').'.');
    });

    $this->artisan('campaigns:install')
        ->expectsOutputToContain($option ? 'Boost updated without discovering.' : 'Boost updated.')
        ->expectsConfirmation(STAR_QUESTION, 'no')
        ->assertSuccessful();
})->with(['with --no-discover' => true, 'before 2.5' => false]);

it('leaves the update to the person when Boost\'s fails', function (): void {
    File::put(base_path('boost.json'), json_encode(['packages' => []]));
    Artisan::command('boost:update', fn () => throw new RuntimeException('Boost is not installed properly.'));

    $this->artisan('campaigns:install')
        ->expectsOutputToContain('php artisan boost:update failed (Boost is not installed properly.): run it yourself')
        ->expectsConfirmation(STAR_QUESTION, 'no')
        ->assertSuccessful();
});

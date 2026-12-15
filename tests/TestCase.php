<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Tests;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Mozex\Campaigns\Addresses\Dns\Resolver;
use Mozex\Campaigns\Addresses\Dns\StaticResolver;
use Mozex\Campaigns\CampaignsServiceProvider;
use Mozex\Campaigns\Tests\Fixtures\LoadsConfig;
use Mozex\Campaigns\Tests\Fixtures\Mcp\SchemaCheckedServer;
use Mozex\Campaigns\Tests\Fixtures\MemberList;
use Mozex\Campaigns\Tests\Support\TestbenchApp;
use Orchestra\Testbench\Concerns\WithWorkbench;
use Orchestra\Testbench\TestCase as Orchestra;

class TestCase extends Orchestra
{
    use WithWorkbench;

    /**
     * Config set before the app boots, and providers booting just before
     * and after the package's, for a test that boots the app again with
     * them (rebootWith()).
     *
     * @var array<string, mixed>
     */
    public static array $bootConfig = [];

    /** @var list<class-string<ServiceProvider>> */
    public static array $bootBefore = [];

    /** @var list<class-string<ServiceProvider>> */
    public static array $bootAfter = [];

    protected function setUp(): void
    {
        // Apps commonly run strict models and a shorter default string length,
        // so the package must work under both. The short default also makes
        // an unsized column fail the column-length test.
        Model::shouldBeStrict();
        Builder::defaultStringLength(125);
        SchemaCheckedServer::$answered = [];
        SchemaCheckedServer::$filled = [];

        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        static::$bootConfig = static::$bootBefore = static::$bootAfter = [];
        LoadsConfig::$config = [];
    }

    /**
     * Boots the app again, as a request to a deployed app finds it: the
     * config set before any provider boots, and these providers booting
     * just before and after the package's (as an app's routes/ai.php loads
     * in laravel/mcp's boot, and its routes/web.php once every provider has
     * booted). The database is migrated afresh, under strict models and the
     * short default string length, as setUp() runs them.
     *
     * @param  array<string, mixed>  $config
     * @param  list<class-string<ServiceProvider>>  $before
     * @param  list<class-string<ServiceProvider>>  $after
     */
    public function rebootWith(array $config = [], array $before = [], array $after = []): void
    {
        static::$bootConfig = $config;
        static::$bootBefore = $before;
        static::$bootAfter = $after;

        // Testbench's teardown turns strict models off and puts the default
        // string length back, so both are set again before the app boots and
        // migrates, as setUp() sets them.
        $this->tearDownTheTestEnvironment();
        Model::shouldBeStrict();
        Builder::defaultStringLength(125);
        $this->setUpTheTestEnvironment();
    }

    public static function applicationBasePath(): string
    {
        return TestbenchApp::path();
    }

    /**
     * The workbench's providers, with any a test asked to boot around the
     * package's.
     *
     * @param  Application  $app
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        $providers = array_values(parent::getPackageProviders($app));
        $at = array_search(CampaignsServiceProvider::class, $providers, true);

        array_splice($providers, $at === false ? count($providers) : $at, 0, static::$bootBefore);

        return [...$providers, ...static::$bootAfter];
    }

    /**
     * Testbench's in-memory SQLite leaves foreign keys off, while Laravel's
     * own SQLite config turns them on, and the package relies on its
     * cascades and nulled keys. Testbench sets no app key, which every app
     * has and previews make their tokens with. Sending goes to the fake
     * driver unless a test picks another, and no domain is looked up: a
     * resolver that can't tell about anything answers until a test binds one
     * of its own.
     *
     * @param  Application  $app
     */
    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.connections.testing.foreign_key_constraints', true);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('campaigns.driver', 'fake');
        $app->bind(Resolver::class, fn (): Resolver => new StaticResolver);
        $app['config']->set('campaigns.list_sources', ['members' => MemberList::class]);

        foreach (static::$bootConfig as $key => $value) {
            $app['config']->set($key, $value);
        }
    }

    protected function defineDatabaseMigrations(): void
    {
        static::runMigrations();
    }

    /**
     * The migrations ship as stubs the app publishes, so they run from the
     * stubs here, in order, exactly as an app would get them.
     */
    public static function runMigrations(): void
    {
        foreach (CampaignsServiceProvider::MIGRATIONS as $migration) {
            (require __DIR__."/../database/migrations/{$migration}.php.stub")->up();
        }

        // The app's own accounts, behind the members list.
        Schema::create('members', function (Blueprint $table): void {
            $table->id();
            $table->string('email', 254)->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('name', 255)->nullable();
            $table->string('locale', 35)->nullable();
            $table->string('country', 2)->nullable();
            $table->timestamp('banned_at')->nullable();
            $table->rememberToken();
            $table->softDeletes();
            $table->timestamps();
        });
    }
}

<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Support;

use Illuminate\Console\Command;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\File;
use Mozex\Campaigns\CampaignsServiceProvider;
use Mozex\Campaigns\Sending\Drivers\DriverManager;
use Throwable;

/**
 * The install command's own steps, beside publishing the config: the
 * migrations, the env block and Laravel Boost. Each runs again safely, so
 * the same command updates an app after a new version.
 */
class Install
{
    /**
     * The package's name in Boost's boost.json.
     */
    public const PACKAGE = 'mozex/laravel-campaigns';

    /**
     * Publishes the migrations the app has neither run nor holds: a stub
     * whose name the migrator ran (a schema dump pruned its file), or whose
     * file is in database/migrations or a folder the app loads migrations
     * from, is skipped. A new one goes beside the first migration, wherever
     * the app keeps it, or into $path (relative to the app's root) when
     * given, else into database/migrations.
     */
    public static function migrations(Command $command, ?string $path = null): void
    {
        /** @var Migrator $migrator */
        $migrator = app('migrator');
        $ran = static::ran($migrator);
        $path = $path !== null && trim($path) !== '' ? base_path(trim($path)) : null;

        // The --path folder too, so a second run before the app loads
        // migrations from it publishes nothing twice.
        $folders = static::folders($migrator, $path);
        $held = [];

        if ($ran === null) {
            $command->warn('The database couldn\'t be read, so only migration files were looked for: a migration whose file a schema dump pruned is published again, so delete it before you migrate.');
            $ran = [];
        }

        foreach ($folders as $folder) {
            foreach (File::glob($folder.DIRECTORY_SEPARATOR.'*.php') as $file) {
                $held[] = $file;
            }
        }

        $target = $path ?? static::folderOf($held, CampaignsServiceProvider::MIGRATIONS[0]) ?? database_path('migrations');
        $published = 0;

        foreach (CampaignsServiceProvider::MIGRATIONS as $name) {
            if (static::holds($ran, $name) || static::folderOf($held, $name) !== null) {
                continue;
            }

            File::ensureDirectoryExists($target);

            $file = $target.DIRECTORY_SEPARATOR.now()->addSeconds($published)->format('Y_m_d_His')."_{$name}.php";
            File::copy(__DIR__."/../../database/migrations/{$name}.php.stub", $file);
            $published++;

            $command->line("Published the migration {$name} into ".static::relative($file).'.');
        }

        if ($published === 0) {
            $command->line('Every migration is already published.');
        }
    }

    /**
     * Appends the package's settings to .env.example when it names none yet,
     * production's commented out and the local ones (sending off, the fake
     * driver) set, so a copy made for a new machine sends nothing.
     */
    public static function envExample(Command $command): void
    {
        $file = base_path('.env.example');

        if (! File::exists($file)) {
            return;
        }

        $contents = File::get($file);

        if (preg_match('/^[ \t]*#?[ \t]*CAMPAIGNS_/m', $contents) === 1) {
            return;
        }

        $driver = config('campaigns.driver');
        $driver = is_string($driver) && trim($driver) !== '' && trim($driver) !== 'fake' ? trim($driver) : DriverManager::DEFAULT;

        $lines = [
            '# Email campaigns (mozex/laravel-campaigns). Nothing is sent until CAMPAIGNS_ENABLED=true, and',
            '# the fake driver keeps each email without sending it. Production\'s settings are commented out.',
            'CAMPAIGNS_ENABLED=false',
            'CAMPAIGNS_DRIVER=fake',
            "# CAMPAIGNS_DRIVER={$driver}",
            '# CAMPAIGNS_URL=',
            '# CAMPAIGNS_FROM_ADDRESS=',
            '# CAMPAIGNS_FROM_NAME=',
            '# CAMPAIGNS_REPLY_TO=',
            '# CAMPAIGNS_POSTAL_ADDRESS=',
            '# CAMPAIGNS_PRIVACY_URL=',
            '# CAMPAIGNS_TEST_ADDRESSES=',
            '# CAMPAIGNS_ALERT_ADDRESS=',
            '# CAMPAIGNS_CACHE_STORE=',
            ...array_map(fn (string $name): string => "# {$name}=", DriverManager::environment($driver)),
        ];

        File::put($file, rtrim($contents, "\r\n")."\n\n".implode("\n", $lines)."\n");

        $command->line('Added the package\'s settings to .env.example.');
    }

    /**
     * Adds the package to an existing boost.json, so Laravel Boost installs
     * its guideline and skill: Boost's own update offers a new package only
     * when run in a terminal, and never from a Composer script.
     */
    public static function boost(Command $command): void
    {
        $file = base_path('boost.json');

        if (! File::exists($file)) {
            return;
        }

        $config = json_decode(File::get($file), true);

        if (! is_array($config)) {
            $command->warn('boost.json can\'t be read, so the package wasn\'t added to it: add '.static::PACKAGE.' to its packages and run php artisan boost:update.');

            return;
        }

        $packages = $config['packages'] ?? [];
        $packages = is_array($packages) ? array_values($packages) : [];

        if (! in_array(static::PACKAGE, $packages, true)) {
            $config['packages'] = [...$packages, static::PACKAGE];
            File::put($file, json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL);
            $command->line('Added '.static::PACKAGE.' to boost.json.');
        }

        $application = $command->getApplication();

        if ($application === null || ! $application->has('boost:update')) {
            $command->line('Run php artisan boost:update to give your coding agent the package\'s guideline and skill.');

            return;
        }

        // Boost before 2.5 has no --no-discover, and never discovers unless
        // asked; a failed update leaves the line to run by hand.
        try {
            $discovers = $application->find('boost:update')->getDefinition()->hasOption('no-discover');
            $command->call('boost:update', $discovers ? ['--no-discover' => true] : []);
        } catch (Throwable $exception) {
            $command->warn('php artisan boost:update failed ('.$exception->getMessage().'): run it yourself to give your coding agent the package\'s guideline and skill.');
        }
    }

    /**
     * The migrations the app ran, by name: none before its migrations table
     * exists, null when the database can't be read (a first install before
     * the database is set up, or a server that can't reach it).
     *
     * @return ?list<string>
     */
    protected static function ran(Migrator $migrator): ?array
    {
        try {
            return $migrator->repositoryExists() ? array_values(array_map('strval', $migrator->getRepository()->getRan())) : [];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * database/migrations, every folder the app loads migrations from, and
     * the --path folder.
     *
     * @return list<string>
     */
    protected static function folders(Migrator $migrator, ?string $path): array
    {
        $folders = [];

        foreach ([database_path('migrations'), ...$migrator->paths(), ...($path === null ? [] : [$path])] as $folder) {
            $real = realpath($folder);

            if ($real !== false && is_dir($real)) {
                $folders[$real] = $real;
            }
        }

        return array_values($folders);
    }

    /**
     * @param  list<string>  $ran
     */
    protected static function holds(array $ran, string $name): bool
    {
        foreach ($ran as $migration) {
            if ($migration === $name || str_ends_with($migration, "_{$name}")) {
                return true;
            }
        }

        return false;
    }

    /**
     * The folder holding a migration of that name, or null.
     *
     * @param  list<string>  $files
     */
    protected static function folderOf(array $files, string $name): ?string
    {
        foreach ($files as $file) {
            $base = basename($file, '.php');

            if ($base === $name || str_ends_with($base, "_{$name}")) {
                return dirname($file);
            }
        }

        return null;
    }

    protected static function relative(string $file): string
    {
        $base = rtrim(base_path(), '\\/').DIRECTORY_SEPARATOR;

        return str_starts_with($file, $base) ? substr($file, strlen($base)) : $file;
    }
}

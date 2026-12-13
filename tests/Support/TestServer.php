<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Tests\Support;

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Builder;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mozex\Campaigns\Tests\TestCase;
use Mozex\TestLanes\Locks\AdvisoryLock;
use Mozex\TestLanes\Locks\MysqlAdvisoryLock;
use Mozex\TestLanes\Locks\PgsqlAdvisoryLock;
use PDO;
use PDOException;
use RuntimeException;

/**
 * A real MySQL or PostgreSQL server for the tests that need one. Each test
 * process keeps a database of its own there, so the suite runs in parallel,
 * and beside another run of it: it takes the first free lane by an advisory
 * lock, which the server drops when the process ends, and works in that
 * lane's database (campaigns_testing_1 and on), kept for later runs.
 *
 * The tables are built once and only emptied between tests, since building
 * them takes longer than nearly every test. A test that changes them, or
 * keys morphs another way, has them built again for the next. A process that
 * ends with them as built says so in the database (MARK), with a hash of what
 * builds them, and the next run on the lane takes them as they are; one that
 * died leaves no mark, so they are built again.
 */
final class TestServer
{
    public const DATABASE = 'campaigns_testing';

    /** The morph key type the suite runs with, as Laravel's own default. */
    protected const MORPHS = 'int';

    protected const LANES = 256;

    /** The table holding the hash, there only between runs. */
    protected const MARK = 'test_lane_mark';

    /** @var array<string, array{lock: PDO, config: array<string, mixed>, marked: bool}> */
    protected static array $lanes = [];

    /**
     * The morph key type the lane's tables were built with, by driver; unset
     * while they must be built.
     *
     * @var array<string, string>
     */
    protected static array $built = [];

    /** @var array<string, list<string>> */
    protected static array $tables = [];

    /**
     * Whether anything listens where the server should be.
     */
    public static function listens(string $driver): bool
    {
        if (isset(self::$lanes[$driver])) {
            return true;
        }

        ['host' => $host, 'port' => $port] = self::config($driver);
        $socket = @fsockopen($host, $port, $code, $message, 2);

        return $socket !== false && fclose($socket);
    }

    /**
     * Points the running test at the lane's database on this server, its
     * tables there and empty.
     */
    public static function use(string $driver): void
    {
        $lane = self::$lanes[$driver] ??= self::claim($driver);

        config()->set("database.connections.{$driver}", [...config("database.connections.{$driver}"), ...$lane['config']]);
        config()->set('database.default', $driver);
        DB::purge($driver);

        $connection = DB::connection();

        if ($lane['marked']) {
            self::$lanes[$driver]['marked'] = false;
            self::$built[$driver] = self::MORPHS;
            self::$tables[$driver] = self::tables();
        }

        if ((self::$built[$driver] ?? null) === Builder::$defaultMorphKeyType) {
            self::clear($connection, self::$tables[$driver]);
        } else {
            Schema::dropAllTables();
            TestCase::runMigrations();
            self::$built[$driver] = Builder::$defaultMorphKeyType;
            self::$tables[$driver] = self::tables();
        }

        $connection->beforeExecuting(function (string $query) use ($driver): void {
            if (preg_match('/^\s*(?:create|alter|drop|rename|truncate)\b/i', $query) === 1) {
                unset(self::$built[$driver]);
            }
        });
    }

    /**
     * @return list<string>
     */
    protected static function tables(): array
    {
        return array_values(array_column(Schema::getTables(Schema::getCurrentSchemaName()), 'name'));
    }

    /**
     * What builds the tables, hashed: the stubs, TestCase, which runs them
     * and adds the app's own table, and the installed Laravel.
     */
    protected static function hash(): string
    {
        $files = [...glob(__DIR__.'/../../database/migrations/*.stub') ?: [], __DIR__.'/../TestCase.php'];

        return hash('sha256', Application::VERSION.implode('', array_map(fn (string $file): string => (string) file_get_contents($file), $files)));
    }

    /**
     * Whether the last process on the lane left its tables as built, taking
     * the mark out, so a run that dies leaves none.
     */
    protected static function takeMark(PDO $database): bool
    {
        try {
            $hash = $database->query('SELECT hash FROM '.self::MARK)->fetchColumn();
        } catch (PDOException) {
            return false;
        }

        $database->exec('DROP TABLE '.self::MARK);

        return $hash === self::hash();
    }

    /**
     * Empties the tables that hold rows. Ids go on from where they were,
     * since starting them over, or truncating, costs far more than a delete,
     * so no test may count on one. The package's foreign keys all cascade or
     * null, so any order works.
     *
     * @param  list<string>  $tables
     */
    protected static function clear(Connection $connection, array $tables): void
    {
        $grammar = $connection->getQueryGrammar();
        $used = $connection->select(implode(' union all ', array_map(
            fn (string $table): string => "select '{$table}' as name where exists (select 1 from {$grammar->wrapTable($table)})",
            $tables,
        )));
        $used = array_map(fn (object $row): string => $row->name, $used);

        $connection->transaction(function () use ($connection, $used): void {
            foreach ($used as $table) {
                $connection->table($table)->delete();
            }
        });
    }

    /**
     * @return array{host: string, port: int, username: string, password: string, url: null}
     */
    protected static function config(string $driver): array
    {
        $prefix = 'CAMPAIGNS_TEST_'.strtoupper($driver).'_';

        return [
            'host' => (string) env($prefix.'HOST', '127.0.0.1'),
            'port' => (int) env($prefix.'PORT', $driver === 'pgsql' ? 5432 : 3306),
            'username' => (string) env($prefix.'USERNAME', $driver === 'pgsql' ? 'postgres' : 'root'),
            'password' => (string) env($prefix.'PASSWORD', $driver === 'pgsql' ? 'postgres' : ''),
            // A DB_URL in the environment would otherwise win over the host
            // and database here, and every table there would be dropped.
            'url' => null,
        ];
    }

    /**
     * @return array{lock: PDO, config: array<string, mixed>, marked: bool}
     */
    protected static function claim(string $driver): array
    {
        $config = self::config($driver);

        /** @var AdvisoryLock $locks */
        $locks = $driver === 'pgsql' ? new PgsqlAdvisoryLock : new MysqlAdvisoryLock;
        // Kept open, outside Laravel, for as long as the process runs.
        $lock = $locks->connect([...$config, 'database' => $driver === 'pgsql' ? 'postgres' : null]);

        foreach (range(1, self::LANES) as $lane) {
            if (! $locks->tryAcquire($lock, crc32(self::DATABASE) & 0x7FFFFFFF, $lane)) {
                continue;
            }

            $database = self::DATABASE.'_'.$lane;

            if ($driver === 'mysql') {
                $lock->exec("CREATE DATABASE IF NOT EXISTS {$database}");
            } elseif ($lock->query("SELECT 1 FROM pg_database WHERE datname = '{$database}'")->fetchColumn() === false) {
                $lock->exec("CREATE DATABASE {$database}");
            }

            $config['database'] = $database;

            register_shutdown_function(function () use ($locks, $config, $driver): void {
                if ((self::$built[$driver] ?? null) === self::MORPHS) {
                    $locks->connect($config)->exec('CREATE TABLE '.self::MARK." AS SELECT '".self::hash()."' AS hash");
                }
            });

            return ['lock' => $lock, 'config' => $config, 'marked' => self::takeMark($locks->connect($config))];
        }

        throw new RuntimeException('Every test lane on the '.$driver.' server is taken.');
    }
}

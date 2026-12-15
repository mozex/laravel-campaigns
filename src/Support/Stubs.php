<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Support;

use Illuminate\Database\Connection;
use Mozex\Campaigns\Models\Subscriber;

/**
 * Whether the app has run a version's migration yet. An app updates the
 * package and migrates in two steps, and for that while (or until somebody
 * remembers) people still sign up, change their address and are mailed, so
 * what a migration adds is written and read only once it is there.
 *
 * Asked of the schema by the last column the migration adds, so one that
 * stopped halfway reads as not run. A yes is kept for as long as the
 * process lives, since a migration never un-runs; a no for a minute, so a
 * worker that outlives the migration picks it up by itself.
 */
class Stubs
{
    /**
     * The last column each version's migration adds.
     */
    protected const LAST = [
        '1.1' => ['campaign_subscribers', 'address_checked_at'],
        '1.2' => ['campaigns', 'order_settings'],
    ];

    /**
     * How long a no holds, in seconds.
     */
    protected const ASK_AGAIN = 60;

    /**
     * Each connection's answers: true, or when it last said no, by the
     * machine's own clock, which a test's travelling doesn't move.
     *
     * @var array<string, true|float>
     */
    protected array $answers = [];

    /**
     * @param  '1.1'|'1.2'  $version
     */
    public static function ran(string $version, ?Connection $connection = null): bool
    {
        return app(static::class)->has($version, $connection ?? (new Subscriber)->getConnection());
    }

    /**
     * @param  '1.1'|'1.2'  $version
     */
    public function has(string $version, Connection $connection): bool
    {
        $key = $version.'|'.static::tables($connection);
        $answer = $this->answers[$key] ?? null;

        if ($answer === true || (is_float($answer) && microtime(true) - $answer < static::ASK_AGAIN)) {
            return $answer === true;
        }

        [$table, $column] = static::LAST[$version];

        $ran = $connection->getSchemaBuilder()->hasColumn($table, $column);
        $this->answers[$key] = $ran ?: microtime(true);

        return $ran;
    }

    /**
     * Whose tables the connection reads: its database, schema and prefix
     * beside its name, since an app that gives each tenant its own switches
     * them under one connection name. PostgreSQL's schema is search_path, or
     * the older schema key.
     */
    public static function tables(Connection $connection): string
    {
        $schema = $connection->getConfig('search_path') ?: $connection->getConfig('schema');

        return implode('|', [$connection->getName(), $connection->getDatabaseName(), $connection->getTablePrefix(), json_encode($schema)]);
    }

    /**
     * Forgets every answer, for a test that changes the tables.
     */
    public function forget(): void
    {
        $this->answers = [];
    }
}

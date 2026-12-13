<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Support;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Mozex\Campaigns\Models\Subscriber;
use Stringable;

/**
 * Which app records are gone, by key: what the sync's orphan pass and the
 * kept sign-ups ask before they delete what stood for a record deleted
 * without a model event. The keys are looked up on the model's own
 * connection, a block at a time, never in a subquery beside the package's
 * tables: the records may live in another database, and MySQL would read
 * them under shared locks, holding up the app's own saves.
 *
 * What is asked for here can't be undone, so the read leans towards
 * "present": on the connection's write host, since a replica that lags
 * would miss a record made a moment ago; without the model's global scopes,
 * since one that hides records (a tenant, say) would lose their people;
 * and with the keys compared without case, since two databases may write
 * one UUID differently.
 */
class MissingRecords
{
    /**
     * How long, in minutes, what stands for a record in another database is
     * left alone after its last change: the app's transaction that made the
     * record may still be open there, while the package's rows, in their own
     * database, are written already.
     */
    public const SETTLE_MINUTES = 10;

    /**
     * Why nothing can be asked of the model's table, or null when it can: it
     * holds no record at all (a truncate, a restore under way), or one it
     * holds isn't found by its own key (a key stored otherwise than the
     * model shows it), and everyone would look gone.
     */
    public static function unreadable(Model $model): ?string
    {
        $one = $model->newQueryWithoutScopes()->useWritePdo()->select($model->getQualifiedKeyName())->first();

        if ($one === null) {
            return "The {$model->getTable()} table holds no records";
        }

        $key = $one->getKey();
        $key = $key instanceof Stringable ? (string) $key : $key;

        return (is_int($key) || is_string($key)) && static::among($model, [$key], trashedAreGone: false) === []
            ? null
            : "The {$model->getTable()} table's records can't be looked up by their key";
    }

    /**
     * The moment after which a change is too recent to judge, or null for
     * records in the package's own database, whose transactions hold both.
     */
    public static function unsettledSince(Model $model): ?CarbonInterface
    {
        return $model->getConnection()->getName() === (new Subscriber)->getConnection()->getName()
            ? null
            : now()->subMinutes(static::SETTLE_MINUTES);
    }

    /**
     * The keys among these that no record has.
     *
     * @param  array<array-key, mixed>  $keys
     * @param  bool  $trashedAreGone  whether a soft-deleted record counts as gone
     * @return list<int|string>
     */
    public static function among(Model $model, array $keys, bool $trashedAreGone = true): array
    {
        $keys = array_values(array_unique(array_filter($keys, fn (mixed $key): bool => is_int($key) || is_string($key))));

        if ($keys === []) {
            return [];
        }

        $records = $model->newQueryWithoutScopes()->useWritePdo()->whereIn($model->getQualifiedKeyName(), $keys);

        // A model using SoftDeletes.
        if ($trashedAreGone && method_exists($model, 'getQualifiedDeletedAtColumn')) {
            $records->whereNull($model->getQualifiedDeletedAtColumn());
        }

        $same = fn (mixed $key): string => strtolower((string) $key);
        $present = array_fill_keys(array_map($same, $records->pluck($model->getKeyName())->all()), true);

        return array_values(array_filter($keys, fn (int|string $key): bool => ! isset($present[$same($key)])));
    }
}

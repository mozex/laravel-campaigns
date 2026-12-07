<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * A list source's record with its timestamps read as dates.
 *
 * Eloquent casts created_at and updated_at only while the model uses
 * timestamps, and a save can turn them off: Laravel's remember-token update
 * sets the record's own switch off around its save (a remember-me sign-in
 * to an account with no token yet, and every logout of one holding a
 * token), and Model::withoutTimestamps() turns them off for the whole class.
 * The model events of such a save see getDates() empty, so the columns read
 * as strings, and a list source comparing them throws.
 */
class RecordTimestamps
{
    /**
     * The record as its class declares its timestamps: itself while they are
     * on, otherwise a copy with each timestamp column the class doesn't cast
     * itself cast as a date. The app's own instance is never changed.
     *
     * @template TModel of Model
     *
     * @param  TModel  $record
     * @return TModel
     */
    public static function cast(Model $record): Model
    {
        if ($record->usesTimestamps() || ! static::declared($record)) {
            return $record;
        }

        $casts = [];

        foreach ([$record->getCreatedAtColumn(), $record->getUpdatedAtColumn()] as $column) {
            if ($column !== null && ! $record->hasCast($column)) {
                $casts[$column] = 'datetime';
            }
        }

        return $casts === [] ? $record : (clone $record)->mergeCasts($casts);
    }

    /**
     * Whether the record's class keeps timestamps, whatever the save around
     * it turned off: a fresh instance holds the class's own setting.
     */
    public static function declared(Model $record): bool
    {
        return $record->usesTimestamps() || $record->newInstance()->timestamps;
    }
}

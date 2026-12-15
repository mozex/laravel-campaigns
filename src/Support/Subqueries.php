<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Support;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Expression;

/**
 * Conditions that no row of a subquery matches, for the queries that pick
 * who a campaign mails.
 *
 * On MySQL they are a count of 0 rather than a NOT EXISTS: beside a person's
 * EXISTS on their lists, two NOT EXISTS make MySQL 8.4 read the lists as a
 * plain join once they are large enough, and answer a person on two of them
 * twice. Everywhere else they are the NOT EXISTS, since PostgreSQL takes
 * each count of 0 to keep one row in 200 and, after a few, reads every
 * subscription again for every person.
 */
class Subqueries
{
    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  Builder<covariant Model>|QueryBuilder  $rows  as an EXISTS takes them
     * @return Builder<TModel>
     */
    public static function none(Builder $query, Builder|QueryBuilder $rows): Builder
    {
        $rows = $rows instanceof Builder ? $rows->toBase() : $rows;

        if (! static::counts($query)) {
            return $query->whereNotExists($rows->select(new Expression('1')));
        }

        $rows->select(new Expression('count(*)'));

        return $query->whereRaw('('.$rows->toSql().') = 0', $rows->getBindings());
    }

    /**
     * whereDoesntHave(), said the same way.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  Closure(Builder<covariant Model>): mixed  $constrain
     * @return Builder<TModel>
     */
    public static function doesntHave(Builder $query, string $relation, Closure $constrain): Builder
    {
        return static::counts($query)
            ? $query->whereHas($relation, $constrain, '=', 0)
            : $query->whereDoesntHave($relation, $constrain);
    }

    /**
     * @param  Builder<covariant Model>  $query
     */
    protected static function counts(Builder $query): bool
    {
        return in_array($query->getModel()->getConnection()->getDriverName(), ['mysql', 'mariadb'], true);
    }
}

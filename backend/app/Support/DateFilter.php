<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class DateFilter
{
    /**
     * Filter a DATE column reliably across both MySQL/MariaDB (preserving leading B-tree indexes)
     * and SQLite (where Laravel date casts may store trailing "00:00:00").
     *
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    public static function eq(Builder $query, string $column, string $date): Builder
    {
        if ($query->getConnection()->getDriverName() === 'sqlite') {
            return $query->whereDate($column, $date);
        }

        return $query->where($column, $date);
    }

    /**
     * Filter a DATE column over an inclusive [from, to] range across MySQL/MariaDB and SQLite.
     *
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    public static function range(Builder $query, string $column, string $from, string $to): Builder
    {
        if ($query->getConnection()->getDriverName() === 'sqlite') {
            return $query->whereDate($column, '>=', $from)->whereDate($column, '<=', $to);
        }

        return $query->where($column, '>=', $from)->where($column, '<=', $to);
    }

    /**
     * Filter a DATE column up to an upper-bound date (<= maxDate) across MySQL/MariaDB and SQLite.
     *
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    public static function lte(Builder $query, string $column, string $maxDate): Builder
    {
        if ($query->getConnection()->getDriverName() === 'sqlite') {
            return $query->whereDate($column, '<=', $maxDate);
        }

        return $query->where($column, '<=', $maxDate);
    }

    /**
     * Filter a DATE column from a lower-bound date (>= minDate) across MySQL/MariaDB and SQLite.
     *
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    public static function gte(Builder $query, string $column, string $minDate): Builder
    {
        if ($query->getConnection()->getDriverName() === 'sqlite') {
            return $query->whereDate($column, '>=', $minDate);
        }

        return $query->where($column, '>=', $minDate);
    }
}

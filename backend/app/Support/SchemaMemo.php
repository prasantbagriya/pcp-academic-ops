<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Schema;

/**
 * Request-scoped memoization for Schema::hasTable / Schema::hasColumn checks.
 * Bound on the Laravel container so each HTTP request and PHPUnit test gets a fresh cache.
 */
final class SchemaMemo
{
    private const TABLE_KEY = 'pcp.memo.schema_tables';

    private const COLUMN_KEY = 'pcp.memo.schema_columns';

    public static function hasTable(string $table): bool
    {
        $app = app();
        /** @var array<string, bool> $cache */
        $cache = $app->bound(self::TABLE_KEY) ? (array) $app->make(self::TABLE_KEY) : [];
        if (array_key_exists($table, $cache)) {
            return $cache[$table];
        }

        $exists = Schema::hasTable($table);
        $cache[$table] = $exists;
        $app->instance(self::TABLE_KEY, $cache);

        return $exists;
    }

    public static function hasColumn(string $table, string $column): bool
    {
        $key = "{$table}.{$column}";
        $app = app();
        /** @var array<string, bool> $cache */
        $cache = $app->bound(self::COLUMN_KEY) ? (array) $app->make(self::COLUMN_KEY) : [];
        if (array_key_exists($key, $cache)) {
            return $cache[$key];
        }

        $exists = self::hasTable($table) && Schema::hasColumn($table, $column);
        $cache[$key] = $exists;
        $app->instance(self::COLUMN_KEY, $cache);

        return $exists;
    }

    public static function flush(): void
    {
        $app = app();
        $app->forgetInstance(self::TABLE_KEY);
        $app->forgetInstance(self::COLUMN_KEY);
    }
}

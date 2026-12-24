<?php

namespace FluxErp\Support\Database;

use Closure;

/**
 * Keeps the column definitions of a table for the lifetime of the process.
 * The schema only changes through migrations, which flush this cache.
 */
class TableColumnCache
{
    /** @var array<string, array<int, object>> */
    protected static array $columns = [];

    public static function flush(): void
    {
        static::$columns = [];
    }

    public static function remember(string $connection, string $table, Closure $callback): array
    {
        return static::$columns[$connection . '.' . $table] ??= $callback();
    }
}

<?php

namespace App\Support\Database;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class SchemaReadiness
{
    public static function hasColumns(array $required): bool
    {
        $connection = Schema::getConnection();
        $key = 'schema-readiness:v1:'.hash('sha256', serialize([
            $connection->getConfig(), $required,
        ]));

        try {
            $cached = Cache::get($key);
            if (is_bool($cached)) {
                return $cached;
            }
        } catch (Throwable) {
            // A cache outage must not prevent the database readiness check.
        }

        $ready = true;
        foreach ($required as $table => $columns) {
            // One schema query per table, rather than one per required column.
            $available = array_map('strtolower', Schema::getColumnListing($table));
            if (array_diff(array_map('strtolower', $columns), $available) !== []) {
                $ready = false;
                break;
            }
        }

        try {
            Cache::put($key, $ready, $ready ? 60 : 5);
        } catch (Throwable) {
            // Keep serving using the checked schema when cache writes fail.
        }

        return $ready;
    }
}

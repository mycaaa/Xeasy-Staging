<?php

namespace App\Support;

/**
 * PERF-01 (6 Dec 2026): short-lived memory for lookups repeated many times in one request (e.g. Verify (Running Km)
 * asked the same employee's eligibility, vehicle, rate override and "does this table exist" for every row: about
 * 15 queries a row, 28 s for one page on xeasy). Values live for $ttl seconds at most, so a long-running process
 * (scheduler, queue) never keeps stale data. Use only for data that does not change within a request.
 */
class Memo
{
    private static array $store = [];

    public static function remember(string $key, callable $fn, int $ttl = 30)
    {
        $now = microtime(true);
        if (isset(self::$store[$key]) && self::$store[$key][0] > $now) {
            return self::$store[$key][1];
        }
        $v = $fn();
        if (count(self::$store) > 20000) {
            self::$store = [];
        }
        self::$store[$key] = [$now + $ttl, $v];

        return $v;
    }

    public static function forget(string $prefix): void
    {
        foreach (array_keys(self::$store) as $k) {
            if (str_starts_with($k, $prefix)) {
                unset(self::$store[$k]);
            }
        }
    }

    /** Schema::hasTable, remembered for 5 minutes (tables are created by the database update, not mid-request). */
    public static function hasTable(?string $conn, string $table): bool
    {
        $c = $conn ?: (string) config('database.default');

        return (bool) self::remember("hasTable|{$c}|{$table}", fn () => \Illuminate\Support\Facades\Schema::connection($c)->hasTable($table), 300);
    }
}

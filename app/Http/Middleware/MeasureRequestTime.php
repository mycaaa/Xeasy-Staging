<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * PERF-10 (13 Nov 2026): measures every page and data request, so the slow screens can be found from real use
 * instead of guesses.
 *  - Adds a Server-Timing header (total, database time, number of queries); the browser's Network tab shows it
 *    under "Timing".
 *  - Writes requests slower than PERF_SLOW_MS (default 1500 ms) to storage/logs/slow-requests.log, one JSON line
 *    with the path, route, time, query count and the slowest queries (SQL text only, never the values).
 *  - "php artisan perf:slow-pages" lists the slowest screens from that file.
 */
class MeasureRequestTime
{
    public function handle(Request $request, Closure $next)
    {
        if (! config('app.perf_measure', true)) {
            return $next($request);
        }
        $start = microtime(true);
        $queries = 0;
        $dbMs = 0.0;
        $slowest = [];
        $repeat = [];
        DB::listen(function (QueryExecuted $q) use (&$queries, &$dbMs, &$slowest, &$repeat) {
            $queries++;
            $dbMs += $q->time;
            if ($queries <= 5000) {
                $k = $q->connectionName.' '.mb_substr(preg_replace('/\s+/', ' ', $q->sql), 0, 110);
                $repeat[$k] = [($repeat[$k][0] ?? 0) + 1, ($repeat[$k][1] ?? 0) + $q->time];
            }
            if ($q->time >= 50) {
                $slowest[] = [round($q->time), $q->connectionName, mb_substr(preg_replace('/\s+/', ' ', $q->sql), 0, 300)];
            }
        });

        $response = $next($request);

        $ms = (microtime(true) - $start) * 1000;
        try {
            $response->headers->set('Server-Timing', sprintf('app;dur=%.0f, db;dur=%.0f;desc="%d queries"', $ms, $dbMs, $queries));
            // 6 Dec 2026: ?_prof=1 by a Super Admin adds the slowest queries (SQL text only, no values) as a header,
            // to find what is slow on the live server, where tinker is not available
            if ($request->query('_prof') && auth()->check() && method_exists(auth()->user(), 'hasRole') && auth()->user()->hasRole('Super Admin')) {
                $top = $slowest;
                usort($top, fn ($a, $b) => $b[0] <=> $a[0]);
                uasort($repeat, fn ($a, $b) => $b[1] <=> $a[1]);
                $rep = [];
                foreach (array_slice($repeat, 0, 8, true) as $k => $v) {
                    $rep[] = [$v[0], round($v[1]), $k];
                }
                // kept small: the web server's proxy refuses a response whose headers are over about 4 KB (502)
                $cut = fn ($rows, $i) => array_map(function ($r) use ($i) { $r[$i] = mb_substr($r[$i], 0, 110); return $r; }, $rows);
                $payload = ['slowest' => $cut(array_slice($top, 0, 4), 2), 'by_sql' => $cut(array_slice($rep, 0, 6), 2)];
                $enc = base64_encode(json_encode($payload, JSON_UNESCAPED_SLASHES));
                if (strlen($enc) > 2800) {
                    $enc = base64_encode(json_encode(['slowest' => $cut(array_slice($top, 0, 2), 2), 'by_sql' => $cut(array_slice($rep, 0, 3), 2)], JSON_UNESCAPED_SLASHES));
                }
                $response->headers->set('X-Prof', substr($enc, 0, 2800));
            }
        } catch (\Throwable $e) {
            // streamed / binary responses
        }
        if ($ms >= (int) config('app.perf_slow_ms', 1500)) {
            usort($slowest, fn ($a, $b) => $b[0] <=> $a[0]);
            $line = json_encode([
                'at' => now()->toDateTimeString(),
                'ms' => (int) $ms,
                'db_ms' => (int) $dbMs,
                'queries' => $queries,
                'method' => $request->method(),
                'path' => '/'.ltrim($request->path(), '/'),
                'route' => $request->route()?->getName(),
                'value' => mb_substr((string) $request->input('value', ''), 0, 40) ?: null,   // 7 Dec 2026: the app's action (common.php?value=...)
                'user' => auth()->id(),
                'company' => session('company_id'),
                'slowest' => array_slice($slowest, 0, 5),
            ], JSON_UNESCAPED_SLASHES);
            try {
                file_put_contents(storage_path('logs/slow-requests.log'), $line."\n", FILE_APPEND | LOCK_EX);
            } catch (\Throwable $e) {
            }
        }

        return $response;
    }
}

<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Server-Timing on every API response (2026-12-09): app = time inside PHP for this request (from PHP's start, so it includes
 * booting the framework), db = time in database queries, q = how many. Lets speed work be measured without the network's noise
 * (curl -D - …, or the browser's network tab → Timing). No data, just durations.
 */
class ServerTiming
{
    public function handle(Request $request, Closure $next)
    {
        $db = 0.0; $n = 0;
        DB::listen(function ($q) use (&$db, &$n) { $db += $q->time; $n++; });
        $response = $next($request);
        $start = defined('LARAVEL_START') ? LARAVEL_START : ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true));
        $response->headers->set('Server-Timing', sprintf('app;dur=%.1f, db;dur=%.1f, q;desc="%d queries"', (microtime(true) - $start) * 1000, $db, $n), false);
        return $response;
    }
}

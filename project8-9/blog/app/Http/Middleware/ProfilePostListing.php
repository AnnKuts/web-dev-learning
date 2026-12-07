<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class ProfilePostListing
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! app()->environment('local', 'testing') || ! $request->is('api/posts')) {
            return $next($request);
        }

        $start = microtime(true);
        $queries = 0;
        $logSql = filter_var(getenv('LAB7_LOG_SQL'), FILTER_VALIDATE_BOOLEAN);
        $captured = [];
        DB::listen(function ($query) use (&$queries, $logSql, &$captured): void {
            $queries++;
            if ($logSql) {
                $captured[] = [
                    'sql' => $query->sql,
                    'bindings' => $query->bindings,
                    'time_ms' => $query->time,
                ];
            }
        });
        $response = $next($request);
        $context = [
            'uri' => $request->getRequestUri(),
            'elapsed_ms' => round((microtime(true) - $start) * 1000, 3),
            'peak_memory_bytes' => memory_get_peak_usage(true),
            'sql_queries' => $queries,
            'status' => $response->getStatusCode(),
        ];
        if ($logSql) {
            $context['queries'] = $captured;
        }
        Log::info('post_listing_profile', $context);

        return $response;
    }
}

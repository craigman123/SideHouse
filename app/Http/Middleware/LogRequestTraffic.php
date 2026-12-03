<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use Illuminate\Support\Facades\Cache;

class LogRequestTraffic
{
    private const INTEGRITY_TTL_MINUTES = 120;

    private const HOURLY_TTL_HOURS = 26;

    public function handle(Request $request, Closure $next): Response
    {
        $startedAt = microtime(true);
        $response = $next($request);

        try {
            if (! $this->isIntegrityTrafficExcluded($request)) {
                $this->recordIntegrityTraffic($request, $response);
            }

            if (! $request->routeIs('admin.reports.system', 'admin.widgets.metrics')) {
                $minute = (int) floor(microtime(true) / 60);
                $status = $response->getStatusCode();
                $durationMs = max(0, (microtime(true) - $startedAt) * 1000);
                $prefix = "system-monitor:traffic:{$minute}";

                Cache::add("{$prefix}:requests", 0, now()->addMinutes(6));
                Cache::increment("{$prefix}:requests");
                Cache::add("{$prefix}:duration-sum", 0, now()->addMinutes(6));
                Cache::increment("{$prefix}:duration-sum", (int) round($durationMs));
                Cache::add("{$prefix}:duration-count", 0, now()->addMinutes(6));
                Cache::increment("{$prefix}:duration-count");

                if ($status >= 400) {
                    Cache::add("{$prefix}:errors", 0, now()->addMinutes(6));
                    Cache::increment("{$prefix}:errors");
                }
            }
        } catch (Throwable $e) {
            // Traffic collection must never affect application responses.
        }

        return $response;
    }

    private function isIntegrityTrafficExcluded(Request $request): bool
    {
        if ($request->ip() === '127.0.0.1') {
            return true;
        }

        if ($request->isMethod('HEAD') && $request->path() === 'index.php') {
            return true;
        }

        if ($request->is('up', 'dashboard', 'admin/dashboard', 'reports/system', 'admin/widgets/metrics')) {
            return true;
        }

        return $request->routeIs('admin.dashboard', 'admin.dashboard.view-as', 'admin.reports.system', 'admin.widgets.metrics');
    }

    private function recordIntegrityTraffic(Request $request, Response $response): void
    {
        $minute = (int) floor(microtime(true) / 60);
        $hour = (int) floor(microtime(true) / 3600);
        $ttl = now()->addMinutes(self::INTEGRITY_TTL_MINUTES);
        $hourlyTtl = now()->addHours(self::HOURLY_TTL_HOURS);
        $method = strtoupper($request->method());
        $method = in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)
            ? $method
            : 'OTHER';
        $statusClass = (int) floor($response->getStatusCode() / 100);

        Cache::add('system-integrity:traffic:since', now()->toIso8601String(), $ttl);
        $hourlySinceKey = 'system-integrity:traffic:hourly-since';
        $hourlySince = Cache::get($hourlySinceKey);
        Cache::put(
            $hourlySinceKey,
            is_string($hourlySince) ? $hourlySince : now()->toIso8601String(),
            $hourlyTtl
        );
        $this->incrementCounter("system-integrity:traffic:{$minute}:method:{$method}", $ttl);
        $this->incrementCounter("system-integrity:traffic:{$minute}:total", $ttl);
        if (in_array($statusClass, [2, 3, 4, 5], true)) {
            $this->incrementCounter("system-integrity:traffic:{$minute}:status:{$statusClass}xx", $ttl);
            $this->incrementCounter("system-integrity:traffic:hour:{$hour}:status:{$statusClass}xx", $hourlyTtl);
        }

        $this->incrementCounter("system-integrity:traffic:hour:{$hour}:method:{$method}", $hourlyTtl);
    }

    private function incrementCounter(string $key, \DateTimeInterface $expiresAt): void
    {
        if (! Cache::add($key, 1, $expiresAt)) {
            Cache::increment($key);
        }
    }
}

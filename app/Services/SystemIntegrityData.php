<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

class SystemIntegrityData
{
    private const CACHE_KEY = 'admin.system-integrity.v2';

    private const PRIVILEGED_ROLES = ['owner', 'admin', 'staff'];

    public function get(bool $refresh = false): array
    {
        try {
            if ($refresh) {
                $data = $this->compute();
                Cache::put(self::CACHE_KEY, $data, now()->addSeconds(60));

                return $data;
            }

            return Cache::remember(self::CACHE_KEY, now()->addSeconds(60), fn () => $this->compute());
        } catch (Throwable $exception) {
            Log::warning('System integrity result cache unavailable', [
                'exception' => $exception::class,
            ]);

            return $this->compute();
        }
    }

    private function compute(): array
    {
        $security = [
            $this->mfaCheck(),
            $this->failedLoginCheck(),
            $this->lockedAccountCheck(),
        ];
        $health = [
            $this->failedJobsCheck(),
            $this->stuckJobsCheck(),
            $this->payMongoMismatchCheck(),
            $this->expiredQrBookingCheck(),
        ];
        $temporaryDisables = $security[0]['temporary_disables'] ?? [];
        $traffic = $this->trafficStats();
        $usersOnline = $this->usersOnline();
        $metrics = $this->metrics();
        $recentFails = $this->recentFails(array_merge($security, $health), $traffic);
        $summary = $this->summary(
            array_merge($security, $health),
            $temporaryDisables,
            $traffic,
            $usersOnline,
            $metrics,
            $recentFails
        );

        return [
            'updated_at' => now()->toIso8601String(),
            'summary' => $summary,
            'security' => $security,
            'system_health' => $health,
            'traffic' => $traffic,
            'users_online' => $usersOnline,
            'metrics' => $metrics,
            'errors' => $this->errorSummary($traffic),
            'recent_fails' => $recentFails,
        ];
    }

    private function summary(
        array $checks,
        array $temporaryDisables,
        array $traffic,
        array $usersOnline,
        array $metrics,
        array $recentFails
    ): array
    {
        $critical = 0;
        $warning = 0;

        foreach ($checks as $check) {
            if ($check['status'] === 'unavailable') {
                $warning++;
            } elseif ($check['status'] === 'problem') {
                $severity = $check['severity'] === 'critical' ? 'critical' : 'warning';
                ${$severity} += max(1, (int) ($check['count'] ?? 0));
            }
        }

        $temporaryCount = array_sum(array_map(
            static fn (array $disable): int => (int) $disable['count'],
            $temporaryDisables
        ));
        $warning += $temporaryCount;
        if (! $traffic['available']) {
            $warning++;
        }
        if (! $traffic['errors_24h']['available']) {
            $warning++;
        }
        if (! $usersOnline['available']) {
            $warning++;
        }
        if (! $metrics['available']) {
            $warning++;
        }
        if (! $recentFails['available']) {
            $warning++;
        }

        return [
            'state' => $critical > 0 ? 'critical' : ($warning > 0 ? 'warnings' : 'all_good'),
            'critical_count' => $critical,
            'warning_count' => $warning,
        ];
    }

    private function trafficStats(): array
    {
        $driver = config('cache.stores.'.config('cache.default').'.driver');
        if ($driver === 'array' || $driver === null) {
            return $this->unavailableTraffic();
        }

        try {
            $nowTimestamp = (int) floor(microtime(true));
            $nowMinute = (int) floor($nowTimestamp / 60);
            $nowHour = (int) floor($nowTimestamp / 3600);
            $methods = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OTHER'];
            $classes = ['2xx', '3xx', '4xx', '5xx'];
            $methodTotals = array_fill_keys($methods, 0);
            $classTotals = array_fill_keys($classes, 0);
            $minuteTotals = [];
            $counterKeys = [
                'system-integrity:traffic:since',
                'system-integrity:traffic:hourly-since',
            ];

            for ($offset = 0; $offset < 60; $offset++) {
                $minute = $nowMinute - $offset;

                if ($offset < 15) {
                    foreach ($methods as $method) {
                        $counterKeys[] = "system-integrity:traffic:{$minute}:method:{$method}";
                    }

                    foreach ($classes as $class) {
                        $counterKeys[] = "system-integrity:traffic:{$minute}:status:{$class}";
                    }
                } else {
                    $counterKeys[] = "system-integrity:traffic:{$minute}:total";
                }
            }

            for ($offset = 0; $offset < 24; $offset++) {
                $hour = $nowHour - $offset;
                foreach (['4xx', '5xx'] as $class) {
                    $counterKeys[] = "system-integrity:traffic:hour:{$hour}:status:{$class}";
                }
            }

            $counterValues = Cache::many($counterKeys);
            $countingSince = $counterValues['system-integrity:traffic:since'] ?? null;
            $hourlySince = $counterValues['system-integrity:traffic:hourly-since'] ?? null;
            $sinceTimestamp = is_string($hourlySince) ? Carbon::parse($hourlySince)->timestamp : null;
            $elapsedSeconds = $sinceTimestamp === null ? null : max(0, $nowTimestamp - $sinceTimestamp);
            $hoursToInclude = $elapsedSeconds === null
                ? 0
                : min(24, max(1, $nowHour - (int) floor($sinceTimestamp / 3600) + 1));
            $errors24h = ['4xx' => 0, '5xx' => 0];

            for ($offset = 0; $offset < $hoursToInclude; $offset++) {
                $hour = $nowHour - $offset;
                foreach (['4xx', '5xx'] as $class) {
                    $errors24h[$class] += (int) ($counterValues["system-integrity:traffic:hour:{$hour}:status:{$class}"] ?? 0);
                }
            }

            for ($offset = 0; $offset < 60; $offset++) {
                $minute = $nowMinute - $offset;
                $total = 0;

                if ($offset < 15) {
                    foreach ($methods as $method) {
                        $count = (int) ($counterValues["system-integrity:traffic:{$minute}:method:{$method}"] ?? 0);
                        $methodTotals[$method] += $count;
                        $total += $count;
                    }

                    foreach ($classes as $class) {
                        $classTotals[$class] += (int) ($counterValues["system-integrity:traffic:{$minute}:status:{$class}"] ?? 0);
                    }
                } else {
                    $total = (int) ($counterValues["system-integrity:traffic:{$minute}:total"] ?? 0);
                }

                $minuteTotals[] = [
                    'minute' => Carbon::createFromTimestamp($minute * 60)->format('H:i'),
                    'count' => $total,
                ];
            }

            $totalRequests = array_sum($methodTotals);
            $methodStats = [];
            foreach ($methods as $method) {
                $methodStats[$method] = [
                    'count' => $methodTotals[$method],
                    'per_minute' => round($methodTotals[$method] / 15, 2),
                    'share' => $totalRequests > 0 ? round($methodTotals[$method] / $totalRequests * 100, 1) : 0,
                ];
            }

            $classStats = [];
            foreach ($classes as $class) {
                $classStats[$class] = [
                    'count' => $classTotals[$class],
                    'share' => $totalRequests > 0 ? round($classTotals[$class] / $totalRequests * 100, 1) : 0,
                ];
            }

            return [
                'available' => true,
                'has_data' => $totalRequests > 0 || array_sum(array_column($minuteTotals, 'count')) > 0,
                'counting_since' => is_string($countingSince) ? $countingSince : null,
                'total_15m' => $totalRequests,
                'requests_per_minute' => round($totalRequests / 15, 2),
                'methods' => $methodStats,
                'status_classes' => $classStats,
                'trend' => array_reverse($minuteTotals),
                'errors_15m' => [
                    '4xx' => $classTotals['4xx'],
                    '5xx' => $classTotals['5xx'],
                ],
                'errors_24h' => [
                    'available' => $sinceTimestamp !== null,
                    '4xx' => $errors24h['4xx'],
                    '5xx' => $errors24h['5xx'],
                    'since' => $elapsedSeconds !== null && $elapsedSeconds < 86400 ? $hourlySince : null,
                    'hours' => $hoursToInclude,
                ],
                'error_rate' => $totalRequests > 0
                    ? round(($classTotals['4xx'] + $classTotals['5xx']) / $totalRequests * 100, 1)
                    : 0,
            ];
        } catch (Throwable $exception) {
            Log::warning('System integrity traffic counters unavailable', [
                'exception' => $exception::class,
            ]);

            return $this->unavailableTraffic();
        }
    }

    private function unavailableTraffic(): array
    {
        return [
            'available' => false,
            'has_data' => false,
            'counting_since' => null,
            'total_15m' => null,
            'requests_per_minute' => null,
            'methods' => null,
            'status_classes' => null,
            'trend' => [],
            'errors_15m' => null,
            'errors_24h' => [
                'available' => false,
                '4xx' => null,
                '5xx' => null,
                'since' => null,
                'hours' => 0,
            ],
            'error_rate' => null,
        ];
    }

    private function usersOnline(): array
    {
        return app(SystemIntegrityOnlineUsers::class)->counts();
    }

    private function metrics(): array
    {
        try {
            $combined = app(MetricsService::class)->combined();
            $database = $combined['database'] ?? [];
            $app = $combined['app'] ?? [];

            return [
                'available' => true,
                'active_connections' => $database['active_connections'] ?? null,
                'queries_per_minute' => $database['queries_per_minute'] ?? null,
                'php_memory_bytes' => $app['php_memory_bytes'] ?? null,
                'server_load' => $app['server_load'] ?? null,
                'average_response_time_ms' => $app['average_response_time_ms'] ?? null,
            ];
        } catch (Throwable $exception) {
            Log::warning('System integrity server metrics unavailable', [
                'exception' => $exception::class,
            ]);

            return [
                'available' => false,
                'active_connections' => null,
                'queries_per_minute' => null,
                'php_memory_bytes' => null,
                'server_load' => null,
                'average_response_time_ms' => null,
            ];
        }
    }

    private function errorSummary(array $traffic): array
    {
        if (! $traffic['available']) {
            return [
                'available' => false,
                '4xx_15m' => null,
                '5xx_15m' => null,
                '4xx_24h' => null,
                '5xx_24h' => null,
                '24h_since' => null,
                '24h_available' => false,
            ];
        }

        return [
            'available' => true,
            '4xx_15m' => $traffic['errors_15m']['4xx'],
            '5xx_15m' => $traffic['errors_15m']['5xx'],
            '4xx_24h' => $traffic['errors_24h']['4xx'],
            '5xx_24h' => $traffic['errors_24h']['5xx'],
            '24h_since' => $traffic['errors_24h']['since'],
            '24h_available' => $traffic['errors_24h']['available'],
        ];
    }

    private function recentFails(array $checks, array $traffic): array
    {
        $result = $this->safeRead('recent_fails', function () use ($checks, $traffic): array {
            $events = [];

            foreach (DB::table('activity_logs')
                ->where('action', 'user.login_failed')
                ->orderByDesc('created_at')
                ->limit(20)
                ->get(['id', 'created_at']) as $row) {
                $events[] = $this->event(
                    'Failed login',
                    $row->created_at,
                    'A failed login attempt was recorded.',
                    'warning',
                    'Activity Logs',
                    (int) $row->id,
                    'user.login_failed'
                );
            }

            if (Schema::hasTable(config('queue.failed.table', 'failed_jobs'))) {
                foreach (DB::table(config('queue.failed.table', 'failed_jobs'))
                    ->orderByDesc('failed_at')
                    ->limit(20)
                    ->get(['failed_at']) as $row) {
                    $events[] = $this->event(
                        'Queue job failed',
                        $row->failed_at,
                        'A queued job failed. Source: failed_jobs; no Activity Log entry exists.',
                        'critical',
                        'failed_jobs'
                    );
                }
            }

            if (Schema::hasTable('payment_webhook_events')) {
                foreach (DB::table('payment_webhook_events')
                    ->where('provider', 'paymongo')
                    ->where('error', 'Amount/currency mismatch')
                    ->orderByDesc('created_at')
                    ->limit(20)
                    ->get(['created_at']) as $row) {
                    $events[] = $this->event(
                        'PayMongo mismatch',
                        $row->created_at,
                        'A payment amount or currency did not match. Source: payment_webhook_events; no Activity Log entry exists.',
                        'critical',
                        'payment_webhook_events'
                    );
                }
            }

            foreach (DB::table('activity_logs')
                ->where('action', 'user_access.account_lock.success')
                ->where('subject_type', 'User')
                ->orderByDesc('created_at')
                ->limit(20)
                ->get(['id', 'created_at']) as $row) {
                $events[] = $this->event(
                    'Account lock recorded',
                    $row->created_at,
                    'An account lock was recorded. Source: Activity Logs.',
                    'warning',
                    'Activity Logs',
                    (int) $row->id,
                    'user_access.account_lock.success'
                );
            }

            $activeDisabledUsers = User::query()
                ->whereIn('role', self::PRIVILEGED_ROLES)
                ->where('mfa_admin_disabled_until', '>', now())
                ->orderByDesc('mfa_admin_disabled_until')
                ->limit(20)
                ->get(['user_id', 'role', 'updated_at']);
            if ($activeDisabledUsers->isNotEmpty()) {
                $userIds = $activeDisabledUsers->pluck('user_id')->map(fn ($id) => (string) $id)->all();
                $disableLogs = DB::table('activity_logs')
                    ->where('action', 'privileged_mfa.disabled')
                    ->where('subject_type', 'User')
                    ->whereIn('subject_id', $userIds)
                    ->orderByDesc('created_at')
                    ->limit(100)
                    ->get(['id', 'subject_id', 'created_at'])
                    ->groupBy('subject_id')
                    ->map(fn ($logs) => $logs->first());

                foreach ($activeDisabledUsers as $user) {
                    $log = $disableLogs->get((string) $user->user_id);
                    $events[] = $this->event(
                        'Temporary MFA disable',
                        $log?->created_at ?? $user->updated_at,
                        ucfirst($user->role).' account has a temporary MFA disable.'
                            .($log ? ' Source: Activity Logs.' : ' Source: MFA account settings; no Activity Log entry found.'),
                        'warning',
                        $log ? 'Activity Logs' : 'MFA account settings',
                        $log ? (int) $log->id : null,
                        $log ? 'privileged_mfa.disabled' : null
                    );
                }
            }

            foreach ($checks as $check) {
                if ($check['status'] === 'problem' && $check['severity'] === 'warning'
                    && ! in_array($check['name'], ['Failed login attempts', 'Locked privileged accounts'], true)) {
                    $source = $check['name'] === 'Expired pending QR bookings'
                        ? 'bookings table; no Activity Log entry is created for this state.'
                        : 'account state; no Activity Log entry is created for this state.';
                    $events[] = $this->event(
                        $check['name'],
                        now(),
                        $check['message'].' Count: '.number_format((int) $check['count']).' Source: '.$source,
                        'warning',
                        $source
                    );
                } elseif ($check['status'] === 'unavailable') {
                    $events[] = $this->event(
                        'Check unavailable',
                        now(),
                        'Could not check '.$check['name'].'.',
                        'warning',
                        'System check'
                    );
                }
            }

            if (! $traffic['available']) {
                $events[] = $this->event(
                    'Traffic stats unavailable',
                    now(),
                    'The configured cache store cannot provide shared traffic counters.',
                    'warning',
                    'Traffic cache'
                );
            }

            if (! $traffic['errors_24h']['available']) {
                $events[] = $this->event(
                    '24-hour response errors unavailable',
                    now(),
                    'No traffic recording start time is available yet.',
                    'warning',
                    'Traffic cache'
                );
            }

            usort($events, static fn (array $a, array $b): int => $b['timestamp'] <=> $a['timestamp']);

            return array_slice($events, 0, 20);
        });

        return $result['available']
            ? ['available' => true, 'items' => $result['data']]
            : ['available' => false, 'items' => []];
    }

    private function event(
        string $type,
        mixed $timestamp,
        string $note,
        string $severity,
        string $source,
        ?int $activityLogId = null,
        ?string $activityLogAction = null,
    ): array
    {
        $date = Carbon::parse($timestamp);

        return [
            'type' => $type,
            'timestamp' => $date->getTimestamp(),
            'relative_time' => $date->diffForHumans(),
            'note' => $note,
            'severity' => $severity,
            'source' => $source,
            'activity_log_id' => $activityLogId,
            'activity_log_action' => $activityLogAction,
        ];
    }

    private function mfaCheck(): array
    {
        $result = $this->safeRead('privileged_mfa', function (): array {
            $missing = User::query()
                ->whereIn('role', self::PRIVILEGED_ROLES)
                ->where(function ($query) {
                    $query->where('mfa_enabled', false)
                        ->orWhereNull('mfa_secret')
                        ->orWhere('mfa_reenroll_required', true);
                })
                ->selectRaw('role, COUNT(*) AS aggregate')
                ->groupBy('role')
                ->pluck('aggregate', 'role')
                ->map(fn ($count) => (int) $count)
                ->all();

            $temporary = User::query()
                ->whereIn('role', self::PRIVILEGED_ROLES)
                ->where('mfa_admin_disabled_until', '>', now())
                ->selectRaw('role, COUNT(*) AS aggregate, MAX(mfa_admin_disabled_until) AS latest_until')
                ->groupBy('role')
                ->get()
                ->mapWithKeys(fn ($row) => [
                    $row->role => [
                        'count' => (int) $row->aggregate,
                        'latest_until' => $row->latest_until,
                    ],
                ])
                ->all();

            return [
                'count' => array_sum($missing),
                'roles' => $missing,
                'temporary_disables' => $temporary,
            ];
        });

        if (! $result['available']) {
            return $this->unavailable('Privileged MFA', 'Current');
        }

        $data = $result['data'];
        $criticalRoles = ($data['roles']['owner'] ?? 0) + ($data['roles']['admin'] ?? 0);

        return [
            'name' => 'Privileged MFA',
            'status' => $data['count'] > 0 ? 'problem' : 'clear',
            'message' => 'Privileged accounts without enabled MFA or requiring re-enrollment.',
            'count' => $data['count'],
            'window' => 'Current',
            'severity' => $criticalRoles > 0 ? 'critical' : 'warning',
            'roles' => $data['roles'],
            'temporary_disables' => $data['temporary_disables'],
        ];
    }

    private function failedLoginCheck(): array
    {
        $result = $this->safeRead('failed_login_attempts', fn (): int => ActivityLog::query()
            ->where('action', 'user.login_failed')
            ->where('created_at', '>=', now()->subHours(24))
            ->count());

        if (! $result['available']) {
            return $this->unavailable('Failed login attempts', 'Last 24 hours');
        }

        $count = $result['data'];

        return [
            'name' => 'Failed login attempts',
            'status' => $count > 10 ? 'problem' : 'clear',
            'message' => 'More than 10 failed login attempts were recorded.',
            'count' => $count,
            'window' => 'Last 24 hours',
            'severity' => 'warning',
        ];
    }

    private function lockedAccountCheck(): array
    {
        $result = $this->safeRead('locked_privileged_accounts', function (): array {
            return User::query()
                ->whereIn('role', self::PRIVILEGED_ROLES)
                ->whereNotNull('locked_at')
                ->selectRaw('role, COUNT(*) AS aggregate')
                ->groupBy('role')
                ->pluck('aggregate', 'role')
                ->map(fn ($count) => (int) $count)
                ->all();
        });

        if (! $result['available']) {
            return $this->unavailable('Locked privileged accounts', 'Current');
        }

        $roles = $result['data'];
        $count = array_sum($roles);

        return [
            'name' => 'Locked privileged accounts',
            'status' => $count > 0 ? 'problem' : 'clear',
            'message' => 'Privileged accounts are locked.',
            'count' => $count,
            'window' => 'Current',
            'severity' => 'warning',
            'roles' => $roles,
        ];
    }

    private function failedJobsCheck(): array
    {
        $table = config('queue.failed.table', 'failed_jobs');
        $result = $this->safeRead('failed_jobs', fn (): int => DB::table($table)
            ->where('failed_at', '>=', now()->subHours(24))
            ->count());

        if (! $result['available']) {
            return $this->unavailable('Failed queue jobs', 'Last 24 hours');
        }

        $count = $result['data'];

        return [
            'name' => 'Failed queue jobs',
            'status' => $count > 0 ? 'problem' : 'clear',
            'message' => 'Queue jobs failed in the last 24 hours.',
            'count' => $count,
            'window' => 'Last 24 hours',
            'severity' => 'critical',
        ];
    }

    private function stuckJobsCheck(): array
    {
        if (config('queue.default') !== 'database') {
            return $this->unavailable('queue', 'Available or reserved for more than 15 minutes');
        }

        $table = config('queue.connections.database.table', 'jobs');
        $cutoff = now()->subMinutes(15)->timestamp;
        $result = $this->safeRead('queue_backlog', fn (): int => DB::table($table)
            ->where(function ($query) use ($cutoff) {
                $query->where(function ($available) use ($cutoff) {
                    $available->whereNull('reserved_at')
                        ->where('available_at', '<', $cutoff);
                })->orWhere('reserved_at', '<', $cutoff);
            })
            ->count());

        if (! $result['available']) {
            return $this->unavailable('queue', 'Available or reserved for more than 15 minutes');
        }

        $count = $result['data'];

        return [
            'name' => 'Queue backlog',
            'status' => $count > 0 ? 'problem' : 'clear',
            'message' => 'Jobs have been available or reserved for more than 15 minutes.',
            'count' => $count,
            'window' => 'Available or reserved for more than 15 minutes',
            'severity' => 'critical',
        ];
    }

    private function payMongoMismatchCheck(): array
    {
        $projection = $this->webhookIdProjection();
        if ($projection === null) {
            return $this->unavailable('PayMongo amount/currency mismatches', 'Last 24 hours');
        }

        $result = $this->safeRead('paymongo_amount_currency_mismatches', function () use ($projection): array {
            $events = DB::table('payment_webhook_events')
                ->where('provider', 'paymongo')
                ->where('error', 'Amount/currency mismatch')
                ->where('created_at', '>=', now()->subHours(24));
            $count = (clone $events)->count();

            if ($count === 0) {
                return ['count' => 0, 'payments' => []];
            }

            $rows = (clone $events)
                ->whereNotNull('payload')
                ->selectRaw($projection['payment_id'].' AS payment_id, '.$projection['intent_id'].' AS payment_intent_id')
                ->orderByDesc('id')
                ->limit(5)
                ->get();

            $intentIds = $rows->pluck('payment_intent_id')->filter()->unique()->values();
            $referenceIds = $intentIds->isEmpty()
                ? collect()
                : DB::table('payment_reference')
                    ->whereIn('payment_intent_id', $intentIds)
                    ->pluck('id', 'payment_intent_id');
            $referenceValues = $referenceIds->values()->unique();
            $bookings = $referenceValues->isEmpty()
                ? collect()
                : DB::table('bookings')
                    ->whereIn('payment_reference_id', $referenceValues)
                    ->orderBy('id')
                    ->limit(25)
                    ->get(['id', 'payment_reference_id'])
                    ->groupBy('payment_reference_id');

            $payments = $rows->map(function ($row) use ($referenceIds, $bookings): array {
                $referenceId = $row->payment_intent_id === null
                    ? null
                    : $referenceIds->get($row->payment_intent_id);
                $bookingIds = $referenceId === null
                    ? []
                    : $bookings->get($referenceId, collect())->pluck('id')->map(fn ($id) => (int) $id)->all();

                return [
                    'payment_id' => $row->payment_id,
                    'booking_ids' => $bookingIds,
                ];
            })->all();

            return [
                'count' => $count,
                'payments' => $payments,
            ];
        });

        if (! $result['available']) {
            return $this->unavailable('PayMongo amount/currency mismatches', 'Last 24 hours');
        }

        $data = $result['data'];

        return [
            'name' => 'PayMongo amount/currency mismatches',
            'status' => $data['count'] > 0 ? 'problem' : 'clear',
            'message' => 'PayMongo reported payments whose amount or currency did not match.',
            'count' => $data['count'],
            'window' => 'Last 24 hours',
            'severity' => 'critical',
            'payments' => $data['payments'],
            'more_payments' => $data['count'] > count($data['payments']),
        ];
    }

    private function expiredQrBookingCheck(): array
    {
        $result = $this->safeRead('expired_pending_qr_bookings', fn (): int => DB::table('bookings')
            ->where('payment_method', 'qrph')
            ->where('status', 'pending')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', now()->subMinutes(2))
            ->count());

        if (! $result['available']) {
            return $this->unavailable('Expired pending QR bookings', 'Past hold expiry by more than 2 minutes');
        }

        $count = $result['data'];

        return [
            'name' => 'Expired pending QR bookings',
            'status' => $count > 0 ? 'problem' : 'clear',
            'message' => 'Pending QR bookings remain after their payment hold expired.',
            'count' => $count,
            'window' => 'Past hold expiry by more than 2 minutes',
            'severity' => 'warning',
        ];
    }

    private function safeRead(string $check, callable $query): array
    {
        try {
            return ['available' => true, 'data' => $query()];
        } catch (Throwable $exception) {
            Log::warning('System integrity check could not run', [
                'check' => $check,
                'exception' => $exception::class,
            ]);

            return ['available' => false];
        }
    }

    private function unavailable(string $name, string $window): array
    {
        return [
            'name' => $name,
            'status' => 'unavailable',
            'message' => null,
            'count' => null,
            'window' => $window,
            'severity' => 'warning',
        ];
    }

    private function webhookIdProjection(): ?array
    {
        return match (DB::getDriverName()) {
            'sqlite' => [
                'payment_id' => "json_extract(payload, '$.data.attributes.data.id')",
                'intent_id' => "json_extract(payload, '$.data.attributes.data.attributes.payment_intent_id')",
            ],
            'pgsql' => [
                'payment_id' => "payload::jsonb #>> '{data,attributes,data,id}'",
                'intent_id' => "payload::jsonb #>> '{data,attributes,data,attributes,payment_intent_id}'",
            ],
            'mysql' => [
                'payment_id' => "JSON_UNQUOTE(JSON_EXTRACT(payload, '$.data.attributes.data.id'))",
                'intent_id' => "JSON_UNQUOTE(JSON_EXTRACT(payload, '$.data.attributes.data.attributes.payment_intent_id'))",
            ],
            default => null,
        };
    }
}

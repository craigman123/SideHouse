<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Database\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDOException;

class SystemIntegrityData
{
    private const CACHE_KEY = 'admin.system-integrity.v1';

    private const PRIVILEGED_ROLES = ['owner', 'admin', 'staff'];

    public function get(bool $refresh = false): array
    {
        if ($refresh) {
            $data = $this->compute();
            Cache::put(self::CACHE_KEY, $data, now()->addSeconds(60));

            return $data;
        }

        return Cache::remember(self::CACHE_KEY, now()->addSeconds(60), fn () => $this->compute());
    }

    private function compute(): array
    {
        return [
            'updated_at' => now()->toIso8601String(),
            'security' => [
                $this->mfaCheck(),
                $this->failedLoginCheck(),
                $this->lockedAccountCheck(),
            ],
            'system_health' => [
                $this->failedJobsCheck(),
                $this->stuckJobsCheck(),
                $this->payMongoMismatchCheck(),
                $this->expiredQrBookingCheck(),
            ],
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
        } catch (ConnectionException|PDOException $exception) {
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

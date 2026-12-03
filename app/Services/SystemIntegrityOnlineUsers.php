<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class SystemIntegrityOnlineUsers
{
    private const CACHE_KEY = 'system-integrity:online-users';

    private const LOCK_KEY = 'system-integrity:online-users:lock';

    private const TTL_MINUTES = 6;

    public function record(User $user): void
    {
        if (! $this->isAvailable()) {
            return;
        }

        $role = $user->role === 'user' ? 'customer' : $user->role;
        if (! in_array($role, ['customer', 'staff', 'admin', 'owner'], true)) {
            return;
        }

        try {
            $userId = (string) $user->getAuthIdentifier();
            $now = now()->timestamp;
            $users = Cache::get(self::CACHE_KEY, []);
            if (is_array($users)
                && (int) ($users[$userId]['last_seen'] ?? 0) > $now - 60
                && ($users[$userId]['role'] ?? null) === $role) {
                return;
            }

            Cache::lock(self::LOCK_KEY, 5)->block(1, function () use ($userId, $role): void {
                $users = Cache::get(self::CACHE_KEY, []);
                if (! is_array($users)) {
                    $users = [];
                }

                $now = now()->timestamp;
                $lastSeen = (int) ($users[$userId]['last_seen'] ?? 0);
                if ($lastSeen > $now - 60 && ($users[$userId]['role'] ?? null) === $role) {
                    return;
                }

                foreach ($users as $id => $entry) {
                    if (! is_array($entry) || (int) ($entry['last_seen'] ?? 0) < $now - 300) {
                        unset($users[$id]);
                    }
                }

                $users[$userId] = ['role' => $role, 'last_seen' => $now];
                Cache::put(self::CACHE_KEY, $users, now()->addMinutes(self::TTL_MINUTES));
            });
        } catch (Throwable $exception) {
            Log::warning('System integrity online-user tracking failed', [
                'exception' => $exception::class,
            ]);

            // Activity tracking must never affect the response.
        }
    }

    public function counts(): array
    {
        if (! $this->isAvailable()) {
            return $this->unavailable();
        }

        try {
            $users = Cache::get(self::CACHE_KEY, []);
            if (! is_array($users)) {
                throw new \RuntimeException('Online user cache has an invalid shape.');
            }

            $roles = ['customer' => 0, 'staff' => 0, 'admin' => 0, 'owner' => 0];
            $cutoff = now()->subMinutes(5)->timestamp;

            foreach ($users as $entry) {
                if (! is_array($entry) || (int) ($entry['last_seen'] ?? 0) < $cutoff) {
                    continue;
                }

                $role = $entry['role'] ?? null;
                if (isset($roles[$role])) {
                    $roles[$role]++;
                }
            }

            return ['available' => true, 'roles' => $roles, 'total' => array_sum($roles)];
        } catch (Throwable $exception) {
            Log::warning('System integrity online-user counts unavailable', [
                'exception' => $exception::class,
            ]);

            return $this->unavailable();
        }
    }

    private function isAvailable(): bool
    {
        $driver = config('cache.stores.'.config('cache.default').'.driver');

        return $driver !== null && $driver !== 'array';
    }

    private function unavailable(): array
    {
        return ['available' => false, 'roles' => null, 'total' => null];
    }
}

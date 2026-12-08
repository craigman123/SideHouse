<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

class MfaChallengeSettings
{
    private const DEFAULTS = [
        'mfa_challenge_max_wrong_codes' => 5,
        'mfa_challenge_lockout_minutes' => 1,
        'mfa_challenge_timeout_minutes' => 5,
    ];

    public function __construct(private readonly SecuritySettings $settings)
    {
    }

    public function current(): array
    {
        $stored = $this->settings->all();

        return [
            'max_wrong_codes' => (int) ($stored['mfa_challenge_max_wrong_codes'] ?? self::DEFAULTS['mfa_challenge_max_wrong_codes']),
            'lockout_minutes' => (int) ($stored['mfa_challenge_lockout_minutes'] ?? self::DEFAULTS['mfa_challenge_lockout_minutes']),
            'timeout_minutes' => (int) ($stored['mfa_challenge_timeout_minutes'] ?? self::DEFAULTS['mfa_challenge_timeout_minutes']),
        ];
    }

    public function save(array $values, int $updatedBy): void
    {
        $settingKeys = [
            'max_wrong_codes' => 'mfa_challenge_max_wrong_codes',
            'lockout_minutes' => 'mfa_challenge_lockout_minutes',
            'timeout_minutes' => 'mfa_challenge_timeout_minutes',
        ];
        $storedValues = [];

        foreach ($settingKeys as $inputKey => $settingKey) {
            if (array_key_exists($inputKey, $values)) {
                $storedValues[$settingKey] = $values[$inputKey];
            }
        }

        $this->settings->saveMany($storedValues, $updatedBy);
    }

    public function startPendingChallenge(Request $request, User $user, ?string $guard = null): void
    {
        $guard = $this->sessionGuard($guard);
        $request->session()->put([
            GuardSessionState::key('mfa_pending_at', $guard) => now()->timestamp,
            GuardSessionState::key('mfa_pending_user_id', $guard) => (int) $user->user_id,
        ]);
    }

    public function ensurePendingChallenge(Request $request, User $user): void
    {
        $guard = $this->sessionGuard();
        $startedAt = $request->session()->get(GuardSessionState::key('mfa_pending_at', $guard));
        $pendingUserId = $request->session()->get(GuardSessionState::key('mfa_pending_user_id', $guard));

        if (
            ! is_numeric($startedAt)
            || (int) $startedAt <= 0
            || ! is_numeric($pendingUserId)
            || (int) $pendingUserId !== (int) $user->user_id
        ) {
            $this->startPendingChallenge($request, $user, $guard);
        }
    }

    public function challengeExpired(Request $request, User $user): bool
    {
        $guard = $this->sessionGuard();
        $startedAt = $request->session()->get(GuardSessionState::key('mfa_pending_at', $guard));
        $pendingUserId = $request->session()->get(GuardSessionState::key('mfa_pending_user_id', $guard));

        if (
            ! is_numeric($startedAt)
            || (int) $startedAt <= 0
            || (int) $startedAt > now()->timestamp
            || ! is_numeric($pendingUserId)
            || (int) $pendingUserId !== (int) $user->user_id
        ) {
            return true;
        }

        return now()->timestamp - (int) $startedAt >= $this->current()['timeout_minutes'] * 60;
    }

    public function clearPendingChallenge(Request $request): void
    {
        $guard = $this->sessionGuard();
        $request->session()->forget([
            GuardSessionState::key('mfa_pending_at', $guard),
            GuardSessionState::key('mfa_pending_user_id', $guard),
        ]);
    }

    public function retryAfter(Request $request, User $user): ?int
    {
        $key = $this->limiterKey($request, $user);
        $maximum = $this->current()['max_wrong_codes'];

        return RateLimiter::tooManyAttempts($key, $maximum)
            ? max(1, RateLimiter::availableIn($key))
            : null;
    }

    public function recordWrongCode(Request $request, User $user): void
    {
        RateLimiter::hit(
            $this->limiterKey($request, $user),
            $this->current()['lockout_minutes'] * 60,
        );
    }

    public function clearWrongCodes(Request $request, User $user): void
    {
        RateLimiter::clear($this->limiterKey($request, $user));
    }

    private function limiterKey(Request $request, User $user): string
    {
        $roleGuard = $request->route()?->defaults['_role_guard'] ?? null;
        $guard = $this->sessionGuard(is_string($roleGuard) ? $roleGuard : null);

        return 'mfa-challenge:'.$guard.':'.$user->user_id;
    }

    private function sessionGuard(?string $guard = null): ?string
    {
        if (! config('auth.multi_guard')) {
            return null;
        }

        return $guard ?? GuardSessionState::currentGuard();
    }
}

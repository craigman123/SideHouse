<?php

namespace App\Support;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class GuardSessionState
{
    private const SESSION_KEYS = [
        'access_version_user_id',
        'access_version',
        'mfa_passed_at',
        'mfa_passed_user_id',
        'mfa_pending_at',
        'mfa_pending_user_id',
        'mfa_temp_secret',
        'mfa_temp_secret_user_id',
        'mfa_setup_voluntary',
        'view_as',
        'view_as_mfa_passed_at',
        'view_as_mfa_passed_user_id',
        'post_login_redirect',
        'login_replaced_notice_pending',
        'lumi_login_popover_pending',
        'lumi_login_popover_shown',
        'lumi_suggestions_seen',
    ];

    public static function currentGuard(): string
    {
        return Auth::getDefaultDriver();
    }

    public static function key(string $key, ?string $guard = null): string
    {
        if (! config('auth.multi_guard')) {
            return $key;
        }

        return $key.'_'.($guard ?? self::currentGuard());
    }

    public static function forgetGuard(Request $request, string $guard): void
    {
        $keys = config('auth.multi_guard')
            ? array_map(static fn (string $key): string => $key.'_'.$guard, self::SESSION_KEYS)
            : self::SESSION_KEYS;

        $request->session()->forget($keys);
    }

    public static function prepareForLogin(Request $request, string $guard, bool $preserveMfa): void
    {
        $request->session()->forget(['url.intended', 'account_replaced_notice']);

        if (! $preserveMfa) {
            self::forgetGuard($request, $guard);

            return;
        }

        $request->session()->forget([
            self::key('access_version_user_id', $guard),
            self::key('access_version', $guard),
            self::key('view_as', $guard),
            self::key('view_as_mfa_passed_at', $guard),
            self::key('view_as_mfa_passed_user_id', $guard),
            self::key('post_login_redirect', $guard),
            self::key('login_replaced_notice_pending', $guard),
        ]);
    }

    public static function logoutCurrentGuard(Request $request): string
    {
        $multiGuard = (bool) config('auth.multi_guard');
        $guard = self::currentGuard();

        $request->session()->forget(['url.intended', 'account_replaced_notice']);

        if ($multiGuard) {
            Auth::guard($guard)->logout();
            self::forgetGuard($request, $guard);
            self::regenerateSession($request);
            $request->session()->regenerateToken();

            return $guard;
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return $guard;
    }

    public static function hasFreshMfaPass(Request $request, int $userId, int $ttl): bool
    {
        $passedAt = $request->session()->get(self::key('mfa_passed_at'));
        $passedUserId = $request->session()->get(self::key('mfa_passed_user_id'));
        $now = now()->timestamp;

        return is_numeric($passedAt)
            && (int) $passedAt > 0
            && (int) $passedAt <= $now
            && ($now - (int) $passedAt) < $ttl
            && (int) $passedUserId === $userId;
    }

    public static function hasStaffViewAsMfaPass(Request $request, int $userId): bool
    {
        $passedAt = $request->session()->get(self::key('view_as_mfa_passed_at'));
        $passedUserId = $request->session()->get(self::key('view_as_mfa_passed_user_id'));

        return $request->session()->get(self::key('view_as')) === 'staff'
            && is_numeric($passedAt)
            && (int) $passedAt > 0
            && (int) $passedAt <= now()->timestamp
            && (int) $passedUserId === $userId;
    }

    public static function clearViewAsMfa(Request $request): void
    {
        $request->session()->forget([
            self::key('view_as_mfa_passed_at'),
            self::key('view_as_mfa_passed_user_id'),
        ]);
    }

    public static function regenerateSession(Request $request): void
    {
        self::runPreservingToken($request, fn () => $request->session()->regenerate());
    }

    public static function runPreservingToken(Request $request, Closure $callback): mixed
    {
        if (! config('auth.multi_guard')) {
            return $callback();
        }

        $token = $request->session()->token();
        $result = $callback();

        if (is_string($token)) {
            $request->session()->put('_token', $token);
        }

        return $result;
    }
}

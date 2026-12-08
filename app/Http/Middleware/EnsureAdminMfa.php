<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\PrivilegedMfaService;
use App\Support\GuardSessionState;
use App\Support\MfaChallengeSettings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAdminMfa
{
    protected int $mfaTtl = 60 * 60 * 8; // 8 hours

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (!$user || !$user->requiresMfa()) {
            return $next($request);
        }

        $mfa = app(PrivilegedMfaService::class);
        $disableExpired = $mfa->hasExpiredDisable($user);
        if ($mfa->isTemporarilyDisabled($user)) {
            return $next($request);
        }

        $user = $mfa->applyExpiredDisable($user);
        if ($disableExpired) {
            $request->session()->forget([
                GuardSessionState::key('mfa_passed_at'),
                GuardSessionState::key('mfa_passed_user_id'),
            ]);
            GuardSessionState::clearViewAsMfa($request);
        }

        if ($mfa->isReenrollmentRequired($user)) {
            $request->session()->forget([
                GuardSessionState::key('mfa_passed_at'),
                GuardSessionState::key('mfa_passed_user_id'),
            ]);
            GuardSessionState::clearViewAsMfa($request);

            return redirect()->route(mfa_route_name('mfa.setup'));
        }

        if (GuardSessionState::hasFreshMfaPass($request, (int) $user->user_id, $this->mfaTtl)) {
            return $next($request);
        }

        if (
            $user->role === 'admin'
            && GuardSessionState::hasStaffViewAsMfaPass($request, (int) $user->user_id)
            && User::query()->whereKey($user->user_id)->value('role') === 'admin'
        ) {
            return $next($request);
        }

        $request->session()->forget([
            GuardSessionState::key('mfa_passed_at'),
            GuardSessionState::key('mfa_passed_user_id'),
        ]);

        if ($user->hasMfaEnabled()) {
            app(MfaChallengeSettings::class)->ensurePendingChallenge($request, $user);

            return redirect()->route(mfa_route_name('mfa.challenge'));
        }

        return redirect()->route(mfa_route_name('mfa.setup'));
    }
}

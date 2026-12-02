<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\ActivityLogger;
use App\Support\GuardSessionState;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ViewAsController extends Controller
{
    private const MFA_TTL_SECONDS = 60 * 60 * 8;

    public function switch(Request $request): RedirectResponse
    {
        $validated = $request->validate(['role' => ['required', Rule::in(['admin', 'owner', 'staff', 'customer'])]]);
        $actor = User::query()->findOrFail($request->user()->user_id);
        abort_unless($actor->role === 'admin', 403, 'Only a real admin can switch access views.');

        $viewAsKey = GuardSessionState::key('view_as');
        $from = $request->session()->get($viewAsKey, 'admin');
        $to = $validated['role'];
        $existingStaffMfaPass = GuardSessionState::hasStaffViewAsMfaPass($request, (int) $actor->user_id);

        if ($to === 'staff') {
            abort_unless(
                $actor->hasMfaEnabled()
                    && ($existingStaffMfaPass
                        || GuardSessionState::hasFreshMfaPass($request, (int) $actor->user_id, self::MFA_TTL_SECONDS)),
                403,
                'Verify MFA before switching to Staff.',
            );

            if (! $existingStaffMfaPass) {
                $request->session()->put([
                    GuardSessionState::key('view_as_mfa_passed_at') => $request->session()->get(GuardSessionState::key('mfa_passed_at')),
                    GuardSessionState::key('view_as_mfa_passed_user_id') => $actor->user_id,
                ]);
            }
        } else {
            GuardSessionState::clearViewAsMfa($request);
        }

        ActivityLogger::log(
            'view_as.switched',
            "Admin #{$actor->user_id} switched access view from {$from} to {$to}.",
            actor: $actor,
            subject: $actor,
            properties: ['from' => $from, 'to' => $to],
        );
        $request->session()->put($viewAsKey, $to);

        return redirect()->to($this->dashboardPath($to));
    }

    public function reset(Request $request): RedirectResponse
    {
        $actor = User::query()->findOrFail($request->user()->user_id);
        abort_unless($actor->role === 'admin', 403, 'Only a real admin can reset the access view.');

        $viewAsKey = GuardSessionState::key('view_as');
        $from = $request->session()->get($viewAsKey, 'admin');
        ActivityLogger::log(
            'view_as.reset',
            "Admin #{$actor->user_id} returned from {$from} view to admin.",
            actor: $actor,
            subject: $actor,
            properties: ['from' => $from, 'to' => 'admin'],
        );
        $request->session()->forget($viewAsKey);
        GuardSessionState::clearViewAsMfa($request);

        return redirect()->to($this->dashboardPath('admin'));
    }

    private function dashboardPath(string $role): string
    {
        if (config('auth.multi_guard')) {
            return match ($role) {
                'owner' => route('owner.dashboard', absolute: false),
                'staff' => route('staff.dashboard', absolute: false),
                'customer' => route('user.dashboard.view-as', absolute: false),
                default => route('admin.dashboard', absolute: false),
            };
        }

        return match ($role) {
            'owner' => route('owner.dashboard', absolute: false),
            'staff' => route('staff.dashboard', absolute: false),
            'customer' => route('user.dashboard.view-as', absolute: false),
            default => route('admin.dashboard.view-as', absolute: false),
        };
    }
}

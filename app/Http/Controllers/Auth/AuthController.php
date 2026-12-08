<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureAccessVersion;
use App\Models\BusinessSetting;
use App\Models\User;
use App\Services\PrivilegedMfaService;
use App\Support\ActivityLogger;
use App\Support\GuardSessionState;
use App\Support\GoogleIdentity;
use App\Support\MfaChallengeSettings;
use App\Support\RoleSafeLoginRedirect;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    public function showLogin()
    {
        $guard = 'customer';

        return view('auth.login', [
            'loginLane' => $guard,
            'loginSubmitUrl' => route('login.submit'),
            'googleAuthUrl' => route('auth.google'),
            'loginHomeUrl' => route('user.dashboard'),
            'mfaSetupInitUrl' => role_route('customer.mfa.setup.init'),
            'mfaEnableUrl' => role_route('customer.mfa.enable'),
            'mfaVerifyUrl' => role_route('customer.mfa.verify'),
            'christmasThemeEnabled' => (bool) BusinessSetting::current()->christmas_theme_enabled,
        ]);
    }

    private function privilegedMfaResponseType(User $user): string
    {
        return $user->hasMfaEnabled()
            && ! app(PrivilegedMfaService::class)->isReenrollmentRequired($user)
            ? 'challenge'
            : 'setup';
    }

    private function privilegedMfaRequired(Request $request, User $user, ?string $guard = null): bool
    {
        $mfa = app(PrivilegedMfaService::class);
        $guard = config('auth.multi_guard')
            ? ($guard ?? GuardSessionState::currentGuard())
            : null;

        if ($mfa->hasExpiredDisable($user)) {
            $user = $mfa->applyExpiredDisable($user);
            $request->session()->forget([
                GuardSessionState::key('mfa_passed_at', $guard),
                GuardSessionState::key('mfa_passed_user_id', $guard),
            ]);
        }

        if ($mfa->isTemporarilyDisabled($user)) {
            return false;
        }

        if ($mfa->isReenrollmentRequired($user) || ! $user->hasMfaEnabled()) {
            return true;
        }

        $passedAt = $request->session()->get(GuardSessionState::key('mfa_passed_at', $guard));
        $passedUserId = $request->session()->get(GuardSessionState::key('mfa_passed_user_id', $guard));

        return ! (
            $passedAt
            && (int) $passedUserId === (int) $user->user_id
            && (now()->timestamp - $passedAt) < 60 * 60 * 8
        );
    }

    private function privilegedMfaResponse(Request $request, User $user)
    {
        $mfaType = $this->privilegedMfaResponseType($user);
        $guard = $user->role;
        if ($mfaType === 'challenge') {
            app(MfaChallengeSettings::class)->startPendingChallenge($request, $user, $guard);
        }
        $routeName = mfa_route_name('mfa.'.$mfaType, config('auth.multi_guard') ? $guard : null);

        if (! $request->expectsJson()) {
            return redirect()->route($routeName);
        }

        return response()->json([
            'mfa_required' => true,
            'mfa_type' => $mfaType,
            'csrf_token' => csrf_token(),
            'mfa_urls' => $this->mfaUrls($guard),
        ]);
    }

    public function login(Request $request)
    {
        $credentials = $request->validate([
            'username' => 'required|string',
            'password' => 'required',
        ]);

        if (config('auth.multi_guard')) {
            return $this->loginOnRoleGuard($request, $credentials);
        }

        $provider = Auth::guard()->getProvider();
        $candidate = $provider->retrieveByCredentials($credentials);
        if (
            $candidate instanceof User
            && $provider->validateCredentials($candidate, $credentials)
            && $candidate->locked_at !== null
        ) {
            return $this->lockedAccountResponse($request);
        }

        $guard = GuardSessionState::currentGuard();
        $previousUser = Auth::guard($guard)->user();
        if (! Auth::attempt($credentials)) {
            ActivityLogger::log(
                'user.login_failed',
                'Failed login attempt from '.$request->ip().'.',
            );

            if ($request->expectsJson()) {
                return response()->json(['message' => 'Invalid username or password.'], 422);
            }

            return back()->withErrors(['username' => 'Invalid username or password.'])->onlyInput('username');
        }

        $user = auth()->user();
        $this->prepareSuccessfulLogin($request, $user, $guard, $previousUser);
        GuardSessionState::regenerateSession($request);
        $this->resetLumiPopoverSession($request);
        $this->recordSuccessfulLogin($request, $user);

        if ($user->requiresMfa()) {
            ActivityLogger::log(
                $user->isAdmin() ? 'admin.logged_in' : 'staff.logged_in',
                $user->name . ' logged in.',
                subject: $user,
            );

            if (app(PrivilegedMfaService::class)->isTemporarilyDisabled($user)) {
                return $this->loginRedirectResponse($request, $user);
            }

            $mfaType = $this->privilegedMfaResponseType($user);
            if ($mfaType === 'challenge') {
                app(MfaChallengeSettings::class)->startPendingChallenge($request, $user, $guard);
            }
            // Tell the frontend to show the correct MFA modal
            if ($request->expectsJson()) {
                return response()->json([
                    'mfa_required' => true,
                    'mfa_type' => $mfaType,
                    'csrf_token' => csrf_token(),
                ]);
            }

            return redirect()->route('mfa.'.$mfaType);
        }

        // Normal user
        ActivityLogger::log(
            'user.logged_in',
            $user->name . ' logged in.',
            subject: $user,
        );

        if ($user->role === 'user' && $user->hasMfaEnabled()) {
            if ($request->expectsJson()) {
                return $this->customerMfaResponse($request);
            }

            return redirect()->route('mfa.challenge');
        }

        if ($user->requiresMfa()) {
            return $this->privilegedMfaResponse($request, $user);
        }

        return $this->loginRedirectResponse($request, $user);
    }

    public function showRegister()
    {
        return view('auth.register', [
            'christmasThemeEnabled' => (bool) BusinessSetting::current()->christmas_theme_enabled,
        ]);
    }

    public function register(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'username' => 'required|string|max:255|unique:users,username',
            'email' => 'required|string|email|max:255|unique:users,email',
            'password' => 'required|min:12|confirmed',
        ]);

        $user = User::create([
            'name' => $validated['name'],
            'username' => $validated['username'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
            'role' => 'user',
        ]);

        $guard = config('auth.multi_guard') ? 'customer' : GuardSessionState::currentGuard();
        $previousUser = Auth::guard($guard)->user();
        $this->prepareSuccessfulLogin($request, $user, $guard, $previousUser);
        Auth::shouldUse($guard);
        Auth::guard($guard)->login($user);
        GuardSessionState::regenerateSession($request);
        $this->resetLumiPopoverSession($request);
        $this->recordSuccessfulLogin($request, $user);

        ActivityLogger::log(
            'user.registered',
            $user->name . ' registered.',
            subject: $user,
        );

        $this->flashReplacementNotice($request, $guard);

        return redirect($this->loginDestination($request, $user, $guard))
            ->with('success', 'Account created! Welcome to Side House.');
    }

    /**
     * Google sign-in for both login and registration — one endpoint
     * handles both, since from the button's perspective there's no
     * meaningful difference: verify the token, then log the matching
     * account in or create one on the spot.
     *
     * Unlike the password flow, a verified Google token IS proof of
     * identity on its own — Google has already confirmed this person
     * owns the email address, so an existing account is logged into
     * directly with no password check.
     */
    public function googleAuth(Request $request)
    {
        $validated = $request->validate([
            'id_token' => ['required', 'string'],
        ]);

        $claims = GoogleIdentity::verifyIdToken($validated['id_token']);

        if ($claims === null) {
            return response()->json([
                'message' => "We couldn't verify that Google sign-in. Please try again.",
            ], 422);
        }

        if (config('auth.multi_guard')) {
            return $this->googleLoginOnRoleGuard($request, $claims);
        }

        $user = User::whereRaw('LOWER(email) = ?', [$claims['email']])->first();
        $isNewAccount = false;

        if ($user === null) {
            $user = User::create([
                'name'     => $claims['name'] ?: Str::before($claims['email'], '@'),
                'username' => $this->generateUniqueUsername($claims['name'] ?? $claims['email']),
                'email'    => $claims['email'],
                // Google already verified this person owns the email, so
                // there's nothing meaningful for a password to protect —
                // a random value just keeps the (required) column filled
                // without implying a real password exists to sign in with
                // any other way.
                'password' => Str::random(40),
                'role'     => 'user',
            ]);
            $user->forceFill(['email_verified_at' => now()])->save();
            $isNewAccount = true;
        }

        if ($user->locked_at !== null) {
            return $this->lockedAccountResponse($request);
        }

        $guard = config('auth.multi_guard') ? 'customer' : GuardSessionState::currentGuard();
        $previousUser = Auth::guard($guard)->user();
        $this->prepareSuccessfulLogin($request, $user, $guard, $previousUser);
        Auth::login($user);
        GuardSessionState::regenerateSession($request);
        $this->resetLumiPopoverSession($request);
        $this->recordSuccessfulLogin($request, $user);

        ActivityLogger::log(
            $isNewAccount ? 'user.registered' : 'user.logged_in',
            $isNewAccount
                ? $user->name . ' registered via Google sign-in.'
                : $user->name . ' logged in via Google sign-in.',
            subject: $user,
        );

        if ($user->role === 'user' && $user->hasMfaEnabled()) {
            return $this->customerMfaResponse($request);
        }

        if ($user->requiresMfa()) {
            if (app(PrivilegedMfaService::class)->isTemporarilyDisabled($user)) {
                return $this->loginRedirectResponse($request, $user);
            }

            return $this->privilegedMfaResponse($request, $user);
        }

        return $this->loginRedirectResponse(
            $request,
            $user,
            $isNewAccount ? 'Account created! Welcome to Side House.' : 'Logged in successfully!',
        );
    }

    private function loginOnRoleGuard(Request $request, array $credentials)
    {
        $provider = Auth::guard('customer')->getProvider();
        $user = $provider->retrieveByCredentials($credentials);
        $guard = $user instanceof User ? $this->guardForRole($user->role) : null;

        if (
            ! $user instanceof User
            || ! $provider->validateCredentials($user, $credentials)
            || $guard === null
        ) {
            ActivityLogger::log(
                'user.login_failed',
                'Failed login attempt from '.$request->ip().'.',
            );

            if ($request->expectsJson()) {
                return response()->json(['message' => 'Invalid username or password.'], 422);
            }

            return back()->withErrors(['username' => 'Invalid username or password.'])->onlyInput('username');
        }

        if ($user->locked_at !== null) {
            return $this->lockedAccountResponse($request);
        }

        Auth::shouldUse($guard);
        if (Auth::guard($guard)->user()?->is($user)) {
            $this->prepareSuccessfulLogin($request, $user, $guard, $user);
            GuardSessionState::regenerateSession($request);

            if ($guard === 'customer' && $this->customerMfaRequired($request, $user)) {
                return $this->customerMfaResponse($request);
            }
            if ($user->requiresMfa()) {
                $mfa = app(PrivilegedMfaService::class);
                if (! $mfa->isTemporarilyDisabled($user)) {
                    if ($mfa->isReenrollmentRequired($user)) {
                        return $this->privilegedMfaResponse($request, $user);
                    }
                    if (
                        $user->hasMfaEnabled()
                        && $this->privilegedMfaRequired($request, $user, $guard)
                    ) {
                        return $this->privilegedMfaResponse($request, $user);
                    }
                }
            }

            return $this->loginRedirectResponse($request, $user);
        }

        $previousUser = Auth::guard($guard)->user();
        Auth::shouldUse($guard);
        $this->prepareSuccessfulLogin($request, $user, $guard, $previousUser);
        GuardSessionState::runPreservingToken(
            $request,
            fn () => Auth::guard($guard)->login($user),
        );
        GuardSessionState::regenerateSession($request);
        $this->resetLumiPopoverSession($request);
        $this->recordSuccessfulLogin($request, $user);

        if ($user->requiresMfa()) {
            ActivityLogger::log(
                $user->isAdmin() ? 'admin.logged_in' : 'staff.logged_in',
                $user->name.' logged in.',
                subject: $user,
            );

            if (app(PrivilegedMfaService::class)->isTemporarilyDisabled($user)) {
                return $this->loginRedirectResponse($request, $user);
            }

            $mfaType = $this->privilegedMfaResponseType($user);
            if ($mfaType === 'challenge') {
                app(MfaChallengeSettings::class)->startPendingChallenge($request, $user, $guard);
            }
            if ($request->expectsJson()) {
                return response()->json([
                    'mfa_required' => true,
                    'mfa_type' => $mfaType,
                    'csrf_token' => csrf_token(),
                    'mfa_urls' => $this->mfaUrls($guard),
                ]);
            }

            return redirect()->route(mfa_route_name(
                'mfa.'.$mfaType,
                $guard,
            ));
        }

        ActivityLogger::log(
            'user.logged_in',
            $user->name.' logged in.',
            subject: $user,
        );

        if ($guard === 'customer' && $this->customerMfaRequired($request, $user)) {
            return $this->customerMfaResponse($request);
        }

        if ($user->requiresMfa()) {
            if (app(PrivilegedMfaService::class)->isTemporarilyDisabled($user)) {
                return $this->loginRedirectResponse($request, $user);
            }

            return $this->privilegedMfaResponse($request, $user);
        }

        return $this->loginRedirectResponse($request, $user);
    }

    private function googleLoginOnRoleGuard(Request $request, array $claims)
    {
        $user = User::whereRaw('LOWER(email) = ?', [$claims['email']])->first();

        $isNewAccount = false;
        if ($user === null) {
            $user = User::create([
                'name' => $claims['name'] ?: Str::before($claims['email'], '@'),
                'username' => $this->generateUniqueUsername($claims['name'] ?? $claims['email']),
                'email' => $claims['email'],
                'password' => Str::random(40),
                'role' => 'user',
            ]);
            $user->forceFill(['email_verified_at' => now()])->save();
            $isNewAccount = true;
        }

        $guard = $this->guardForRole($user->role);
        if ($guard === null) {
            return response()->json([
                'message' => "We couldn't verify that Google sign-in. Please try again.",
            ], 422);
        }

        if ($user->locked_at !== null) {
            return $this->lockedAccountResponse($request);
        }

        Auth::shouldUse($guard);
        if (Auth::guard($guard)->user()?->is($user)) {
            $this->prepareSuccessfulLogin($request, $user, $guard, $user);
            GuardSessionState::regenerateSession($request);

            if ($guard === 'customer' && $this->customerMfaRequired($request, $user)) {
                return $this->customerMfaResponse($request);
            }
            if ($user->requiresMfa()) {
                $mfa = app(PrivilegedMfaService::class);
                if (! $mfa->isTemporarilyDisabled($user)) {
                    if ($mfa->isReenrollmentRequired($user)) {
                        return $this->privilegedMfaResponse($request, $user);
                    }
                    if (
                        $user->hasMfaEnabled()
                        && $this->privilegedMfaRequired($request, $user, $guard)
                    ) {
                        return $this->privilegedMfaResponse($request, $user);
                    }
                }
            }

            return response()->json([
                'message' => 'Logged in successfully!',
                'redirect' => $this->loginDestination($request, $user, $guard),
            ]);
        }

        $previousUser = Auth::guard($guard)->user();
        Auth::shouldUse($guard);
        $this->prepareSuccessfulLogin($request, $user, $guard, $previousUser);
        GuardSessionState::runPreservingToken(
            $request,
            fn () => Auth::guard($guard)->login($user),
        );
        GuardSessionState::regenerateSession($request);
        $this->resetLumiPopoverSession($request);
        $this->recordSuccessfulLogin($request, $user);

        ActivityLogger::log(
            $isNewAccount ? 'user.registered' : 'user.logged_in',
            $isNewAccount
                ? $user->name.' registered via Google sign-in.'
                : $user->name.' logged in via Google sign-in.',
            subject: $user,
        );

        if ($guard === 'customer' && $this->customerMfaRequired($request, $user)) {
            return $this->customerMfaResponse($request);
        }

        if ($user->requiresMfa()) {
            if (app(PrivilegedMfaService::class)->isTemporarilyDisabled($user)) {
                return $this->loginRedirectResponse($request, $user);
            }

            return $this->privilegedMfaResponse($request, $user);
        }

        return $this->loginRedirectResponse(
            $request,
            $user,
            $isNewAccount ? 'Account created! Welcome to Side House.' : 'Logged in successfully!',
        );
    }

    private function guardForRole(string $role): ?string
    {
        return match ($role) {
            'user' => 'customer',
            'admin', 'owner', 'staff' => $role,
            default => null,
        };
    }

    private function mfaUrls(string $guard): array
    {
        if ($guard === 'customer') {
            return [
                'setup_init' => role_route('customer.mfa.setup.init'),
                'enable' => role_route('customer.mfa.enable'),
                'verify' => role_route('customer.mfa.verify'),
            ];
        }

        return [
            'setup_init' => route(mfa_route_name('mfa.setup.init', $guard), absolute: false),
            'enable' => route(mfa_route_name('mfa.enable', $guard), absolute: false),
            'verify' => route(mfa_route_name('mfa.verify', $guard), absolute: false),
        ];
    }

    private function customerMfaRequired(Request $request, User $user): bool
    {
        if ($user->role !== 'user' || !$user->hasMfaEnabled()) {
            return false;
        }

        $passedAt = $request->session()->get(GuardSessionState::key(
            'mfa_passed_at',
            config('auth.multi_guard') ? 'customer' : null,
        ));
        $passedUserId = $request->session()->get(GuardSessionState::key(
            'mfa_passed_user_id',
            config('auth.multi_guard') ? 'customer' : null,
        ));

        return !(
            $passedAt
            && (int) $passedUserId === (int) $user->user_id
            && (now()->timestamp - $passedAt) < 60 * 60 * 8
        );
    }

    private function customerMfaResponse(Request $request)
    {
        app(MfaChallengeSettings::class)->startPendingChallenge(
            $request,
            $request->user(),
            config('auth.multi_guard') ? 'customer' : null,
        );

        if (!$request->expectsJson()) {
            return redirect()->to(role_route('customer.mfa.challenge'));
        }

        return response()->json([
            'mfa_required' => true,
            'mfa_type' => 'challenge',
            'csrf_token' => csrf_token(),
            'mfa_urls' => $this->mfaUrls('customer'),
        ]);
    }

    private function prepareSuccessfulLogin(
        Request $request,
        User $user,
        string $guard,
        ?User $previousUser,
    ): void {
        $redirects = app(RoleSafeLoginRedirect::class);
        $intended = $redirects->captureIntended($request, $user);
        $sameAccount = $previousUser?->is($user) ?? false;

        GuardSessionState::prepareForLogin($request, $guard, $sameAccount);
        $redirects->rememberIntended($request, $guard, $intended);
        $redirects->markReplacement($request, $guard, $previousUser !== null && ! $sameAccount);
    }

    private function loginDestination(Request $request, User $user, string $guard): string
    {
        return app(RoleSafeLoginRedirect::class)->destination($request, $user, $guard);
    }

    private function flashReplacementNotice(Request $request, string $guard): void
    {
        app(RoleSafeLoginRedirect::class)->flashReplacementNotice($request, $guard);
    }

    private function loginRedirectResponse(
        Request $request,
        User $user,
        string $message = 'Logged in successfully!',
    ) {
        $guard = GuardSessionState::currentGuard();
        $this->flashReplacementNotice($request, $guard);
        $destination = $this->loginDestination($request, $user, $guard);

        if ($request->expectsJson()) {
            return response()->json([
                'redirect' => $destination,
                'message' => $message,
            ]);
        }

        return redirect($destination)->with('success', $message);
    }

    private function lockedAccountResponse(Request $request)
    {
        $message = 'This account has been demoted.';

        if ($request->expectsJson()) {
            return response()->json(['message' => $message], 403);
        }

        return back()->withErrors(['username' => $message])->onlyInput('username');
    }

    /**
     * Builds a unique username from a Google display name (falling back
     * to the email local-part if no name claim came through) — lowercased,
     * alnum/underscore only, with a numeric suffix appended if the base
     * is already taken.
     */
    private function generateUniqueUsername(string $seed): string
    {
        $base = Str::of($seed)
            ->before('@')
            ->lower()
            ->replaceMatches('/[^a-z0-9]+/', '_')
            ->trim('_');

        if ($base->isEmpty()) {
            $base = Str::of('user');
        }

        $base = $base->limit(30, '');

        $username = (string) $base;
        $suffix = 1;

        while (User::where('username', $username)->exists()) {
            $suffix++;
            $username = (string) $base . $suffix;
        }

        return $username;
    }

    private function recordSuccessfulLogin(Request $request, User $user): void
    {
        $user->forceFill(['last_login_at' => now()])->save();
        $user->refresh();
        EnsureAccessVersion::stamp($request, $user);
    }

    private function resetLumiPopoverSession(Request $request): void
    {
        $request->session()->forget([
            GuardSessionState::key('lumi_login_popover_pending'),
            GuardSessionState::key('lumi_login_popover_shown'),
            GuardSessionState::key('lumi_suggestions_seen'),
        ]);
        $request->session()->put(GuardSessionState::key('lumi_login_popover_pending'), true);
    }

    public function logout(Request $request)
    {
        $guard = GuardSessionState::currentGuard();
        $user = config('auth.multi_guard')
            ? Auth::guard($guard)->user()
            : Auth::user();

        if ($user) {
            ActivityLogger::log(
                'user.logged_out',
                $user->name . ' logged out.',
                subject: $user,
            );
        }

        $guard = GuardSessionState::logoutCurrentGuard($request);

        $loginRoute = config('auth.multi_guard') && $guard !== 'customer'
            ? $guard.'.login'
            : 'login';

        return redirect()->route($loginRoute)->with('success', 'Logged out successfully.');
    }
}

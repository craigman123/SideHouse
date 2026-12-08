<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureAccessVersion;
use App\Models\User;
use App\Services\Passkeys\PasskeyAssertionVerifier;
use App\Support\ActivityLogger;
use App\Support\GuardSessionState;
use App\Support\RoleSafeLoginRedirect;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Spatie\LaravelPasskeys\Actions\GeneratePasskeyRegisterOptionsAction;
use Spatie\LaravelPasskeys\Actions\StorePasskeyAction;
use Spatie\LaravelPasskeys\Support\Config;
use Spatie\LaravelPasskeys\Models\Passkey as SpatiePasskey;
use Throwable;

class CustomerPasskeyController extends Controller
{
    private const MAX_PASSKEYS = 5;
    private const CEREMONY_TTL_SECONDS = 300;
    private const LOGIN_ERROR = 'Unable to sign in with that passkey. Try your password instead.';

    public function authenticationOptions(): \Illuminate\Http\Response
    {
        $action = Config::getAction(
            'generate_passkey_authentication_options',
            \Spatie\LaravelPasskeys\Actions\GeneratePasskeyAuthenticationOptionsAction::class,
        );

        return response($action->execute(), 200)->header('Content-Type', 'application/json');
    }

    public function authenticate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'start_authentication_response' => ['required', 'string', 'json'],
        ]);

        $optionsJson = $request->session()->pull('passkey-authentication-options');
        $createdAt = $request->session()->pull('passkey-authentication-options-created-at');

        if (! $this->validCeremony($optionsJson, $createdAt) || ! $this->consumeChallenge($optionsJson)) {
            return $this->loginFailure();
        }

        try {
            $passkey = app(PasskeyAssertionVerifier::class)->verify(
                $validated['start_authentication_response'],
                $optionsJson,
            );
        } catch (Throwable $exception) {
            Log::notice('Passkey authentication failed.', [
                'exception_type' => $exception::class,
            ]);

            return $this->loginFailure();
        }

        $user = $passkey?->authenticatable;
        if (! $user instanceof User || $user->role !== 'user' || $user->locked_at !== null) {
            return $this->loginFailure();
        }

        $guard = config('auth.multi_guard') ? 'customer' : GuardSessionState::currentGuard();
        $previousUser = Auth::guard($guard)->user();
        $redirects = app(RoleSafeLoginRedirect::class);
        $intended = $redirects->captureIntended($request, $user);

        GuardSessionState::prepareForLogin($request, $guard, $previousUser?->is($user) ?? false);
        $redirects->rememberIntended($request, $guard, $intended);
        $redirects->markReplacement($request, $guard, $previousUser !== null && ! $previousUser->is($user));

        Auth::shouldUse($guard);
        GuardSessionState::runPreservingToken(
            $request,
            fn () => Auth::guard($guard)->login($user),
        );
        GuardSessionState::regenerateSession($request);

        if ($user->hasMfaEnabled()) {
            $request->session()->put([
                GuardSessionState::key('mfa_passed_at', $guard) => now()->timestamp,
                GuardSessionState::key('mfa_passed_user_id', $guard) => (int) $user->user_id,
            ]);
        }

        $user->forceFill(['last_login_at' => now()])->save();
        $user->refresh();
        EnsureAccessVersion::stamp($request, $user);
        $redirects->flashReplacementNotice($request, $guard);
        ActivityLogger::log(
            'user.passkey_logged_in',
            "{$user->name} signed in with a passkey.",
            actor: $user,
            subject: $user,
        );

        return response()->json([
            'redirect' => $redirects->destination($request, $user, $guard),
            'message' => 'Logged in successfully!',
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $user = $this->customer($request);

        return response()->json([
            'passkeys' => $user->passkeys()
                ->orderByDesc('created_at')
                ->get(['id', 'name', 'last_used_at', 'created_at']),
        ]);
    }

    public function registrationOptions(Request $request): \Illuminate\Http\Response|JsonResponse
    {
        $user = $this->customer($request);
        $validated = $request->validate([
            'current_password' => ['required', 'string'],
        ]);

        if (! Hash::check($validated['current_password'], $user->password)) {
            return response()->json(['message' => 'The current password is incorrect.'], 422);
        }

        if ($user->passkeys()->count() >= self::MAX_PASSKEYS) {
            return response()->json(['message' => 'You can save up to five passkeys.'], 422);
        }

        $action = Config::getAction(
            'generate_passkey_register_options',
            GeneratePasskeyRegisterOptionsAction::class,
        );
        $optionsJson = $action->execute($user);

        $request->session()->put([
            'passkey-registration-options' => $optionsJson,
            'passkey-registration-options-created-at' => now()->timestamp,
        ]);

        return response($optionsJson, 200)->header('Content-Type', 'application/json');
    }

    public function store(Request $request): JsonResponse
    {
        $user = $this->customer($request);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'start_registration_response' => ['required', 'string', 'json'],
        ]);

        $optionsJson = $request->session()->pull('passkey-registration-options');
        $createdAt = $request->session()->pull('passkey-registration-options-created-at');
        if (! $this->validCeremony($optionsJson, $createdAt) || ! $this->consumeChallenge($optionsJson)) {
            return response()->json(['message' => 'Passkey setup expired. Start again.'], 422);
        }

        try {
            $passkey = DB::transaction(function () use ($user, $validated, $optionsJson): SpatiePasskey {
                $lockedUser = User::query()->lockForUpdate()->findOrFail($user->getKey());
                if ($lockedUser->role !== 'user' || $lockedUser->passkeys()->count() >= self::MAX_PASSKEYS) {
                    abort(422, 'You can save up to five passkeys.');
                }

                $action = Config::getAction('store_passkey', StorePasskeyAction::class);

                return $action->execute(
                    $lockedUser,
                    $validated['start_registration_response'],
                    $optionsJson,
                    config('passkeys.relying_party.id'),
                    ['name' => $validated['name']],
                );
            });
        } catch (Throwable $exception) {
            Log::notice('Passkey registration failed.', [
                'exception_type' => $exception::class,
            ]);

            return response()->json(['message' => 'Unable to add this passkey. Please try again.'], 422);
        }

        ActivityLogger::log(
            'user.passkey_added',
            "{$user->name} added a passkey.",
            actor: $user,
            subject: $passkey,
            properties: ['passkey_id' => $passkey->getKey()],
        );

        return response()->json([
            'message' => 'Passkey added.',
            'passkey' => $this->summary($passkey),
        ], 201);
    }

    public function destroy(Request $request, string $passkey): JsonResponse
    {
        $user = $this->customer($request);
        $ownedPasskey = $user->passkeys()->whereKey($passkey)->first();

        if (! $ownedPasskey) {
            return response()->json(['message' => 'Passkey not found.'], 404);
        }

        ActivityLogger::log(
            'user.passkey_removed',
            "{$user->name} removed a passkey.",
            actor: $user,
            subject: $ownedPasskey,
            properties: ['passkey_id' => $ownedPasskey->getKey()],
        );
        $ownedPasskey->delete();

        return response()->json(['message' => 'Passkey removed.']);
    }

    private function customer(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->role === 'user', 403);

        return $user;
    }

    private function validCeremony(mixed $optionsJson, mixed $createdAt): bool
    {
        return is_string($optionsJson)
            && is_numeric($createdAt)
            && (int) $createdAt <= now()->timestamp
            && now()->timestamp - (int) $createdAt <= self::CEREMONY_TTL_SECONDS;
    }

    private function consumeChallenge(string $optionsJson): bool
    {
        return Cache::add(
            'passkeys:used:'.hash('sha256', $optionsJson),
            true,
            now()->addSeconds(self::CEREMONY_TTL_SECONDS),
        );
    }

    private function loginFailure(): JsonResponse
    {
        return response()->json(['message' => self::LOGIN_ERROR], 422);
    }

    private function summary(SpatiePasskey $passkey): array
    {
        return [
            'id' => $passkey->getKey(),
            'name' => $passkey->name,
            'last_used_at' => $passkey->last_used_at,
            'created_at' => $passkey->created_at,
        ];
    }
}

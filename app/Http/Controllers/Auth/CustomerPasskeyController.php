<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureAccessVersion;
use App\Mail\PasskeyAddedNoticeMail;
use App\Models\User;
use App\Services\Passkeys\PasskeyAssertionVerifier;
use App\Support\ActivityLogger;
use App\Support\BrevoMailer;
use App\Support\GuardSessionState;
use App\Support\RoleSafeLoginRedirect;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Spatie\LaravelPasskeys\Actions\GeneratePasskeyRegisterOptionsAction;
use Spatie\LaravelPasskeys\Actions\StorePasskeyAction;
use Spatie\LaravelPasskeys\Support\Config;
use Spatie\LaravelPasskeys\Support\Serializer;
use Spatie\LaravelPasskeys\Models\Passkey as SpatiePasskey;
use Throwable;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\PublicKeyCredential;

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

        if ($user->passkeys()->count() >= self::MAX_PASSKEYS) {
            Log::warning('Passkey registration options denied.', [
                'reason' => 'Maximum passkey count reached.',
                'rp_id_used' => config('passkeys.relying_party.id'),
                'expected_origins' => config('passkeys.allowed_origins', []),
                'received_origin' => $request->headers->get('Origin'),
            ]);

            return response()->json(['message' => 'You can save up to five passkeys.'], 422);
        }

        $rpId = config('passkeys.relying_party.id');
        try {
            $action = Config::getAction(
                'generate_passkey_register_options',
                GeneratePasskeyRegisterOptionsAction::class,
            );
            $optionsJson = $action->execute($user);
        } catch (Throwable $exception) {
            $reason = $exception->getPrevious() ?? $exception;
            Log::warning('Passkey registration options generation failed.', [
                'exception_type' => $reason::class,
                'exception_message' => $reason->getMessage(),
                'rp_id_used' => $rpId,
                'expected_origins' => config('passkeys.allowed_origins', []),
                'received_origin' => $request->headers->get('Origin'),
            ]);

            throw $exception;
        }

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
            'start_registration_response' => ['required', 'string', 'json'],
        ]);

        $optionsJson = $request->session()->pull('passkey-registration-options');
        $createdAt = $request->session()->pull('passkey-registration-options-created-at');
        if (! $this->validCeremony($optionsJson, $createdAt) || ! $this->consumeChallenge($optionsJson)) {
            Log::warning('Passkey registration ceremony rejected.', [
                'reason' => 'Registration options missing, expired, or already used.',
                'options_found_in_session' => is_string($optionsJson),
                'options_age_seconds' => is_numeric($createdAt)
                    ? now()->timestamp - (int) $createdAt
                    : null,
                'user_verification' => $this->userVerificationFlag(
                    $validated['start_registration_response'],
                ),
                'expected_rp_id' => config('passkeys.relying_party.id'),
                'expected_origins' => config('passkeys.allowed_origins', []),
                'received_origin' => $request->headers->get('Origin'),
            ]);

            return response()->json(['message' => 'Passkey setup expired. Start again.'], 422);
        }

        try {
            $userAgent = $request->userAgent();
            $passkey = DB::transaction(function () use ($user, $validated, $optionsJson, $userAgent): SpatiePasskey {
                $lockedUser = User::query()->lockForUpdate()->findOrFail($user->getKey());
                if ($lockedUser->role !== 'user' || $lockedUser->passkeys()->count() >= self::MAX_PASSKEYS) {
                    abort(422, 'You can save up to five passkeys.');
                }

                $action = Config::getAction('store_passkey', StorePasskeyAction::class);
                $name = $this->passkeyName($userAgent, $lockedUser);

                return $action->execute(
                    $lockedUser,
                    $validated['start_registration_response'],
                    $optionsJson,
                    config('passkeys.relying_party.id'),
                    ['name' => $name],
                );
            });
        } catch (Throwable $exception) {
            $reason = $exception->getPrevious() ?? $exception;
            Log::warning('Passkey registration failed.', [
                'exception_type' => $reason::class,
                'exception_message' => $reason->getMessage(),
                'options_found_in_session' => is_string($optionsJson),
                'options_age_seconds' => is_numeric($createdAt)
                    ? now()->timestamp - (int) $createdAt
                    : null,
                'user_verification' => $this->userVerificationFlag(
                    $validated['start_registration_response'],
                ),
                'expected_rp_id' => config('passkeys.relying_party.id'),
                'expected_origins' => config('passkeys.allowed_origins', []),
                'received_origin' => $request->headers->get('Origin'),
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
        $this->sendPasskeyAddedEmailAfterResponse($user);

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

    private function passkeyName(?string $userAgent, User $user): string
    {
        $userAgent ??= '';

        $browser = match (true) {
            preg_match('/Edg(?:A|iOS)?\//i', $userAgent) === 1 => 'Edge',
            preg_match('/OPR\//i', $userAgent) === 1 => 'Opera',
            preg_match('/FxiOS\//i', $userAgent) === 1,
            preg_match('/Firefox\//i', $userAgent) === 1 => 'Firefox',
            preg_match('/CriOS\//i', $userAgent) === 1,
            preg_match('/Chrome\//i', $userAgent) === 1 => 'Chrome',
            preg_match('/Safari\//i', $userAgent) === 1 => 'Safari',
            default => null,
        };

        $platform = match (true) {
            preg_match('/Android/i', $userAgent) === 1 => 'Android',
            preg_match('/iPhone|iPod/i', $userAgent) === 1 => 'iPhone',
            preg_match('/iPad/i', $userAgent) === 1 => 'iPad',
            preg_match('/Windows NT/i', $userAgent) === 1 => 'Windows',
            preg_match('/Macintosh|Mac OS X/i', $userAgent) === 1 => 'Mac',
            preg_match('/Linux/i', $userAgent) === 1 => 'Linux',
            default => null,
        };

        if ($browser !== null && $platform !== null) {
            return "{$browser} on {$platform}";
        }

        return 'Passkey '.($user->passkeys()->count() + 1);
    }

    private function sendPasskeyAddedEmailAfterResponse(User $user): void
    {
        $sent = false;
        $email = $user->email;
        $name = $user->name;
        $userId = (int) $user->user_id;

        app()->terminating(static function () use (&$sent, $email, $name, $userId): void {
            if ($sent) {
                return;
            }
            $sent = true;

            try {
                BrevoMailer::send($email, $name, new PasskeyAddedNoticeMail($name));
            } catch (Throwable $exception) {
                Log::error('Passkey-added email could not be sent.', [
                    'user_id' => $userId,
                    'exception' => $exception::class,
                ]);
            }
        });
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

    private function userVerificationFlag(string $credentialJson): ?bool
    {
        try {
            $credential = Serializer::make()->fromJson($credentialJson, PublicKeyCredential::class);
        } catch (Throwable) {
            return null;
        }

        if (
            ! $credential instanceof PublicKeyCredential
            || ! $credential->response instanceof AuthenticatorAttestationResponse
        ) {
            return null;
        }

        return $credential->response->attestationObject->authData->isUserVerified();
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

<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Mail\PasswordResetCodeMail;
use App\Models\User;
use App\Support\BrevoMailer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class PasswordResetController extends Controller
{
    private const CODE_TTL_MINUTES = 10;

    private const RESEND_COOLDOWN_SECONDS = 60;

    private const WRONG_CODE_ATTEMPTS = 5;

    public function sendCode(Request $request): JsonResponse
    {
        $email = $this->validatedEmail($request);

        $limited = $this->checkLimits(
            $request,
            'send',
            $email,
            emailLimit: 5,
            ipLimit: 20,
            decaySeconds: 3600,
            message: 'Too many reset-code requests. Please try again later.',
        );
        if ($limited) {
            return $limited;
        }

        $cooldownKey = $this->limitKey('send-cooldown', 'email', $email);
        if (RateLimiter::tooManyAttempts($cooldownKey, 1)) {
            return response()->json([
                'message' => 'Please wait before requesting another code.',
                'retry_after' => max(1, RateLimiter::availableIn($cooldownKey)),
            ], 429);
        }
        RateLimiter::hit($cooldownKey, self::RESEND_COOLDOWN_SECONDS);

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $codeHash = $this->secretHash($code);
        // Perform the same keyed-hash comparison whether or not an account matches.
        hash_equals($codeHash, $this->secretHash($code));
        $user = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();
        $existingToken = DB::table('password_reset_tokens')->where('email', $email)->first();

        if ($existingToken) {
            RateLimiter::clear($this->codeAttemptKey($email, $existingToken));
        }

        DB::transaction(function () use ($email, $codeHash, $user): void {
            DB::table('password_reset_tokens')->updateOrInsert(
                ['email' => $email],
                [
                    'token' => 'code:'.$codeHash,
                    'created_at' => now(),
                ],
            );

            if (!$user instanceof User || $user->role !== 'user') {
                DB::table('password_reset_tokens')->where('email', $email)->delete();
            }
        });

        if ($user instanceof User && $user->role === 'user') {
            $this->sendCodeAfterResponse($email, $user->name, (int) $user->user_id, $code);
        }

        return response()->json([
            'message' => 'If an account exists for that email, a reset code has been sent.',
        ]);
    }

    public function verifyCode(Request $request): JsonResponse
    {
        $email = $this->validatedEmail($request);
        $validated = $request->validate([
            'code' => ['required', 'string', 'size:6', 'regex:/^[0-9]{6}$/'],
        ]);

        $limited = $this->checkLimits(
            $request,
            'verify',
            $email,
            emailLimit: 5,
            ipLimit: 20,
            decaySeconds: 60,
            message: 'Too many code attempts. Please try again in a minute.',
        );
        if ($limited) {
            return $limited;
        }

        $result = DB::transaction(function () use ($email, $validated): array {
            $row = DB::table('password_reset_tokens')
                ->where('email', $email)
                ->lockForUpdate()
                ->first();

            if (!$row) {
                return ['status' => 'invalid'];
            }

            $attemptKey = $this->codeAttemptKey($email, $row);
            if ($this->isExpired($row->created_at)) {
                DB::table('password_reset_tokens')->where('email', $email)->delete();
                RateLimiter::clear($attemptKey);

                return ['status' => 'expired'];
            }

            if (!str_starts_with($row->token, 'code:')) {
                return ['status' => 'invalid'];
            }

            $storedHash = substr($row->token, strlen('code:'));
            if (!hash_equals($storedHash, $this->secretHash($validated['code']))) {
                RateLimiter::hit($attemptKey, self::CODE_TTL_MINUTES * 60);
                if (RateLimiter::attempts($attemptKey) >= self::WRONG_CODE_ATTEMPTS) {
                    DB::table('password_reset_tokens')->where('email', $email)->delete();
                    RateLimiter::clear($attemptKey);
                }

                return ['status' => 'invalid'];
            }

            $proof = bin2hex(random_bytes(32));
            DB::table('password_reset_tokens')->where('email', $email)->update([
                'token' => 'proof:'.$this->secretHash($proof),
                'created_at' => now(),
            ]);
            RateLimiter::clear($attemptKey);

            return ['status' => 'verified', 'proof' => $proof];
        });

        if ($result['status'] === 'verified') {
            return response()->json([
                'message' => 'Code verified. Set a new password.',
                'proof' => $result['proof'],
            ]);
        }

        return response()->json([
            'message' => $result['status'] === 'expired'
                ? 'That code has expired. Request a new one.'
                : 'That code is invalid. Check it or request a new one.',
        ], 422);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $email = $this->validatedEmail($request);
        $identity = $request->validate([
            'proof' => ['nullable', 'string', 'max:128'],
        ]);

        if (!is_string($identity['proof'] ?? null) || $identity['proof'] === '') {
            return $this->invalidProofResponse();
        }

        $proof = $identity['proof'];

        $result = DB::transaction(function () use ($email, $proof, $request): string {
            $row = DB::table('password_reset_tokens')
                ->where('email', $email)
                ->lockForUpdate()
                ->first();

            if (!$row) {
                return 'invalid';
            }

            if ($this->isExpired($row->created_at)) {
                DB::table('password_reset_tokens')->where('email', $email)->delete();

                return 'expired';
            }

            if (!str_starts_with($row->token, 'proof:')) {
                return 'invalid';
            }

            $storedHash = substr($row->token, strlen('proof:'));
            if (!hash_equals($storedHash, $this->secretHash($proof))) {
                return 'invalid';
            }

            $user = User::query()
                ->whereRaw('LOWER(email) = ?', [$email])
                ->lockForUpdate()
                ->first();

            if (!$user || $user->role !== 'user') {
                DB::table('password_reset_tokens')->where('email', $email)->delete();

                return 'invalid';
            }

            $validated = $request->validate([
                'password' => ['required', 'string', 'min:12', 'confirmed'],
            ]);

            $user->forceFill([
                'password' => $validated['password'],
                'remember_token' => Str::random(60),
            ])->save();

            DB::table('sessions')->where('user_id', $user->user_id)->delete();
            DB::table('password_reset_tokens')->where('email', $email)->delete();

            return 'reset';
        });

        if ($result !== 'reset') {
            return $this->invalidProofResponse($result === 'expired');
        }

        return response()->json([
            'message' => 'Password reset successfully.',
            'redirect' => route('login'),
        ]);
    }

    private function sendCodeAfterResponse(string $email, string $name, int $userId, string $code): void
    {
        $sent = false;

        app()->terminating(static function () use (&$sent, $email, $name, $userId, $code): void {
            // Application instances may run termination callbacks more than once.
            if ($sent) {
                return;
            }
            $sent = true;

            try {
                BrevoMailer::send(
                    $email,
                    $name,
                    new PasswordResetCodeMail($code, self::CODE_TTL_MINUTES, $name),
                );
            } catch (Throwable $exception) {
                Log::error('Password reset email could not be sent.', [
                    'user_id' => $userId,
                    'exception' => $exception::class,
                ]);
            }
        });
    }

    private function checkLimits(
        Request $request,
        string $action,
        string $email,
        int $emailLimit,
        int $ipLimit,
        int $decaySeconds,
        string $message,
    ): ?JsonResponse {
        $limits = [
            [$this->limitKey($action, 'email', $email), $emailLimit],
            [$this->limitKey($action, 'ip', (string) $request->ip()), $ipLimit],
        ];
        $retryAfter = 0;

        foreach ($limits as [$key, $maximum]) {
            if (RateLimiter::tooManyAttempts($key, $maximum)) {
                $retryAfter = max($retryAfter, RateLimiter::availableIn($key), 1);
            }
        }

        if ($retryAfter > 0) {
            return response()->json([
                'message' => $message,
                'retry_after' => $retryAfter,
            ], 429);
        }

        foreach ($limits as [$key]) {
            RateLimiter::hit($key, $decaySeconds);
        }

        return null;
    }

    private function limitKey(string $action, string $subject, string $value): string
    {
        return 'password-reset:'.$action.':'.$subject.':'.hash('sha256', $value);
    }

    private function codeAttemptKey(string $email, object $row): string
    {
        return 'password-reset:code-attempts:'.hash(
            'sha256',
            $email.'|'.$row->token.'|'.$row->created_at,
        );
    }

    private function validatedEmail(Request $request): string
    {
        $email = $request->input('email');
        if (is_string($email)) {
            $request->merge(['email' => trim($email)]);
        }

        $validated = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
        ]);

        return mb_strtolower($validated['email']);
    }

    private function secretHash(string $value): string
    {
        $key = (string) config('app.key');
        if ($key === '') {
            throw new RuntimeException('APP_KEY must be configured for password resets.');
        }

        return hash_hmac('sha256', $value, $key);
    }

    private function isExpired(?string $createdAt): bool
    {
        return $createdAt === null
            || Carbon::parse($createdAt)->lte(now()->subMinutes(self::CODE_TTL_MINUTES));
    }

    private function invalidProofResponse(bool $expired = false): JsonResponse
    {
        return response()->json([
            'message' => $expired
                ? 'Your reset session has expired. Start again to request a new code.'
                : 'Your reset session is invalid. Start again to request a new code.',
            'reset_to_start' => true,
        ], 422);
    }
}

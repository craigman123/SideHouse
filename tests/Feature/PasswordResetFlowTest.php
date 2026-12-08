<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class PasswordResetFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.key' => str_repeat('k', 32),
            'services.brevo.key' => 'fake-brevo-key',
            'mail.from.address' => 'test@example.test',
            'mail.from.name' => 'Side House',
        ]);
        Http::fake([
            'https://api.brevo.com/*' => Http::response([], 201),
        ]);
    }

    public function test_unknown_email_and_non_customer_roles_receive_the_same_response_without_email(): void
    {
        $unknownResponse = $this->postJson(route('password.reset.request'), [
            'email' => 'unknown@example.test',
        ])->assertOk();

        foreach (['admin', 'owner', 'staff'] as $role) {
            $user = User::factory()->create(['role' => $role]);

            $response = $this->postJson(route('password.reset.request'), [
                'email' => $user->email,
            ])->assertOk();

            $this->assertSame($unknownResponse->json(), $response->json());
            $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
        }

        Http::assertNothingSent();
    }

    public function test_login_and_register_pages_include_the_password_reset_flow(): void
    {
        $this->get(route('login'))
            ->assertOk()
            ->assertSee('Forgot password?')
            ->assertSee('password-reset/request');

        $this->get(route('register'))
            ->assertOk()
            ->assertSee('Forgot password?')
            ->assertSee('password-reset/request');
    }

    public function test_google_created_customer_can_receive_a_code_with_the_generic_response(): void
    {
        $unknownResponse = $this->postJson(route('password.reset.request'), [
            'email' => 'not-registered@example.test',
        ])->assertOk();

        $user = User::factory()->create([
            'role' => 'user',
            'email' => 'Google.User@example.test',
            'email_verified_at' => now(),
            'password' => Str::random(40),
        ]);

        $response = $this->postJson(route('password.reset.request'), [
            'email' => '  GOOGLE.USER@EXAMPLE.TEST  ',
        ])->assertOk();

        $this->assertSame($unknownResponse->json(), $response->json());
        $row = DB::table('password_reset_tokens')->where('email', strtolower($user->email))->first();
        $this->assertNotNull($row);
        $this->assertStringStartsWith('code:', $row->token);
        $this->assertSame(64, strlen(substr($row->token, strlen('code:'))));

        $code = $this->codeFromSentMail();
        $this->assertMatchesRegularExpression('/^[0-9]{6}$/', $code);
        $this->assertNotSame('code:'.$code, $row->token);
        Http::assertSent(fn (ClientRequest $request): bool => str_contains(
            (string) $request['htmlContent'],
            'It expires in 10 minutes.',
        ));
    }

    public function test_valid_reset_consumes_proof_rotates_remember_token_and_deletes_only_users_sessions(): void
    {
        $user = User::factory()->create(['role' => 'user']);
        $otherUser = User::factory()->create(['role' => 'user']);
        $oldRememberToken = $user->remember_token;

        DB::table('sessions')->insert([
            [
                'id' => 'reset-user-session',
                'user_id' => $user->user_id,
                'ip_address' => '127.0.0.1',
                'user_agent' => 'test',
                'payload' => 'payload',
                'last_activity' => now()->timestamp,
            ],
            [
                'id' => 'other-user-session',
                'user_id' => $otherUser->user_id,
                'ip_address' => '127.0.0.1',
                'user_agent' => 'test',
                'payload' => 'payload',
                'last_activity' => now()->timestamp,
            ],
        ]);

        $this->postJson(route('password.reset.request'), ['email' => $user->email])->assertOk();
        $code = $this->codeFromSentMail();

        $verified = $this->postJson(route('password.reset.verify'), [
            'email' => $user->email,
            'code' => $code,
        ])->assertOk();
        $proof = $verified->json('proof');
        $this->assertIsString($proof);

        $proofRow = DB::table('password_reset_tokens')->where('email', $user->email)->first();
        $this->assertStringStartsWith('proof:', $proofRow->token);
        $this->assertNotSame('code:'.hash_hmac('sha256', $code, config('app.key')), $proofRow->token);

        $this->postJson(route('password.reset.verify'), [
            'email' => $user->email,
            'code' => $code,
        ])->assertStatus(422);
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $user->email]);

        $this->postJson(route('password.reset.complete'), [
            'email' => $otherUser->email,
            'proof' => $proof,
            'password' => 'A-new-long-password',
            'password_confirmation' => 'A-new-long-password',
        ])->assertStatus(422)->assertJsonPath('reset_to_start', true);
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $user->email]);

        $this->postJson(route('password.reset.complete'), [
            'email' => $user->email,
            'proof' => $proof,
            'password' => 'A-new-long-password',
            'password_confirmation' => 'A-new-long-password',
        ])->assertOk()->assertJsonPath('redirect', route('login'));

        $user->refresh();
        $this->assertTrue(password_verify('A-new-long-password', $user->password));
        $this->assertNotSame($oldRememberToken, $user->remember_token);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
        $this->assertDatabaseMissing('sessions', ['id' => 'reset-user-session']);
        $this->assertDatabaseHas('sessions', ['id' => 'other-user-session', 'user_id' => $otherUser->user_id]);
        $this->assertGuest();

        $this->postJson(route('password.reset.verify'), [
            'email' => $user->email,
            'code' => $code,
        ])->assertStatus(422);
    }

    public function test_wrong_and_expired_codes_are_rejected_and_expired_rows_are_deleted(): void
    {
        $user = User::factory()->create(['role' => 'user']);
        $this->postJson(route('password.reset.request'), ['email' => $user->email])->assertOk();
        $code = $this->codeFromSentMail();
        $wrongCode = $code === '999999' ? '000000' : '999999';

        $this->postJson(route('password.reset.verify'), [
            'email' => $user->email,
            'code' => $wrongCode,
        ])->assertStatus(422);
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $user->email]);

        DB::table('password_reset_tokens')->where('email', $user->email)->update([
            'created_at' => now()->subMinutes(11),
        ]);

        $this->postJson(route('password.reset.verify'), [
            'email' => $user->email,
            'code' => $code,
        ])->assertStatus(422)->assertJsonPath('message', 'That code has expired. Request a new one.');
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
    }

    public function test_five_wrong_codes_invalidate_the_code(): void
    {
        $user = User::factory()->create(['role' => 'user']);
        $this->postJson(route('password.reset.request'), ['email' => $user->email])->assertOk();
        $code = $this->codeFromSentMail();
        $wrongCode = $code === '999999' ? '000000' : '999999';

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson(route('password.reset.verify'), [
                'email' => $user->email,
                'code' => $wrongCode,
            ])->assertStatus(422);
        }

        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
    }

    public function test_missing_proof_and_invalid_passwords_do_not_change_the_password(): void
    {
        $user = User::factory()->create(['role' => 'user']);
        $originalPassword = $user->password;

        $this->postJson(route('password.reset.complete'), [
            'email' => $user->email,
            'password' => 'A-new-long-password',
            'password_confirmation' => 'A-new-long-password',
        ])->assertStatus(422)->assertJsonPath('reset_to_start', true);

        $this->postJson(route('password.reset.request'), ['email' => $user->email])->assertOk();
        $code = $this->codeFromSentMail();
        $proof = $this->postJson(route('password.reset.verify'), [
            'email' => $user->email,
            'code' => $code,
        ])->assertOk()->json('proof');

        $this->postJson(route('password.reset.complete'), [
            'email' => $user->email,
            'proof' => $proof,
            'password' => 'short',
            'password_confirmation' => 'short',
        ])->assertStatus(422);

        $this->postJson(route('password.reset.complete'), [
            'email' => $user->email,
            'proof' => $proof,
            'password' => 'A-new-long-password',
            'password_confirmation' => 'A-different-long-password',
        ])->assertStatus(422);

        $this->assertSame($originalPassword, $user->fresh()->password);
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $user->email]);

        DB::table('password_reset_tokens')->where('email', $user->email)->update([
            'created_at' => now()->subMinutes(11),
        ]);
        $this->postJson(route('password.reset.complete'), [
            'email' => $user->email,
            'proof' => $proof,
            'password' => 'A-new-long-password',
            'password_confirmation' => 'A-new-long-password',
        ])->assertStatus(422)->assertJsonPath('reset_to_start', true);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
    }

    public function test_resend_cooldown_and_send_limits_apply_per_email_and_ip(): void
    {
        $email = 'send-limit@example.test';
        $this->postJson(route('password.reset.request'), ['email' => $email])->assertOk();
        $this->postJson(route('password.reset.request'), ['email' => $email])
            ->assertStatus(429)
            ->assertJsonPath('message', 'Please wait before requesting another code.');

        Cache::flush();
        for ($request = 0; $request < 5; $request++) {
            if ($request > 0) {
                $this->travel(61)->seconds();
            }
            $this->postJson(route('password.reset.request'), ['email' => $email])->assertOk();
        }
        $this->travel(61)->seconds();
        $this->postJson(route('password.reset.request'), ['email' => $email])->assertStatus(429);

        $this->travelBack();
        Cache::flush();
        for ($request = 0; $request < 20; $request++) {
            $this->postJson(route('password.reset.request'), [
                'email' => 'ip-limit-'.$request.'@example.test',
            ])->assertOk();
        }
        $this->postJson(route('password.reset.request'), [
            'email' => 'ip-limit-overflow@example.test',
        ])->assertStatus(429);
    }

    public function test_verify_limits_apply_per_email_and_per_ip(): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson(route('password.reset.verify'), [
                'email' => 'verify-limit@example.test',
                'code' => '123456',
            ])->assertStatus(422);
        }
        $this->postJson(route('password.reset.verify'), [
            'email' => 'verify-limit@example.test',
            'code' => '123456',
        ])->assertStatus(429);

        $this->travel(61)->seconds();
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $this->postJson(route('password.reset.verify'), [
                'email' => 'verify-ip-'.$attempt.'@example.test',
                'code' => '123456',
            ])->assertStatus(422);
        }
        $this->postJson(route('password.reset.verify'), [
            'email' => 'verify-ip-overflow@example.test',
            'code' => '123456',
        ])->assertStatus(429);
        $this->travelBack();
    }

    private function codeFromSentMail(): string
    {
        $code = null;
        Http::assertSent(function (ClientRequest $request) use (&$code): bool {
            if (!str_starts_with($request->url(), 'https://api.brevo.com/v3/smtp/email')) {
                return false;
            }

            $payload = json_decode($request->body(), true);
            $html = is_array($payload) ? (string) ($payload['htmlContent'] ?? '') : '';
            if (preg_match('/>\s*([0-9]{6})\s*</', $html, $matches) === 1) {
                $code = $matches[1];
            }

            return true;
        });

        $this->assertIsString($code);

        return $code;
    }
}

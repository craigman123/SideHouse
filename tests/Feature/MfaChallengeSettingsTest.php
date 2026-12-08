<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\GuardSessionState;
use App\Support\MfaChallengeSettings;
use App\Support\SecuritySettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use PragmaRX\Google2FA\Google2FA;
use Tests\Feature\Concerns\UsesMultiGuardEnvironment;
use Tests\TestCase;

class MfaChallengeSettingsTest extends TestCase
{
    use RefreshDatabase;
    use UsesMultiGuardEnvironment;

    private bool $multiGuard;

    protected function setUp(): void
    {
        $this->multiGuard = getenv('MULTI_GUARD_ENABLED') === 'true';
        $this->setMultiGuardEnvironment($this->multiGuard);
        parent::setUp();
        config(['auth.multi_guard' => $this->multiGuard]);
        Cache::forget('security_settings.values');
    }

    protected function tearDown(): void
    {
        Auth::shouldUse('web');
        parent::tearDown();
        $this->restoreMultiGuardEnvironment();
    }

    public function test_defaults_keep_five_wrong_codes_one_minute_and_five_minute_challenge(): void
    {
        $this->assertSame([
            'max_wrong_codes' => 5,
            'lockout_minutes' => 1,
            'timeout_minutes' => 5,
        ], app(MfaChallengeSettings::class)->current());

        $customer = $this->user('user');
        $this->postJson('/login', [
            'username' => $customer->username,
            'password' => 'password',
        ])->assertOk()->assertJsonPath('mfa_required', true);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/mfa/verify', ['code' => 'wrong-code'])->assertUnprocessable();
        }

        $this->postJson('/mfa/verify', ['code' => 'wrong-code'])->assertStatus(429);
        $this->travel(61)->seconds();
        $this->postJson('/mfa/verify', ['code' => 'wrong-code'])->assertUnprocessable();
    }

    public function test_saved_limits_apply_to_customer_and_all_privileged_challenge_routes(): void
    {
        $actor = $this->user('admin');
        app(SecuritySettings::class)->saveMany([
            'mfa_challenge_max_wrong_codes' => 3,
            'mfa_challenge_lockout_minutes' => 2,
            'mfa_challenge_timeout_minutes' => 15,
        ], (int) $actor->user_id);

        foreach (['user', 'admin', 'owner', 'staff'] as $role) {
            $user = $this->user($role);
            $guard = $this->guardFor($role);
            $url = $this->verifyUrlFor($role);
            $this->actingAs($user, $guard)->withSession([
                'access_version_user_id' => $user->user_id,
                'access_version' => $user->access_version,
                'mfa_pending_at' => now()->timestamp,
                'mfa_pending_user_id' => $user->user_id,
            ]);

            for ($attempt = 0; $attempt < 3; $attempt++) {
                $this->postJson($url, ['code' => 'wrong-code'])->assertUnprocessable();
            }

            $this->postJson($url, ['code' => 'wrong-code'])
                ->assertStatus(429)
                ->assertHeader('Retry-After');
        }
    }

    public function test_configured_lockout_duration_expires_and_challenge_timeout_returns_to_password_login(): void
    {
        $actor = $this->user('admin');
        app(SecuritySettings::class)->saveMany([
            'mfa_challenge_max_wrong_codes' => 3,
            'mfa_challenge_lockout_minutes' => 2,
            'mfa_challenge_timeout_minutes' => 15,
        ], (int) $actor->user_id);

        $customer = $this->user('user');
        $this->actingAs($customer, $this->guardFor('user'))->withSession([
            'access_version_user_id' => $customer->user_id,
            'access_version' => $customer->access_version,
            'mfa_pending_at' => now()->timestamp,
            'mfa_pending_user_id' => $customer->user_id,
        ]);
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->postJson('/mfa/verify', ['code' => 'wrong-code'])->assertUnprocessable();
        }
        $this->postJson('/mfa/verify', ['code' => 'wrong-code'])->assertStatus(429);

        $this->travel(61)->seconds();
        $this->postJson('/mfa/verify', ['code' => 'wrong-code'])->assertStatus(429);
        $this->travel(60)->seconds();
        $this->postJson('/mfa/verify', ['code' => 'wrong-code'])->assertUnprocessable();

        app(SecuritySettings::class)->saveMany([
            'mfa_challenge_timeout_minutes' => 2,
        ], (int) $actor->user_id);
        $expiredCustomer = $this->user('user');
        $this->postJson('/login', [
            'username' => $expiredCustomer->username,
            'password' => 'password',
        ])->assertOk()->assertJsonPath('mfa_required', true);

        $this->travel(2)->minutes();
        $this->postJson('/mfa/verify', ['code' => 'wrong-code'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'mfa_challenge_expired')
            ->assertJsonPath('redirect', route('login', absolute: false));

        $guard = $this->guardFor('user') ?? 'web';
        $this->assertGuest($guard);
        $this->assertSame(
            'Your MFA challenge expired. Please sign in again.',
            session('error'),
        );
    }

    public function test_admin_can_save_settings_with_old_and_new_values_in_the_audit_log(): void
    {
        $admin = $this->user('admin');
        $this->signInAdmin($admin)->put(route('admin.configuration.mfa-challenge.update'), [
            'max_wrong_codes' => 7,
            'lockout_minutes' => 4,
            'timeout_minutes' => 10,
        ])->assertRedirect(route('admin.configuration.index'));

        $this->assertDatabaseHas('security_settings', [
            'key' => 'mfa_challenge_max_wrong_codes',
            'value' => '7',
            'updated_by' => $admin->user_id,
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'configuration.mfa_challenge_updated',
            'user_id' => $admin->user_id,
        ]);

        $log = \App\Models\ActivityLog::query()
            ->where('action', 'configuration.mfa_challenge_updated')
            ->latest('id')
            ->firstOrFail();
        $this->assertSame(5, $log->properties['old_values']['max_wrong_codes']);
        $this->assertSame(7, $log->properties['new_values']['max_wrong_codes']);
        $this->assertSame(1, $log->properties['old_values']['lockout_minutes']);
        $this->assertSame(4, $log->properties['new_values']['lockout_minutes']);
        $this->assertSame(5, $log->properties['old_values']['timeout_minutes']);
        $this->assertSame(10, $log->properties['new_values']['timeout_minutes']);
    }

    public function test_out_of_range_values_are_rejected_and_non_admins_cannot_save_settings(): void
    {
        $admin = $this->user('admin');
        $this->signInAdmin($admin)->putJson(route('admin.configuration.mfa-challenge.update'), [
            'max_wrong_codes' => 2,
            'lockout_minutes' => 61,
            'timeout_minutes' => 16,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['max_wrong_codes', 'lockout_minutes', 'timeout_minutes']);

        foreach (['owner', 'staff', 'user'] as $role) {
            $user = $this->user($role);
            $response = $this->actingAs($user, $this->guardFor($role))
                ->putJson(route('admin.configuration.mfa-challenge.update'), [
                    'max_wrong_codes' => 5,
                    'lockout_minutes' => 1,
                    'timeout_minutes' => 5,
                ]);
            $this->assertContains($response->getStatusCode(), [401, 403]);
        }
    }

    private function user(string $role): User
    {
        $suffix = bin2hex(random_bytes(5));

        return User::create([
            'username' => "{$role}-mfa-settings-{$suffix}",
            'name' => ucfirst($role).' MFA Settings',
            'email' => "{$role}-mfa-settings-{$suffix}@example.test",
            'password' => 'password',
            'role' => $role,
            'mfa_enabled' => true,
            'mfa_method' => 'totp',
            'mfa_secret' => (new Google2FA())->generateSecretKey(),
            'mfa_recovery_codes' => [],
            'access_version' => 1,
        ]);
    }

    private function signInAdmin(User $admin): self
    {
        $guard = $this->guardFor('admin');

        return $this->actingAs($admin, $guard)->withSession([
            'access_version_user_id' => $admin->user_id,
            'access_version' => $admin->access_version,
            'mfa_passed_at' => now()->timestamp,
            'mfa_passed_user_id' => $admin->user_id,
        ]);
    }

    private function guardFor(string $role): ?string
    {
        if (! $this->multiGuard) {
            return null;
        }

        return $role === 'user' ? 'customer' : $role;
    }

    private function verifyUrlFor(string $role): string
    {
        if (! $this->multiGuard || $role === 'user') {
            return '/mfa/verify';
        }

        return '/'.$role.'/mfa/verify';
    }
}

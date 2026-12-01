<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\GuardSessionState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class AuthSessionReplacementTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Auth::forgetGuards();
        Auth::shouldUse('web');
        parent::tearDown();
    }

    public function test_admin_intended_destination_cannot_cross_into_customer_only_pages(): void
    {
        $admin = $this->user('admin', ['mfa_admin_disabled_until' => now()->addHour()]);

        $this->withSession(['url.intended' => '/my-dashboard'])
            ->postJson('/login', [
                'username' => $admin->username,
                'password' => 'password',
            ])
            ->assertOk()
            ->assertJsonPath('redirect', '/dashboard')
            ->assertSessionMissing('url.intended');
    }

    public function test_admin_home_remains_the_admin_default_for_its_intended_dashboard(): void
    {
        $admin = $this->user('admin', ['mfa_admin_disabled_until' => now()->addHour()]);

        $this->withSession(['url.intended' => '/dashboard'])
            ->postJson('/login', [
                'username' => $admin->username,
                'password' => 'password',
            ])
            ->assertOk()
            ->assertJsonPath('redirect', '/dashboard')
            ->assertSessionMissing('url.intended');
    }

    public function test_user_login_keeps_a_valid_intended_url(): void
    {
        $customer = $this->user('user');

        $this->withSession(['url.intended' => '/my-dashboard?source=login'])
            ->postJson('/login', [
                'username' => $customer->username,
                'password' => 'password',
            ])
            ->assertOk()
            ->assertJsonPath('redirect', '/my-dashboard?source=login')
            ->assertSessionMissing('url.intended');
    }

    public function test_login_clears_the_current_guards_view_as_state(): void
    {
        $admin = $this->user('admin', ['mfa_admin_disabled_until' => now()->addHour()]);
        $guard = config('auth.multi_guard') ? 'admin' : null;
        $viewAsKey = GuardSessionState::key('view_as', $guard);

        $this->withSession([$viewAsKey => 'customer'])
            ->postJson('/login', [
                'username' => $admin->username,
                'password' => 'password',
            ])
            ->assertOk()
            ->assertSessionMissing($viewAsKey);
    }

    public function test_logout_clears_intended_url_and_current_guard_view_as_state(): void
    {
        $admin = $this->user('admin', ['mfa_admin_disabled_until' => now()->addHour()]);
        $guard = config('auth.multi_guard') ? 'admin' : null;
        $viewAsKey = GuardSessionState::key('view_as', $guard);
        $logoutPath = config('auth.multi_guard') ? '/admin/logout' : '/logout';

        $this->postJson('/login', [
            'username' => $admin->username,
            'password' => 'password',
        ])->assertOk();

        $this->withSession([
            'url.intended' => '/my-dashboard',
            $viewAsKey => 'customer',
        ])->post($logoutPath)
            ->assertSessionMissing('url.intended')
            ->assertSessionMissing($viewAsKey);
    }

    public function test_html_mfa_uses_only_a_role_compatible_intended_destination(): void
    {
        $secret = (new Google2FA())->generateSecretKey();
        $admin = $this->user('admin', [
            'mfa_enabled' => true,
            'mfa_secret' => $secret,
        ]);
        $mfaBase = config('auth.multi_guard') ? '/admin/mfa' : '/mfa';

        $this->withSession(['url.intended' => '/my-dashboard'])
            ->post('/login', [
                'username' => $admin->username,
                'password' => 'password',
            ])
            ->assertRedirect($mfaBase.'/challenge')
            ->assertSessionMissing('url.intended');

        $this->post($mfaBase.'/verify', [
            'code' => (new Google2FA())->getCurrentOtp($secret),
        ])->assertRedirect('/dashboard')
            ->assertSessionMissing('url.intended');
    }

    public function test_second_login_replacement_notice_respects_guard_coexistence(): void
    {
        $firstAdmin = $this->user('admin', ['mfa_admin_disabled_until' => now()->addHours(2)]);

        $this->postJson('/login', [
            'username' => $firstAdmin->username,
            'password' => 'password',
        ])->assertOk();

        if (config('auth.multi_guard')) {
            $customer = $this->user('user');
            $this->postJson('/login', [
                'username' => $customer->username,
                'password' => 'password',
            ])->assertOk()
                ->assertJsonPath('redirect', '/my-dashboard')
                ->assertSessionMissing('account_replaced_notice');

            Auth::forgetGuards();
            $this->assertSame($firstAdmin->user_id, Auth::guard('admin')->user()?->user_id);
            $this->assertSame($customer->user_id, Auth::guard('customer')->user()?->user_id);

            $secondAdmin = $this->user('admin', ['mfa_admin_disabled_until' => now()->addHours(2)]);
            $this->postJson('/login', [
                'username' => $secondAdmin->username,
                'password' => 'password',
            ])->assertOk()
                ->assertSessionHas(
                    'account_replaced_notice',
                    'You were signed in as another account. It has been replaced.',
                );

            Auth::forgetGuards();
            $this->assertSame($secondAdmin->user_id, Auth::guard('admin')->user()?->user_id);
            $this->assertSame($customer->user_id, Auth::guard('customer')->user()?->user_id);
            $this->get('/dashboard')->assertOk()
                ->assertSee('data-notice=', false)
                ->assertSee('It has been replaced.');

            return;
        }

        $customer = $this->user('user');
        $this->postJson('/login', [
            'username' => $customer->username,
            'password' => 'password',
        ])->assertOk()
            ->assertJsonPath('redirect', '/my-dashboard')
            ->assertSessionHas(
                'account_replaced_notice',
                'You were signed in as another account. It has been replaced.',
            );

        Auth::forgetGuards();
        $this->assertSame($customer->user_id, Auth::guard('web')->user()?->user_id);
        $this->get('/my-dashboard')->assertOk()
            ->assertSee('data-notice=', false)
            ->assertSee('It has been replaced.');
    }

    public function test_guest_login_does_not_show_an_account_replacement_notice(): void
    {
        $customer = $this->user('user');

        $this->get('/my-dashboard')->assertRedirect(route('login'));

        $this->postJson('/login', [
            'username' => $customer->username,
            'password' => 'password',
        ])->assertOk()
            ->assertJsonPath('redirect', '/my-dashboard')
            ->assertSessionMissing('account_replaced_notice');
    }

    private function user(string $role, array $attributes = []): User
    {
        static $sequence = 0;
        $sequence++;

        return User::create(array_merge([
            'username' => "session-replacement-{$role}-{$sequence}",
            'name' => ucfirst($role).' Session Replacement',
            'email' => "session-replacement-{$role}-{$sequence}@example.test",
            'password' => 'password',
            'role' => $role,
            'access_version' => 1,
        ], $attributes));
    }
}

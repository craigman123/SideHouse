<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\User;
use App\Services\UserAccessService;
use App\Support\ActivityLogger;
use App\Support\GuardSessionState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class ViewAsAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    public function test_real_admin_can_switch_and_reset_with_audited_real_actor(): void
    {
        $admin = $this->user('admin', ['mfa_enabled' => true, 'mfa_secret' => 'JBSWY3DPEHPK3PXP']);
        $this->signIn($admin)->post('/switch-access', ['role' => 'staff'])
            ->assertRedirect('/staff/dashboard')
            ->assertSessionHas(GuardSessionState::key('view_as', config('auth.multi_guard') ? 'admin' : null), 'staff');
        $this->assertSame(
            $admin->user_id,
            session(GuardSessionState::key('view_as_mfa_passed_user_id', config('auth.multi_guard') ? 'admin' : null)),
        );

        $log = ActivityLog::query()->where('action', 'view_as.switched')->firstOrFail();
        $this->assertSame($admin->user_id, $log->user_id);
        $this->assertSame(['from' => 'admin', 'to' => 'staff'], $log->properties);

        $this->post('/switch-access/reset')
            ->assertRedirect(config('auth.multi_guard') ? '/dashboard' : '/admin/dashboard')
            ->assertSessionMissing(GuardSessionState::key('view_as', config('auth.multi_guard') ? 'admin' : null));
        $this->assertNull(session(GuardSessionState::key('view_as_mfa_passed_user_id', config('auth.multi_guard') ? 'admin' : null)));
        $this->assertSame(
            $admin->user_id,
            session(GuardSessionState::key('mfa_passed_user_id', config('auth.multi_guard') ? 'admin' : null)),
        );
        $reset = ActivityLog::query()->where('action', 'view_as.reset')->firstOrFail();
        $this->assertSame($admin->user_id, $reset->user_id);
        $this->assertSame(['from' => 'staff', 'to' => 'admin', 'view_as' => 'staff'], $reset->properties);
    }

    public function test_verified_admin_viewing_staff_does_not_reach_mfa_challenge_and_can_switch_back(): void
    {
        $admin = $this->user('admin', ['mfa_enabled' => true, 'mfa_secret' => 'JBSWY3DPEHPK3PXP']);
        $guard = config('auth.multi_guard') ? 'admin' : null;

        $this->signIn($admin)->post('/switch-access', ['role' => 'staff'])
            ->assertRedirect('/staff/dashboard');
        $passedAt = session(GuardSessionState::key('mfa_passed_at', $guard));
        $this->get('/staff/dashboard')->assertOk();
        $this->get('/staff/profile')->assertOk();

        $this->post('/switch-access/reset')
            ->assertRedirect(config('auth.multi_guard') ? '/dashboard' : '/admin/dashboard')
            ->assertSessionHas(GuardSessionState::key('mfa_passed_user_id', $guard), $admin->user_id)
            ->assertSessionMissing(GuardSessionState::key('view_as_mfa_passed_user_id', $guard));

        $this->get(config('auth.multi_guard') ? '/dashboard' : '/admin/dashboard')->assertOk();
        $this->assertSame($passedAt, session(GuardSessionState::key('mfa_passed_at', $guard)));
    }

    public function test_verified_staff_view_as_remains_exempt_after_the_normal_mfa_ttl(): void
    {
        $admin = $this->user('admin', ['mfa_enabled' => true, 'mfa_secret' => 'JBSWY3DPEHPK3PXP']);

        $this->signIn($admin)->post('/switch-access', ['role' => 'staff'])
            ->assertRedirect('/staff/dashboard');

        $this->travel(9)->hours();
        $this->get('/staff/dashboard')->assertOk();
    }

    public function test_unverified_admin_cannot_enter_staff_view_as_and_is_challenged_as_admin(): void
    {
        $admin = $this->user('admin', ['mfa_enabled' => true, 'mfa_secret' => 'JBSWY3DPEHPK3PXP']);
        $guard = config('auth.multi_guard') ? 'admin' : null;
        $challenge = route(mfa_route_name('mfa.challenge', $guard));

        $this->signInWithoutMfa($admin, ['view_as' => 'staff'])
            ->get('/staff/dashboard')
            ->assertRedirect($challenge);

        $this->post('/switch-access', ['role' => 'staff'])->assertRedirect($challenge);
        $this->assertNull(session(GuardSessionState::key('view_as_mfa_passed_user_id', $guard)));
    }

    public function test_direct_staff_login_still_requires_mfa(): void
    {
        $staff = $this->user('staff', ['mfa_enabled' => true, 'mfa_secret' => 'KRSXG5DSNFXGOIDB']);

        $this->signInWithoutMfa($staff)
            ->get('/staff/dashboard')
            ->assertRedirect(route(mfa_route_name('mfa.challenge', config('auth.multi_guard') ? 'staff' : null)));
    }

    public function test_staff_view_as_mfa_challenge_uses_the_real_admin_account(): void
    {
        $adminSecret = 'JBSWY3DPEHPK3PXP';
        $staffSecret = 'KRSXG5DSNFXGOIDB';
        $admin = $this->user('admin', ['mfa_enabled' => true, 'mfa_secret' => $adminSecret]);
        $adminGuard = config('auth.multi_guard') ? 'admin' : null;
        $verifyUrl = route(mfa_route_name('mfa.verify', $adminGuard));

        $this->signIn($admin, ['view_as' => 'staff']);
        $challengePath = config('auth.multi_guard') ? '/staff/mfa/challenge' : '/mfa/challenge';
        $this->get($challengePath)->assertOk()->assertSee('action="'.$verifyUrl.'"', false);

        $verifyPath = config('auth.multi_guard') ? '/staff/mfa/verify' : '/mfa/verify';
        $this->postJson($verifyPath, ['code' => (new \PragmaRX\Google2FA\Google2FA())->getCurrentOtp($staffSecret)])
            ->assertUnprocessable();
        $this->postJson($verifyPath, ['code' => (new \PragmaRX\Google2FA\Google2FA())->getCurrentOtp($adminSecret)])
            ->assertOk()
            ->assertJsonPath('message', 'Verified');
    }

    public function test_logging_out_from_staff_view_as_logs_out_the_real_admin_and_clears_its_mfa_proof(): void
    {
        $admin = $this->user('admin', ['mfa_enabled' => true, 'mfa_secret' => 'JBSWY3DPEHPK3PXP']);
        $guard = config('auth.multi_guard') ? 'admin' : null;

        $this->signIn($admin)->post('/switch-access', ['role' => 'staff'])
            ->assertRedirect('/staff/dashboard');

        $this->post(config('auth.multi_guard') ? '/staff/logout' : '/logout')
            ->assertRedirect(route(config('auth.multi_guard') ? 'admin.login' : 'login'))
            ->assertSessionMissing(GuardSessionState::key('view_as', $guard))
            ->assertSessionMissing(GuardSessionState::key('view_as_mfa_passed_user_id', $guard));
        $this->assertGuest(config('auth.multi_guard') ? 'admin' : null);
    }

    public function test_only_real_admin_can_switch_and_roles_are_validated(): void
    {
        foreach ([
            'owner' => '/owner/profile',
            'staff' => '/staff/profile',
            'user' => '/my-dashboard',
        ] as $role => $page) {
            $denied = $this->signIn($this->user($role))->post('/switch-access', ['role' => 'admin']);
            if (config('auth.multi_guard')) {
                $denied->assertRedirect(route('admin.login'));
            } else {
                $denied->assertForbidden();
            }
            $this->get($page)->assertOk()->assertDontSee('data-switch-access');
        }

        $admin = $this->user('admin');
        $this->signIn($admin)->get('/dashboard')->assertOk()->assertSee('data-switch-access', false);
        $this->signIn($admin)->postJson('/switch-access', ['role' => 'superuser'])->assertUnprocessable();
        $this->postJson('/switch-access/reset')->assertRedirect(config('auth.multi_guard') ? '/dashboard' : '/admin/dashboard');
    }

    public function test_effective_role_and_permissions_follow_view_mode_and_panel_is_available_in_each_layout(): void
    {
        $admin = $this->user('admin');
        $access = app(UserAccessService::class);
        Auth::shouldUse('admin');
        $request = Request::create('/');
        $request->setUserResolver(fn () => $admin);
        $session = app('session')->driver();
        foreach ([
            'admin' => 'admin',
            'owner' => 'owner',
            'staff' => 'staff',
            'customer' => 'user',
        ] as $view => $effective) {
            $session->put(GuardSessionState::key('view_as', 'admin'), $view);
            $request->setLaravelSession($session);
            $this->assertSame($effective, $access->effectiveRole($admin, $request));
        }

        $adminHome = '/staff/profile';
        $this->signIn($admin, ['view_as' => 'staff'])->get($adminHome)->assertOk()
            ->assertSee('data-switch-access', false)->assertSee('Viewing as Staff');
        $this->assertTrue($access->allows($admin, 'calendar_events.open_play'));
        $this->assertFalse($access->allows($admin, 'bookings.create'));
        $this->assertFalse($access->allows($admin, 'calendar_events.manage'));
        ActivityLogger::log('view_as.test_action', 'Test action while viewing as staff.', actor: $admin);
        $this->assertSame(['view_as' => 'staff'], ActivityLog::query()->where('action', 'view_as.test_action')->firstOrFail()->properties);
        $this->get('/staff/dashboard')->assertOk()->assertSee('data-switch-access', false);
        $this->get('/reports/system')->assertForbidden();
        if (! config('auth.multi_guard')) {
            $this->get('/dashboard')->assertForbidden();
        }
        $this->postJson(role_route('admin.bookings.walk-in.store'), [])->assertForbidden();
        $this->postJson(role_route('admin.blocks.store'), ['type' => 'closed'])->assertForbidden();
        $this->postJson(role_route('admin.blocks.store'), ['type' => 'maintenance'])->assertForbidden();

        $this->signIn($admin, ['view_as' => 'owner']);
        $this->get('/owner/profile')
            ->assertOk()->assertSee('data-switch-access', false)->assertSee('Viewing as Owner');
        $this->post('/switch-access/reset')
            ->assertRedirect(config('auth.multi_guard') ? '/dashboard' : '/admin/dashboard')
            ->assertSessionMissing(GuardSessionState::key('view_as', config('auth.multi_guard') ? 'admin' : null));
        $this->signIn($admin, ['view_as' => 'owner']);
        $targetAdmin = $this->user('admin');
        $this->patchJson(role_route('admin.users.update', ['user' => $targetAdmin->user_id]), [
            'role' => 'staff', 'password' => 'password',
        ])->assertForbidden();
        $this->get('/reports/system')->assertForbidden();

        $this->signIn($admin, ['view_as' => 'customer']);
        $this->get('/user/dashboard')->assertOk()->assertSee('data-switch-access', false)
            ->assertSee('This is your own admin account.');
        $this->post('/switch-access/reset')
            ->assertRedirect(config('auth.multi_guard') ? '/dashboard' : '/admin/dashboard')
            ->assertSessionMissing(GuardSessionState::key('view_as', config('auth.multi_guard') ? 'admin' : null));
    }

    public function test_view_as_is_cleared_for_a_real_non_admin_and_on_logout(): void
    {
        $owner = $this->user('owner');
        $this->signIn($owner, ['view_as' => 'staff'])->get('/owner/profile')
            ->assertOk()->assertSessionMissing(GuardSessionState::key('view_as', config('auth.multi_guard') ? 'owner' : null));

        $admin = $this->user('admin');
        $this->signIn($admin, ['view_as' => 'owner'])->post(config('auth.multi_guard') ? '/admin/logout' : '/logout')
            ->assertRedirect(route(config('auth.multi_guard') ? 'admin.login' : 'login'))
            ->assertSessionMissing(GuardSessionState::key('view_as', config('auth.multi_guard') ? 'admin' : null));
        $this->assertGuest(config('auth.multi_guard') ? 'admin' : null);

        $customer = $this->user('user');
        $this->withSession(['view_as' => 'staff'])->post('/login', [
            'username' => $customer->username,
            'password' => 'password',
        ])->assertRedirect('/my-dashboard')
            ->assertSessionMissing(GuardSessionState::key('view_as', config('auth.multi_guard') ? 'customer' : null));

        $admin = $this->user('admin');
        $this->signIn($admin, ['view_as' => 'owner']);
        $admin->forceFill(['role' => 'owner', 'access_version' => 2])->save();
        $this->get(config('auth.multi_guard') ? '/dashboard' : '/owner/profile')
            ->assertRedirect(route(config('auth.multi_guard') ? 'admin.login' : 'login'))
            ->assertSessionMissing(GuardSessionState::key('view_as', config('auth.multi_guard') ? 'admin' : null));
    }

    public function test_customer_view_as_persists_active_switcher_and_banner_across_all_customer_pages(): void
    {
        $admin = $this->user('admin');
        $customerPages = [
            '/user/dashboard',
            '/my-dashboard',
            '/whats-new',
            '/book',
            '/my-bookings',
            '/profile',
            '/notifications',
            '/notifications/announcements',
            '/my-membership',
            '/feedback',
            '/lumi',
        ];

        $this->signIn($admin, ['view_as' => 'customer']);
        foreach ($customerPages as $path) {
            $response = $this->get($path)->assertOk();
            $html = $response->getContent();
            $response->assertSee('data-switch-access', false)
                ->assertSee('<small>Viewing as Customer</small>', false)
                ->assertSee('<strong>Viewing as Customer</strong>', false)
                ->assertSee('Return to Admin');
            $this->assertMatchesRegularExpression('/name="role"\s+value="customer"\s+aria-current="true"/', $html, $path);
            $this->assertDoesNotMatchRegularExpression('/name="role"\s+value="admin"\s+aria-current="true"/', $html, $path);
        }

        $customer = $this->user('user');
        $this->signIn($customer);
        foreach ($customerPages as $path) {
            $this->get($path)->assertOk()
                ->assertDontSee('data-switch-access')
                ->assertDontSee('view-as-banner');
        }

        $this->signIn($admin, ['view_as' => 'owner']);
        $ownerHtml = $this->get('/owner/dashboard')->assertOk()
            ->assertSee('<small>Viewing as Owner</small>', false)
            ->assertSee('<strong>Viewing as Owner</strong>', false)
            ->getContent();
        $this->assertMatchesRegularExpression('/name="role"\s+value="owner"\s+aria-current="true"/', $ownerHtml);

        $this->signIn($admin, ['view_as' => 'staff']);
        $staffHtml = $this->get('/staff/dashboard')->assertOk()
            ->assertSee('<small>Viewing as Staff</small>', false)
            ->assertSee('<strong>Viewing as Staff</strong>', false)
            ->getContent();
        $this->assertMatchesRegularExpression('/name="role"\s+value="staff"\s+aria-current="true"/', $staffHtml);
    }

    public function test_real_login_and_switch_to_customer_persists_across_sidebar_routes_with_multi_guard_on(): void
    {
        config(['auth.multi_guard' => true]);
        $google2fa = new \PragmaRX\Google2FA\Google2FA();
        $secret = $google2fa->generateSecretKey();
        $admin = $this->user('admin', ['name' => 'AdminLaneTester', 'mfa_enabled' => true, 'mfa_secret' => $secret]);
        $customer = $this->user('user', ['name' => 'CustomerLaneTester']);

        // Also sign in a customer account first (multi-guard browser session with an existing customer lane).
        $this->postJson('/login', [
            'username' => $customer->username,
            'password' => 'password',
        ])->assertOk();

        // Log in as admin through the real login + MFA flow, then switch to Customer.
        $this->postJson('/login', [
            'username' => $admin->username,
            'password' => 'password',
        ])->assertOk()->assertJsonPath('mfa_required', true);

        $this->postJson('/admin/mfa/verify', [
            'code' => $google2fa->getCurrentOtp($secret),
        ])->assertOk()->assertJsonPath('redirect', '/dashboard');

        $switchResponse = $this->followingRedirects()->post('/switch-access', ['role' => 'customer']);
        $switchResponse->assertOk()
            ->assertSee('data-switch-access', false)
            ->assertSee('Viewing as Customer');

        foreach (['/my-dashboard', '/whats-new', '/book', '/my-bookings', '/profile', '/notifications', '/notifications/announcements', '/my-membership', '/feedback'] as $path) {
            $page = $this->followingRedirects()->get($path)->assertOk();
            $page->assertSee('data-switch-access', false)
                ->assertSee('<small>Viewing as Customer</small>', false)
                ->assertSee('<strong>Viewing as Customer</strong>', false)
                ->assertSee($admin->name)
                ->assertDontSee($customer->name);
        }

        // After Return to Admin, view_as_admin is cleared and the customer guard behaves normally again.
        $this->post('/switch-access/reset')
            ->assertRedirect('/dashboard')
            ->assertSessionMissing(GuardSessionState::key('view_as', 'admin'));

        $customerPage = $this->get('/my-dashboard')->assertOk();
        $customerPage->assertSee($customer->name)
            ->assertDontSee($admin->name)
            ->assertDontSee('data-switch-access')
            ->assertDontSee('view-as-banner');

        // A customer with only a customer guard session never reaches privileged dashboards or sees switcher.
        $onlyCustomer = $this->user('user');
        $this->signIn($onlyCustomer);
        $this->get('/my-dashboard')->assertOk()->assertDontSee('data-switch-access')->assertDontSee('view-as-banner');
        $this->get('/dashboard')->assertRedirect('/admin/login');
        $this->get('/owner/dashboard')->assertRedirect('/owner/login');
        $this->get('/staff/dashboard')->assertRedirect('/staff/login');

        // A non-elevated account cannot use a forged view_as_admin session value to gain admin access or see switcher.
        $this->actingAs($onlyCustomer, 'customer')->withSession([
            GuardSessionState::key('access_version_user_id', 'customer') => $onlyCustomer->user_id,
            GuardSessionState::key('access_version', 'customer') => (int) $onlyCustomer->access_version,
            GuardSessionState::key('view_as', 'admin') => 'customer',
        ]);
        $this->get('/my-dashboard')->assertOk()
            ->assertDontSee('data-switch-access')
            ->assertDontSee('view-as-banner');
        $this->get('/dashboard')->assertRedirect('/admin/login');

        $staff = $this->user('staff');
        $this->signIn($staff, [GuardSessionState::key('view_as', 'admin') => 'customer']);
        $this->get('/staff/dashboard')->assertOk()
            ->assertDontSee('data-switch-access')
            ->assertDontSee('view-as-banner');
        $this->get('/dashboard')->assertRedirect('/admin/login');
    }

    public function test_real_login_and_switch_to_customer_persists_across_sidebar_routes_with_multi_guard_off(): void
    {
        config(['auth.multi_guard' => false]);
        Auth::shouldUse('web');
        $google2fa = new \PragmaRX\Google2FA\Google2FA();
        $secret = $google2fa->generateSecretKey();
        $admin = $this->user('admin', ['name' => 'AdminSingleGuard', 'mfa_enabled' => true, 'mfa_secret' => $secret]);

        $this->postJson('/login', [
            'username' => $admin->username,
            'password' => 'password',
        ])->assertOk()->assertJsonPath('mfa_required', true);

        $this->postJson('/mfa/verify', [
            'code' => $google2fa->getCurrentOtp($secret),
        ])->assertOk();

        $switchResponse = $this->followingRedirects()->post('/switch-access', ['role' => 'customer']);
        $switchResponse->assertOk()
            ->assertSee('data-switch-access', false)
            ->assertSee('Viewing as Customer');

        foreach (['/my-dashboard', '/whats-new', '/book', '/my-bookings', '/profile', '/notifications', '/notifications/announcements', '/my-membership', '/feedback'] as $path) {
            $page = $this->followingRedirects()->get($path)->assertOk();
            $page->assertSee('data-switch-access', false)
                ->assertSee('<small>Viewing as Customer</small>', false)
                ->assertSee('<strong>Viewing as Customer</strong>', false)
                ->assertSee($admin->name);
        }

        $this->post('/switch-access/reset')
            ->assertRedirect('/admin/dashboard')
            ->assertSessionMissing('view_as');
    }

    private function signIn(User $user, array $extra = []): self
    {
        return $this->actingAs($user)->withSession([
            'access_version_user_id' => $user->user_id,
            'access_version' => (int) $user->access_version,
            'mfa_passed_at' => now()->timestamp,
            'mfa_passed_user_id' => $user->user_id,
            ...$extra,
        ]);
    }

    private function user(string $role, array $attributes = []): User
    {
        static $sequence = 0;
        $sequence++;

        return User::create(array_merge([
            'username' => "view-as-{$role}-{$sequence}",
            'name' => ucfirst($role).' View As',
            'email' => "view-as-{$role}-{$sequence}@example.test",
            'password' => 'password',
            'role' => $role,
            'permissions' => $role === 'staff' ? ['bookings.view', 'customers.view'] : null,
            'access_version' => 1,
        ], $attributes));
    }

    private function signInWithoutMfa(User $user, array $extra = []): self
    {
        $guard = config('auth.multi_guard') ? ($user->role === 'user' ? 'customer' : $user->role) : null;

        return $this->actingAs($user)->withSession([
            GuardSessionState::key('access_version_user_id', $guard) => $user->user_id,
            GuardSessionState::key('access_version', $guard) => (int) $user->access_version,
            ...$extra,
        ]);
    }
}

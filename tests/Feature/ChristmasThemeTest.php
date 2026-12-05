<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\BusinessSetting;
use App\Models\Court;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ChristmasThemeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        BusinessSetting::forgetCache();
    }

    public function test_theme_is_server_rendered_only_on_landing_login_and_register_when_enabled(): void
    {
        $this->setThemeEnabled(false);

        foreach (['/', '/login', '/register'] as $path) {
            $response = $this->get($path)->assertOk();
            $response->assertDontSee('christmas-theme.css')
                ->assertDontSee('christmas-theme.js')
                ->assertDontSee('christmas-garland-band.png')
                ->assertDontSee('data-christmas-snow-panel')
                ->assertDontSee('christmas-panel-snow')
                ->assertDontSee('christmas-theme"', false);
        }

        $this->setThemeEnabled(true);
        Court::create([
            'name' => 'Christmas Theme Snow Court',
            'width' => 10,
            'length' => 20,
            'hourly_rate' => 100,
            'status' => 'active',
        ]);

        $landing = $this->get('/')->assertOk();
        $landing->assertSee('class="guest-landing-page christmas-theme"', false)
            ->assertSee('christmas-theme.css')
            ->assertSee('christmas-theme.js')
            ->assertSee('christmas-garland-band.png')
            ->assertSee('alt=""', false);
        $this->assertSame(10, substr_count($landing->getContent(), 'data-christmas-snow-panel='));

        foreach (['/login' => 'auth-page', '/register' => 'auth-page'] as $path => $bodyClass) {
            $response = $this->get($path)->assertOk();
            $response->assertSee('class="'.$bodyClass.' christmas-theme"', false)
                ->assertSee('christmas-theme.css')
                ->assertSee('christmas-theme.js')
                ->assertSee('christmas-garland-band.png')
                ->assertSee('data-christmas-snow-panel="auth"', false);
            $this->assertSame(1, substr_count($response->getContent(), 'data-christmas-snow-panel='));
        }
    }

    public function test_only_the_two_requested_parols_render_on_the_three_enabled_pages(): void
    {
        foreach (['/', '/login', '/register'] as $path) {
            $this->setThemeEnabled(false);
            $html = $this->get($path)->assertOk()->getContent();
            $this->assertStringNotContainsString('christmas-decoration-layer', $html);
            $this->assertSame(0, substr_count($html, 'christmas-hanger--parol christmas-hanger--parol-'));

            $this->setThemeEnabled(true);
            $html = $this->get($path)->assertOk()->getContent();
            $this->assertSame(2, substr_count($html, 'christmas-hanger--parol christmas-hanger--parol-'));
            $this->assertStringContainsString('parol_01_red_rosette.png', $html);
            $this->assertStringContainsString('parol_04_sun_star.png', $html);
            $this->assertStringNotContainsString('parol_02_blue_star.png', $html);
            $this->assertStringNotContainsString('parol_03_round_yellow.png', $html);
        }
    }

    public function test_enabled_theme_does_not_leak_to_guest_payment_mfa_or_dashboards(): void
    {
        $this->setThemeEnabled(true);
        BusinessSetting::current()->update([
            'open_hour' => 8,
            'close_hour' => 7,
            'step_minutes' => 30,
            'closed_weekdays' => [],
        ]);

        $court = Court::create([
            'name' => 'Christmas Theme Court',
            'width' => 10,
            'length' => 20,
            'hourly_rate' => 100,
            'status' => 'active',
        ]);
        $date = now()->addDay()->toDateString();

        $payment = $this->get(route('guest.book.payment', [
            'court_id' => $court->id,
            'date' => $date,
            'slots' => [$date.' 06:00', $date.' 06:30'],
        ]))->assertOk();
        $this->assertThemeMarkupAbsent($payment->getContent());

        $customer = $this->user('user');
        $this->signIn($customer);
        $setup = $this->get(role_route('customer.mfa.setup'))->assertOk();
        $this->assertThemeMarkupAbsent($setup->getContent());
        $challenge = $this->get(role_route('customer.mfa.challenge'))->assertOk();
        $this->assertThemeMarkupAbsent($challenge->getContent());
        $dashboard = $this->get('/my-dashboard')->assertOk();
        $this->assertThemeMarkupAbsent($dashboard->getContent());

        $admin = $this->user('admin');
        $this->signIn($admin);
        $dashboard = $this->get('/dashboard')->assertOk();
        $this->assertThemeMarkupAbsent($dashboard->getContent());
    }

    public function test_owner_and_admin_can_toggle_theme_and_log_each_change_with_cache_invalidation(): void
    {
        foreach (['admin', 'owner'] as $role) {
            $user = $this->user($role);
            $enabledRoute = 'configuration.christmas-theme.update';
            $configurationRoute = $role === 'owner'
                ? 'owner.configuration'
                : 'admin.configuration.index';
            $configurationPath = $role === 'owner'
                ? '/owner/configuration'
                : '/admin/configuration';

            $this->signIn($user)->get($configurationPath)->assertOk()
                ->assertSee('Christmas theme')
                ->assertSee('role="switch"', false);
            BusinessSetting::current();
            $this->assertTrue(Cache::has('business_settings.current'));

            $this->put(route($enabledRoute), ['enabled' => '1'])
                ->assertRedirect(route($configurationRoute));

            $this->assertFalse(Cache::has('business_settings.current'));
            $this->assertDatabaseHas('activity_logs', [
                'user_id' => $user->user_id,
                'action' => 'configuration.christmas_theme_updated',
                'description' => $user->name.' turned the Christmas theme on.',
            ]);
            $this->get('/')->assertOk()
                ->assertSee('class="guest-landing-page christmas-theme"', false);

            $this->put(route($enabledRoute), ['enabled' => '0'])
                ->assertRedirect(route($configurationRoute));
            $this->assertDatabaseHas('activity_logs', [
                'user_id' => $user->user_id,
                'action' => 'configuration.christmas_theme_updated',
                'description' => $user->name.' turned the Christmas theme off.',
            ]);
        }

        $this->assertSame(4, ActivityLog::query()
            ->where('action', 'configuration.christmas_theme_updated')
            ->count());
    }

    public function test_staff_and_customers_cannot_call_the_shared_theme_toggle_endpoint(): void
    {
        foreach (['staff', 'user'] as $role) {
            $user = $this->user($role);
            $this->signIn($user);

            $this->put(route('configuration.christmas-theme.update'), ['enabled' => '1'])
                ->assertForbidden();
        }

        $this->assertFalse((bool) BusinessSetting::current()->christmas_theme_enabled);
        $this->assertSame(0, ActivityLog::query()
            ->where('action', 'configuration.christmas_theme_updated')
            ->count());
    }

    public function test_toggle_validates_boolean_input_and_only_logs_actual_changes(): void
    {
        $admin = $this->user('admin');
        $this->signIn($admin);

        $this->put(route('configuration.christmas-theme.update'), ['enabled' => 'invalid'])
            ->assertSessionHasErrors('enabled');
        $this->put(route('configuration.christmas-theme.update'), ['enabled' => '0'])
            ->assertRedirect(route('admin.configuration.index'));

        $this->assertSame(0, ActivityLog::query()
            ->where('action', 'configuration.christmas_theme_updated')
            ->count());
    }

    public function test_theme_migration_adds_a_non_nullable_off_by_default_column_and_rolls_back_cleanly(): void
    {
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertTrue(Schema::hasColumn('business_settings', 'christmas_theme_enabled'));

        $migration = require database_path('migrations/2026_12_05_050000_add_christmas_theme_enabled_to_business_settings.php');
        $migration->down();

        $this->assertFalse(Schema::hasColumn('business_settings', 'christmas_theme_enabled'));
        $this->assertTrue(Schema::hasColumn('business_settings', 'open_hour'));

        $migration->up();

        $this->assertTrue(Schema::hasColumn('business_settings', 'christmas_theme_enabled'));
        $column = collect(DB::select("PRAGMA table_info('business_settings')"))
            ->firstWhere('name', 'christmas_theme_enabled');
        $this->assertNotNull($column);
        $this->assertSame(1, (int) $column->notnull);
        $this->assertSame('0', trim((string) $column->dflt_value, "'"));
        $this->assertFalse((bool) DB::table('business_settings')->value('christmas_theme_enabled'));
    }

    private function setThemeEnabled(bool $enabled): void
    {
        BusinessSetting::current()->update(['christmas_theme_enabled' => $enabled]);
    }

    private function assertThemeMarkupAbsent(string $html): void
    {
        $this->assertStringNotContainsString('christmas-theme.css', $html);
        $this->assertStringNotContainsString('christmas-theme.js', $html);
        $this->assertStringNotContainsString('christmas-theme"', $html);
        $this->assertStringNotContainsString('christmas-garland-band.png', $html);
        $this->assertStringNotContainsString('data-christmas-snow-panel', $html);
        $this->assertStringNotContainsString('christmas-panel-snow', $html);
    }

    private function user(string $role): User
    {
        static $sequence = 0;
        $sequence++;

        return User::create([
            'username' => "christmas-theme-{$role}-{$sequence}",
            'name' => ucfirst($role).' Theme Tester',
            'email' => "christmas-theme-{$role}-{$sequence}@example.test",
            'password' => 'password',
            'role' => $role,
        ]);
    }

    private function signIn(User $user): self
    {
        return $this->actingAs($user)->withSession([
            'access_version_user_id' => $user->user_id,
            'access_version' => 1,
            'mfa_passed_at' => now()->timestamp,
            'mfa_passed_user_id' => $user->user_id,
        ]);
    }
}

<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class DashboardSidebarBreakpointAndIconsTest extends TestCase
{
    use RefreshDatabase;

    public function test_shared_breakpoint_matches_between_css_and_js_and_removes_stale_801px_check(): void
    {
        $css = file_get_contents(public_path('css/shared/dashboard-shell.css'));
        $js = file_get_contents(public_path('js/shared/dashboard-shell.js'));

        $this->assertNotFalse($css);
        $this->assertNotFalse($js);

        $this->assertSame(1, preg_match('/--dashboard-mobile-breakpoint:\s*(\d+)px\s*;/', $css, $varMatch));
        $this->assertSame(1, preg_match('/@media\s*\(max-width:\s*(\d+)px\)\s*\{[^}]*html\.admin-layout-shell/s', $css, $mediaMatch));
        $this->assertSame($varMatch[1], $mediaMatch[1]);

        $this->assertStringContainsString('--dashboard-mobile-breakpoint', $js);
        $this->assertStringNotContainsString('801px', $js);
        $this->assertStringContainsString('transform-origin: center;', $css);
    }

    public function test_new_collapse_and_switch_role_icons_are_rendered_without_old_icons_for_all_role_layouts(): void
    {
        $admin = $this->createUser('admin');
        $owner = $this->createUser('owner');
        $staff = $this->createUser('staff');
        $customer = $this->createUser('user');

        $roleCases = [
            ['user' => $admin, 'guard' => 'admin', 'url' => route('admin.dashboard'), 'expectsSwitch' => true],
            ['user' => $owner, 'guard' => 'owner', 'url' => route('owner.dashboard'), 'expectsSwitch' => false],
            ['user' => $staff, 'guard' => 'staff', 'url' => route('staff.dashboard'), 'expectsSwitch' => false],
            ['user' => $customer, 'guard' => 'customer', 'url' => route('user.dashboard'), 'expectsSwitch' => false],
        ];

        foreach ($roleCases as $case) {
            $html = $this->actAsRole($case['user'], $case['guard'])
                ->get($case['url'])
                ->assertOk()
                ->getContent();

            $this->assertIcons($html, $case['expectsSwitch'], $case['guard']);
        }

        foreach (['owner' => route('owner.dashboard'), 'staff' => route('staff.dashboard'), 'customer' => route('user.dashboard')] as $viewAs => $url) {
            $viewAsHtml = $this->actAsRole($admin, 'admin')
                ->withSession(['view_as_admin' => $viewAs])
                ->get($url)
                ->assertOk()
                ->getContent();

            $this->assertIcons($viewAsHtml, true, "admin_view_as_{$viewAs}");
        }
    }

    private function assertIcons(string $html, bool $expectsSwitchIcon, string $label): void
    {
        // Old collapse and switch-access icons must not exist.
        $this->assertStringNotContainsString('M5 12h14m-6-6 6 6-6 6', $html, "Old collapse icon left in {$label}");
        $this->assertStringNotContainsString('M19 12H5m6 6-6-6 6-6', $html, "Old expand icon left in {$label}");
        $this->assertStringNotContainsString('M9 3v18', $html, "Old user collapse icon left in {$label}");
        $this->assertStringNotContainsString('M4 7h10a4 4 0 0 1 4 4v1', $html, "Old switch icon left in {$label}");

        // New collapse icon must exist with fill="currentColor".
        $this->assertStringContainsString('<path d="M11 3h2v18h-2z"></path><path d="M2 8.01v7.98c0 .43.49.67.82.39L8 12 2.82 7.62c-.33-.28-.82-.04-.82.39Z"></path><path d="M21.18 7.62 16 12l5.18 4.38c.33.28.82.04.82-.39V8.01c0-.43-.49-.67-.82-.39Z"></path>', $html, "New collapse icon missing in {$label}");
        $this->assertSame(1, preg_match('/data-(?:admin-)?sidebar-icon="collapse"[^>]*fill="currentColor"/', $html), "Collapse icon missing fill=currentColor in {$label}");

        if ($expectsSwitchIcon) {
            $this->assertStringContainsString('<path d="m18.77 16.27 1.69 1.07A9.97 9.97 0 0 0 22 12h-2c0 1.52-.43 2.99-1.23 4.27"></path>', $html, "New switch-access icon missing in {$label}");
            $this->assertSame(1, preg_match('/class="switch-access-icon"[^>]*fill="currentColor"/', $html), "Switch icon missing class/currentColor in {$label}");
        }
    }

    private function createUser(string $role): User
    {
        return User::query()->create([
            'username' => "{$role}-sidebar-".uniqid(),
            'name' => ucfirst($role).' Sidebar User',
            'email' => "{$role}-sidebar-".uniqid().'@example.test',
            'password' => 'password',
            'role' => $role,
        ]);
    }

    private function actAsRole(User $user, string $roleGuard): self
    {
        $guard = config('auth.multi_guard') ? $roleGuard : 'web';
        Auth::shouldUse($guard);
        $suffix = config('auth.multi_guard') ? '_'.$guard : '';

        return $this->actingAs($user, $guard)->withSession([
            'access_version_user_id'.$suffix => $user->user_id,
            'access_version'.$suffix => 1,
            'mfa_passed_at'.$suffix => now()->timestamp,
            'mfa_passed_user_id'.$suffix => $user->user_id,
        ]);
    }
}

<?php

namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\Notification;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\UsesMultiGuardEnvironment;
use Tests\TestCase;

class AnnouncementSystemTest extends TestCase
{
    use RefreshDatabase;
    use UsesMultiGuardEnvironment;

    private static int $sequence = 0;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Auth::shouldUse('web');
        parent::tearDown();
    }

    private function user(string $role): User
    {
        self::$sequence++;

        return User::create([
            'username' => "announcement-{$role}-".self::$sequence,
            'name' => ucfirst($role).' Announcement Test',
            'email' => "announcement-{$role}-".self::$sequence.'@example.test',
            'password' => 'password',
            'role' => $role,
            'access_version' => 1,
        ]);
    }

    private function signInAsRole(User $user): self
    {
        $guard = config('auth.multi_guard')
            ? match ($user->role) {
                'owner' => 'owner',
                'admin' => 'admin',
                'staff' => 'staff',
                default => 'customer',
            }
        : 'web';

        $session = $guard === 'web'
            ? [
                'access_version_user_id' => $user->user_id,
                'access_version' => $user->access_version,
                'mfa_passed_at' => now()->timestamp,
                'mfa_passed_user_id' => $user->user_id,
            ]
            : [
                "access_version_user_id_{$guard}" => $user->user_id,
                "access_version_{$guard}" => $user->access_version,
                "mfa_passed_at_{$guard}" => now()->timestamp,
                "mfa_passed_user_id_{$guard}" => $user->user_id,
            ];

        return $this->actingAs($user, $guard)->withSession($session);
    }

    private function absolutePayload(array $overrides = []): array
    {
        return array_merge([
            'title' => 'Court hours update',
            'body' => 'Courts close early this Friday.',
            'type' => 'absolute',
            'icon' => 'calendar',
            'start_date' => '2026-12-03',
            'end_date' => '2026-12-10',
            'is_active' => true,
        ], $overrides);
    }

    public function test_admin_and_owner_can_create_and_toggle_absolute_announcements(): void
    {
        $notificationCount = 0;
        foreach (['admin', 'owner'] as $role) {
            $actor = $this->user($role);
            $customer = $this->user('user');
            $prefix = $role === 'owner' ? 'owner' : 'admin';

            $created = $this->signInAsRole($actor)
                ->postJson(route($prefix.'.announcements.store'), $this->absolutePayload([
                    'title' => "{$role} announcement",
                ]))
                ->assertOk()
                ->assertJsonPath('announcement.type', 'absolute')
                ->assertJsonPath('announcement.icon', 'calendar');

            $announcement = Announcement::query()->findOrFail($created->json('announcement.id'));
            self::assertSame($role.' announcement', $announcement->title);
            self::assertSame('2026-12-03', $announcement->start_date->toDateString());
            self::assertSame('2026-12-10', $announcement->end_date->toDateString());
            self::assertTrue($announcement->is_active);
            $notificationCount += User::query()->count();
            self::assertSame($notificationCount, Notification::query()->where('type', Notification::TYPE_ANNOUNCEMENT)->count());
            self::assertDatabaseHas('notifications', [
                'user_id' => $customer->user_id,
                'title' => "{$role} announcement",
                'type' => Notification::TYPE_ANNOUNCEMENT,
            ]);

            $this->patchJson(route($prefix.'.announcements.active', $announcement), ['is_active' => false])
                ->assertOk()
                ->assertJsonPath('is_active', false);
            self::assertFalse($announcement->fresh()->is_active);

            $this->deleteJson(route($prefix.'.announcements.destroy', $announcement))
                ->assertOk();
            self::assertDatabaseMissing('announcements', ['id' => $announcement->id]);
            self::assertSame($notificationCount, Notification::query()->where('type', Notification::TYPE_ANNOUNCEMENT)->count());
        }
    }

    public function test_minimal_announcement_keeps_legacy_payload_and_bell_fanout(): void
    {
        $admin = $this->user('admin');
        $owner = $this->user('owner');
        $staff = $this->user('staff');
        $customer = $this->user('user');

        $response = $this->signInAsRole($admin)->postJson(route('admin.announcements.store'), [
            'title' => 'Court closed',
            'body' => 'The courts are closed tomorrow.',
        ])->assertOk()->assertJsonPath('announcement.type', 'minimal');

        $announcement = Announcement::query()->findOrFail($response->json('announcement.id'));
        self::assertNull($announcement->icon);
        self::assertNull($announcement->start_date);
        self::assertNull($announcement->end_date);
        self::assertTrue($announcement->is_active);
        self::assertSame(4, Notification::query()->where('type', Notification::TYPE_ANNOUNCEMENT)->count());

        foreach ([$owner, $staff, $customer] as $recipient) {
            self::assertDatabaseHas('notifications', [
                'user_id' => $recipient->user_id,
                'title' => 'Court closed',
            ]);
        }
    }

    public function test_legacy_rows_default_to_minimal_and_active(): void
    {
        DB::table('announcements')->insert([
            'title' => 'Legacy announcement',
            'body' => 'Existing message.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $announcement = Announcement::query()->firstOrFail();
        self::assertSame('minimal', $announcement->type);
        self::assertNull($announcement->icon);
        self::assertNull($announcement->start_date);
        self::assertNull($announcement->end_date);
        self::assertTrue($announcement->is_active);
    }

    public function test_invalid_icon_or_reversed_schedule_is_rejected_without_fanout(): void
    {
        $owner = $this->user('owner');
        $this->user('user');

        $this->signInAsRole($owner)
            ->postJson(route('owner.announcements.store'), $this->absolutePayload(['icon' => 'arbitrary-svg']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['icon']);

        $missingIcon = $this->absolutePayload();
        unset($missingIcon['icon']);
        $this->postJson(route('owner.announcements.store'), $missingIcon)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['icon']);

        $this->postJson(route('owner.announcements.store'), $this->absolutePayload([
            'start_date' => '2026-12-11',
            'end_date' => '2026-12-10',
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['end_date']);

        self::assertDatabaseCount('announcements', 0);
        self::assertDatabaseCount('notifications', 0);
    }

    public function test_staff_and_customers_cannot_manage_announcements(): void
    {
        $staff = $this->user('staff');
        $customer = $this->user('user');
        $announcement = Announcement::create($this->absolutePayload());

        foreach ([$staff, $customer] as $actor) {
            $this->signInAsRole($actor)
                ->postJson(route('admin.announcements.store'), $this->absolutePayload())
                ->assertStatus(config('auth.multi_guard') ? 401 : 403);
        }

        $this->signInAsRole($staff)
            ->patchJson(route('owner.announcements.active', $announcement), ['is_active' => false])
            ->assertStatus(config('auth.multi_guard') ? 401 : 403);

        self::assertTrue($announcement->fresh()->is_active);
        self::assertDatabaseCount('notifications', 0);
    }

    public function test_admin_and_owner_pages_render_their_own_write_routes(): void
    {
        foreach (['admin', 'owner'] as $role) {
            $actor = $this->user($role);
            $prefix = $role === 'owner' ? 'owner' : 'admin';
            $indexRoute = $role === 'owner' ? 'owner.announcements' : 'admin.announcements.index';
            $announcement = Announcement::create($this->absolutePayload());

            $page = $this->signInAsRole($actor)->get(route($indexRoute))->assertOk();
            $page->assertSee('data-store-url="'.route($prefix.'.announcements.store').'"', false)
                ->assertSee('announcement-active-toggle')
                ->assertSee('data-toggle-url="'.route($prefix.'.announcements.active', $announcement).'"', false)
                ->assertSee('Absolute (dashboard ad)')
                ->assertSee('announcementIcon')
                ->assertDontSee('<select id="announcementIcon"', false)
                ->assertSee('role="radiogroup"', false)
                ->assertSee('type="radio"', false)
                ->assertSee('name="icon"', false)
                ->assertSee('href="#ci-calendar"', false)
                ->assertSee('aria-label="Absolute: Calendar"', false)
                ->assertSee('announcementStartDate')
                ->assertSee('announcementEndDate');

            foreach (Announcement::ICON_KEYS as $iconKey) {
                $page->assertSee('id="announcementIcon-'.$iconKey.'"', false)
                    ->assertSee('value="'.$iconKey.'"', false)
                    ->assertSee('href="#ci-'.$iconKey.'"', false);
            }

            self::assertSame(
                count(Announcement::ICON_KEYS),
                substr_count($page->getContent(), 'class="announcement-icon-radio"'),
            );
        }
    }

    public function test_selected_radio_icon_key_is_accepted_and_stored(): void
    {
        $admin = $this->user('admin');
        $this->signInAsRole($admin);

        $this->get(route('admin.announcements.index'))
            ->assertOk()
            ->assertSee('name="icon"', false)
            ->assertSee('value="wallet"', false);

        $this->post(route('admin.announcements.store'), $this->absolutePayload(['icon' => 'wallet']))
            ->assertRedirect(route('admin.announcements.index'));

        self::assertDatabaseHas('announcements', [
            'type' => 'absolute',
            'icon' => 'wallet',
        ]);
    }

    public function test_dashboard_shows_only_current_active_absolutes_and_no_empty_slot(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 16:00:00', 'Asia/Manila'));
        $customer = $this->user('user');

        Announcement::create($this->absolutePayload([
            'title' => 'Current ad',
            'body' => '<script>alert(1)</script>Full customer text.',
            'end_date' => '2026-12-03',
        ]));
        Announcement::create($this->absolutePayload([
            'title' => 'Second current ad',
            'body' => 'Second full message.',
            'end_date' => '2026-12-03',
        ]));
        Announcement::create($this->absolutePayload([
            'title' => 'Future ad',
            'start_date' => '2026-12-04',
        ]));
        Announcement::create($this->absolutePayload([
            'title' => 'Expired ad',
            'start_date' => '2026-11-20',
            'end_date' => '2026-12-02',
        ]));
        Announcement::create($this->absolutePayload([
            'title' => 'Inactive ad',
            'is_active' => false,
        ]));
        Announcement::create([
            'title' => 'Minimal announcement',
            'body' => 'Bell only.',
        ]);
        Announcement::create($this->absolutePayload([
            'title' => 'Invalid icon ad',
            'icon' => 'not-in-sprite',
        ]));

        $dashboard = $this->signInAsRole($customer)->get(route('user.dashboard'))->assertOk();
        $dashboard->assertSee('Current ad')
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;Full customer text.', false)
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertDontSee('Future ad')
            ->assertDontSee('Expired ad')
            ->assertDontSee('Inactive ad')
            ->assertDontSee('Minimal announcement')
            ->assertDontSee('Invalid icon ad')
            ->assertSee('absolute-announcement-card', false)
            ->assertSee('aria-roledescription="carousel"', false)
            ->assertSee('data-announcement-autoplay="5000"', false)
            ->assertSee('data-announcement-dot', false)
            ->assertSee('aria-label="Show announcement 1 of 2"', false)
            ->assertSee('aria-current="true"', false)
            ->assertDontSee('Pause')
            ->assertDontSee('data-announcement-previous', false)
            ->assertDontSee('data-announcement-next', false)
            ->assertDontSee('data-announcement-pause', false)
            ->assertDontSee('data-announcement-count', false)
            ->assertDontSee('data-announcement-close', false)
            ->assertSee('Second current ad');
        self::assertSame(2, substr_count($dashboard->getContent(), 'data-announcement-dot'));
    }

    public function test_dashboard_has_no_announcement_placeholder_when_no_absolute_is_active(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 16:00:00', 'Asia/Manila'));
        $customer = $this->user('user');
        Announcement::create($this->absolutePayload([
            'title' => 'Not active yet',
            'start_date' => '2026-12-04',
        ]));

        $dashboard = $this->signInAsRole($customer)->get(route('user.dashboard'))->assertOk();
        $dashboard->assertSee('My Credits')
            ->assertDontSee('absolute-announcement-card')
            ->assertDontSee('Not active yet');
    }

    public function test_single_dashboard_announcement_has_no_carousel_controls_or_behavior(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 16:00:00', 'Asia/Manila'));
        $customer = $this->user('user');
        Announcement::create($this->absolutePayload(['title' => 'Only current ad']));

        $dashboard = $this->signInAsRole($customer)->get(route('user.dashboard'))->assertOk();
        $dashboard->assertSee('Only current ad')
            ->assertSee('absolute-announcement-card', false)
            ->assertDontSee('data-announcement-carousel', false)
            ->assertDontSee('data-announcement-slide', false)
            ->assertDontSee('data-announcement-dot', false)
            ->assertDontSee('data-announcement-autoplay', false)
            ->assertDontSee('data-announcement-previous', false)
            ->assertDontSee('data-announcement-next', false)
            ->assertDontSee('data-announcement-pause', false)
            ->assertDontSee('data-announcement-count', false)
            ->assertDontSee('data-announcement-close', false)
            ->assertDontSee('Pause');
    }

    public function test_customer_announcements_page_lists_announcement_notifications_only(): void
    {
        $customer = $this->user('user');
        $announcement = Notification::create([
            'user_id' => $customer->user_id,
            'type' => Notification::TYPE_ANNOUNCEMENT,
            'title' => 'Full announcement title',
            'body' => 'Full announcement message without dashboard clamping.',
        ]);
        $bookingNotification = Notification::create([
            'user_id' => $customer->user_id,
            'type' => 'booking_status',
            'title' => 'Booking update',
            'body' => 'Your booking is confirmed.',
        ]);

        $page = $this->signInAsRole($customer)->get(route('user.announcements.index'))->assertOk();
        $page->assertSee('Full announcement title')
            ->assertSee('Full announcement message without dashboard clamping.')
            ->assertSee('Announcements')
            ->assertDontSee('Booking update')
            ->assertSee('action="'.route('user.announcements.mark-all-read').'"', false);

        $this->post(route('user.announcements.mark-all-read'))
            ->assertRedirect(route('user.announcements.index'));
        self::assertNotNull($announcement->fresh()->read_at);
        self::assertNull($bookingNotification->fresh()->read_at);
    }

    public function test_only_customers_can_open_the_customer_announcements_page(): void
    {
        $staff = $this->user('staff');

        $response = $this->signInAsRole($staff)->get(route('user.announcements.index'));

        if (config('auth.multi_guard')) {
            $response->assertRedirect(route('login'));
        } else {
            $response->assertForbidden();
        }
    }
}

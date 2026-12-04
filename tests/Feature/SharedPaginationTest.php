<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Announcement;
use App\Models\Booking;
use App\Models\Court;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SharedPaginationTest extends TestCase
{
    use RefreshDatabase;

    private static int $sequence = 0;

    private function user(string $role): User
    {
        self::$sequence++;

        return User::create([
            'username' => "pagination-{$role}-".self::$sequence,
            'name' => ucfirst($role).' Pagination Test',
            'email' => "pagination-{$role}-".self::$sequence.'@example.test',
            'password' => 'password',
            'role' => $role,
            'permissions' => $role === 'staff' ? ['activity_logs.view'] : null,
            'access_version' => 1,
        ]);
    }

    private function signInAs(User $user): self
    {
        $guard = config('auth.multi_guard')
            ? match ($user->role) {
                'owner' => 'owner',
                'admin' => 'admin',
                'staff' => 'staff',
                default => 'customer',
            }
        : 'web';

        return $this->actingAs($user, $guard)->withSession([
            'access_version_user_id' => $user->user_id,
            'access_version' => $user->access_version,
            'mfa_passed_at' => now()->timestamp,
            'mfa_passed_user_id' => $user->user_id,
        ]);
    }

    private function createActivityLogs(int $count, string $actorName, ?Booking $booking = null): void
    {
        for ($index = 0; $index < $count; $index++) {
            $timestamp = now()->subMinutes($index);
            $log = ActivityLog::create([
                'user_name' => $actorName,
                'action' => 'booking.created',
                'subject_type' => $booking ? 'Booking' : null,
                'subject_id' => $booking ? (string) $booking->id : null,
                'description' => "pagination-entry-{$index}",
            ]);
            $log->forceFill([
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ])->save();
        }
    }

    public function test_admin_and_owner_activity_logs_keep_filters_when_page_two_loads(): void
    {
        $this->createActivityLogs(26, 'Pagination Actor');

        foreach (['admin', 'owner'] as $role) {
            $actor = $this->user($role);
            $path = $role === 'owner' ? '/owner/activity-logs' : '/activity_logs';
            $query = http_build_query(['user' => 'Pagination Actor', 'action' => 'booking.created']);

            $pageOne = $this->signInAs($actor)->get("{$path}?{$query}")->assertOk();
            $pageOne->assertSee('css/shared/pagination.css')
                ->assertSee('shared-pagination', false)
                ->assertSee('<ul class="pagination">', false)
                ->assertSee('user=Pagination', false)
                ->assertSee('action=booking.created', false)
                ->assertSee('page=2', false);

            $pageTwo = $this->get("{$path}?{$query}&page=2")->assertOk();
            $pageTwo->assertSee('Showing 26 to 26 of 26 results')
                ->assertSee('pagination-entry-25')
                ->assertSee('user=Pagination', false)
                ->assertSee('action=booking.created', false);
        }
    }

    public function test_staff_activity_logs_use_shared_markup_and_page_two_keeps_filters(): void
    {
        $staff = $this->user('staff');
        $customer = $this->user('user');
        $court = Court::create([
            'name' => 'Pagination Court',
            'width' => 10,
            'length' => 20,
            'hourly_rate' => 500,
            'status' => 'active',
        ]);
        $booking = Booking::create([
            'user_id' => $customer->user_id,
            'customer_name' => $customer->name,
            'contact_number' => '09171234567',
            'court_id' => $court->id,
            'date' => now('Asia/Manila')->toDateString(),
            'start_time' => '09:00',
            'end_time' => '10:00',
            'status' => 'paid',
            'source' => 'online',
            'amount' => 500,
        ]);
        $this->createActivityLogs(26, 'Staff Pagination Actor', $booking);
        $query = http_build_query(['user' => 'Staff Pagination Actor', 'action' => 'booking.created']);

        $page = $this->signInAs($staff)->get("/staff/activity-logs?{$query}")->assertOk();
        $page->assertSee('css/shared/pagination.css')
            ->assertSee('shared-pagination', false)
            ->assertSee('<ul class="pagination">', false)
            ->assertSee('page=2', false);

        $pageTwo = $this->getJson("/staff/activity-logs/data?{$query}&page=2")->assertOk();
        $pageTwo->assertJsonPath('pagination.current_page', 2)
            ->assertJsonPath('pagination.from', 26)
            ->assertJsonPath('pagination.to', 26)
            ->assertJsonPath('pagination.total', 26)
            ->assertJsonPath('data.0.description', 'pagination-entry-25');
    }

    public function test_announcements_pagination_works_for_admin_and_owner(): void
    {
        for ($index = 0; $index < 16; $index++) {
            $timestamp = now()->subMinutes($index);
            $announcement = Announcement::create([
                'title' => "Pagination announcement {$index}",
                'body' => 'A paginated announcement.',
                'type' => 'minimal',
            ]);
            $announcement->forceFill([
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ])->save();
        }

        foreach (['admin', 'owner'] as $role) {
            $actor = $this->user($role);
            $route = $role === 'owner' ? '/owner/announcements' : '/announcements';
            $pageOne = $this->signInAs($actor)->get($route)->assertOk();
            $pageOne->assertSee('shared-pagination', false)
                ->assertSee('<ul class="pagination">', false)
                ->assertSee('page=2', false);

            $pageTwo = $this->get("{$route}?page=2")->assertOk();
            $pageTwo->assertSee('Pagination announcement 15')
                ->assertSee('<ul class="pagination">', false);
        }
    }

    public function test_user_notifications_pagination_works_on_both_notification_lists(): void
    {
        $customer = $this->user('user');
        foreach ([Notification::TYPE_BOOKING_STATUS, Notification::TYPE_ANNOUNCEMENT] as $type) {
            for ($index = 0; $index < 21; $index++) {
                $timestamp = now()->subMinutes($index);
                $notification = Notification::create([
                    'user_id' => $customer->user_id,
                    'type' => $type,
                    'title' => "Pagination {$type} notification {$index}",
                    'body' => 'A paginated notification.',
                ]);
                $notification->forceFill([
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ])->save();
            }
        }

        foreach ([
            ['/notifications', Notification::TYPE_BOOKING_STATUS],
            ['/notifications/announcements', Notification::TYPE_ANNOUNCEMENT],
        ] as [$path, $type]) {
            $pageOne = $this->signInAs($customer)->get($path)->assertOk();
            $pageOne->assertSee('css/shared/pagination.css')
                ->assertSee('shared-pagination', false)
                ->assertSee('<ul class="pagination">', false)
                ->assertSee('page=2', false);

            $pageTwo = $this->get("{$path}?page=2")->assertOk();
            if ($path === '/notifications') {
                $pageTwo->assertSee('Pagination booking_status notification 10')
                    ->assertSee('Pagination announcement notification 10');
            } else {
                $pageTwo->assertSee("Pagination {$type} notification 20");
            }

            $pageTwo
                ->assertSee('<ul class="pagination">', false);
        }
    }

    public function test_shared_pagination_is_opt_in_and_loaded_once_per_layout(): void
    {
        $dashboard = file_get_contents(resource_path('views/layouts/partials/dashboard-shell.blade.php'));
        $user = file_get_contents(resource_path('views/layouts/user.blade.php'));
        $styles = file_get_contents(public_path('css/shared/pagination.css'));

        $this->assertIsString($dashboard);
        $this->assertIsString($user);
        $this->assertIsString($styles);
        $this->assertSame(1, substr_count($dashboard, "asset('css/shared/pagination.css')"));
        $this->assertSame(1, substr_count($user, "asset('css/shared/pagination.css')"));
        $this->assertStringContainsString('.shared-pagination nav > ul.pagination', $styles);
        $this->assertStringContainsString('flex-wrap: wrap;', $styles);
        $this->assertStringContainsString('list-style: none;', $styles);
        $this->assertStringNotContainsString('shared-pagination', file_get_contents(resource_path('views/partials/bookings-board.blade.php')));
        $this->assertStringNotContainsString('shared-pagination', file_get_contents(resource_path('views/admin/user-ranks/index.blade.php')));
    }
}

<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Booking;
use App\Models\BookingSlot;
use App\Models\Court;
use App\Models\CourtBlock;
use App\Models\OpenPlayResult;
use App\Models\User;
use App\Services\OverviewMetricsService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class OverviewMetricsTest extends TestCase
{
    use RefreshDatabase;

    private static int $sequence = 0;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_staff_and_owner_metrics_are_authorized_no_store_and_do_not_expose_payment_or_contact_data(): void
    {
        Cache::flush();
        $staff = $this->user('staff', ['bookings.view']);
        $owner = $this->user('owner');
        $customer = $this->user('user');
        $this->booking($this->court(), [
            'customer_name' => 'Private Metrics Customer',
            'email' => 'private-metrics@example.test',
            'contact_number' => '09171234567',
            'date' => now('Asia/Manila')->toDateString(),
            'start_time' => '09:00',
            'end_time' => '10:00',
            'status' => 'paid',
            'amount' => 9999,
        ]);

        $staffPage = $this->signIn($staff)->get(route('staff.dashboard'))->assertOk();
        $staffPage->assertSee('data-overview-metrics', false)
            ->assertSee('overview-metrics.css')
            ->assertSee('overview-metrics.js')
            ->assertSee('Pending payment holds today');

        $staffResponse = $this->signIn($staff)->getJson(route('staff.overview.data'))
            ->assertOk();
        $this->assertStringContainsString('no-store', $staffResponse->headers->get('Cache-Control'));
        $ownerResponse = $this->signIn($owner)->getJson(route('owner.overview.data'))
            ->assertOk();
        $this->assertStringContainsString('no-store', $ownerResponse->headers->get('Cache-Control'));

        foreach ([$staffResponse->json('metrics'), $ownerResponse->json()] as $metrics) {
            $encoded = json_encode($metrics, JSON_THROW_ON_ERROR);
            foreach ([
                'Private Metrics Customer',
                'private-metrics@example.test',
                '09171234567',
            ] as $privateValue) {
                $this->assertStringNotContainsString($privateValue, $encoded);
            }

            $this->assertArrayNotHasKey('amount', $metrics);
            $this->assertArrayNotHasKey('payment_reference_id', $metrics);
            $this->assertArrayNotHasKey('email', $metrics);
            $this->assertArrayNotHasKey('contact_number', $metrics);
        }

        $ownerPage = $this->signIn($owner)->get(route('owner.dashboard'))->assertOk();
        $ownerPage->assertSee('data-overview-metrics', false)
            ->assertSee('Open play sessions')
            ->assertSee('overview-metrics.css')
            ->assertSee('overview-metrics.js');

        $admin = $this->user('admin');
        $adminPage = $this->signIn($admin)->get('/dashboard')->assertOk();
        $adminPage->assertSee('System health')
            ->assertDontSee('data-overview-metrics', false)
            ->assertDontSee('overview-metrics.js');
        $staffViewAs = $this->signIn($admin, ['view_as' => 'staff'])->get('/staff/dashboard')->assertOk();
        $staffViewAs->assertSee('staffSyncStatus', false)
            ->assertSee('data-overview-metrics', false)
            ->assertDontSee('System health');

        $customerStaff = $this->signIn($customer)->getJson(route('staff.overview.data'));
        $this->assertFalse($customerStaff->isSuccessful());
        $customerOwner = $this->signIn($customer)->getJson(route('owner.overview.data'));
        $this->assertFalse($customerOwner->isSuccessful());

        $staffWithoutPermission = $this->user('staff', []);
        $deniedResponse = $this->signIn($staffWithoutPermission)
            ->getJson(route('staff.overview.data'))
            ->assertForbidden();
        $this->assertStringContainsString(
            'no-store',
            $deniedResponse->headers->get('Cache-Control'),
        );
    }

    public function test_metric_cards_are_role_specific_accessible_links_with_reduced_motion_support(): void
    {
        $now = CarbonImmutable::parse('2026-12-05 12:00:00', 'Asia/Manila');
        Carbon::setTestNow($now);
        CarbonImmutable::setTestNow($now);
        Cache::flush();

        $staff = $this->user('staff', ['bookings.view', 'activity_logs.view']);
        $staffHtml = $this->signIn($staff)->get(route('staff.dashboard'))->assertOk()->getContent();
        $staffDocument = new \DOMDocument();
        @$staffDocument->loadHTML($staffHtml);
        $staffXPath = new \DOMXPath($staffDocument);
        $staffCards = $staffXPath->query('//*[@data-overview-metrics]//*[@data-metric-link]');
        $this->assertSame(10, $staffCards->length);

        $staffLinkCount = 0;
        foreach ($staffCards as $card) {
            $key = $card->getAttribute('data-metric-link');
            $anchors = $staffXPath->query('.//a', $card);
            $this->assertSame(1, $staffXPath->query('.//*[@data-icon]', $card)->length);
            $this->assertSame(1, $staffXPath->query('.//*[@data-icon]/svg[@aria-hidden="true"]', $card)->length);

            if ($key === 'month-moves') {
                $this->assertSame('article', $card->nodeName);
                $this->assertSame(0, $anchors->length);

                continue;
            }

            $this->assertSame('a', $card->nodeName, "{$key} should be a link for staff.");
            $this->assertSame(0, $anchors->length, "{$key} should not contain a nested link.");
            $this->assertNotSame('', trim($card->getAttribute('aria-label')));
            $this->assertSame('/staff/bookings', parse_url($card->getAttribute('href'), PHP_URL_PATH));
            $staffLinkCount++;
        }
        $this->assertSame(9, $staffLinkCount);

        $todayLink = $staffXPath->query('//*[@data-metric-link="today-bookings"]')->item(0);
        parse_str(parse_url($todayLink->getAttribute('href'), PHP_URL_QUERY), $todayQuery);
        $this->assertSame('board', $todayQuery['view']);
        $this->assertSame('2026-12-05', $todayQuery['date']);
        $pendingLink = $staffXPath->query('//*[@data-metric-link="today-pending"]')->item(0);
        parse_str(parse_url($pendingLink->getAttribute('href'), PHP_URL_QUERY), $pendingQuery);
        $this->assertSame('list', $pendingQuery['view']);
        $this->assertSame('pending', $pendingQuery['status']);
        $this->assertSame('2026-12-05', $pendingQuery['date']);
        $cancelledLink = $staffXPath->query('//*[@data-metric-link="month-cancelled"]')->item(0);
        parse_str(parse_url($cancelledLink->getAttribute('href'), PHP_URL_QUERY), $cancelledQuery);
        $this->assertSame('cancelled', $cancelledQuery['status']);

        $owner = $this->user('owner');
        $ownerHtml = $this->signIn($owner)->get(route('owner.dashboard'))->assertOk()->getContent();
        $ownerDocument = new \DOMDocument();
        @$ownerDocument->loadHTML($ownerHtml);
        $ownerXPath = new \DOMXPath($ownerDocument);
        $ownerCards = $ownerXPath->query('//*[@data-overview-metrics]//*[@data-metric-link]');
        $this->assertSame(10, $ownerCards->length);

        foreach ($ownerCards as $card) {
            $key = $card->getAttribute('data-metric-link');
            $this->assertSame('a', $card->nodeName, "{$key} should be a link for the owner.");
            $this->assertSame(0, $ownerXPath->query('.//a', $card)->length, "{$key} should not contain a nested link.");
            $this->assertNotSame('', trim($card->getAttribute('aria-label')));

            $expectedPath = $key === 'month-moves' ? '/owner/activity-logs' : '/owner/bookings';
            $this->assertSame($expectedPath, parse_url($card->getAttribute('href'), PHP_URL_PATH));
        }
        $ownerMove = $ownerXPath->query('//*[@data-metric-link="month-moves"]')->item(0);
        $this->assertNotSame('', trim($ownerMove->getAttribute('aria-label')));

        $metricsCss = file_get_contents(public_path('css/shared/overview-metrics.css'));
        $staffCss = file_get_contents(public_path('css/staff/staff-overview.css'));
        $this->assertStringContainsString('@media (prefers-reduced-motion: reduce)', $metricsCss);
        $this->assertStringContainsString('@media (prefers-reduced-motion: reduce)', $staffCss);
    }

    public function test_period_counts_use_active_slot_dates_and_separate_valid_pending_holds(): void
    {
        $now = CarbonImmutable::parse('2026-12-01 00:15:00', 'Asia/Manila');
        Carbon::setTestNow($now);
        CarbonImmutable::setTestNow($now);
        Cache::flush();

        $court = $this->court();
        $this->booking($court, [
            'date' => '2026-12-01',
            'start_time' => '09:00',
            'end_time' => '10:00',
            'status' => 'paid',
            'source' => 'walk_in',
        ]);
        $this->booking($court, [
            'date' => '2026-12-01',
            'start_time' => '09:30',
            'end_time' => '10:30',
            'status' => 'confirmed',
            'source' => 'online',
        ]);
        $this->booking($court, [
            'date' => '2026-12-01',
            'start_time' => '12:00',
            'end_time' => '13:00',
            'status' => 'pending',
            'expires_at' => $now->addMinutes(30),
        ]);
        $this->booking($court, [
            'date' => '2026-12-01',
            'start_time' => '13:00',
            'end_time' => '14:00',
            'status' => 'pending',
            'expires_at' => $now->subMinutes(5),
        ]);
        $this->booking($court, [
            'date' => '2026-12-01',
            'start_time' => '14:00',
            'end_time' => '15:00',
            'status' => 'cancelled',
        ]);
        $this->booking($court, [
            'date' => '2026-12-01',
            'start_time' => '15:00',
            'end_time' => '16:00',
            'status' => 'expired',
        ]);

        $multiDate = $this->booking($court, [
            'date' => '2026-11-29',
            'start_time' => '23:00',
            'end_time' => '00:30',
            'status' => 'paid',
        ]);
        $this->slot($multiDate, $court, '2026-11-30', '23:00', '23:59');
        $this->slot($multiDate, $court, '2026-12-01', '00:00', '00:30');

        $this->booking($court, [
            'date' => '2026-11-30',
            'start_time' => '23:30',
            'end_time' => '00:30',
            'status' => 'confirmed',
        ]);
        $this->booking($court, [
            'date' => '2026-12-31',
            'start_time' => '16:00',
            'end_time' => '17:00',
            'status' => 'paid',
        ]);

        $metrics = app(OverviewMetricsService::class)->forDashboard();

        $this->assertSame(['bookings' => 3, 'pending' => 1], $metrics['periods']['today']);
        $this->assertSame(['bookings' => 4, 'pending' => 1], $metrics['periods']['week']);
        $this->assertSame(['bookings' => 4, 'pending' => 1], $metrics['periods']['month']);
        $this->assertSame(['bookings' => 5, 'pending' => 1], $metrics['periods']['total']);

        $today = collect($metrics['bookings_per_day'])->firstWhere('date', '2026-12-01');
        $this->assertSame(['date' => '2026-12-01', 'bookings' => 3, 'pending' => 1], $today);
        $this->assertSame('2026-12-01', $metrics['busiest_day']['date']);
        $this->assertSame(3, $metrics['busiest_day']['bookings']);
        $this->assertSame(['hour' => '09:00', 'bookings' => 2], $metrics['busiest_hour']);

        $currentCourt = collect($metrics['courts_now'])->firstWhere('court_id', $court->id);
        $this->assertSame(2, $currentCourt['booking_count']);
        $this->assertSame(0, $currentCourt['pending_count']);

        $staff = $this->user('staff', ['bookings.view']);
        $staffData = $this->signIn($staff)->getJson(route('staff.overview.data'))->assertOk();
        $staffData->assertJsonPath('booking_count', 3)
            ->assertJsonPath('metrics.periods.today.bookings', 3);
    }

    public function test_cancellation_moves_and_open_play_counts_use_their_recorded_events(): void
    {
        $now = CarbonImmutable::parse('2026-12-05 12:00:00', 'Asia/Manila');
        Carbon::setTestNow($now);
        CarbonImmutable::setTestNow($now);
        Cache::flush();

        $actor = $this->user('staff', ['bookings.view']);
        $court = $this->court();
        $booking = $this->booking($court, [
            'date' => '2026-12-05',
            'start_time' => '09:00',
            'end_time' => '10:00',
            'status' => 'paid',
        ]);

        $this->activity([
            'user_id' => $actor->user_id,
            'user_name' => $actor->name,
            'action' => 'booking.cancelled',
            'subject_type' => 'Booking',
            'subject_id' => (string) $booking->id,
        ], $now);
        $this->activity([
            'user_id' => $actor->user_id,
            'user_name' => $actor->name,
            'action' => 'booking.cancelled',
            'subject_type' => 'Booking',
            'subject_id' => (string) $booking->id,
        ], $now->subMonth());
        $this->activity([
            'user_id' => $actor->user_id,
            'user_name' => $actor->name,
            'action' => 'booking.admin_updated',
            'subject_type' => 'Booking',
            'subject_id' => (string) $booking->id,
            'properties' => ['changes' => ['date' => ['from' => '2026-12-04', 'to' => '2026-12-05']]],
        ], $now);
        $this->activity([
            'user_id' => $actor->user_id,
            'user_name' => $actor->name,
            'action' => 'booking.admin_updated',
            'subject_type' => 'Booking',
            'subject_id' => (string) $booking->id,
            'properties' => ['changes' => ['notes' => ['from' => null, 'to' => 'updated']]],
        ], $now);
        $this->activity([
            'user_id' => $actor->user_id,
            'user_name' => $actor->name,
            'action' => 'calendar.admin_override',
            'subject_type' => 'CourtBlock',
            'subject_id' => '1',
            'properties' => ['moved_booking_ids' => [$booking->id]],
        ], $now);

        CourtBlock::create([
            'court_id' => $court->id,
            'type' => 'open_play',
            'title' => 'Metrics Open Play',
            'block_date' => '2026-12-06',
            'start_time' => '10:00',
            'end_time' => '12:00',
            'created_by' => $actor->user_id,
        ]);
        CourtBlock::create([
            'court_id' => $court->id,
            'type' => 'maintenance',
            'title' => 'Maintenance',
            'block_date' => '2026-12-07',
            'start_time' => '10:00',
            'end_time' => '12:00',
            'created_by' => $actor->user_id,
        ]);

        $metrics = app(OverviewMetricsService::class)->forDashboard();
        $this->assertSame(1, $metrics['cancelled']['month']);
        $this->assertSame(2, $metrics['moves_recorded']['month']);
        $this->assertSame(1, $metrics['open_play_counts']['month']);
    }

    public function test_open_play_joining_counts_deduplicate_roster_players_and_only_show_saved_capacity(): void
    {
        $now = CarbonImmutable::parse('2026-12-05 12:00:00', 'Asia/Manila');
        Carbon::setTestNow($now);
        CarbonImmutable::setTestNow($now);
        Cache::flush();

        $staff = $this->user('staff', ['bookings.view']);
        $customer = $this->user('user');
        $court = $this->court();
        $event = CourtBlock::create([
            'court_id' => $court->id,
            'type' => 'open_play',
            'title' => 'Current Open Play',
            'block_date' => '2026-12-05',
            'start_time' => '11:30',
            'end_time' => '12:30',
            'max_players' => 8,
            'created_by' => $staff->user_id,
        ]);
        CourtBlock::create([
            'court_id' => $court->id,
            'type' => 'open_play',
            'title' => 'No Limit Open Play',
            'block_date' => '2026-12-05',
            'start_time' => '15:00',
            'end_time' => '16:00',
            'max_players' => null,
            'created_by' => $staff->user_id,
        ]);
        $booking = $this->booking($court, [
            'user_id' => $customer->user_id,
            'customer_name' => 'Roster Customer',
            'date' => '2026-12-05',
            'start_time' => '11:30',
            'end_time' => '12:30',
            'status' => 'paid',
            'court_block_id' => $event->id,
        ]);
        $result = OpenPlayResult::create([
            'court_block_id' => $event->id,
            'open_play_title' => $event->title,
            'open_play_date' => '2026-12-05',
            'start_time' => '11:30',
            'end_time' => '12:30',
            'court_label' => $court->name,
            'tokens_per_win' => 1,
            'podiums_per_level' => 3,
            'status' => 'draft',
        ]);
        $result->players()->create([
            'booking_id' => $booking->id,
            'user_id' => $customer->user_id,
            'player_type' => 'account',
            'display_name' => 'Roster Customer',
            'payment_status' => 'paid',
            'is_active' => true,
        ]);
        $result->players()->create([
            'player_type' => 'guest',
            'display_name' => 'Roster Guest',
            'guest_email' => 'roster-guest@example.test',
            'guest_phone' => '09170000000',
            'payment_status' => 'paid',
            'is_active' => true,
        ]);
        $result->players()->create([
            'player_type' => 'guest',
            'display_name' => 'Inactive Guest',
            'is_active' => false,
        ]);

        $staffResponse = $this->signIn($staff)->getJson(route('staff.overview.data'))->assertOk();
        $staffResponse->assertJsonPath('metrics.open_play_sessions.0.joining_count', 2)
            ->assertJsonPath('metrics.open_play_sessions.0.max_players', 8)
            ->assertJsonPath('metrics.open_play_sessions.1.max_players', null)
            ->assertJsonPath('metrics.courts_now.0.open_play_active', true)
            ->assertJsonPath('metrics.courts_now.0.open_play_player_count', 2);

        $owner = $this->user('owner');
        $ownerPage = $this->signIn($owner)->get(route('owner.dashboard'))->assertOk();
        $ownerPage->assertSee('2 / 8 joining')
            ->assertSee('0 joining')
            ->assertDontSee('0 / 0 joining')
            ->assertDontSee('roster-guest@example.test')
            ->assertDontSee('09170000000');
    }

    public function test_all_courts_open_play_roster_count_is_not_misassigned_to_each_court(): void
    {
        $now = CarbonImmutable::parse('2026-12-05 12:00:00', 'Asia/Manila');
        Carbon::setTestNow($now);
        CarbonImmutable::setTestNow($now);
        Cache::flush();

        $staff = $this->user('staff', ['bookings.view']);
        $firstCourt = $this->court();
        $secondCourt = $this->court('Second Metrics Court');
        $event = CourtBlock::create([
            'court_id' => null,
            'type' => 'open_play',
            'title' => 'All Courts Open Play',
            'block_date' => '2026-12-05',
            'start_time' => '11:30',
            'end_time' => '12:30',
            'created_by' => $staff->user_id,
        ]);
        $result = OpenPlayResult::create([
            'court_block_id' => $event->id,
            'open_play_title' => $event->title,
            'open_play_date' => '2026-12-05',
            'start_time' => '11:30',
            'end_time' => '12:30',
            'court_label' => 'All courts',
            'tokens_per_win' => 1,
            'podiums_per_level' => 3,
            'status' => 'draft',
        ]);
        $result->players()->create([
            'player_type' => 'guest',
            'display_name' => 'Open Play Guest',
            'is_active' => true,
        ]);

        $metrics = app(OverviewMetricsService::class)->forDashboard();
        $this->assertSame(1, $metrics['open_play_sessions'][0]['joining_count']);

        foreach ([$firstCourt->id, $secondCourt->id] as $courtId) {
            $courtMetrics = collect($metrics['courts_now'])->firstWhere('court_id', $courtId);
            $this->assertTrue($courtMetrics['open_play_active']);
            $this->assertNull($courtMetrics['open_play_player_count']);
        }
    }

    public function test_metrics_cache_refreshes_after_sixty_seconds(): void
    {
        $now = CarbonImmutable::parse('2026-12-05 12:00:00', 'Asia/Manila');
        Carbon::setTestNow($now);
        CarbonImmutable::setTestNow($now);
        Cache::flush();

        $court = $this->court();
        $service = app(OverviewMetricsService::class);
        $first = $service->forDashboard();
        $this->booking($court, [
            'date' => '2026-12-05',
            'start_time' => '15:00',
            'end_time' => '16:00',
            'status' => 'paid',
        ]);

        $cached = $service->forDashboard();
        $this->assertSame(0, $first['periods']['today']['bookings']);
        $this->assertSame(0, $cached['periods']['today']['bookings']);

        $later = $now->addSeconds(61);
        Carbon::setTestNow($later);
        CarbonImmutable::setTestNow($later);
        $fresh = $service->forDashboard();
        $this->assertSame(1, $fresh['periods']['today']['bookings']);
    }

    private function user(string $role, ?array $permissions = null): User
    {
        self::$sequence++;

        return User::create([
            'username' => "overview-metrics-{$role}-".self::$sequence,
            'name' => ucfirst($role).' Metrics User',
            'email' => "overview-metrics-{$role}-".self::$sequence.'@example.test',
            'password' => 'password',
            'role' => $role,
            'permissions' => $permissions,
        ]);
    }

    private function signIn(User $user, array $extraSession = []): self
    {
        return $this->actingAs($user)->withSession([
            'access_version_user_id' => $user->user_id,
            'access_version' => 1,
            'mfa_passed_at' => now()->timestamp,
            'mfa_passed_user_id' => $user->user_id,
            ...$extraSession,
        ]);
    }

    private function court(string $name = 'Metrics Court'): Court
    {
        return Court::create([
            'name' => $name,
            'width' => 10,
            'length' => 20,
            'hourly_rate' => 500,
            'status' => 'active',
        ]);
    }

    private function booking(Court $court, array $overrides = []): Booking
    {
        return Booking::create(array_merge([
            'customer_name' => 'Metrics Customer',
            'court_id' => $court->id,
            'date' => '2026-12-05',
            'start_time' => '09:00',
            'end_time' => '10:00',
            'status' => 'paid',
            'source' => 'online',
            'amount' => 500,
        ], $overrides));
    }

    private function slot(Booking $booking, Court $court, string $date, string $start, string $end): BookingSlot
    {
        return BookingSlot::create([
            'booking_id' => $booking->id,
            'court_id' => $court->id,
            'date' => $date,
            'start_time' => $start,
            'end_time' => $end,
            'price' => 250,
        ]);
    }

    private function activity(array $attributes, CarbonImmutable $createdAt): ActivityLog
    {
        $activity = new ActivityLog($attributes);
        $activity->forceFill([
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ])->save();

        return $activity;
    }
}

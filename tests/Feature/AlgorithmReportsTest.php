<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingSlot;
use App\Models\BusinessSetting;
use App\Models\CardPurchase;
use App\Models\Court;
use App\Models\CourtBlock;
use App\Models\ActivityLog;
use App\Models\MembershipPlan;
use App\Models\OpenPlayResult;
use App\Models\OpenPlayResultPlayer;
use App\Models\PaymentReference;
use App\Models\SpecificDateTimeClosure;
use App\Models\User;
use App\Models\WeeklyCourtClosure;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AlgorithmReportsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        BusinessSetting::forgetCache();
        Carbon::setTestNow(Carbon::parse('2026-12-08 12:00:00', 'Asia/Manila'));
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-08 12:00:00', 'Asia/Manila'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_only_admin_and_owner_can_open_the_page_and_data_endpoint(): void
    {
        $admin = $this->user('admin');
        $owner = $this->user('owner');
        $staff = $this->user('staff');
        $customer = $this->user('user');
        $adminUrl = route('admin.algorithm-reports.index');
        $dataUrl = route('admin.algorithm-reports.data');

        $this->get($adminUrl)->assertRedirect();
        $this->get($dataUrl)->assertRedirect();

        foreach ([$admin, $owner] as $allowed) {
            $page = $this->signIn($allowed)->get(role_route('admin.algorithm-reports.index'))->assertOk();
            $page->assertSee('id="algorithmCalendarGrid"', false)
                ->assertSee('id="algorithmWeekdayGrid"', false)
                ->assertSee('id="algorithmPeakHoursGrid"', false)
                ->assertSee('href="#shell-icon-algorithm-reports"', false)
                ->assertSee('focusable="false"', false);
            $this->getJson(role_route('admin.algorithm-reports.data'))->assertOk();
        }

        foreach ([$staff, $customer] as $denied) {
            $response = $this->signIn($denied)->get($adminUrl);
            self::assertTrue($response->isForbidden() || $response->isRedirect());

            $dataResponse = $this->get($dataUrl);
            self::assertTrue($dataResponse->isForbidden() || $dataResponse->isRedirect());
        }
    }

    public function test_calendar_uses_paid_booking_dates_and_sql_quartile_levels(): void
    {
        $admin = $this->user('admin');
        $player = $this->user('user');
        $court = $this->court('Court A');

        for ($day = 1; $day <= 8; $day++) {
            for ($index = 0; $index < $day; $index++) {
                $booking = $this->booking($player, $court, sprintf('2026-12-%02d', $day), 'paid');
                if ($day === 8 && $index === 0) {
                    $this->slot($booking, $court, '2026-12-08', '23:30:00', '00:00:00');
                    $this->slot($booking, $court, '2026-12-09', '00:00:00', '00:30:00');
                }
            }
        }
        $this->booking($player, $court, '2026-12-08', 'pending');
        $this->booking($player, $court, '2026-12-08', 'cancelled');

        $data = $this->signIn($admin)->getJson(route('admin.algorithm-reports.data', [
            'range' => 'this_month',
            'month' => '2026-12',
        ]))->assertOk()->json();

        $days = collect($data['calendar']['days'])->keyBy('date');
        self::assertSame(1, $days['2026-12-01']['bookings']);
        self::assertSame(8, $days['2026-12-08']['bookings']);
        self::assertSame(1, $days['2026-12-01']['level']);
        self::assertSame(2, $days['2026-12-03']['level']);
        self::assertSame(3, $days['2026-12-05']['level']);
        self::assertSame(4, $days['2026-12-08']['level']);
        self::assertSame(0.5, $days['2026-12-08']['booked_hours']);
        self::assertSame(0.5, $days['2026-12-09']['booked_hours']);
        $peakCells = collect($data['peak_hours'])->keyBy(
            fn ($cell) => $cell['weekday'].':'.$cell['hour']
        );
        self::assertEquals(0, $peakCells['2:22']['booked_hours']);
        self::assertGreaterThan(0, $peakCells['2:22']['available_hours']);
        self::assertSame(0, $peakCells['2:22']['level']);
        self::assertSame(36, $data['summary']['current']['paid_bookings']);
        self::assertSame(1, $data['summary']['current']['pending_bookings']);
        self::assertSame(1, $data['summary']['current']['cancelled_bookings']);
        self::assertSame('Cancelled (includes expired unpaid holds)', $data['cancellations']['cancelled_label']);
        self::assertArrayNotHasKey('no_shows', $data['cancellations']);
    }

    public function test_player_stats_separate_finalized_open_play_and_reconcile_cash_without_credits(): void
    {
        $admin = $this->user('admin');
        $player = $this->user('user');
        $court = $this->court('Court A');
        $booking = $this->booking($player, $court, '2026-12-08', 'paid', [
            'amount' => 1000,
            'given_used' => 100,
            'reserved_used' => 100,
            'cash_due' => 800,
            'cash_paid' => 800,
            'confirmed_at' => '2026-12-08 09:00:00',
        ]);
        $reference = PaymentReference::query()->create([
            'payment_method' => 'qrph',
            'amount' => 800,
            'confirmed_at' => '2026-12-08 09:00:00',
            'cash_due' => 800,
            'cash_paid' => 800,
        ]);
        $booking->update(['payment_reference_id' => $reference->id]);
        $this->slot($booking, $court, '2026-12-08', '10:00:00', '11:00:00');

        $plan = MembershipPlan::query()->create([
            'name' => 'Test Card',
            'price' => 400,
            'type' => 'card',
            'discount_type' => 'fixed',
            'discount_value' => 0,
            'discount_percent' => 0,
            'duration_days' => 30,
            'status' => 'active',
        ]);
        $cardReference = PaymentReference::query()->create([
            'payment_method' => 'qrph',
            'amount' => 300,
            'confirmed_at' => '2026-12-08 10:00:00',
            'cash_due' => 300,
            'cash_paid' => 300,
        ]);
        CardPurchase::query()->create([
            'user_id' => $player->user_id,
            'membership_plan_id' => $plan->id,
            'plan_name' => 'Test Card',
            'plan_price' => 400,
            'discount_type' => 'fixed',
            'discount_value' => 0,
            'credits_applied' => 100,
            'amount_due' => 300,
            'status' => 'paid',
            'payment_reference_id' => $cardReference->id,
            'paid_at' => '2026-12-08 10:00:00',
        ]);
        $result = OpenPlayResult::query()->create([
            'open_play_title' => 'Tuesday Open Play',
            'open_play_date' => '2026-12-08',
            'start_time' => '18:00:00',
            'end_time' => '20:00:00',
            'court_label' => 'Court A',
            'tokens_per_win' => 1,
            'podiums_per_level' => 1,
            'minimum_tokens_for_placement' => 0,
            'status' => 'finalized',
            'finalized_at' => '2026-12-08 20:00:00',
        ]);
        OpenPlayResultPlayer::query()->create([
            'open_play_result_id' => $result->id,
            'user_id' => $player->user_id,
            'display_name' => $player->name,
            'is_active' => true,
        ]);

        $data = $this->signIn($admin)->getJson(route('admin.algorithm-reports.data', [
            'range' => 'this_month',
            'month' => '2026-12',
            'players_range' => 'all',
        ]))->assertOk()->json();

        $revenue = $data['summary']['current'];
        self::assertEquals(800, $revenue['booking_cash_collected']);
        self::assertEquals(300, $revenue['membership_card_sales']);
        self::assertEquals(1100, $revenue['total_cash_collected']);
        self::assertEquals(200, $revenue['credits_used_on_bookings']);
        self::assertEquals(800, $revenue['average_booking_cash']);
        self::assertEquals(27.27, $revenue['membership_cash_share_percent']);

        $playerRow = collect($data['players']['items'])->firstWhere('username', $player->username);
        self::assertSame(1, $playerRow['paid_bookings']);
        self::assertEquals(1, $playerRow['booked_hours']);
        self::assertSame(1, $playerRow['open_play_sessions']);
        self::assertArrayNotHasKey('email', $playerRow);
        self::assertArrayNotHasKey('phone_number', $playerRow);
        self::assertTrue($data['players']['capped']);
        self::assertSame(100000, $data['players']['row_limit']);
    }

    public function test_csv_export_neutralizes_formulas_excludes_contact_and_logs_actor_and_period(): void
    {
        $admin = $this->user('admin');
        $court = $this->court('Court A');
        $formulaNames = [
            '=HYPERLINK("https://example.test")',
            '+SUM(1,1)',
            '-1+2',
            '@SUM(1,1)',
        ];
        $privateContacts = [];

        foreach ($formulaNames as $index => $name) {
            $player = $this->user('user');
            $player->update([
                'name' => $name,
                'phone_number' => '63900000'.str_pad((string) $index, 2, '0', STR_PAD_LEFT),
            ]);
            $privateContacts[] = [$player->email, $player->phone_number];
            $this->booking($player, $court, '2026-12-08', 'paid');
        }

        $response = $this->signIn($admin)->get(route('admin.algorithm-reports.data', [
            'range' => 'this_month',
            'month' => '2026-12',
            'players_range' => 'all',
            'format' => 'csv',
        ]))->assertOk();
        $csv = $response->streamedContent();

        self::assertStringContainsString("'=HYPERLINK", $csv);
        self::assertStringContainsString("'+SUM", $csv);
        self::assertStringContainsString("'-1+2", $csv);
        self::assertStringContainsString("'@SUM", $csv);
        foreach ($privateContacts as [$email, $phone]) {
            self::assertStringNotContainsString($email, $csv);
            self::assertStringNotContainsString($phone, $csv);
        }

        $log = ActivityLog::query()
            ->where('action', 'algorithm_reports.csv_exported')
            ->latest('id')
            ->firstOrFail();
        self::assertSame($admin->user_id, $log->user_id);
        self::assertNotNull($log->created_at);
        self::assertSame('full_report', $log->properties['section']);
        self::assertSame('2026-12-01 to 2026-12-08', $log->properties['date_range']);
    }

    public function test_occupancy_subtracts_closed_dates_weekly_closures_specific_closing_and_blocks(): void
    {
        $admin = $this->user('admin');
        $player = $this->user('user');
        $court = $this->court('Court A');
        $closedCourt = $this->court('Court B');
        $settings = BusinessSetting::current();
        $settings->forceFill([
            'open_hour' => 8,
            'close_hour' => 14,
            'step_minutes' => 60,
            'closed_weekdays' => [1],
        ])->save();
        BusinessSetting::forgetCache();

        WeeklyCourtClosure::query()->create([
            'weekday' => 2,
            'court_id' => $court->id,
            'start_time' => '09:00:00',
            'end_time' => '10:00:00',
            'active' => true,
        ]);
        CourtBlock::query()->create([
            'court_id' => $court->id,
            'type' => 'closed',
            'title' => 'Maintenance',
            'block_date' => '2026-12-08',
            'start_time' => '11:00:00',
            'end_time' => '12:00:00',
            'created_by' => $admin->user_id,
        ]);
        \App\Models\CourtClosure::query()->create([
            'court_id' => $closedCourt->id,
            'date' => '2026-12-08',
            'reason' => 'Closed',
        ]);
        SpecificDateTimeClosure::query()->create([
            'date' => '2026-12-08',
            'time_closing' => '13:00:00',
        ]);
        $booking = $this->booking($player, $court, '2026-12-08', 'paid');
        $this->slot($booking, $court, '2026-12-08', '08:00:00', '09:00:00');

        $data = $this->signIn($admin)->getJson(route('admin.algorithm-reports.data', [
            'range' => 'this_month',
            'month' => '2026-12',
        ]))->assertOk()->json();

        self::assertEquals(74, $data['summary']['current']['available_hours']);
        self::assertEquals(1, $data['summary']['current']['booked_hours']);
        self::assertEquals(1.35, $data['summary']['current']['occupancy_percent']);
    }

    private function user(string $role): User
    {
        static $counter = 0;
        $counter++;

        return User::query()->create([
            'username' => "algorithm-{$role}-{$counter}",
            'name' => ucfirst($role).' Test Player',
            'email' => "algorithm-{$role}-{$counter}@example.test",
            'password' => 'password',
            'role' => $role,
        ]);
    }

    private function signIn(User $user): self
    {
        $guard = config('auth.multi_guard')
            ? ($user->role === 'user' ? 'customer' : $user->role)
            : 'web';

        return $this->actingAs($user, $guard)->withSession([
            'access_version_user_id' => $user->user_id,
            'access_version' => 1,
            'mfa_passed_at' => now()->timestamp,
            'mfa_passed_user_id' => $user->user_id,
        ]);
    }

    private function court(string $name): Court
    {
        static $counter = 0;
        $counter++;

        return Court::query()->create([
            'name' => $name.' '.$counter,
            'width' => 10,
            'length' => 20,
            'hourly_rate' => 1000,
            'status' => 'active',
        ]);
    }

    private function booking(User $user, Court $court, string $date, string $status, array $overrides = []): Booking
    {
        return Booking::query()->create(array_merge([
            'user_id' => $user->user_id,
            'customer_name' => $user->name,
            'email' => $user->email,
            'court_id' => $court->id,
            'date' => $date,
            'start_time' => '10:00:00',
            'end_time' => '11:00:00',
            'amount' => 1000,
            'payment_method' => 'qrph',
            'status' => $status,
        ], $overrides));
    }

    private function slot(Booking $booking, Court $court, string $date, string $start, string $end): BookingSlot
    {
        $id = DB::table('booking_slots')->insertGetId([
            'booking_id' => $booking->id,
            'court_id' => $court->id,
            'date' => $date,
            'start_time' => $start,
            'end_time' => $end,
            'price' => 1000,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return BookingSlot::query()->findOrFail($id);
    }
}

<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BusinessSetting;
use App\Models\Court;
use App\Models\CourtBlock;
use App\Models\CourtClosure;
use App\Models\OpenPlayResult;
use App\Models\SpecificDateTimeClosure;
use App\Models\User;
use App\Support\GuardSessionState;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminBookingsCalendarEndpointTest extends TestCase
{
    use RefreshDatabase;

    private function admin(bool $mfa = true): User
    {
        $admin = User::create([
            'username' => 'calendar-endpoint-admin', 'name' => 'Calendar Admin',
            'email' => 'calendar-endpoint@example.test', 'password' => 'password', 'role' => 'admin',
        ]);
        if ($mfa) {
            $this->actingAs($admin)->withSession([
                'mfa_passed_at' => now()->timestamp,
                'mfa_passed_user_id' => $admin->user_id,
                'access_version_user_id' => $admin->user_id,
                'access_version' => 1,
            ]);
        } else {
            $this->actingAs($admin)->withSession([
                'access_version_user_id' => $admin->user_id,
                'access_version' => 1,
            ]);
            if (config('auth.multi_guard')) {
                $this->assertSame(
                    (int) $admin->user_id,
                    session()->get(GuardSessionState::key('access_version_user_id', 'admin')),
                );
                $this->assertSame(1, session()->get(GuardSessionState::key('access_version', 'admin')));
            }
        }
        return $admin;
    }

    public function test_endpoint_returns_same_calendar_shape_as_page_and_includes_past_items(): void
    {
        BusinessSetting::query()->firstOrFail();
        $admin = $this->admin();
        $court = Court::create(['name' => 'Court A', 'width' => 10, 'length' => 20, 'hourly_rate' => 500, 'status' => 'active']);
        $booking = Booking::create([
            'customer_name' => 'Past Customer', 'contact_number' => '09171234567', 'court_id' => $court->id,
            'date' => '2020-05-10', 'start_time' => '09:00', 'end_time' => '10:00', 'status' => 'paid',
            'source' => 'online', 'amount' => 500,
        ]);
        $manualBooking = Booking::create([
            'customer_name' => 'Legacy Manual Booking', 'court_id' => $court->id,
            'date' => '2020-05-10', 'start_time' => '13:00', 'end_time' => '14:00',
            'status' => 'confirmed', 'amount' => 0,
        ]);
        CourtClosure::create([
            'court_id' => $court->id, 'date' => '2020-05-10', 'reason' => 'Legacy closure',
        ]);
        SpecificDateTimeClosure::create([
            'date' => '2020-05-10', 'time_closing' => '18:00',
        ]);
        $block = CourtBlock::create([
            'court_id' => $court->id, 'type' => 'open_play', 'title' => 'Open play', 'block_date' => '2020-05-10',
            'start_time' => '11:00', 'end_time' => '12:00', 'created_by' => $admin->user_id,
            'max_players' => 8, 'price_per_player' => 125,
        ]);
        $participant = Booking::create([
            'customer_name' => 'Open Play Participant', 'contact_number' => '09170000000', 'court_id' => $court->id,
            'court_block_id' => $block->id, 'date' => '2020-05-10', 'start_time' => '11:00', 'end_time' => '12:00', 'status' => 'pending',
            'source' => 'online', 'amount' => 125,
        ]);
        $participant->slots()->create([
            'court_id' => $court->id, 'date' => '2020-05-10', 'start_time' => '11:00',
            'end_time' => '12:00', 'price' => 125,
        ]);
        OpenPlayResult::query()->create([
            'court_block_id' => $block->id,
            'open_play_title' => $block->title,
            'open_play_date' => $block->block_date->toDateString(),
            'start_time' => $block->start_time,
            'end_time' => $block->end_time,
            'court_label' => $court->name,
            'tokens_per_win' => 1,
            'podiums_per_level' => 1,
            'status' => 'draft',
        ]);
        $this->assertDatabaseHas('booking_slots', ['booking_id' => $participant->id, 'start_time' => '11:00']);

        $response = $this->getJson('/admin/bookings/calendar?from=2020-05-10&to=2020-05-10')->assertOk();
        $response->assertJsonStructure([
            'bookings' => [['id', 'updated_at', 'customer', 'contact_number', 'email', 'notes', 'court_id', 'court', 'date', 'start', 'end', 'status', 'source', 'amount', 'slots', 'equipment']],
            'blocks' => [['id', 'updated_at', 'court_id', 'type', 'title', 'notes', 'block_date', 'start_time', 'end_time', 'max_players', 'price_per_player', 'participant_count', 'result_status']],
            'closures', 'closingCutoffs', 'courts', 'businessSettings', 'server_time',
        ])->assertJsonPath('bookings.0.id', $booking->id)->assertJsonPath('blocks.0.id', $block->id)
            ->assertJsonPath('blocks.0.max_players', 8)->assertJsonPath('blocks.0.price_per_player', '125.00')
            ->assertJsonPath('blocks.0.participant_count', 1)
            ->assertJsonPath('blocks.0.result_status', 'draft')
            ->assertJsonFragment(['id' => $manualBooking->id, 'customer' => 'Legacy Manual Booking'])
            ->assertJsonPath('closures.0.reason', 'Legacy closure')
            ->assertJsonPath('closingCutoffs.0.time_closing', '18:00');
        $response->assertJsonMissing(['id' => $participant->id]);
        $this->assertStringContainsString('+08:00', $response->json('server_time'));
        $this->assertSame(now('Asia/Manila')->toDateString(), $response->json('businessSettings.today'));

        $this->getJson('/guest-book/availability?court_id='.$court->id.'&date=2020-05-10')
            ->assertOk()->assertJsonPath('open_play.0.max_players', 8)
            ->assertJsonPath('open_play.0.price_per_player', 125)->assertJsonPath('open_play.0.joined', 1);
    }

    public function test_calendar_links_only_existing_customers_and_only_for_roles_with_customer_access(): void
    {
        BusinessSetting::query()->firstOrFail();
        $admin = $this->admin();
        $court = Court::create([
            'name' => 'Link Court', 'width' => 10, 'length' => 20, 'hourly_rate' => 500, 'status' => 'active',
        ]);
        $block = CourtBlock::create([
            'court_id' => $court->id, 'type' => 'open_play', 'title' => 'Link Test Open Play',
            'block_date' => '2020-05-10', 'start_time' => '11:00', 'end_time' => '12:00',
            'created_by' => $admin->user_id, 'max_players' => 8, 'price_per_player' => 125,
        ]);
        $bookedAccount = User::create([
            'username' => 'calendar-linked-account', 'name' => 'Booked Account',
            'email' => 'calendar-linked-account@example.test', 'password' => 'password', 'role' => 'user',
        ]);
        $unbookedAccount = User::create([
            'username' => 'calendar-unbooked-account', 'name' => 'Unbooked Account',
            'email' => 'calendar-unbooked-account@example.test', 'password' => 'password', 'role' => 'user',
        ]);
        $accountBooking = Booking::create([
            'user_id' => $bookedAccount->user_id, 'customer_name' => 'Booked Account',
            'court_id' => $court->id, 'court_block_id' => $block->id, 'date' => '2020-05-10',
            'start_time' => '11:00', 'end_time' => '12:00', 'status' => 'paid',
            'source' => 'online', 'amount' => 125,
        ]);
        $guestBooking = Booking::create([
            'customer_name' => 'Booked Guest', 'email' => 'calendar-booked-guest@example.test',
            'court_id' => $court->id, 'court_block_id' => $block->id, 'date' => '2020-05-10',
            'start_time' => '11:00', 'end_time' => '12:00', 'status' => 'paid',
            'source' => 'online', 'amount' => 125,
        ]);
        $result = OpenPlayResult::create([
            'court_block_id' => $block->id, 'open_play_title' => $block->title,
            'open_play_date' => $block->block_date->toDateString(), 'start_time' => $block->start_time,
            'end_time' => $block->end_time, 'court_label' => $court->name,
            'tokens_per_win' => 1, 'podiums_per_level' => 1, 'status' => 'draft',
        ]);
        $result->players()->create([
            'booking_id' => $accountBooking->id, 'user_id' => $bookedAccount->user_id,
            'player_type' => 'account', 'display_name' => 'Booked Account', 'is_active' => true,
        ]);
        $result->players()->create([
            'user_id' => $unbookedAccount->user_id, 'player_type' => 'account',
            'display_name' => 'Unbooked Account', 'is_active' => true,
        ]);
        $result->players()->create([
            'booking_id' => $guestBooking->id, 'player_type' => 'guest',
            'display_name' => 'Booked Guest', 'guest_email' => 'calendar-booked-guest@example.test',
            'is_active' => true,
        ]);
        $result->players()->create([
            'player_type' => 'guest', 'display_name' => 'Guest Only',
            'guest_email' => 'calendar-guest-only@example.test', 'is_active' => true,
        ]);

        $accountLookupQueries = 0;
        DB::listen(function (QueryExecuted $query) use (&$accountLookupQueries): void {
            $sql = strtolower($query->sql);
            if (str_contains($sql, 'bookings')
                && preg_match('/where\s+["`]?user_id["`]?\s+in\s*\(/', $sql) === 1) {
                $accountLookupQueries++;
            }
        });

        $calendarUrl = '/admin/bookings/calendar?from=2020-05-10&to=2020-05-10';
        $response = $this->getJson($calendarUrl)->assertOk();
        $participants = collect($response->json('blocks'))
            ->firstWhere('id', $block->id)['participants'];
        $participantsByName = collect($participants)->keyBy('name');

        $this->assertSame(
            route('admin.customers.index', ['highlight' => 'user-'.$bookedAccount->user_id]),
            $participantsByName['Booked Account']['customer_url'],
        );
        $this->assertArrayNotHasKey('customer_url', $participantsByName['Unbooked Account']);
        $this->assertSame(
            route('admin.customers.index', ['highlight' => 'booking-'.$guestBooking->id]),
            $participantsByName['Booked Guest']['customer_url'],
        );
        $this->assertArrayNotHasKey('customer_url', $participantsByName['Guest Only']);
        $this->assertSame(1, $accountLookupQueries);
        foreach ($participants as $participant) {
            $this->assertArrayNotHasKey('user_id', $participant);
            $this->assertArrayNotHasKey('guest_email', $participant);
            $this->assertArrayNotHasKey('_customer_user_id', $participant);
            $this->assertArrayNotHasKey('_customer_booking_id', $participant);
        }

        $staff = User::create([
            'username' => 'calendar-no-customers-access', 'name' => 'Calendar Staff',
            'email' => 'calendar-no-customers-access@example.test', 'password' => 'password',
            'role' => 'staff', 'permissions' => ['calendar_events.open_play'],
        ]);
        $this->actingAs($staff)->withSession([
            'access_version_user_id' => $staff->user_id,
            'access_version' => 1,
            'mfa_passed_at' => now()->timestamp,
            'mfa_passed_user_id' => $staff->user_id,
        ]);
        Auth::shouldUse(config('auth.multi_guard') ? 'staff' : 'web');
        $staffResponse = $this->getJson(role_route('admin.bookings.calendar').'?from=2020-05-10&to=2020-05-10')->assertOk();
        $staffParticipants = collect($staffResponse->json('blocks'))
            ->firstWhere('id', $block->id)['participants'];
        foreach ($staffParticipants as $participant) {
            $this->assertArrayNotHasKey('customer_url', $participant);
        }
        $this->assertSame(1, $accountLookupQueries);
    }

    public function test_endpoint_rejects_a_101_day_range_and_invalid_dates(): void
    {
        $this->admin();
        $this->getJson('/admin/bookings/calendar?from=2026-01-01&to=2026-04-11')->assertUnprocessable();
        $this->getJson('/admin/bookings/calendar?from=not-a-date&to=2026-01-02')->assertUnprocessable();
        $this->getJson('/admin/bookings/calendar?from=2026-01-03&to=2026-01-02')->assertUnprocessable();
    }

    public function test_endpoint_requires_admin_authentication_and_mfa(): void
    {
        $this->getJson('/admin/bookings/calendar?from=2020-01-01&to=2020-01-02')->assertUnauthorized();
        $this->admin(false);
        $this->get('/admin/bookings/calendar?from=2020-01-01&to=2020-01-02')
            ->assertRedirect(route(mfa_route_name('mfa.setup', 'admin')));
    }

    public function test_unchanged_calendar_range_returns_not_modified(): void
    {
        $this->admin();
        $url = '/admin/bookings/calendar?from=2020-01-01&to=2020-01-31';
        $etag = $this->getJson($url)->assertOk()->headers->get('ETag');
        $this->assertNotEmpty($etag);
        $this->withHeaders(['If-None-Match' => $etag])->get($url)->assertStatus(304)
            ->assertHeader('X-Venue-Date', now('Asia/Manila')->toDateString())
            ->assertHeader('X-Venue-Time');
    }
}

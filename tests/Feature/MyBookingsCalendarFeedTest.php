<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Court;
use App\Models\CourtBlock;
use App\Models\OpenPlayResult;
use App\Models\OpenPlayResultPlayer;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MyBookingsCalendarFeedTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-15 12:00:00', 'Asia/Manila'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_feed_is_owner_and_range_scoped_and_excludes_cancelled_bookings(): void
    {
        $owner = User::factory()->create(['role' => 'user']);
        $otherUser = User::factory()->create(['role' => 'user']);
        $court = Court::query()->create([
            'name' => 'Calendar Feed Court',
            'width' => 10,
            'length' => 20,
            'hourly_rate' => 200,
            'status' => 'active',
        ]);
        $pastBooking = $this->booking($owner, $court, '2026-12-01', 'paid');
        $cancelledBooking = $this->booking($owner, $court, '2026-12-10', 'cancelled');
        $otherBooking = $this->booking($otherUser, $court, '2026-12-11', 'paid');
        $outsideRangeBooking = $this->booking($owner, $court, '2026-11-30', 'paid');

        $response = $this->actingAs($owner, config('auth.multi_guard') ? 'customer' : null)
            ->getJson(route('user.bookings.calendar-feed', [
                'start' => '2026-12-01',
                'end' => '2026-12-31',
            ]))
            ->assertOk();
        $ids = array_column($response->json('bookings'), 'id');

        $this->assertSame([$pastBooking->id], $ids);
        $this->assertNotContains($cancelledBooking->id, $ids);
        $this->assertNotContains($otherBooking->id, $ids);
        $this->assertNotContains($outsideRangeBooking->id, $ids);
    }

    public function test_feed_rejects_ranges_longer_than_62_days(): void
    {
        $owner = User::factory()->create(['role' => 'user']);

        $this->actingAs($owner, config('auth.multi_guard') ? 'customer' : null)
            ->getJson(route('user.bookings.calendar-feed', [
                'start' => '2026-01-01',
                'end' => '2026-03-04',
            ]))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'range_too_large');
    }

    public function test_busy_feed_exposes_safe_open_play_capacity_and_book_url(): void
    {
        $owner = User::factory()->create(['role' => 'user']);
        $court = Court::query()->create([
            'name' => 'Open Play Feed Court',
            'width' => 10,
            'length' => 20,
            'hourly_rate' => 200,
            'status' => 'active',
        ]);
        $fullSession = $this->openPlayBlock($owner, $court, '20:00:00', 2);
        $partialSession = $this->openPlayBlock($owner, $court, '21:00:00', 4);
        $cancelledSession = $this->openPlayBlock($owner, $court, '22:00:00', 4);
        $removedSession = $this->openPlayBlock($owner, $court, '23:00:00', 4);

        foreach (range(1, 2) as $index) {
            $player = User::factory()->create(['role' => 'user']);
            $this->booking($player, $court, '2026-12-16', 'paid')
                ->update(['court_block_id' => $fullSession->id]);
        }

        $activePlayer = User::factory()->create(['role' => 'user']);
        $this->booking($activePlayer, $court, '2026-12-16', 'paid')
            ->update(['court_block_id' => $partialSession->id]);
        $cancelledPlayer = User::factory()->create(['role' => 'user']);
        $this->booking($cancelledPlayer, $court, '2026-12-16', 'cancelled')
            ->update(['court_block_id' => $partialSession->id]);
        $ownRegistration = $this->booking($owner, $court, '2026-12-16', 'paid');
        $ownRegistration->update(['court_block_id' => $partialSession->id]);
        $cancelledRegistration = $this->booking($owner, $court, '2026-12-16', 'cancelled');
        $cancelledRegistration->update(['court_block_id' => $cancelledSession->id]);
        $removedRegistration = $this->booking($owner, $court, '2026-12-16', 'paid');
        $removedRegistration->update(['court_block_id' => $removedSession->id]);

        $result = OpenPlayResult::query()->create([
            'court_block_id' => $partialSession->id,
            'open_play_title' => 'Private result title',
            'open_play_date' => '2026-12-16',
            'start_time' => '21:00:00',
            'end_time' => '22:00:00',
            'court_label' => $court->name,
            'tokens_per_win' => 1,
            'podiums_per_level' => 1,
            'minimum_tokens_for_placement' => 0,
            'status' => 'draft',
        ]);
        OpenPlayResultPlayer::query()->create([
            'open_play_result_id' => $result->id,
            'player_type' => 'guest',
            'display_name' => 'Removed player private name',
            'is_active' => false,
        ]);
        $removedResult = OpenPlayResult::query()->create([
            'court_block_id' => $removedSession->id,
            'open_play_title' => 'Removed registration result',
            'open_play_date' => '2026-12-16',
            'start_time' => '23:00:00',
            'end_time' => '00:00:00',
            'court_label' => $court->name,
            'tokens_per_win' => 1,
            'podiums_per_level' => 1,
            'minimum_tokens_for_placement' => 0,
            'status' => 'draft',
        ]);
        OpenPlayResultPlayer::query()->create([
            'open_play_result_id' => $removedResult->id,
            'booking_id' => $removedRegistration->id,
            'user_id' => $owner->user_id,
            'player_type' => 'account',
            'display_name' => $owner->name,
            'is_member_at_entry' => false,
            'wins' => 0,
            'losses' => 0,
            'is_active' => false,
        ]);

        $response = $this->actingAs($owner, config('auth.multi_guard') ? 'customer' : null)
            ->getJson(route('user.bookings.busy-feed', [
                'start' => '2026-12-16',
                'end' => '2026-12-17',
            ]))
            ->assertOk();
        $entries = collect($response->json('busy_ranges'))
            ->keyBy('open_play_id');
        $fullEntry = $entries->get($fullSession->id);
        $partialEntry = $entries->get($partialSession->id);
        $cancelledEntry = $entries->get($cancelledSession->id);
        $removedEntry = $entries->get($removedSession->id);

        $this->assertNotNull($fullEntry);
        $this->assertSame(0, $fullEntry['slots_left']);
        $this->assertSame(2, $fullEntry['capacity']);
        $this->assertFalse($fullEntry['joined']);
        $this->assertNull($fullEntry['registration_id']);
        $this->assertSame(
            route('book.index', [
                'date' => '2026-12-16',
                'time' => '20:00',
                'court' => $court->id,
                'court_block_id' => $fullSession->id,
            ]),
            $fullEntry['join_url']
        );

        $this->assertNotNull($partialEntry);
        $this->assertSame(2, $partialEntry['slots_left']);
        $this->assertSame(4, $partialEntry['capacity']);
        $this->assertTrue($partialEntry['joined']);
        $this->assertSame($ownRegistration->id, $partialEntry['registration_id']);
        $this->assertSame(
            [
                'court', 'start', 'end', 'type', 'open_play_id', 'slots_left',
                'capacity', 'join_url', 'joined', 'registration_id',
            ],
            array_keys($partialEntry)
        );
        $this->assertFalse($cancelledEntry['joined']);
        $this->assertNull($cancelledEntry['registration_id']);
        $this->assertFalse($removedEntry['joined']);
        $this->assertNull($removedEntry['registration_id']);
        $this->assertArrayNotHasKey('user_id', $partialEntry);
        $this->assertArrayNotHasKey('name', $partialEntry);
        $this->assertArrayNotHasKey('email', $partialEntry);
        $this->assertArrayNotHasKey('payment_reference_id', $partialEntry);
        $this->assertStringNotContainsString($activePlayer->name, json_encode($response->json('busy_ranges')));
        $this->assertStringNotContainsString($activePlayer->email, json_encode($response->json('busy_ranges')));
        $this->assertStringNotContainsString(
            'Removed player private name',
            json_encode($response->json('busy_ranges'))
        );
    }

    private function openPlayBlock(User $owner, Court $court, string $start, int $capacity): CourtBlock
    {
        $end = sprintf('%02d:00:00', ((int) substr($start, 0, 2) + 1) % 24);

        return CourtBlock::query()->create([
            'court_id' => $court->id,
            'type' => 'open_play',
            'title' => 'Private open play title',
            'block_date' => '2026-12-16',
            'start_time' => $start,
            'end_time' => $end,
            'max_players' => $capacity,
            'price_per_player' => 100,
            'created_by' => $owner->user_id,
        ]);
    }

    private function booking(User $user, Court $court, string $date, string $status): Booking
    {
        return Booking::query()->create([
            'user_id' => $user->user_id,
            'customer_name' => $user->name,
            'contact_number' => '09171234567',
            'email' => $user->email,
            'court_id' => $court->id,
            'date' => $date,
            'start_time' => '11:00:00',
            'end_time' => '12:00:00',
            'amount' => 200,
            'given_used' => 50,
            'reserved_used' => 50,
            'cash_due' => 100,
            'cash_paid' => 100,
            'status' => $status,
            'source' => 'online',
        ]);
    }
}

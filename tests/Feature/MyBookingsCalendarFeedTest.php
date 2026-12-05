<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Court;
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

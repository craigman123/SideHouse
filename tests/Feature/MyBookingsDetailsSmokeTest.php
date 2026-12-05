<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Court;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MyBookingsDetailsSmokeTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_read_booking_details(): void
    {
        [$owner, , $booking] = $this->bookingFixture();
        $guard = config('auth.multi_guard') ? 'customer' : null;

        $this->actingAs($owner, $guard)
            ->getJson(route('user.bookings.details', ['booking' => $booking->id]))
            ->assertOk()
            ->assertJsonPath('booking_code', 'Booking #'.$booking->id)
            ->assertJsonPath('court', 'Details Test Court')
            ->assertJsonPath('given_used', 25)
            ->assertJsonPath('reserved_used', 25)
            ->assertJsonPath('cash_paid', 150);
    }

    public function test_another_user_is_blocked_from_booking_details(): void
    {
        [, $otherUser, $booking] = $this->bookingFixture();
        $guard = config('auth.multi_guard') ? 'customer' : null;

        $this->actingAs($otherUser, $guard)
            ->getJson(route('user.bookings.details', ['booking' => $booking->id]))
            ->assertNotFound();
    }

    private function bookingFixture(): array
    {
        $owner = User::factory()->create(['role' => 'user']);
        $otherUser = User::factory()->create(['role' => 'user']);
        $court = Court::query()->create([
            'name' => 'Details Test Court',
            'width' => 10,
            'length' => 20,
            'hourly_rate' => 200,
            'status' => 'active',
        ]);
        $booking = Booking::query()->create([
            'user_id' => $owner->user_id,
            'customer_name' => $owner->name,
            'contact_number' => '09171234567',
            'email' => $owner->email,
            'court_id' => $court->id,
            'date' => '2030-05-16',
            'start_time' => '11:00:00',
            'end_time' => '12:00:00',
            'amount' => 200,
            'given_used' => 25,
            'reserved_used' => 25,
            'cash_due' => 150,
            'cash_paid' => 150,
            'status' => 'paid',
            'source' => 'online',
        ]);

        return [$owner, $otherUser, $booking];
    }
}

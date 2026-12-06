<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Court;
use App\Models\CourtBlock;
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

    public function test_open_play_registration_details_are_owner_only_and_use_safe_receipt_fields(): void
    {
        [$owner, , $registration] = $this->openPlayRegistrationFixture();
        $guard = config('auth.multi_guard') ? 'customer' : null;

        $this->actingAs($owner, $guard)
            ->getJson(route('user.bookings.open-play.details', ['registration' => $registration->id]))
            ->assertOk()
            ->assertJsonPath('booking_code', 'Booking #'.$registration->id)
            ->assertJsonPath('session_title', 'Details Open Play')
            ->assertJsonPath('date', '2035-05-16')
            ->assertJsonPath('start_time', '18:00:00')
            ->assertJsonPath('end_time', '20:00:00')
            ->assertJsonPath('amount', 200)
            ->assertJsonPath('qr_image_data', null)
            ->assertJsonPath('can_cancel', true)
            ->assertJsonPath('cancel_url', route('user.bookings.cancel', ['booking' => $registration->id]))
            ->assertJsonMissingPath('email')
            ->assertJsonMissingPath('customer_name');
    }

    public function test_another_user_is_blocked_from_open_play_registration_details(): void
    {
        [, $otherUser, $registration] = $this->openPlayRegistrationFixture();
        $guard = config('auth.multi_guard') ? 'customer' : null;

        $this->actingAs($otherUser, $guard)
            ->getJson(route('user.bookings.open-play.details', ['registration' => $registration->id]))
            ->assertNotFound();
    }

    private function openPlayRegistrationFixture(): array
    {
        [$owner, $otherUser, $registration] = $this->bookingFixture();
        $block = CourtBlock::query()->create([
            'court_id' => $registration->court_id,
            'type' => 'open_play',
            'title' => 'Details Open Play',
            'block_date' => '2035-05-16',
            'start_time' => '18:00:00',
            'end_time' => '20:00:00',
            'max_players' => 8,
            'price_per_player' => 100,
            'created_by' => $owner->user_id,
        ]);
        $registration->update([
            'court_block_id' => $block->id,
            'date' => '2035-05-16',
            'start_time' => '18:00:00',
            'end_time' => '20:00:00',
        ]);

        return [$owner, $otherUser, $registration];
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

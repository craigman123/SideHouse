<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Booking;
use App\Models\BookingSlot;
use App\Models\Court;
use App\Models\Equipment;
use App\Models\PaymentReference;
use App\Models\Receipt;
use App\Models\User;
use App\Support\GuardSessionState;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Feature\Concerns\UsesMultiGuardEnvironment;
use Tests\TestCase;

class CustomerBookingDetailsTest extends TestCase
{
    use RefreshDatabase;
    use UsesMultiGuardEnvironment;

    private int $sequence = 0;

    protected function setUp(): void
    {
        $this->setMultiGuardEnvironment(true);
        parent::setUp();
        config(['cache.default' => 'array']);
    }

    protected function tearDown(): void
    {
        Auth::shouldUse('web');
        parent::tearDown();
        $this->restoreMultiGuardEnvironment();
    }

    public function test_admin_owner_and_staff_with_spending_permission_receive_booking_details_and_receipt_qr(): void
    {
        $fixture = $this->bookingFixture('paid', true);

        foreach (['admin', 'owner', 'staff'] as $role) {
            $user = $this->user($role);
            if ($role === 'staff') {
                $user->forceFill(['permissions' => [
                    'customers.view',
                    'customers.view_spending',
                    'bookings.view',
                    'activity_logs.view',
                ]])->save();
            }

            Auth::forgetGuards();
            $response = $this->signIn($user)->getJson($this->detailsPath($role, $fixture['booking']->id));

            $response->assertOk()
                ->assertJsonPath('booking.court', 'Details Test Court')
                ->assertJsonPath('booking.slots.0.date', '2027-02-03')
                ->assertJsonPath('booking.slots.1.date', '2027-02-04')
                ->assertJsonPath('booking.duration_minutes', 120)
                ->assertJsonPath('booking.payment_status', 'paid')
                ->assertJsonPath('booking.amount', 500)
                ->assertJsonPath('booking.payment_reference', $fixture['payment']->id)
                ->assertJsonPath('booking.equipment.0.name', 'Rental Racket')
                ->assertJsonPath('booking.equipment.0.quantity', 2)
                ->assertJsonPath('booking.qr.label', 'Receipt verification QR');
            $this->assertStringStartsWith('data:image/svg+xml;base64,', $response->json('booking.qr.image_data'));
            $this->assertStringNotContainsString($fixture['receipt']->receipt_token, $response->getContent());
        }
    }

    public function test_staff_without_spending_permission_gets_neither_amount_reference_nor_qr(): void
    {
        $fixture = $this->bookingFixture('paid', true);
        $staff = $this->user('staff');
        $staff->forceFill(['permissions' => ['customers.view', 'bookings.view']])->save();

        $response = $this->signIn($staff)
            ->getJson($this->detailsPath('staff', $fixture['booking']->id));

        $response->assertOk()
            ->assertJsonMissingPath('booking.amount')
            ->assertJsonMissingPath('booking.payment_reference')
            ->assertJsonMissingPath('booking.qr');
    }

    public function test_paid_receipt_qr_also_requires_bookings_view(): void
    {
        $fixture = $this->bookingFixture('paid', true);
        $staff = $this->user('staff');
        $staff->forceFill(['permissions' => ['customers.view', 'customers.view_spending']])->save();

        $response = $this->signIn($staff)
            ->getJson($this->detailsPath('staff', $fixture['booking']->id));

        $response->assertOk()
            ->assertJsonPath('booking.amount', 500)
            ->assertJsonPath('booking.payment_reference', $fixture['payment']->id)
            ->assertJsonMissingPath('booking.qr');
    }

    public function test_pending_qr_requires_a_future_expiry_and_cancelled_bookings_have_no_qr(): void
    {
        $staff = $this->user('staff');
        $staff->forceFill(['permissions' => [
            'customers.view',
            'customers.view_spending',
            'bookings.view',
        ]])->save();

        $pending = $this->bookingFixture('pending', false, true);
        $expired = $this->bookingFixture('pending', false, false);
        $expired['payment']->forceFill(['qr_code_expires_at' => now()->subMinute()])->save();
        $cancelled = $this->bookingFixture('cancelled', false, true);
        $expiredBooking = $this->bookingFixture('expired', false, true);

        foreach ([
            [$pending, true],
            [$expired, false],
            [$cancelled, false],
            [$expiredBooking, false],
        ] as [$fixture, $hasQr]) {
            Auth::forgetGuards();
            $response = $this->signIn($staff)
                ->getJson($this->detailsPath('staff', $fixture['booking']->id));
            $response->assertOk();
            $this->assertSame($hasQr, $response->json('booking.qr') !== null);
            if ($hasQr) {
                $this->assertSame('Payment QR', $response->json('booking.qr.label'));
                $this->assertSame('https://paymongo.example/qr.png', $response->json('booking.qr.image_url'));
            }
        }
    }

    public function test_access_is_required_and_a_missing_booking_returns_not_found(): void
    {
        $fixture = $this->bookingFixture('pending');
        $user = $this->user('user');

        $this->signIn($user, 'admin')
            ->getJson($this->detailsPath('admin', $fixture['booking']->id))
            ->assertForbidden();

        Auth::forgetGuards();
        $this->signIn($this->user('admin'))
            ->getJson($this->detailsPath('admin', 999999))
            ->assertNotFound();
    }

    public function test_history_is_limited_to_one_query_and_formats_reschedule_and_initial_walk_in(): void
    {
        $fixture = $this->bookingFixture('paid', true);
        ActivityLog::query()->create([
            'user_name' => 'Admin Actor',
            'action' => 'calendar.admin_override',
            'subject_type' => 'Booking',
            'subject_id' => (string) $fixture['booking']->id,
            'properties' => [
                'old_time' => null,
                'new_time' => ['date' => '2027-02-03', 'start' => '18:00', 'end' => '20:00'],
            ],
        ]);
        ActivityLog::query()->create([
            'user_name' => 'Owner Actor',
            'action' => 'booking.rescheduled',
            'subject_type' => 'Booking',
            'subject_id' => (string) $fixture['booking']->id,
            'properties' => [
                'old_date' => '2027-02-03',
                'old_start_time' => '18:00:00',
                'old_end_time' => '20:00:00',
                'new_date' => '2027-02-04',
                'new_start_time' => '19:00:00',
                'new_end_time' => '21:00:00',
            ],
        ]);

        $admin = $this->user('admin');
        $authenticatedRequest = $this->signIn($admin);
        $activityQueries = 0;
        DB::listen(static function (QueryExecuted $query) use (&$activityQueries): void {
            if (str_contains(strtolower($query->sql), 'activity_logs')) {
                $activityQueries++;
            }
        });

        $response = $authenticatedRequest->getJson($this->detailsPath('admin', $fixture['booking']->id));

        $response->assertOk()
            ->assertJsonPath('booking.schedule_history.0.event', 'rescheduled')
            ->assertJsonPath('booking.schedule_history.0.old.date', '2027-02-03')
            ->assertJsonPath('booking.schedule_history.0.new.date', '2027-02-04')
            ->assertJsonPath('booking.schedule_history.1.event', 'created');
        $this->assertSame(1, $activityQueries);
    }

    public function test_booking_details_endpoint_is_throttled(): void
    {
        $admin = $this->user('admin');
        $fixture = $this->bookingFixture('pending');
        RateLimiter::clear('customer-booking-details');

        for ($attempt = 0; $attempt < 30; $attempt++) {
            Auth::forgetGuards();
            $this->signIn($admin)
                ->getJson($this->detailsPath('admin', $fixture['booking']->id))
                ->assertOk();
        }

        Auth::forgetGuards();
        $this->signIn($admin)
            ->getJson($this->detailsPath('admin', $fixture['booking']->id))
            ->assertTooManyRequests();
    }

    private function bookingFixture(string $status, bool $confirmed = false, bool $includeQr = false): array
    {
        $this->sequence++;
        $court = Court::query()->create([
            'name' => 'Details Test Court',
            'width' => 10,
            'length' => 20,
            'hourly_rate' => 500,
            'status' => 'active',
        ]);
        $payment = PaymentReference::withoutEvents(static fn (): PaymentReference => PaymentReference::query()->create([
            'payment_method' => 'qrph',
            'amount' => 1000,
            'confirmed_at' => $confirmed ? now() : null,
            'qr_image_url' => $includeQr ? 'https://paymongo.example/qr.png' : null,
            'qr_code_expires_at' => $includeQr ? now()->addHour() : null,
        ]));
        $booking = Booking::query()->create([
            'customer_name' => 'Booking Details Customer',
            'email' => 'details@example.test',
            'contact_number' => '09123456789',
            'court_id' => $court->id,
            'payment_reference_id' => $payment->id,
            'date' => '2027-02-03',
            'start_time' => '18:00:00',
            'end_time' => '20:00:00',
            'amount' => 500,
            'payment_method' => 'qrph',
            'status' => $status,
            'source' => 'walk-in',
            'notes' => 'Door code and other customer note.',
            'expires_at' => $status === 'pending' ? now()->addHour() : null,
        ]);
        BookingSlot::query()->create([
            'booking_id' => $booking->id,
            'court_id' => $court->id,
            'date' => '2027-02-03',
            'start_time' => '18:00:00',
            'end_time' => '19:00:00',
            'price' => 250,
        ]);
        $equipment = Equipment::query()->create([
            'name' => 'Rental Racket',
            'price' => 100,
            'stock_total' => 10,
        ]);
        $booking->equipment()->create([
            'equipment_id' => $equipment->id,
            'quantity' => 2,
            'price_each' => 100,
        ]);
        BookingSlot::query()->create([
            'booking_id' => $booking->id,
            'court_id' => $court->id,
            'date' => '2027-02-04',
            'start_time' => '00:00:00',
            'end_time' => '01:00:00',
            'price' => 250,
        ]);

        $receipt = null;
        if ($confirmed) {
            $receipt = Receipt::query()->create([
                'payment_reference_id' => $payment->id,
                'receipt_number' => 'SH-DETAILS-'.str_pad((string) $this->sequence, 4, '0', STR_PAD_LEFT),
                'receipt_token' => str_repeat('r', 64),
            ]);
        }

        return compact('court', 'payment', 'booking', 'receipt');
    }

    private function user(string $role): User
    {
        return User::factory()->create(['role' => $role]);
    }

    private function signIn(User $user, ?string $guard = null): self
    {
        $guard ??= $user->role === 'user' ? 'customer' : $user->role;
        $this->actingAs($user, $guard);
        $session = [
            GuardSessionState::key('mfa_passed_at', $guard) => now()->timestamp,
            GuardSessionState::key('mfa_passed_user_id', $guard) => $user->user_id,
            GuardSessionState::key('access_version_user_id', $guard) => $user->user_id,
            GuardSessionState::key('access_version', $guard) => (int) $user->fresh()->access_version,
        ];

        return $this->withSession($session);
    }

    private function detailsPath(string $role, int $bookingId): string
    {
        return route($role.'.customers.booking-details', $bookingId);
    }
}

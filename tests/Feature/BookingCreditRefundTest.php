<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Court;
use App\Models\CreditTransaction;
use App\Models\CreditWallet;
use App\Models\PaymentReference;
use App\Models\User;
use App\Services\CreditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BookingCreditRefundTest extends TestCase
{
    use RefreshDatabase;

    public function test_given_only_refunds_as_given_credit(): void
    {
        $result = $this->refund(['given_used' => 100], ['given_balance' => 0, 'reserved_balance' => 0]);

        $this->assertSame(100, $result['wallet']->fresh()->given_balance);
        $this->assertSame(0, $result['wallet']->fresh()->reserved_balance);
    }

    public function test_qrph_only_refunds_as_reserved_credit(): void
    {
        $result = $this->refund(['cash_paid' => 100], ['given_balance' => 0, 'reserved_balance' => 0]);

        $this->assertSame(0, $result['wallet']->fresh()->given_balance);
        $this->assertSame(100, $result['wallet']->fresh()->reserved_balance);
    }

    public function test_qrph_and_given_refunds_each_to_its_source(): void
    {
        $result = $this->refund(
            ['given_used' => 40, 'cash_paid' => 60],
            ['given_balance' => 0, 'reserved_balance' => 0]
        );

        $this->assertSame(40, $result['wallet']->fresh()->given_balance);
        $this->assertSame(60, $result['wallet']->fresh()->reserved_balance);
    }

    public function test_reserved_only_stays_reserved_credit(): void
    {
        $result = $this->refund(['reserved_used' => 100], ['given_balance' => 0, 'reserved_balance' => 0]);

        $this->assertSame(0, $result['wallet']->fresh()->given_balance);
        $this->assertSame(100, $result['wallet']->fresh()->reserved_balance);
    }

    public function test_qrph_given_and_reserved_refunds_mixed_split(): void
    {
        $result = $this->refund(
            ['given_used' => 30, 'reserved_used' => 20, 'cash_paid' => 50],
            ['given_balance' => 0, 'reserved_balance' => 0]
        );

        $this->assertSame(30, $result['wallet']->fresh()->given_balance);
        $this->assertSame(70, $result['wallet']->fresh()->reserved_balance);
    }

    public function test_double_cancel_never_refunds_twice(): void
    {
        $setup = $this->refund(['given_used' => 100], ['given_balance' => 0, 'reserved_balance' => 0]);

        $setup['booking']->update(['status' => 'cancelled']);
        app(CreditService::class)->refundForCancellation($setup['booking'], $setup['user']);

        $this->assertSame(100, $setup['wallet']->fresh()->given_balance);
        $this->assertSame(1, CreditTransaction::where('booking_id', $setup['booking']->id)
            ->where('reason', 'booking_cancellation')
            ->count());
    }

    public function test_old_booking_without_stored_split_keeps_old_no_refund_behavior(): void
    {
        $setup = $this->refund(
            ['given_used' => 0, 'reserved_used' => 0, 'cash_paid' => 0, 'cash_due' => 0, 'amount' => 100],
            ['given_balance' => 0, 'reserved_balance' => 0]
        );

        $this->assertSame(0, $setup['wallet']->fresh()->given_balance);
        $this->assertSame(0, $setup['wallet']->fresh()->reserved_balance);
        $this->assertSame(0, CreditTransaction::where('booking_id', $setup['booking']->id)->count());
    }

    public function test_every_cancellation_entry_point_uses_the_shared_cancellation_and_refund_services(): void
    {
        $customerController = file_get_contents(app_path('Http/Controllers/User/User_UserController.php'));
        $guestController = file_get_contents(app_path('Http/Controllers/Guest/GuestBookingController.php'));
        $adminController = file_get_contents(app_path('Http/Controllers/Admin/BookingController.php'));
        $service = file_get_contents(app_path('Services/BookingCancellationService.php'));

        $this->assertIsString($customerController);
        $this->assertIsString($guestController);
        $this->assertIsString($adminController);
        $this->assertIsString($service);
        $this->assertStringContainsString("cancelOne(\$booking, \$user, 'customer')", $customerController);
        $this->assertStringContainsString('cancelGuestCheckout($booking)', $guestController);
        $this->assertStringContainsString('cancelOne($booking, $actor, $role', $adminController);
        $this->assertStringContainsString('refundForCancellation($locked, $beneficiary, $actor)', $service);
    }

    private function refund(array $bookingOverrides, array $walletOverrides): array
    {
        static $sequence = 0;
        $sequence++;

        $user = User::create([
            'name' => 'Refund User',
            'username' => 'refund'.$sequence,
            'email' => 'refund'.$sequence.'@example.test',
            'password' => 'password',
            'role' => 'user',
        ]);
        $wallet = CreditWallet::create(array_merge([
            'user_id' => $user->user_id,
            'given_balance' => 0,
            'reserved_balance' => 0,
        ], $walletOverrides));
        $court = Court::create([
            'name' => 'Refund Court',
            'width' => 10,
            'length' => 20,
            'hourly_rate' => 100,
            'status' => 'active',
        ]);
        $reference = PaymentReference::create(array_merge([
            'payment_method' => 'qrph',
            'amount' => 100,
            'given_used' => 0,
            'reserved_used' => 0,
            'cash_due' => 0,
            'cash_paid' => 0,
            'confirmed_at' => now(),
            'matched_credit_user_id' => $user->user_id,
        ], $bookingOverrides));
        $booking = Booking::create(array_merge([
            'user_id' => $user->user_id,
            'customer_name' => 'Refund User',
            'court_id' => $court->id,
            'payment_reference_id' => $reference->id,
            'date' => now()->addDay()->toDateString(),
            'start_time' => '18:00',
            'end_time' => '19:00',
            'amount' => 100,
            'given_used' => 0,
            'reserved_used' => 0,
            'cash_due' => 0,
            'cash_paid' => 0,
            'payment_method' => 'qrph',
            'status' => 'paid',
            'confirmed_at' => now(),
        ], $bookingOverrides));

        $result = app(CreditService::class)->refundForCancellation($booking, $user);

        return [
            'result' => $result,
            'booking' => $booking,
            'reference' => $reference,
            'user' => $user,
            'wallet' => $wallet,
        ];
    }
}

<?php

namespace Tests\Feature;

use App\Jobs\SendBookingCancellationEmail;
use App\Mail\BookingCancellationMail;
use App\Models\ActivityLog;
use App\Models\Booking;
use App\Models\Court;
use App\Models\CourtBlock;
use App\Models\CreditPaymentHold;
use App\Models\CreditTransaction;
use App\Models\CreditWallet;
use App\Models\Notification;
use App\Models\PaymentReference;
use App\Models\User;
use App\Support\GuardSessionState;
use App\Services\CreditService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactionsManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;

class BookingCancellationTest extends TestCase
{
    use RefreshDatabase;

    private static int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $transactionsManager = new DatabaseTransactionsManager([]);
        $this->app->instance('db.transactions', $transactionsManager);
        DB::connection()->setTransactionManager($transactionsManager);
        Carbon::setTestNow(Carbon::parse('2030-05-15 10:00:00', 'Asia/Manila'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_cancel_permission_is_role_scoped_and_customers_keep_their_own_booking_route(): void
    {
        Queue::fake();
        $customer = $this->user('user');
        $otherCustomer = $this->user('user');
        $staff = $this->user('staff', ['bookings.cancel']);
        $unauthorizedStaff = $this->user('staff', ['bookings.view']);
        $booking = $this->booking(['user_id' => $customer->user_id]);

        $this->postAs($unauthorizedStaff, $this->cancelUri($unauthorizedStaff, $booking))
            ->assertForbidden();
        $this->assertSame('pending', $booking->fresh()->status);

        $this->postAs($staff, $this->cancelUri($staff, $booking))
            ->assertOk()->assertJsonPath('message', 'Booking cancelled.');
        $this->assertSame('cancelled', $booking->fresh()->status);

        $otherBooking = $this->booking(['user_id' => $otherCustomer->user_id]);
        $this->postAs($customer, route('user.bookings.cancel', ['booking' => $otherBooking->id]))
            ->assertForbidden();
        $this->assertSame('pending', $otherBooking->fresh()->status);

        $customerBooking = $this->booking(['user_id' => $customer->user_id]);
        $this->postAs($customer, route('user.bookings.cancel', ['booking' => $customerBooking->id]))
            ->assertOk();
        $this->assertSame('cancelled', $customerBooking->fresh()->status);

        $customerAdminRoute = $this->postAs($customer, '/admin/bookings/'.$otherBooking->id.'/cancel');
        if (config('auth.multi_guard')) {
            $customerAdminRoute->assertUnauthorized();
        } else {
            $customerAdminRoute->assertForbidden();
        }
    }

    public function test_staff_admin_and_owner_are_locked_out_of_pending_bookings_until_the_payment_hold_expires(): void
    {
        Queue::fake();
        $customer = $this->user('user');
        $staff = $this->user('staff', ['bookings.cancel', 'bookings.edit']);
        $admin = $this->user('admin');
        $owner = $this->user('owner');
        $wallet = CreditWallet::query()->create([
            'user_id' => $customer->user_id,
            'given_balance' => 0,
            'reserved_balance' => 0,
        ]);
        $reference = $this->paymentReference($customer, [
            'amount' => 300,
            'given_used' => 100,
            'reserved_used' => 0,
            'cash_due' => 300,
            'cash_paid' => 0,
            'credit_status' => 'held',
            'credit_held_at' => now(),
        ]);
        $hold = CreditPaymentHold::query()->create([
            'payment_reference_id' => $reference->id,
            'user_id' => $customer->user_id,
            'given_held' => 100,
            'reserved_held' => 0,
            'status' => 'held',
            'held_at' => now(),
        ]);
        $target = $this->booking([
            'user_id' => $customer->user_id,
            'payment_reference_id' => $reference->id,
            'date' => '2030-05-16',
            'amount' => 200,
            'given_used' => 100,
            'cash_due' => 100,
            'expires_at' => now()->addMinutes(15),
        ]);
        $sibling = $this->booking([
            'user_id' => $customer->user_id,
            'payment_reference_id' => $reference->id,
            'court_id' => $target->court_id,
            'date' => '2030-05-17',
            'amount' => 200,
            'cash_due' => 200,
        ]);
        $holdBefore = $hold->fresh()->getAttributes();

        foreach ([$staff, $admin, $owner] as $actor) {
            $message = "Awaiting payment. This booking is locked until it's paid or the hold expires at May 15, 2030 10:15 AM.";
            $this->postAs($actor, $this->cancelUri($actor, $target))
                ->assertUnprocessable()
                ->assertJsonPath('message', $message);
            $this->patchAs($actor, $this->bookingUri($actor, $target), [
                'contact_number' => '09179998888',
            ])->assertUnprocessable()->assertJsonPath('message', $message);
            $this->patchAs($actor, $this->bookingUri($actor, $target), [
                'amount' => 300,
            ])->assertUnprocessable()->assertJsonPath('message', $message);
            $this->patchAs($actor, $this->bookingUri($actor, $target), [
                'status' => 'paid',
            ])->assertUnprocessable()->assertJsonPath('message', $message);
            $this->patchAs($actor, $this->bookingUri($actor, $target), [
                'date' => '2030-05-16',
                'start_time' => '13:00',
                'end_time' => '14:00',
                'dry_run' => true,
            ])->assertUnprocessable()->assertJsonPath('message', $message);
            $this->patchAs($actor, $this->bookingUri($actor, $target), [
                'date' => '2030-05-16',
                'start_time' => '13:00',
                'end_time' => '14:00',
            ])->assertUnprocessable()->assertJsonPath('message', $message);
        }

        $target->expires_at = now()->subSecond();
        $target->save();
        foreach ([$staff, $admin, $owner] as $index => $actor) {
            $date = '2030-05-'.(18 + $index);
            $this->patchAs($actor, $this->bookingUri($actor, $target), [
                'contact_number' => '09179998888',
            ])->assertOk();
            $this->patchAs($actor, $this->bookingUri($actor, $target), [
                'date' => $date,
                'start_time' => '13:00',
                'end_time' => '14:00',
            ])->assertOk();
        }

        $this->assertSame('pending', $target->fresh()->status);
        $this->assertSame('2030-05-20', $target->fresh()->date->toDateString());
        $this->assertSame('pending', $sibling->fresh()->status);
        $this->assertSame(0, $wallet->fresh()->given_balance);
        $this->assertSame(0, $wallet->fresh()->reserved_balance);
        $this->assertSame($holdBefore, $hold->fresh()->getAttributes());
        $this->assertSame('held', $reference->fresh()->credit_status);
        $this->assertSame(0, ActivityLog::query()->where('action', 'booking.cancelled')->count());
        Queue::assertNothingPushed();
    }

    public function test_expired_pending_holds_can_be_cancelled_by_staff_admin_and_owner(): void
    {
        Queue::fake();
        $actors = [
            $this->user('staff', ['bookings.cancel']),
            $this->user('admin'),
            $this->user('owner'),
        ];

        foreach ($actors as $actor) {
            $customer = $this->user('user');
            $wallet = CreditWallet::query()->create([
                'user_id' => $customer->user_id,
                'given_balance' => 0,
                'reserved_balance' => 0,
            ]);
            $reference = $this->paymentReference($customer, [
                'credit_status' => 'held',
                'credit_held_at' => now()->subMinutes(20),
            ]);
            CreditPaymentHold::query()->create([
                'payment_reference_id' => $reference->id,
                'user_id' => $customer->user_id,
                'given_held' => 0,
                'reserved_held' => 0,
                'status' => 'held',
                'held_at' => now()->subMinutes(20),
            ]);
            $booking = $this->booking([
                'payment_reference_id' => $reference->id,
                'expires_at' => now()->subSecond(),
            ]);

            $this->postAs($actor, $this->cancelUri($actor, $booking))->assertOk();
            $this->assertSame('cancelled', $booking->fresh()->status);
            $this->assertSame('released', $reference->fresh()->credit_status);
            $this->assertSame(0, $wallet->fresh()->given_balance);
            $this->assertSame(0, $wallet->fresh()->reserved_balance);
        }
    }

    public function test_customer_can_self_cancel_a_pending_booking_during_its_payment_hold(): void
    {
        Queue::fake();
        $customer = $this->user('user');
        $booking = $this->booking([
            'user_id' => $customer->user_id,
            'expires_at' => now()->addMinutes(15),
        ]);

        $this->postAs($customer, route('user.bookings.cancel', ['booking' => $booking->id]))->assertOk();

        $this->assertSame('cancelled', $booking->fresh()->status);
    }

    public function test_paid_booking_is_not_locked_by_a_future_expiry_timestamp(): void
    {
        $admin = $this->user('admin');
        $booking = $this->booking([
            'status' => 'paid',
            'expires_at' => now()->addMinutes(15),
        ]);

        $this->patchAs($admin, $this->bookingUri($admin, $booking), [
            'contact_number' => '09179998888',
        ])->assertOk();

        $this->assertSame('paid', $booking->fresh()->status);
        $this->assertSame('09179998888', $booking->fresh()->contact_number);
    }

    public function test_staff_cannot_cancel_ended_bookings_but_admin_and_owner_can(): void
    {
        Queue::fake();
        $staff = $this->user('staff', ['bookings.cancel']);
        $admin = $this->user('admin');
        $owner = $this->user('owner');
        $staffPastBooking = $this->booking([
            'date' => '2030-05-15',
            'start_time' => '08:00:00',
            'end_time' => '10:00:00',
        ]);

        $this->postAs($staff, $this->cancelUri($staff, $staffPastBooking))
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Staff can only cancel bookings that have not ended.');
        $this->assertSame('pending', $staffPastBooking->fresh()->status);

        $adminPastBooking = $this->booking(['date' => '2030-05-10']);
        $this->postAs($admin, $this->cancelUri($admin, $adminPastBooking))->assertOk();
        $this->assertSame('cancelled', $adminPastBooking->fresh()->status);

        $ownerPastBooking = $this->booking(['date' => '2030-05-10']);
        $this->postAs($owner, $this->cancelUri($owner, $ownerPastBooking))->assertOk();
        $this->assertSame('cancelled', $ownerPastBooking->fresh()->status);
    }

    public function test_staff_open_play_block_applies_to_linked_and_legacy_participants_only(): void
    {
        Queue::fake();
        $staff = $this->user('staff', ['bookings.cancel']);
        $admin = $this->user('admin');
        $owner = $this->user('owner');
        $court = $this->court();

        $directEvent = $this->openPlay($court, $admin);
        $direct = $this->booking([
            'court_id' => $court->id,
            'court_block_id' => $directEvent->id,
            'date' => '2030-05-15',
            'start_time' => '11:00:00',
            'end_time' => '12:00:00',
        ]);
        $this->postAs($staff, $this->cancelUri($staff, $direct))
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Staff cannot cancel bookings linked to open play. An owner or admin must cancel this booking.');
        $this->assertSame('pending', $direct->fresh()->status);

        $legacyEvent = $this->openPlay($court, $admin, ['start_time' => '13:00:00', 'end_time' => '14:00:00']);
        $legacy = $this->booking([
            'court_id' => $court->id,
            'date' => '2030-05-15',
            'start_time' => '13:00:00',
            'end_time' => '14:00:00',
            'source' => 'online',
        ]);
        $this->postAs($staff, $this->cancelUri($staff, $legacy))
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Staff cannot cancel bookings linked to open play. An owner or admin must cancel this booking.');
        $this->assertSame('pending', $legacy->fresh()->status);

        $this->postAs($admin, $this->cancelUri($admin, $direct))->assertOk();
        $this->postAs($owner, $this->cancelUri($owner, $legacy))->assertOk();
        $this->assertSame('cancelled', $direct->fresh()->status);
        $this->assertSame('cancelled', $legacy->fresh()->status);
        $this->assertNotNull($legacyEvent);
    }

    public function test_staff_paid_cancel_refunds_each_split_and_logs_the_canceller(): void
    {
        Queue::fake();
        $staff = $this->user('staff', ['bookings.cancel']);
        $cases = [
            ['given only', ['given_used' => 100], 100, 0],
            ['QR Ph only', ['cash_due' => 100, 'cash_paid' => 100], 0, 100],
            ['reserved only', ['reserved_used' => 100], 0, 100],
            ['QR Ph and given', ['given_used' => 40, 'cash_due' => 60, 'cash_paid' => 60], 40, 60],
            ['all three', ['given_used' => 30, 'reserved_used' => 20, 'cash_due' => 50, 'cash_paid' => 50], 30, 70],
        ];

        foreach ($cases as [$label, $split, $expectedGiven, $expectedReserved]) {
            $customer = $this->user('user');
            $wallet = CreditWallet::query()->create([
                'user_id' => $customer->user_id,
                'given_balance' => 0,
                'reserved_balance' => 0,
            ]);
            $reference = $this->paymentReference($customer, array_merge([
                'amount' => 100,
                'given_used' => $split['given_used'] ?? 0,
                'reserved_used' => $split['reserved_used'] ?? 0,
                'cash_due' => $split['cash_due'] ?? 0,
                'cash_paid' => $split['cash_paid'] ?? 0,
            ], $split));
            $booking = $this->booking(array_merge([
                'user_id' => $customer->user_id,
                'payment_reference_id' => $reference->id,
                'date' => '2030-05-16',
                'status' => 'paid',
                'amount' => 100,
                'given_used' => 0,
                'reserved_used' => 0,
                'cash_due' => 0,
                'cash_paid' => 0,
            ], $split));

            $this->postAs($staff, $this->cancelUri($staff, $booking), ['reason' => 'Venue schedule change'])->assertOk();

            $this->assertSame('cancelled', $booking->fresh()->status, $label);
            $this->assertSame($expectedGiven, $wallet->fresh()->given_balance, $label);
            $this->assertSame($expectedReserved, $wallet->fresh()->reserved_balance, $label);
            $this->assertDatabaseHas('credit_transactions', [
                'booking_id' => $booking->id,
                'created_by' => $staff->user_id,
                'reason' => 'booking_cancellation',
            ]);
            $cancelLog = ActivityLog::query()
                ->where('action', 'booking.cancelled')
                ->where('subject_id', $booking->id)
                ->sole();
            $this->assertSame($staff->user_id, (int) $cancelLog->user_id, $label);
            $this->assertSame('staff', $cancelLog->properties['actor_role'], $label);
            $this->assertSame('Venue schedule change', $cancelLog->properties['reason'], $label);
            $this->assertSame($expectedGiven, $cancelLog->properties['given_refunded'], $label);
            $this->assertSame($expectedReserved, $cancelLog->properties['reserved_refunded'], $label);
            $creditLog = ActivityLog::query()
                ->where('action', 'booking.credit_refunded')
                ->where('subject_id', $booking->id)
                ->sole();
            $this->assertSame($staff->user_id, (int) $creditLog->user_id, $label);
            $expectedTransactionCount = (int) ($expectedGiven > 0) + (int) ($expectedReserved > 0);
            $transactions = CreditTransaction::query()->where('booking_id', $booking->id)->get();
            $this->assertCount($expectedTransactionCount, $transactions, $label);
            $this->assertTrue($transactions->every(
                fn (CreditTransaction $transaction): bool => (int) $transaction->created_by === (int) $staff->user_id,
            ), $label);
        }

        Queue::assertPushed(SendBookingCancellationEmail::class, 5);
        $this->assertSame(5, Notification::query()->count());
    }

    public function test_pending_cancel_releases_the_original_credit_hold(): void
    {
        Queue::fake();
        $customer = $this->user('user');
        $wallet = CreditWallet::query()->create([
            'user_id' => $customer->user_id,
            'given_balance' => 60,
            'reserved_balance' => 40,
        ]);
        $reference = $this->paymentReference($customer, [
            'given_used' => 60,
            'reserved_used' => 40,
            'cash_due' => 0,
        ]);
        DB::transaction(function () use ($customer, $reference): void {
            app(CreditService::class)->debitForCheckout($customer, 60, 40, $reference);
        });
        $booking = $this->booking([
            'user_id' => $customer->user_id,
            'payment_reference_id' => $reference->id,
            'given_used' => 60,
            'reserved_used' => 40,
            'status' => 'pending',
        ]);

        $this->postAs($customer, route('user.bookings.cancel', ['booking' => $booking->id]))->assertOk();

        $this->assertSame('cancelled', $booking->fresh()->status);
        $this->assertSame(60, $wallet->fresh()->given_balance);
        $this->assertSame(40, $wallet->fresh()->reserved_balance);
        $this->assertDatabaseHas('credit_payment_holds', [
            'payment_reference_id' => $reference->id,
            'status' => 'released',
        ]);
    }

    public function test_paid_legacy_booking_without_a_stored_split_is_not_guessed_or_refunded(): void
    {
        Queue::fake();
        $staff = $this->user('staff', ['bookings.cancel']);
        $customer = $this->user('user');
        $wallet = CreditWallet::query()->create([
            'user_id' => $customer->user_id,
            'given_balance' => 0,
            'reserved_balance' => 0,
        ]);
        $booking = $this->booking([
            'user_id' => $customer->user_id,
            'status' => 'paid',
            'amount' => 100,
            'given_used' => 0,
            'reserved_used' => 0,
            'cash_due' => 0,
            'cash_paid' => 0,
        ]);

        $this->postAs($staff, $this->cancelUri($staff, $booking))->assertOk();

        $this->assertSame('cancelled', $booking->fresh()->status);
        $this->assertSame(0, $wallet->fresh()->given_balance);
        $this->assertSame(0, $wallet->fresh()->reserved_balance);
        $this->assertSame(0, CreditTransaction::query()->where('booking_id', $booking->id)->count());
    }

    public function test_customer_paid_cancel_is_idempotent_and_sends_one_email_and_notice(): void
    {
        Queue::fake();
        $customer = $this->user('user');
        $wallet = CreditWallet::query()->create([
            'user_id' => $customer->user_id,
            'given_balance' => 0,
            'reserved_balance' => 0,
        ]);
        $reference = $this->paymentReference($customer, ['given_used' => 100]);
        $booking = $this->booking([
            'user_id' => $customer->user_id,
            'payment_reference_id' => $reference->id,
            'status' => 'paid',
            'given_used' => 100,
        ]);
        $url = route('user.bookings.cancel', ['booking' => $booking->id]);

        $this->postAs($customer, $url)
            ->assertOk()
            ->assertJsonPath('refunded_credit', 100)
            ->assertJsonPath('refunded_reserved_credit', 0)
            ->assertJsonPath('given_balance', 100)
            ->assertJsonPath('reserved_balance', 0);
        $this->postAs($customer, $url)->assertUnprocessable()
            ->assertJsonPath('message', 'This booking is already cancelled.')
            ->assertJsonPath('code', 'already_cancelled');

        $this->assertSame('cancelled', $booking->fresh()->status);
        $this->assertSame(100, $wallet->fresh()->given_balance);
        $this->assertSame(1, CreditTransaction::query()->where('booking_id', $booking->id)->count());
        $this->assertSame(1, ActivityLog::query()->where('action', 'booking.cancelled')->where('subject_id', $booking->id)->count());
        $this->assertSame(1, Notification::query()->where('user_id', $customer->user_id)->count());
        Queue::assertPushed(SendBookingCancellationEmail::class, 1);
    }

    public function test_customer_cancel_returns_refund_amounts_and_updated_balances(): void
    {
        Queue::fake();
        $customer = $this->user('user');
        $wallet = CreditWallet::query()->create([
            'user_id' => $customer->user_id,
            'given_balance' => 5,
            'reserved_balance' => 7,
        ]);
        $reference = $this->paymentReference($customer, [
            'given_used' => 40,
            'reserved_used' => 20,
            'cash_due' => 40,
            'cash_paid' => 40,
        ]);
        $booking = $this->booking([
            'user_id' => $customer->user_id,
            'payment_reference_id' => $reference->id,
            'status' => 'paid',
            'given_used' => 40,
            'reserved_used' => 20,
            'cash_due' => 40,
            'cash_paid' => 40,
        ]);

        $this->postAs($customer, route('user.bookings.cancel', ['booking' => $booking->id]))
            ->assertOk()
            ->assertJsonPath('refunded_credit', 40)
            ->assertJsonPath('refunded_reserved_credit', 60)
            ->assertJsonPath('given_balance', 45)
            ->assertJsonPath('reserved_balance', 67);

        $this->assertSame(45, $wallet->fresh()->given_balance);
        $this->assertSame(67, $wallet->fresh()->reserved_balance);
    }

    public function test_cancel_preview_matches_cancel_without_mutating_state(): void
    {
        Queue::fake();
        $customer = $this->user('user');
        $wallet = CreditWallet::query()->create([
            'user_id' => $customer->user_id,
            'given_balance' => 5,
            'reserved_balance' => 7,
        ]);
        $reference = $this->paymentReference($customer, [
            'given_used' => 40,
            'reserved_used' => 20,
            'cash_due' => 40,
            'cash_paid' => 40,
        ]);
        $booking = $this->booking([
            'user_id' => $customer->user_id,
            'payment_reference_id' => $reference->id,
            'status' => 'paid',
            'given_used' => 40,
            'reserved_used' => 20,
            'cash_due' => 40,
            'cash_paid' => 40,
        ]);

        $this->postAs($customer, route('user.bookings.cancel.preview', ['booking' => $booking->id]))
            ->assertOk()
            ->assertExactJson([
                'refunded_credit' => 40,
                'refunded_reserved_credit' => 60,
            ]);

        $this->assertSame('paid', $booking->fresh()->status);
        $this->assertSame(5, $wallet->fresh()->given_balance);
        $this->assertSame(7, $wallet->fresh()->reserved_balance);
        $this->assertSame(0, CreditTransaction::query()->where('booking_id', $booking->id)->count());
        $this->assertSame(0, ActivityLog::query()->where('subject_id', $booking->id)->count());

        $this->postAs($customer, route('user.bookings.cancel', ['booking' => $booking->id]))
            ->assertOk()
            ->assertJsonPath('refunded_credit', 40)
            ->assertJsonPath('refunded_reserved_credit', 60);
    }

    public function test_customer_cannot_preview_or_cancel_another_users_booking(): void
    {
        $owner = $this->user('user');
        $otherUser = $this->user('user');
        $booking = $this->booking([
            'user_id' => $owner->user_id,
            'status' => 'paid',
            'given_used' => 100,
        ]);

        $this->postAs($otherUser, route('user.bookings.cancel.preview', ['booking' => $booking->id]))
            ->assertForbidden()
            ->assertJsonPath('code', 'not_owner');
        $this->postAs($otherUser, route('user.bookings.cancel', ['booking' => $booking->id]))
            ->assertForbidden()
            ->assertJsonPath('code', 'not_owner');

        $this->assertSame('paid', $booking->fresh()->status);
        $this->assertSame(0, CreditTransaction::query()->where('booking_id', $booking->id)->count());
    }

    public function test_guest_cancel_all_emails_once_for_all_pending_dates(): void
    {
        Queue::fake();
        $reference = PaymentReference::query()->create([
            'payment_method' => 'qrph',
            'amount' => 200,
            'cash_due' => 200,
        ]);
        $first = $this->booking([
            'payment_reference_id' => $reference->id,
            'poll_token' => 'guest-cancel-token',
            'email' => 'guest-cancel@example.test',
            'expires_at' => now()->addMinutes(15),
        ]);
        $second = $this->booking([
            'payment_reference_id' => $reference->id,
            'date' => '2030-05-17',
            'email' => 'guest-cancel@example.test',
            'expires_at' => now()->addMinutes(15),
        ]);
        $url = '/guest/bookings/'.$first->id.'/cancel-all';

        $this->withSession(['booking_token_'.$first->id => 'guest-cancel-token'])
            ->postJson($url)
            ->assertOk()
            ->assertJsonPath('cancelled', 2);

        $this->withSession(['booking_token_'.$first->id => 'guest-cancel-token'])
            ->postJson($url)
            ->assertOk()
            ->assertJsonPath('cancelled', 0);

        $this->assertSame('cancelled', $first->fresh()->status);
        $this->assertSame('cancelled', $second->fresh()->status);
        $this->assertSame(0, Notification::query()->count());
        $this->assertSame(2, ActivityLog::query()->where('action', 'booking.cancelled')->count());
        Queue::assertPushed(SendBookingCancellationEmail::class, 1);
        $job = Queue::pushed(SendBookingCancellationEmail::class)[0];
        $this->assertCount(2, $job->bookings);
    }

    public function test_staff_email_uses_venue_label_and_escapes_reason(): void
    {
        Queue::fake();
        $staff = $this->user('staff', ['bookings.cancel']);
        $customer = $this->user('user');
        $booking = $this->booking(['user_id' => $customer->user_id]);
        $reason = '<script>alert("x")</script>';

        $this->postAs($staff, $this->cancelUri($staff, $booking), ['reason' => $reason])->assertOk();

        Queue::assertPushed(SendBookingCancellationEmail::class, 1);
        $job = Queue::pushed(SendBookingCancellationEmail::class)[0];
        $this->assertSame('the venue', $job->cancelledBy);
        $this->assertSame($reason, $job->reason);
        $html = (new BookingCancellationMail(
            $job->customerName,
            $job->bookings,
            $job->cancelledBy,
            $job->reason,
        ))->render();
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringNotContainsString('<script>alert', $html);
        $this->assertStringNotContainsString($staff->name, $html);
    }

    public function test_mail_failure_does_not_undo_cancellation_and_is_logged(): void
    {
        Queue::fake();
        config(['services.brevo.key' => 'test-api-key']);
        Http::fake(['https://api.brevo.com/*' => Http::response(['message' => 'failed'], 503)]);

        $staff = $this->user('staff', ['bookings.cancel']);
        $booking = $this->booking();
        $this->postAs($staff, $this->cancelUri($staff, $booking))->assertOk();

        $job = Queue::pushed(SendBookingCancellationEmail::class)[0];
        Log::spy();
        try {
            $job->handle();
            $this->fail('The failed Brevo response should throw.');
        } catch (RuntimeException $exception) {
            $job->failed($exception);
        }

        $this->assertSame('cancelled', $booking->fresh()->status);
        Log::shouldHaveReceived('error')
            ->once()
            ->withArgs(static fn ($message): bool => $message === 'Booking cancellation email failed.');
    }

    public function test_staff_audit_log_failure_rolls_back_status_and_refund(): void
    {
        Queue::fake();
        $staff = $this->user('staff', ['bookings.cancel']);
        $customer = $this->user('user');
        $wallet = CreditWallet::query()->create([
            'user_id' => $customer->user_id,
            'given_balance' => 0,
            'reserved_balance' => 0,
        ]);
        $booking = $this->booking([
            'user_id' => $customer->user_id,
            'status' => 'paid',
            'given_used' => 100,
        ]);
        Event::listen('eloquent.creating: '.ActivityLog::class, static function (ActivityLog $log): void {
            if ($log->action === 'booking.cancelled') {
                throw new RuntimeException('Audit storage unavailable.');
            }
        });
        $this->withoutExceptionHandling();

        try {
            $this->postAs($staff, $this->cancelUri($staff, $booking));
            $this->fail('The strict audit failure should abort the transaction.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Audit storage unavailable.', $exception->getMessage());
        }

        $this->assertSame('paid', $booking->fresh()->status);
        $this->assertSame(0, $wallet->fresh()->given_balance);
        $this->assertSame(0, CreditTransaction::query()->where('booking_id', $booking->id)->count());
        $this->assertSame(0, ActivityLog::query()->where('action', 'booking.cancelled')->count());
        Queue::assertNothingPushed();
    }

    public function test_cancel_reason_is_limited_to_255_characters(): void
    {
        $staff = $this->user('staff', ['bookings.cancel']);
        $booking = $this->booking();

        $this->postAs($staff, $this->cancelUri($staff, $booking), ['reason' => str_repeat('x', 256)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reason');
        $this->assertSame('pending', $booking->fresh()->status);
    }

    public function test_customer_cancel_and_preview_enforce_strict_one_hour_cutoff_and_ui_visibility(): void
    {
        Queue::fake();
        $tz = (string) config('app.timezone', 'Asia/Manila');
        Carbon::setTestNow(Carbon::parse('2030-05-15 10:00:00', $tz));

        $customer = $this->user('user');
        $wallet = CreditWallet::query()->create([
            'user_id' => $customer->user_id,
            'given_balance' => 0,
            'reserved_balance' => 0,
        ]);

        $moreThanOneHourRef = $this->paymentReference($customer, ['given_used' => 100]);
        $moreThanOneHour = $this->booking([
            'user_id' => $customer->user_id,
            'payment_reference_id' => $moreThanOneHourRef->id,
            'date' => '2030-05-15',
            'start_time' => '11:00:01',
            'end_time' => '12:00:00',
            'status' => 'paid',
            'given_used' => 100,
        ]);

        $exactlyOneHourRef = $this->paymentReference($customer, ['given_used' => 100]);
        $exactlyOneHour = $this->booking([
            'user_id' => $customer->user_id,
            'payment_reference_id' => $exactlyOneHourRef->id,
            'date' => '2030-05-15',
            'start_time' => '11:00:00',
            'end_time' => '12:00:00',
            'status' => 'paid',
            'given_used' => 100,
        ]);

        $lessThanOneHourRef = $this->paymentReference($customer, ['given_used' => 100]);
        $lessThanOneHour = $this->booking([
            'user_id' => $customer->user_id,
            'payment_reference_id' => $lessThanOneHourRef->id,
            'date' => '2030-05-15',
            'start_time' => '10:30:00',
            'end_time' => '11:30:00',
            'status' => 'paid',
            'given_used' => 100,
        ]);

        $pastStarted = $this->booking([
            'user_id' => $customer->user_id,
            'date' => '2030-05-15',
            'start_time' => '09:30:00',
            'end_time' => '10:30:00',
            'status' => 'paid',
        ]);

        // Exactly 1:00:00 before start and <1 hour are blocked for preview, JSON cancel, and direct form POST.
        foreach ([$exactlyOneHour, $lessThanOneHour] as $blocked) {
            $this->postAs($customer, route('user.bookings.cancel.preview', ['booking' => $blocked->id]))
                ->assertUnprocessable()
                ->assertJsonPath('code', 'too_late_to_cancel')
                ->assertJsonPath('message', 'Bookings can only be cancelled at least 1 hour before the start time.');

            $this->postAs($customer, route('user.bookings.cancel', ['booking' => $blocked->id]))
                ->assertUnprocessable()
                ->assertJsonPath('code', 'too_late_to_cancel')
                ->assertJsonPath('message', 'Bookings can only be cancelled at least 1 hour before the start time.');

            $this->postFormAs($customer, route('user.bookings.cancel', ['booking' => $blocked->id]))
                ->assertRedirect()
                ->assertSessionHas('error', 'Bookings can only be cancelled at least 1 hour before the start time.');

            $this->assertSame('paid', $blocked->fresh()->status);
        }

        // Past/started booking cannot be cancelled either.
        $this->postAs($customer, route('user.bookings.cancel', ['booking' => $pastStarted->id]))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'past');
        $this->assertSame('paid', $pastStarted->fresh()->status);
        Queue::assertNothingPushed();
        $this->assertSame(0, $wallet->fresh()->given_balance);

        // UI rendering on Overview and My Bookings:
        // - >1h row shows Cancel button; upcoming <1h / =1h rows show closed note; past row shows neither.
        $overviewHtml = $this->getAs($customer, route('user.dashboard'))
            ->assertOk()
            ->getContent();
        $this->assertSame(1, substr_count($overviewHtml, 'data-cancel'));
        $this->assertSame(2, substr_count($overviewHtml, 'Cancellation closed (less than 1 hour before start)'));

        $myBookingsHtml = $this->getAs($customer, route('user.bookings'))
            ->assertOk()
            ->getContent();
        $this->assertSame(1, substr_count($myBookingsHtml, 'data-cancel'));
        $this->assertSame(2, substr_count($myBookingsHtml, 'Cancellation closed (less than 1 hour before start)'));

        // Booking >1h ahead succeeds on both preview and cancel, refunds credit, and queues email.
        $this->postAs($customer, route('user.bookings.cancel.preview', ['booking' => $moreThanOneHour->id]))
            ->assertOk()
            ->assertJsonPath('refunded_credit', 100);
        $this->postAs($customer, route('user.bookings.cancel', ['booking' => $moreThanOneHour->id]))
            ->assertOk();
        $this->assertSame('cancelled', $moreThanOneHour->fresh()->status);
        $this->assertSame(100, $wallet->fresh()->given_balance);
        Queue::assertPushed(SendBookingCancellationEmail::class, 1);
    }

    public function test_multi_slot_and_multi_date_booking_uses_earliest_active_slot_for_one_hour_rule(): void
    {
        Queue::fake();
        $tz = (string) config('app.timezone', 'Asia/Manila');
        Carbon::setTestNow(Carbon::parse('2030-05-15 10:00:00', $tz));

        $customer = $this->user('user');

        // Active first slot is at 10:45 (< 1h), later slots are tomorrow -> blocked.
        $blocked = $this->booking([
            'user_id' => $customer->user_id,
            'date' => '2030-05-15',
            'start_time' => '10:30:00',
            'end_time' => '12:00:00',
            'status' => 'paid',
        ]);
        $blocked->slots()->create([
            'court_id' => $blocked->court_id,
            'date' => '2030-05-15',
            'start_time' => '10:30:00',
            'end_time' => '10:45:00',
            'price' => 50,
            'is_active' => false,
        ]);
        $blocked->slots()->create([
            'court_id' => $blocked->court_id,
            'date' => '2030-05-15',
            'start_time' => '10:45:00',
            'end_time' => '11:45:00',
            'price' => 50,
            'is_active' => true,
        ]);
        $blocked->slots()->create([
            'court_id' => $blocked->court_id,
            'date' => '2030-05-16',
            'start_time' => '14:00:00',
            'end_time' => '15:00:00',
            'price' => 50,
            'is_active' => true,
        ]);

        $this->postAs($customer, route('user.bookings.cancel', ['booking' => $blocked->id]))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'too_late_to_cancel');
        $this->assertSame('paid', $blocked->fresh()->status);

        // Cancelled/inactive 10:30 slot ignored; earliest active slot is 12:00 (> 1h) -> allowed.
        $allowed = $this->booking([
            'user_id' => $customer->user_id,
            'date' => '2030-05-15',
            'start_time' => '10:30:00',
            'end_time' => '13:00:00',
            'status' => 'paid',
        ]);
        $allowed->slots()->create([
            'court_id' => $allowed->court_id,
            'date' => '2030-05-15',
            'start_time' => '10:30:00',
            'end_time' => '11:00:00',
            'price' => 50,
            'is_active' => false,
        ]);
        $allowed->slots()->create([
            'court_id' => $allowed->court_id,
            'date' => '2030-05-15',
            'start_time' => '12:00:00',
            'end_time' => '13:00:00',
            'price' => 50,
            'is_active' => true,
        ]);

        $this->postAs($customer, route('user.bookings.cancel', ['booking' => $allowed->id]))
            ->assertOk();
        $this->assertSame('cancelled', $allowed->fresh()->status);
    }

    public function test_open_play_registration_enforces_one_hour_cutoff_in_details_and_cancel(): void
    {
        Queue::fake();
        $tz = (string) config('app.timezone', 'Asia/Manila');
        Carbon::setTestNow(Carbon::parse('2030-05-15 10:00:00', $tz));

        $admin = $this->user('admin');
        $customer = $this->user('user');
        $court = $this->court();

        $soonOpenPlay = $this->openPlay($court, $admin, [
            'block_date' => '2030-05-15',
            'start_time' => '10:45:00',
            'end_time' => '12:45:00',
        ]);
        $soonBooking = $this->booking([
            'user_id' => $customer->user_id,
            'court_id' => $court->id,
            'court_block_id' => $soonOpenPlay->id,
            'date' => '2030-05-15',
            'start_time' => '10:45:00',
            'end_time' => '12:45:00',
            'status' => 'paid',
        ]);

        $this->getAs($customer, route('user.bookings.open-play.details', ['registration' => $soonBooking->id]))
            ->assertOk()
            ->assertJsonPath('can_cancel', false)
            ->assertJsonPath('within_cancel_window', true);

        $this->postAs($customer, route('user.bookings.cancel', ['booking' => $soonBooking->id]))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'too_late_to_cancel');
        $this->assertSame('paid', $soonBooking->fresh()->status);

        $laterOpenPlay = $this->openPlay($court, $admin, [
            'block_date' => '2030-05-15',
            'start_time' => '12:00:00',
            'end_time' => '14:00:00',
        ]);
        $laterBooking = $this->booking([
            'user_id' => $customer->user_id,
            'court_id' => $court->id,
            'court_block_id' => $laterOpenPlay->id,
            'date' => '2030-05-15',
            'start_time' => '12:00:00',
            'end_time' => '14:00:00',
            'status' => 'paid',
        ]);

        $this->getAs($customer, route('user.bookings.open-play.details', ['registration' => $laterBooking->id]))
            ->assertOk()
            ->assertJsonPath('can_cancel', true)
            ->assertJsonPath('within_cancel_window', false);

        $this->postAs($customer, route('user.bookings.cancel', ['booking' => $laterBooking->id]))
            ->assertOk();
        $this->assertSame('cancelled', $laterBooking->fresh()->status);
    }

    public function test_staff_admin_and_owner_can_still_cancel_inside_the_one_hour_window(): void
    {
        Queue::fake();
        $tz = (string) config('app.timezone', 'Asia/Manila');
        Carbon::setTestNow(Carbon::parse('2030-05-15 10:00:00', $tz));

        $customer = $this->user('user');
        $actors = [
            $this->user('staff', ['bookings.cancel']),
            $this->user('admin'),
            $this->user('owner'),
        ];

        foreach ($actors as $actor) {
            $booking = $this->booking([
                'user_id' => $customer->user_id,
                'date' => '2030-05-15',
                'start_time' => '10:30:00',
                'end_time' => '11:30:00',
                'status' => 'paid',
            ]);

            $this->postAs($actor, $this->cancelUri($actor, $booking))
                ->assertOk()
                ->assertJsonPath('message', 'Booking cancelled.');
            $this->assertSame('cancelled', $booking->fresh()->status);
        }
    }

    private function user(string $role, ?array $permissions = null): User
    {
        self::$sequence++;

        return User::query()->create([
            'username' => "cancel-test-{$role}-".self::$sequence,
            'name' => ucfirst($role).' Cancel Test '.self::$sequence,
            'email' => "cancel-test-".self::$sequence.'@example.test',
            'password' => 'password',
            'role' => $role,
            'permissions' => $permissions,
        ]);
    }

    private function court(): Court
    {
        return Court::query()->create([
            'name' => 'Cancellation Court',
            'width' => 10,
            'length' => 20,
            'hourly_rate' => 100,
            'status' => 'active',
        ]);
    }

    private function booking(array $overrides = []): Booking
    {
        $court = $this->court();

        return Booking::query()->create(array_merge([
            'customer_name' => 'Cancellation Customer',
            'contact_number' => '09171234567',
            'email' => 'cancel-customer@example.test',
            'court_id' => $court->id,
            'date' => '2030-05-16',
            'start_time' => '11:00:00',
            'end_time' => '12:00:00',
            'amount' => 100,
            'given_used' => 0,
            'reserved_used' => 0,
            'cash_due' => 0,
            'cash_paid' => 0,
            'status' => 'pending',
            'source' => 'online',
        ], $overrides));
    }

    private function paymentReference(User $user, array $overrides = []): PaymentReference
    {
        return PaymentReference::query()->create(array_merge([
            'payment_method' => 'qrph',
            'amount' => 100,
            'given_used' => 0,
            'reserved_used' => 0,
            'cash_due' => 0,
            'cash_paid' => 0,
            'matched_credit_user_id' => $user->user_id,
        ], $overrides));
    }

    private function openPlay(Court $court, User $creator, array $overrides = []): CourtBlock
    {
        return CourtBlock::query()->create(array_merge([
            'court_id' => $court->id,
            'type' => 'open_play',
            'title' => 'Cancellation Open Play',
            'block_date' => '2030-05-15',
            'start_time' => '11:00:00',
            'end_time' => '12:00:00',
            'created_by' => $creator->user_id,
            'max_players' => 8,
            'price_per_player' => 100,
        ], $overrides));
    }

    private function postAs(User $actor, string $url, array $payload = []): TestResponse
    {
        $guard = config('auth.multi_guard')
            ? ($actor->role === 'user' ? 'customer' : $actor->role)
            : null;
        $sessionGuard = config('auth.multi_guard') ? $guard : null;
        $this->actingAs($actor, $guard)->withSession([
            GuardSessionState::key('mfa_passed_at', $sessionGuard) => now()->timestamp,
            GuardSessionState::key('mfa_passed_user_id', $sessionGuard) => $actor->user_id,
            GuardSessionState::key('access_version_user_id', $sessionGuard) => $actor->user_id,
            GuardSessionState::key('access_version', $sessionGuard) => 1,
        ]);

        return $this->postJson($url, $payload);
    }

    private function postFormAs(User $actor, string $url, array $payload = []): TestResponse
    {
        $guard = config('auth.multi_guard')
            ? ($actor->role === 'user' ? 'customer' : $actor->role)
            : null;
        $sessionGuard = config('auth.multi_guard') ? $guard : null;
        $this->actingAs($actor, $guard)->withSession([
            GuardSessionState::key('mfa_passed_at', $sessionGuard) => now()->timestamp,
            GuardSessionState::key('mfa_passed_user_id', $sessionGuard) => $actor->user_id,
            GuardSessionState::key('access_version_user_id', $sessionGuard) => $actor->user_id,
            GuardSessionState::key('access_version', $sessionGuard) => 1,
        ]);

        return $this->from(route('user.bookings'))->post($url, $payload);
    }

    private function getAs(User $actor, string $url): TestResponse
    {
        $guard = config('auth.multi_guard')
            ? ($actor->role === 'user' ? 'customer' : $actor->role)
            : null;
        $sessionGuard = config('auth.multi_guard') ? $guard : null;
        $this->actingAs($actor, $guard)->withSession([
            GuardSessionState::key('mfa_passed_at', $sessionGuard) => now()->timestamp,
            GuardSessionState::key('mfa_passed_user_id', $sessionGuard) => $actor->user_id,
            GuardSessionState::key('access_version_user_id', $sessionGuard) => $actor->user_id,
            GuardSessionState::key('access_version', $sessionGuard) => 1,
        ]);

        return $this->get($url);
    }

    private function cancelUri(User $actor, Booking $booking): string
    {
        $prefix = config('auth.multi_guard') && in_array($actor->role, ['owner', 'staff'], true)
            ? '/'.$actor->role
            : '';

        return $prefix.'/admin/bookings/'.$booking->id.'/cancel';
    }

    private function bookingUri(User $actor, Booking $booking): string
    {
        $prefix = config('auth.multi_guard') && in_array($actor->role, ['owner', 'staff'], true)
            ? '/'.$actor->role
            : '';

        return $prefix.'/admin/bookings/'.$booking->id;
    }

    private function patchAs(User $actor, string $url, array $payload = []): TestResponse
    {
        $guard = config('auth.multi_guard')
            ? ($actor->role === 'user' ? 'customer' : $actor->role)
            : null;
        $sessionGuard = config('auth.multi_guard') ? $guard : null;
        $this->actingAs($actor, $guard)->withSession([
            GuardSessionState::key('mfa_passed_at', $sessionGuard) => now()->timestamp,
            GuardSessionState::key('mfa_passed_user_id', $sessionGuard) => $actor->user_id,
            GuardSessionState::key('access_version_user_id', $sessionGuard) => $actor->user_id,
            GuardSessionState::key('access_version', $sessionGuard) => 1,
        ]);

        return $this->patchJson($url, $payload);
    }
}

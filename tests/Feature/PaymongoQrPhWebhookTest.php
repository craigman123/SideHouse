<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Court;
use App\Models\CreditTransaction;
use App\Models\CreditWallet;
use App\Models\ManualCreditRefund;
use App\Models\PaymentReference;
use App\Models\Receipt;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactionsManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PaymongoQrPhWebhookTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Treat each request transaction as the root so after-commit observers run inside the test.
        $transactionsManager = new DatabaseTransactionsManager([]);
        $this->app->instance('db.transactions', $transactionsManager);
        DB::connection()->setTransactionManager($transactionsManager);
    }

    public function test_signed_payment_paid_webhook_creates_one_receipt_and_replay_changes_nothing(): void
    {
        $paymentReference = $this->paymentReference('pi_webhook_match');
        $booking = $this->pendingBooking($paymentReference);
        $paymentIntentId = $paymentReference->payment_intent_id;
        $attributes = [
            'payment_intent_id' => $paymentIntentId,
            'amount' => (int) round($paymentReference->amount * 100),
            'currency' => 'PHP',
        ];
        Queue::fake();

        $this->postPaymentPaidWebhook('evt_webhook_match', $attributes)
            ->assertOk()
            ->assertJsonPath('message', 'OK');

        $this->assertSame('paid', $booking->fresh()->status);
        $this->assertNotNull($paymentReference->fresh()->confirmed_at);
        $this->assertSame(1, Receipt::query()->count());

        $bookingState = $booking->fresh()->getAttributes();
        $paymentReferenceState = $paymentReference->fresh()->getAttributes();
        $receiptState = Receipt::query()->sole()->getAttributes();
        $webhookEventState = DB::table('payment_webhook_events')
            ->where('event_id', 'evt_webhook_match')
            ->sole();

        $this->postPaymentPaidWebhook('evt_webhook_match', $attributes)
            ->assertOk()
            ->assertJsonPath('message', 'Already processed');

        $this->assertSame($bookingState, $booking->fresh()->getAttributes());
        $this->assertSame($paymentReferenceState, $paymentReference->fresh()->getAttributes());
        $this->assertSame($receiptState, Receipt::query()->sole()->getAttributes());
        $this->assertSame(1, Receipt::query()->count());
        $this->assertEquals(
            (array) $webhookEventState,
            (array) DB::table('payment_webhook_events')->where('event_id', 'evt_webhook_match')->sole(),
        );
    }

    public function test_signed_payment_paid_event_without_intent_id_is_acknowledged_and_logged(): void
    {
        Log::spy();

        $paymentReference = $this->paymentReference('pi_missing_id_target');
        $booking = $this->pendingBooking($paymentReference);

        $this->postPaymentPaidWebhook('evt_missing_intent', [
            'amount' => 10000,
            'currency' => 'PHP',
        ])->assertOk()->assertJsonPath('message', 'Ignored');

        $this->assertSame('pending', $booking->fresh()->status);
        $this->assertDatabaseHas('payment_webhook_events', [
            'event_id' => 'evt_missing_intent',
            'status' => 'completed',
        ]);
        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(static fn ($message, $context): bool => $message === 'PayMongo webhook payment.paid missing or invalid payment_intent_id'
                && ($context['reason'] ?? null) === 'missing_or_invalid_payment_intent_id');
    }

    public function test_signed_payment_paid_event_with_unknown_intent_id_is_acknowledged_and_logged(): void
    {
        Log::spy();

        $paymentReference = $this->paymentReference('pi_known_but_not_in_event');
        $booking = $this->pendingBooking($paymentReference);

        $this->postPaymentPaidWebhook('evt_unknown_intent', [
            'payment_intent_id' => 'pi_unknown',
            'amount' => 10000,
            'currency' => 'PHP',
        ])->assertOk()->assertJsonPath('message', 'No matching payment reference');

        $this->assertSame('pending', $booking->fresh()->status);
        $this->assertDatabaseHas('payment_webhook_events', [
            'event_id' => 'evt_unknown_intent',
            'status' => 'completed',
        ]);
        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(static fn ($message, $context): bool => $message === 'PayMongo webhook payment.paid has no matching payment reference'
                && ($context['reason'] ?? null) === 'no_matching_payment_reference');
    }

    public function test_signed_amount_mismatch_is_acknowledged_without_confirming_booking(): void
    {
        Log::spy();

        $paymentReference = $this->paymentReference('pi_amount_mismatch');
        $booking = $this->pendingBooking($paymentReference);

        $this->postPaymentPaidWebhook('evt_amount_mismatch', [
            'payment_intent_id' => $paymentReference->payment_intent_id,
            'amount' => 5000,
            'currency' => 'PHP',
        ])->assertOk()->assertJsonPath('message', 'Ignored');

        $this->assertSame('pending', $booking->fresh()->status);
        $this->assertDatabaseHas('payment_webhook_events', [
            'event_id' => 'evt_amount_mismatch',
            'status' => 'completed',
        ]);
        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(static fn ($message, $context): bool => $message === 'PayMongo webhook payment.paid ignored: amount or currency mismatch'
                && ($context['reason'] ?? null) === 'amount_or_currency_mismatch');
    }

    public function test_payment_paid_for_cancelled_booking_keeps_it_cancelled_and_logs_warning(): void
    {
        Log::spy();

        $customer = User::query()->create([
            'username' => 'cancelled-webhook-customer',
            'name' => 'Cancelled Webhook Customer',
            'email' => 'cancelled-webhook@example.test',
            'password' => 'password',
            'role' => 'user',
        ]);
        $wallet = CreditWallet::query()->create([
            'user_id' => $customer->user_id,
            'given_balance' => 0,
            'reserved_balance' => 0,
        ]);
        $paymentReference = $this->paymentReference('pi_cancelled_booking');
        $paymentReference->update([
            'credit_status' => 'released',
            'matched_credit_user_id' => $customer->user_id,
        ]);
        $booking = $this->pendingBooking($paymentReference);
        $booking->update(['status' => 'cancelled']);
        DB::table('credit_payment_holds')->insert([
            'payment_reference_id' => $paymentReference->id,
            'user_id' => $customer->user_id,
            'given_held' => 0,
            'reserved_held' => 25,
            'status' => 'released',
            'held_at' => now()->subHour(),
            'released_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $holdBefore = DB::table('credit_payment_holds')
            ->where('payment_reference_id', $paymentReference->id)
            ->first();

        $this->postPaymentPaidWebhook('evt_cancelled_booking', [
            'payment_intent_id' => $paymentReference->payment_intent_id,
            'amount' => (int) round($paymentReference->amount * 100),
            'currency' => 'PHP',
        ])->assertOk()->assertJsonPath('message', 'Booking already cancelled');

        $this->assertSame('cancelled', $booking->fresh()->status);
        $this->assertSame(100, $wallet->fresh()->reserved_balance);
        $this->assertNotNull($paymentReference->fresh()->late_payment_processed_at);
        $this->assertEquals($holdBefore, DB::table('credit_payment_holds')
            ->where('payment_reference_id', $paymentReference->id)
            ->first());
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'payment.late_cancelled_booking',
            'subject_type' => 'Booking',
            'subject_id' => $booking->id,
        ]);
        $this->assertDatabaseHas('payment_webhook_events', [
            'event_id' => 'evt_cancelled_booking',
            'status' => 'completed',
        ]);
        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(static fn ($message, $context): bool => $message === 'PayMongo payment.paid received for a cancelled booking'
                && ($context['reason'] ?? null) === 'booking_already_cancelled');
    }

    public function test_late_payment_for_cancelled_no_credit_customer_restores_reserved_credit_once(): void
    {
        Log::spy();

        $customer = User::query()->create([
            'username' => 'cancelled-no-credit-customer',
            'name' => 'Cancelled No Credit Customer',
            'email' => 'cancelled-no-credit@example.test',
            'password' => 'password',
            'role' => 'user',
        ]);
        $wallet = CreditWallet::query()->create([
            'user_id' => $customer->user_id,
            'given_balance' => 12,
            'reserved_balance' => 4,
        ]);
        $paymentReference = $this->paymentReference('pi_cancelled_no_credit');
        $booking = $this->pendingBooking($paymentReference, ['user_id' => $customer->user_id]);
        $slot = $booking->slots()->create([
            'court_id' => $booking->court_id,
            'date' => $booking->date->toDateString(),
            'start_time' => '18:00:00',
            'end_time' => '19:00:00',
            'price' => 100,
        ]);
        DB::table('booking_slots')->where('id', $slot->id)->update(['is_active' => false]);
        $booking->update(['status' => 'cancelled']);
        $slotBefore = DB::table('booking_slots')->where('id', $slot->id)->first();
        $holdCountBefore = DB::table('credit_payment_holds')
            ->where('payment_reference_id', $paymentReference->id)
            ->count();
        $attributes = [
            'payment_intent_id' => $paymentReference->payment_intent_id,
            'amount' => (int) round($paymentReference->amount * 100),
            'currency' => 'PHP',
        ];

        $this->postPaymentPaidWebhook('evt_cancelled_no_credit', $attributes, paymentResourceId: 'pay_late_cancelled_no_credit')
            ->assertOk()
            ->assertJsonPath('message', 'Booking already cancelled');
        $this->postPaymentPaidWebhook('evt_cancelled_no_credit', $attributes, paymentResourceId: 'pay_late_cancelled_no_credit')
            ->assertOk()
            ->assertJsonPath('message', 'Already processed');
        $this->postPaymentPaidWebhook('evt_cancelled_no_credit_retry', $attributes, paymentResourceId: 'pay_late_cancelled_no_credit')
            ->assertOk()
            ->assertJsonPath('message', 'Booking already cancelled');

        $this->assertSame('cancelled', $booking->fresh()->status);
        $this->assertSame(12, $wallet->fresh()->given_balance);
        $this->assertSame(104, $wallet->fresh()->reserved_balance);
        $this->assertSame(1, CreditTransaction::query()
            ->where('late_payment_key', 'late-payment:'.$paymentReference->id)
            ->count());
        $this->assertNotNull($paymentReference->fresh()->late_payment_processed_at);
        $this->assertEquals($slotBefore, DB::table('booking_slots')->where('id', $slot->id)->first());
        $this->assertSame($holdCountBefore, DB::table('credit_payment_holds')
            ->where('payment_reference_id', $paymentReference->id)
            ->count());
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'payment.late_cancelled_booking',
            'subject_type' => 'Booking',
            'subject_id' => $booking->id,
        ]);
        $this->assertSame(1, DB::table('activity_logs')
            ->where('action', 'payment.late_cancelled_booking')
            ->where('subject_id', $booking->id)
            ->count());
        Log::shouldHaveReceived('warning')
            ->withArgs(static fn ($message, $context): bool => $message === 'PayMongo payment.paid received for a cancelled booking'
                && ($context['reason'] ?? null) === 'booking_already_cancelled');
    }

    public function test_retry_after_confirmed_payment_and_cancellation_does_not_refund_again(): void
    {
        $customer = User::query()->create([
            'username' => 'confirmed-cancelled-customer',
            'name' => 'Confirmed Cancelled Customer',
            'email' => 'confirmed-cancelled@example.test',
            'password' => 'password',
            'role' => 'user',
        ]);
        $wallet = CreditWallet::query()->create([
            'user_id' => $customer->user_id,
            'given_balance' => 0,
            'reserved_balance' => 100,
        ]);
        $paymentReference = $this->paymentReference('pi_confirmed_then_cancelled');
        $paymentReference->update([
            'confirmed_at' => now(),
            'cash_paid' => 100,
        ]);
        $booking = $this->pendingBooking($paymentReference, [
            'user_id' => $customer->user_id,
            'status' => 'cancelled',
        ]);

        $this->postPaymentPaidWebhook('evt_confirmed_then_cancelled_retry', [
            'payment_intent_id' => $paymentReference->payment_intent_id,
            'amount' => (int) round($paymentReference->amount * 100),
            'currency' => 'PHP',
        ], paymentResourceId: 'pay_confirmed_then_cancelled')
            ->assertOk()
            ->assertJsonPath('message', 'Booking already cancelled');

        $this->assertSame('cancelled', $booking->fresh()->status);
        $this->assertSame(100, $wallet->fresh()->reserved_balance);
        $this->assertNull($paymentReference->fresh()->late_payment_processed_at);
        $this->assertSame(0, CreditTransaction::query()
            ->where('late_payment_key', 'late-payment:'.$paymentReference->id)
            ->count());
        $this->assertSame(0, DB::table('activity_logs')
            ->where('action', 'payment.late_cancelled_booking')
            ->where('subject_id', $booking->id)
            ->count());
    }

    public function test_partial_cancelled_checkout_refunds_only_cancelled_booking_cash_and_pays_sibling(): void
    {
        Log::spy();
        Queue::fake();

        $customer = User::query()->create([
            'username' => 'partial-cancelled-customer',
            'name' => 'Partial Cancelled Customer',
            'email' => 'partial-cancelled@example.test',
            'password' => 'password',
            'role' => 'user',
        ]);
        $wallet = CreditWallet::query()->create([
            'user_id' => $customer->user_id,
            'given_balance' => 0,
            'reserved_balance' => 0,
        ]);
        $paymentReference = $this->paymentReference('pi_partial_cancelled_checkout');
        $cancelledBooking = $this->pendingBooking($paymentReference, [
            'user_id' => $customer->user_id,
            'amount' => 40,
            'cash_due' => 40,
            'status' => 'cancelled',
        ]);
        $pendingSibling = Booking::query()->create([
            'user_id' => $customer->user_id,
            'customer_name' => $customer->name,
            'contact_number' => '09171234567',
            'email' => $customer->email,
            'court_id' => $cancelledBooking->court_id,
            'payment_reference_id' => $paymentReference->id,
            'payment_method' => 'qrph',
            'date' => now()->addDays(3)->toDateString(),
            'start_time' => '18:00:00',
            'end_time' => '19:00:00',
            'amount' => 60,
            'cash_due' => 60,
            'status' => 'pending',
        ]);
        $attributes = [
            'payment_intent_id' => $paymentReference->payment_intent_id,
            'amount' => (int) round($paymentReference->amount * 100),
            'currency' => 'PHP',
        ];

        $this->postPaymentPaidWebhook('evt_partial_cancelled_checkout', $attributes)
            ->assertOk()
            ->assertJsonPath('message', 'OK');
        $this->postPaymentPaidWebhook('evt_partial_cancelled_checkout', $attributes)
            ->assertOk()
            ->assertJsonPath('message', 'Already processed');

        $this->assertSame('cancelled', $cancelledBooking->fresh()->status);
        $this->assertSame('paid', $pendingSibling->fresh()->status);
        $this->assertSame(40, $wallet->fresh()->reserved_balance);
        $this->assertSame(1, CreditTransaction::query()
            ->where('late_payment_key', 'late-payment:'.$paymentReference->id)
            ->count());
        $this->assertSame(100, $paymentReference->fresh()->cash_paid);
        $this->assertNotNull($paymentReference->fresh()->confirmed_at);
        $this->assertNotNull($paymentReference->fresh()->late_payment_processed_at);
        $this->assertSame(1, Receipt::query()->count());
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'payment.late_cancelled_booking',
            'subject_type' => 'Booking',
            'subject_id' => $cancelledBooking->id,
        ]);
        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(static fn ($message, $context): bool => $message === 'PayMongo payment.paid received for a cancelled booking'
                && ($context['reason'] ?? null) === 'booking_already_cancelled');
    }

    public function test_late_payment_for_cancelled_guest_booking_creates_one_manual_refund(): void
    {
        $paymentReference = $this->paymentReference('pi_cancelled_guest_no_credit');
        $booking = $this->pendingBooking($paymentReference);
        $booking->update(['status' => 'cancelled']);
        $attributes = [
            'payment_intent_id' => $paymentReference->payment_intent_id,
            'amount' => (int) round($paymentReference->amount * 100),
            'currency' => 'PHP',
        ];

        $this->postPaymentPaidWebhook('evt_cancelled_guest_no_credit', $attributes)
            ->assertOk()
            ->assertJsonPath('message', 'Booking already cancelled');
        $this->postPaymentPaidWebhook('evt_cancelled_guest_no_credit', $attributes)
            ->assertOk()
            ->assertJsonPath('message', 'Already processed');

        $this->assertSame('cancelled', $booking->fresh()->status);
        $this->assertSame(1, ManualCreditRefund::query()
            ->where('payment_reference_id', $paymentReference->id)
            ->count());
        $this->assertDatabaseHas('manual_credit_refunds', [
            'payment_reference_id' => $paymentReference->id,
            'cash_amount' => 100,
        ]);
        $this->assertSame(0, CreditTransaction::query()
            ->where('payment_reference_id', $paymentReference->id)
            ->count());
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'payment.late_cancelled_booking',
            'subject_type' => 'Booking',
            'subject_id' => $booking->id,
        ]);
        $this->assertSame(1, DB::table('activity_logs')
            ->where('action', 'payment.late_cancelled_booking')
            ->where('subject_id', $booking->id)
            ->count());
    }

    public function test_wrong_intent_or_amount_for_cancelled_booking_never_recovers_payment(): void
    {
        Log::spy();

        $customer = User::query()->create([
            'username' => 'cancelled-mismatch-customer',
            'name' => 'Cancelled Mismatch Customer',
            'email' => 'cancelled-mismatch@example.test',
            'password' => 'password',
            'role' => 'user',
        ]);
        $wallet = CreditWallet::query()->create([
            'user_id' => $customer->user_id,
            'given_balance' => 7,
            'reserved_balance' => 9,
        ]);
        $paymentReference = $this->paymentReference('pi_cancelled_mismatch');
        $booking = $this->pendingBooking($paymentReference, ['user_id' => $customer->user_id]);
        $booking->update(['status' => 'cancelled']);

        $this->postPaymentPaidWebhook('evt_cancelled_wrong_intent', [
            'payment_intent_id' => 'pi_unknown_cancelled',
            'amount' => 10000,
            'currency' => 'PHP',
        ])->assertOk()->assertJsonPath('message', 'No matching payment reference');
        $this->postPaymentPaidWebhook('evt_cancelled_wrong_amount', [
            'payment_intent_id' => $paymentReference->payment_intent_id,
            'amount' => 5000,
            'currency' => 'PHP',
        ])->assertOk()->assertJsonPath('message', 'Ignored');

        $this->assertSame('cancelled', $booking->fresh()->status);
        $this->assertSame(7, $wallet->fresh()->given_balance);
        $this->assertSame(9, $wallet->fresh()->reserved_balance);
        $this->assertNull($paymentReference->fresh()->late_payment_processed_at);
        $this->assertSame('none', $paymentReference->fresh()->credit_status);
        $this->assertSame(0, CreditTransaction::query()
            ->where('payment_reference_id', $paymentReference->id)
            ->count());
        $this->assertSame(0, ManualCreditRefund::query()
            ->where('payment_reference_id', $paymentReference->id)
            ->count());
        $this->assertSame(0, DB::table('activity_logs')
            ->where('action', 'payment.late_cancelled_booking')
            ->where('subject_id', $booking->id)
            ->count());
    }

    public function test_signature_is_rejected_before_missing_intent_id_validation(): void
    {
        Log::spy();

        $this->postPaymentPaidWebhook('evt_bad_signature', [
            'amount' => 10000,
            'currency' => 'PHP',
        ], validSignature: false)
            ->assertBadRequest()
            ->assertJsonPath('message', 'Invalid signature');

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(static fn ($message): bool => $message === 'PayMongo webhook signature mismatch');
        $this->assertSame(0, DB::table('payment_webhook_events')->count());
    }

    public function test_signed_malformed_payload_is_acknowledged_and_logged(): void
    {
        Log::spy();

        $this->postSignedWebhookPayload('{invalid')
            ->assertOk()
            ->assertJsonPath('message', 'Ignored');

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(static fn ($message, $context): bool => $message === 'PayMongo webhook ignored: malformed JSON'
                && ($context['reason'] ?? null) === 'malformed_json');
    }

    private function postPaymentPaidWebhook(
        string $eventId,
        array $paymentAttributes,
        bool $validSignature = true,
        ?string $paymentResourceId = null,
    ): TestResponse {
        $payload = json_encode([
            'data' => [
                'id' => $eventId,
                'attributes' => [
                    'type' => 'payment.paid',
                    'data' => [
                        'id' => $paymentResourceId ?? 'pay_'.$eventId,
                        'attributes' => $paymentAttributes,
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        return $this->postSignedWebhookPayload($payload, $validSignature);
    }

    private function postSignedWebhookPayload(string $payload, bool $validSignature = true): TestResponse
    {
        $secret = 'webhook-test-secret';
        config(['services.paymongo.webhook_secret' => $secret]);

        $timestamp = (string) time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$payload, $secret);
        if (! $validSignature) {
            $signature = str_repeat('0', strlen($signature));
        }

        return $this->call('POST', '/guest-book/payment/qrph/webhook', [], [], [], [
            'HTTP_PAYMONGO_SIGNATURE' => "t={$timestamp},te={$signature},li=",
            'CONTENT_TYPE' => 'application/json',
        ], $payload);
    }

    private function paymentReference(string $intentId, array $overrides = []): PaymentReference
    {
        return PaymentReference::query()->create(array_merge([
            'payment_method' => 'qrph',
            'amount' => 100,
            'cash_due' => 100,
            'cash_paid' => 0,
            'given_used' => 0,
            'reserved_used' => 0,
            'payment_intent_id' => $intentId,
            'credit_status' => 'none',
        ], $overrides));
    }

    private function pendingBooking(PaymentReference $paymentReference, array $overrides = []): Booking
    {
        $court = Court::query()->create([
            'name' => 'Webhook Test Court',
            'width' => 10,
            'length' => 20,
            'hourly_rate' => 500,
            'status' => 'active',
        ]);

        return Booking::query()->create(array_merge([
            'customer_name' => 'Webhook Test Guest',
            'contact_number' => '09171234567',
            'email' => 'webhook@example.test',
            'court_id' => $court->id,
            'payment_reference_id' => $paymentReference->id,
            'payment_method' => 'qrph',
            'date' => now()->addDays(2)->toDateString(),
            'start_time' => '18:00:00',
            'end_time' => '19:00:00',
            'amount' => 100,
            'status' => 'pending',
        ], $overrides));
    }
}

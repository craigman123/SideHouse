<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Court;
use App\Models\PaymentReference;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PaymongoQrPhWebhookTest extends TestCase
{
    use RefreshDatabase;

    public function test_signed_payment_paid_event_confirms_matching_pending_booking(): void
    {
        $paymentReference = $this->paymentReference('pi_webhook_match');
        $booking = $this->pendingBooking($paymentReference);

        $this->postPaymentPaidWebhook('evt_webhook_match', [
            'payment_intent_id' => 'pi_webhook_match',
            'amount' => 10000,
            'currency' => 'PHP',
        ])->assertOk()->assertJsonPath('message', 'OK');

        $this->assertSame('paid', $booking->fresh()->status);
        $this->assertNotNull($paymentReference->fresh()->confirmed_at);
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
            'payment_intent_id' => 'pi_amount_mismatch',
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

    public function test_replaying_signed_payment_paid_event_is_idempotent(): void
    {
        $paymentReference = $this->paymentReference('pi_webhook_replay');
        $booking = $this->pendingBooking($paymentReference);
        $attributes = [
            'payment_intent_id' => 'pi_webhook_replay',
            'amount' => 10000,
            'currency' => 'PHP',
        ];

        $this->postPaymentPaidWebhook('evt_webhook_replay', $attributes)
            ->assertOk()
            ->assertJsonPath('message', 'OK');
        $this->postPaymentPaidWebhook('evt_webhook_replay', $attributes)
            ->assertOk()
            ->assertJsonPath('message', 'Already processed');

        $this->assertSame('paid', $booking->fresh()->status);
        $this->assertSame(
            1,
            DB::table('payment_webhook_events')
                ->where('event_id', 'evt_webhook_replay')
                ->count(),
        );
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
    ): TestResponse {
        $payload = json_encode([
            'data' => [
                'id' => $eventId,
                'attributes' => [
                    'type' => 'payment.paid',
                    'data' => [
                        'id' => 'pay_'.$eventId,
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

    private function paymentReference(string $intentId): PaymentReference
    {
        return PaymentReference::query()->create([
            'payment_method' => 'qrph',
            'amount' => 100,
            'cash_due' => 100,
            'cash_paid' => 0,
            'given_used' => 0,
            'reserved_used' => 0,
            'payment_intent_id' => $intentId,
        ]);
    }

    private function pendingBooking(PaymentReference $paymentReference): Booking
    {
        $court = Court::query()->create([
            'name' => 'Webhook Test Court',
            'width' => 10,
            'length' => 20,
            'hourly_rate' => 500,
            'status' => 'active',
        ]);

        return Booking::query()->create([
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
        ]);
    }
}

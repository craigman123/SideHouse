<?php

namespace Tests\Feature;

use App\Jobs\SendPaymentReceiptEmail;
use App\Mail\PaymentReceiptMail;
use App\Models\Booking;
use App\Models\Court;
use App\Models\PaymentReference;
use App\Models\Receipt;
use App\Models\User;
use App\Observers\PaymentReferenceObserver;
use App\Support\QrCodeGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class PaymentReceiptEmailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Queue::fake();
    }

    public function test_paid_transition_queues_one_receipt_and_replays_do_not_resend(): void
    {
        $paymentReference = $this->paymentReference(['amount' => 150, 'cash_due' => 150]);
        $firstBooking = $this->booking($paymentReference, 'paid');
        $secondBooking = $this->booking($paymentReference, 'paid', [
            'date' => '2026-12-21',
            'amount' => 50,
        ]);
        $observer = new PaymentReferenceObserver();

        $observer->created($paymentReference);
        $paymentReference->update(['confirmed_at' => now()]);
        $observer->updated($paymentReference);

        $receipt = Receipt::query()->sole();
        $this->assertSame(64, strlen($receipt->receipt_token));
        Queue::assertPushed(SendPaymentReceiptEmail::class, 1);

        $observer->updated($paymentReference);
        Queue::assertPushed(SendPaymentReceiptEmail::class, 1);

        (new SendPaymentReceiptEmail($receipt->id))->handle();
        $observer->updated($paymentReference);

        Mail::assertSent(PaymentReceiptMail::class, function (PaymentReceiptMail $mail) use ($firstBooking, $secondBooking): bool {
            $html = $mail->render();

            return $mail->bookings->count() === 2
                && $mail->bookings->contains('id', $firstBooking->id)
                && $mail->bookings->contains('id', $secondBooking->id)
                && str_contains($html, 'Booking total')
                && str_contains($html, '&#8369;150.00')
                && str_contains($html, 'Dec 21, 2026');
        });
        Mail::assertSent(PaymentReceiptMail::class, 1);
        Queue::assertPushed(SendPaymentReceiptEmail::class, 1);
        $this->assertNotNull($receipt->fresh()->email_sent_at);
    }

    public function test_receipt_classes_referenced_by_the_paid_flow_resolve(): void
    {
        foreach ([
            PaymentReferenceObserver::class,
            Receipt::class,
            SendPaymentReceiptEmail::class,
            PaymentReceiptMail::class,
            QrCodeGenerator::class,
        ] as $class) {
            $this->assertTrue(class_exists($class), "Expected {$class} to be autoloadable.");
        }
    }

    public function test_guest_booking_receives_the_shared_payment_receipt_mail(): void
    {
        $paymentReference = $this->paymentReference(['confirmed_at' => now()]);
        $booking = $this->booking($paymentReference, 'paid', [
            'user_id' => null,
            'email' => 'guest@example.test',
        ]);

        (new PaymentReferenceObserver())->created($paymentReference);
        $receipt = Receipt::query()->sole();
        (new SendPaymentReceiptEmail($receipt->id))->handle();

        Mail::assertSent(PaymentReceiptMail::class, fn (PaymentReceiptMail $mail): bool => $mail->hasTo('guest@example.test')
            && $mail->bookings->contains('id', $booking->id));
        $this->assertNotNull($receipt->fresh()->email_sent_at);
    }

    public function test_registered_customer_receives_the_shared_payment_receipt_mail(): void
    {
        $customer = User::factory()->create(['email' => 'member@example.test']);
        $paymentReference = $this->paymentReference(['confirmed_at' => now()]);
        $booking = $this->booking($paymentReference, 'paid', [
            'user_id' => $customer->user_id,
            'email' => $customer->email,
        ]);

        (new PaymentReferenceObserver())->created($paymentReference);
        $receipt = Receipt::query()->sole();
        (new SendPaymentReceiptEmail($receipt->id))->handle();

        Mail::assertSent(PaymentReceiptMail::class, fn (PaymentReceiptMail $mail): bool => $mail->hasTo('member@example.test')
            && $mail->bookings->contains('id', $booking->id));
        $this->assertNotNull($receipt->fresh()->email_sent_at);
    }

    public function test_credits_only_payment_receives_receipt_with_inline_qr_content(): void
    {
        $paymentReference = $this->paymentReference([
            'amount' => 0,
            'given_used' => 80,
            'reserved_used' => 20,
            'cash_due' => 0,
            'confirmed_at' => now(),
        ]);
        $booking = $this->booking($paymentReference, 'paid', [
            'customer_name' => '<img src=x onerror=alert(1)>',
            'amount' => 100,
        ]);

        (new PaymentReferenceObserver())->created($paymentReference);
        $receipt = Receipt::query()->sole();
        Queue::assertPushed(SendPaymentReceiptEmail::class, 1);

        (new SendPaymentReceiptEmail($receipt->id))->handle();
        Mail::assertSent(PaymentReceiptMail::class, function (PaymentReceiptMail $mail) use ($receipt, $booking): bool {
            $html = $mail->render();

            return str_contains($html, $receipt->receipt_number)
                && str_contains($html, 'cid:receipt-qr@sidehouse')
                && str_contains($html, '&#8369;100.00')
                && str_contains($html, 'Given credits')
                && str_contains($html, '&lt;img src=x onerror=alert(1)&gt;')
                && ! str_contains($html, $receipt->receipt_token)
                && $mail->bookings->contains('id', $booking->id);
        });

        $png = QrCodeGenerator::png($receipt->receipt_token);
        $this->assertSame("\x89PNG\r\n\x1a\n", substr($png, 0, 8));
        $this->assertNotSame(false, getimagesizefromstring($png));
        $this->assertStringNotContainsString($receipt->receipt_token, $png);
        $this->assertNotNull($receipt->fresh()->email_sent_at);
    }

    public function test_unconfirmed_and_expired_payment_references_do_not_queue_receipts(): void
    {
        $observer = new PaymentReferenceObserver();

        $pending = $this->paymentReference();
        $this->booking($pending, 'pending');
        $observer->created($pending);

        $expired = $this->paymentReference([
            'qr_code_expires_at' => now()->subMinute(),
        ]);
        $this->booking($expired, 'cancelled');
        $observer->created($expired);

        $this->assertSame(0, Receipt::query()->count());
        Queue::assertNothingPushed();
        Mail::assertNothingOutgoing();
    }

    public function test_receipt_tokens_are_unique_and_never_written_to_application_logs(): void
    {
        $logged = [];
        Log::listen(function (MessageLogged $event) use (&$logged): void {
            $logged[] = [$event->message, $event->context];
        });

        $observer = new PaymentReferenceObserver();
        $first = $this->paymentReference(['confirmed_at' => now()]);
        $second = $this->paymentReference(['confirmed_at' => now()]);
        $this->booking($first, 'paid');
        $this->booking($second, 'paid');

        $observer->created($first);
        $observer->created($second);

        $receipts = Receipt::query()->orderBy('id')->get();
        $this->assertCount(2, $receipts);
        $this->assertNotSame($receipts[0]->receipt_token, $receipts[1]->receipt_token);
        $this->assertStringNotContainsString(
            $receipts[0]->receipt_token,
            json_encode($logged, JSON_PARTIAL_OUTPUT_ON_ERROR),
        );
        $this->assertStringNotContainsString(
            $receipts[1]->receipt_token,
            json_encode($logged, JSON_PARTIAL_OUTPUT_ON_ERROR),
        );
    }

    private function paymentReference(array $overrides = []): PaymentReference
    {
        return PaymentReference::query()->create(array_merge([
            'payment_method' => 'qrph',
            'amount' => 100,
            'given_used' => 0,
            'reserved_used' => 0,
            'cash_due' => 100,
            'cash_paid' => 0,
        ], $overrides));
    }

    private function booking(PaymentReference $paymentReference, string $status, array $overrides = []): Booking
    {
        $court = Court::query()->firstOrCreate(
            ['name' => 'Receipt Court'],
            ['width' => 10, 'length' => 20, 'hourly_rate' => 500, 'status' => 'active'],
        );

        return Booking::query()->create(array_merge([
            'customer_name' => 'Receipt Guest',
            'contact_number' => '09171234567',
            'email' => 'guest@example.test',
            'court_id' => $court->id,
            'payment_reference_id' => $paymentReference->id,
            'payment_method' => 'qrph',
            'date' => '2026-12-20',
            'start_time' => '18:00:00',
            'end_time' => '19:00:00',
            'amount' => 100,
            'status' => $status,
        ], $overrides));
    }
}

<?php

namespace App\Jobs;

use App\Mail\PaymentReceiptMail;
use App\Models\Receipt;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class SendPaymentReceiptEmail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(public int $receiptId)
    {
    }

    public function handle(): void
    {
        $receipt = Receipt::query()
            ->with('paymentReference.couponRedemption.coupon.plan')
            ->find($this->receiptId);

        if (! $receipt || $receipt->email_sent_at !== null) {
            return;
        }

        $paymentReference = $receipt->paymentReference;
        $bookings = $paymentReference?->bookings()
            ->with(['court', 'slots'])
            ->orderBy('date')
            ->orderBy('start_time')
            ->get();
        $recipient = $bookings?->first()?->email;

        if (! $recipient || ! $bookings) {
            Receipt::query()
                ->whereKey($receipt->id)
                ->whereNull('email_sent_at')
                ->update([
                    'email_queued_at' => null,
                    'updated_at' => now(),
                ]);
            Log::warning('Receipt email skipped: no booking email found', [
                'receipt_id' => $receipt->id,
            ]);
            return;
        }

        Mail::to($recipient)->send(new PaymentReceiptMail($receipt, $bookings));

        Receipt::query()
            ->whereKey($receipt->id)
            ->whereNull('email_sent_at')
            ->update([
                'email_queued_at' => null,
                'email_sent_at' => now(),
                'updated_at' => now(),
            ]);
    }

    public function failed(?Throwable $exception): void
    {
        Receipt::query()
            ->whereKey($this->receiptId)
            ->whereNull('email_sent_at')
            ->update([
                'email_queued_at' => null,
                'updated_at' => now(),
            ]);

        Log::error('Receipt email job failed', [
            'receipt_id' => $this->receiptId,
            'exception' => $exception ? $exception::class : null,
        ]);
    }
}

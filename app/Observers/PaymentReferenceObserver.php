<?php

namespace App\Observers;

use App\Jobs\SendPaymentReceiptEmail;
use App\Models\PaymentReference;
use App\Models\Receipt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Fires the payment-receipt email the moment a PaymentReference becomes
 * confirmed, whether that happens via PaymongoQrPhController's webhook
 * or a manual/counter payment recorded straight into the paid state.
 * Hooking this on the model rather than in the webhook controller means
 * we can't forget to send it, and it fires exactly once per payment
 * either way.
 */
class PaymentReferenceObserver
{
    /**
     * Covers the (currently unused but supported) case of a
     * PaymentReference being created already-confirmed, e.g. a manual/
     * counter payment recorded straight into the paid state.
     */

    public bool $afterCommit = true;

    public function created(PaymentReference $paymentReference): void
    {
        if ($paymentReference->confirmed_at !== null) {
            $this->sendReceipt($paymentReference);
        }
    }

    /**
     * The normal path: webhook confirms payment sometime after the
     * PaymentReference row already exists, so confirmed_at flips from
     * null to a timestamp on an update.
     */
    public function updated(PaymentReference $paymentReference): void
    {
        if ($paymentReference->wasChanged('confirmed_at') && $paymentReference->confirmed_at !== null) {
            $this->sendReceipt($paymentReference);
        }
    }

    private function sendReceipt(PaymentReference $paymentReference): void
    {
        if ($paymentReference->cardPurchase()->exists()) {
            return;
        }

        $receipt = null;
        $claimedForQueue = false;

        try {
            if (! $paymentReference->bookings()->whereNotNull('email')->exists()) {
                Log::warning('Receipt email skipped: no booking email found', [
                    'payment_reference_id' => $paymentReference->id,
                ]);
                return;
            }

            $receipt = Receipt::query()->firstOrCreate(
                ['payment_reference_id' => $paymentReference->id],
                [
                    'receipt_number' => 'SH-'.now('Asia/Manila')->format('Ymd').'-'.strtoupper(Str::random(8)),
                    'receipt_token' => bin2hex(random_bytes(32)),
                ],
            );

            if ($receipt->email_sent_at !== null || $receipt->email_queued_at !== null) {
                return;
            }

            $claimedForQueue = Receipt::query()
                ->whereKey($receipt->id)
                ->whereNull('email_sent_at')
                ->whereNull('email_queued_at')
                ->update([
                    'email_queued_at' => now(),
                    'updated_at' => now(),
                ]) === 1;

            if ($claimedForQueue) {
                SendPaymentReceiptEmail::dispatch($receipt->id);
            }
        } catch (Throwable $exception) {
            if ($claimedForQueue && $receipt !== null) {
                Receipt::query()
                    ->whereKey($receipt->id)
                    ->whereNull('email_sent_at')
                    ->update([
                        'email_queued_at' => null,
                        'updated_at' => now(),
                    ]);
            }

            Log::error('Receipt email could not be queued', [
                'payment_reference_id' => $paymentReference->id,
                'exception' => $exception::class,
            ]);
        }
    }
}
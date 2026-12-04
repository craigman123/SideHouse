<?php

namespace App\Console\Commands;

use App\Enums\CreditReason;
use App\Models\CardPurchase;
use App\Models\PaymentReference;
use App\Services\CreditService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ExpireCardPurchases extends Command
{
    protected $signature = 'membership:expire-card-purchases';

    protected $description = 'Expire pending Card purchases and release their credit holds';

    public function handle(): int
    {
        $purchaseIds = CardPurchase::query()
            ->where('status', 'pending')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->pluck('id');

        $expiredCount = 0;
        foreach ($purchaseIds as $purchaseId) {
            $referenceId = CardPurchase::query()->whereKey($purchaseId)->value('payment_reference_id');

            DB::transaction(function () use ($purchaseId, $referenceId, &$expiredCount): void {
                $paymentReference = $referenceId
                    ? PaymentReference::query()->whereKey($referenceId)->lockForUpdate()->first()
                    : null;
                $purchase = CardPurchase::query()->whereKey($purchaseId)->lockForUpdate()->first();

                if (
                    ! $purchase
                    || $purchase->status !== 'pending'
                    || ! $purchase->expires_at
                    || $purchase->expires_at->isFuture()
                    || $paymentReference?->confirmed_at !== null
                ) {
                    return;
                }

                if ($paymentReference) {
                    app(CreditService::class)->releasePaymentHold(
                        $paymentReference,
                        CreditReason::CardPurchaseExpiry
                    );
                }

                $purchase->update(['status' => 'expired']);
                $expiredCount++;
            });
        }

        $this->info("Expired {$expiredCount} Card purchase(s).");

        return self::SUCCESS;
    }
}

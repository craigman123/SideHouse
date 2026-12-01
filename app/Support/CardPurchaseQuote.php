<?php

namespace App\Support;

use App\Models\CreditWallet;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\CreditService;

final class CardPurchaseQuote
{
    public static function calculate(
        MembershipPlan $plan,
        User $user,
        CreditService $creditService,
        bool $useCredits
    ): array {
        $priceCents = (int) round((float) $plan->price * 100);
        $quote = $creditService->quoteAndSpendForGuestCheckout($user, intdiv($priceCents, 100));
        $wallet = CreditWallet::query()->where('user_id', $user->user_id)->first();
        $givenUsed = $useCredits ? (int) $quote['given_used'] : 0;
        $reservedUsed = $useCredits ? (int) $quote['reserved_used'] : 0;
        $creditsApplied = $givenUsed + $reservedUsed;
        $amountDueCents = max(0, $priceCents - $creditsApplied * 100);
        $minimumCash = max(1, (int) config('credit.qr_minimum_php', 1));
        $belowMinimumPrice = $priceCents < $minimumCash * 100;
        $belowMinimumRemainder = $amountDueCents > 0 && $amountDueCents < $minimumCash * 100;
        $paymentAvailable = ! $belowMinimumPrice && ! $belowMinimumRemainder;
        $paymentWarning = $belowMinimumPrice
            ? "This Card plan's price is below the ₱{$minimumCash}.00 minimum for online purchase."
            : ($belowMinimumRemainder
                ? "The remaining amount is below the ₱{$minimumCash}.00 minimum for QR payment. Turn off credits or choose another Card plan."
                : '');

        return [
            'price_cents' => $priceCents,
            'given_balance' => (int) ($wallet?->given_balance ?? 0),
            'reserved_balance' => (int) ($wallet?->reserved_balance ?? 0),
            'given_used' => $givenUsed,
            'reserved_used' => $reservedUsed,
            'credits_applied' => $creditsApplied,
            'amount_due_cents' => $amountDueCents,
            'amount_due' => $amountDueCents / 100,
            'payment_minimum_php' => $minimumCash,
            'payment_available' => $paymentAvailable,
            'payment_warning' => $paymentWarning,
        ];
    }
}

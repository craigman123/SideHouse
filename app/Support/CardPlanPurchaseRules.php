<?php

namespace App\Support;

use App\Models\MembershipPlan;

final class CardPlanPurchaseRules
{
    public static function isOnlinePurchasable(MembershipPlan $plan): bool
    {
        return $plan->type === 'card'
            && $plan->status === 'active'
            && (float) $plan->price > 0
            && $plan->discount_type === 'percentage'
            && MembershipPlanExpiry::resolve($plan->expiry_date)['status'] !== 'expired';
    }

    public static function validityLabel(MembershipPlan $plan): string
    {
        $expiry = MembershipPlanExpiry::resolve($plan->expiry_date);
        $expiryLabel = $plan->expiry_date?->format('M j, Y');
        $durationDays = (int) $plan->duration_days;

        return $expiryLabel
            ? ($expiry['status'] === 'expired' ? 'Expired '.$expiryLabel : 'Valid through '.$expiryLabel)
            : ($durationDays > 0 ? $durationDays.' days from payment' : 'Validity not set');
    }
}

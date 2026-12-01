<?php

namespace App\Support;

use App\Models\MembershipPlan;

final class MembershipPlanDiscountLabel
{
    public static function format(MembershipPlan $plan): string
    {
        $value = (float) $plan->discount_value;

        return $plan->discount_type === 'percentage'
            ? number_format($value, 0).'% off'
            : '₱'.number_format($value, 2).' off';
    }
}

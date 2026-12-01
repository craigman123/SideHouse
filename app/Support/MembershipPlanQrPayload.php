<?php

namespace App\Support;

use App\Models\MembershipPlan;

final class MembershipPlanQrPayload
{
    public static function forPlan(MembershipPlan $plan): string
    {
        return self::encode([
            'type' => $plan->type,
            'title' => $plan->name,
            'description' => $plan->description ?? '',
            'price' => $plan->price,
            'discount_type' => $plan->discount_type,
            'discount_value' => $plan->discount_value,
            'players' => $plan->type === 'card' ? $plan->players : null,
            'expiry_date' => $plan->expiry_date?->toDateString(),
        ]);
    }

    public static function encode(array $membership): string
    {
        return json_encode([
            'type' => $membership['type'] ?? null,
            'title' => $membership['title'],
            'description' => $membership['description'],
            'price' => $membership['price'],
            'discount_type' => $membership['discount_type'],
            'discount_value' => $membership['discount_value'],
            'players' => $membership['players'],
            'expiry_date' => $membership['expiry_date'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}

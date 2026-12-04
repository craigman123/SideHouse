<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

final class MembershipTerm
{
    public static function expiry(
        ?string $fixedExpiryDate,
        int $durationDays,
        CarbonImmutable $startDate,
    ): CarbonImmutable {
        $expiry = $fixedExpiryDate
            ? CarbonImmutable::parse($fixedExpiryDate, 'Asia/Manila')
            : $startDate->addDays(max(0, $durationDays));

        if ($expiry->lt($startDate)) {
            throw ValidationException::withMessages([
                'expires_at' => 'This card plan has already expired and cannot be given.',
            ]);
        }

        return $expiry;
    }
}

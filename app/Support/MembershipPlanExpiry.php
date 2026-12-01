<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use DateTimeInterface;

final class MembershipPlanExpiry
{
    public const EXPIRING_SOON_DAYS = 7;

    /**
     * @return array{status: 'active'|'expiring-soon'|'expired', days_remaining: int|null}
     */
    public static function resolve(?DateTimeInterface $expiryDate, ?DateTimeInterface $currentDate = null): array
    {
        if ($expiryDate === null) {
            return ['status' => 'active', 'days_remaining' => null];
        }

        $timezone = config('app.timezone');
        $today = $currentDate
            ? CarbonImmutable::instance($currentDate)->setTimezone($timezone)->startOfDay()
            : CarbonImmutable::now($timezone)->startOfDay();
        $expiry = CarbonImmutable::parse($expiryDate->format('Y-m-d'), $timezone)->startOfDay();

        if ($expiry->lt($today)) {
            return ['status' => 'expired', 'days_remaining' => null];
        }

        $daysRemaining = (int) $today->diffInDays($expiry);

        return [
            'status' => $daysRemaining <= self::EXPIRING_SOON_DAYS ? 'expiring-soon' : 'active',
            'days_remaining' => $daysRemaining,
        ];
    }
}

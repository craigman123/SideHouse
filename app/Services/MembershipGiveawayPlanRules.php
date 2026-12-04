<?php

namespace App\Services;

use App\Models\MembershipPlan;
use App\Support\MembershipTerm;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class MembershipGiveawayPlanRules
{
    private const TIMEZONE = 'Asia/Manila';

    public function assertEligible(MembershipPlan $plan): void
    {
        if ($plan->type === 'card') {
            if (
                $plan->expiry_date
                && $plan->expiry_date->toDateString() < CarbonImmutable::now(self::TIMEZONE)->toDateString()
            ) {
                throw ValidationException::withMessages([
                    'expires_at' => 'This card plan has already expired and cannot be given.',
                ]);
            }

            return;
        }

        abort_unless($plan->type === 'coupon' && config('coupons.enabled'), 404);

        $today = CarbonImmutable::now(self::TIMEZONE)->toDateString();
        if ($plan->status !== 'active') {
            throw ValidationException::withMessages([
                'membership_plan' => 'Inactive coupon plans cannot be given.',
            ]);
        }
        if ($plan->expiry_date && $plan->expiry_date->toDateString() < $today) {
            throw ValidationException::withMessages([
                'expires_at' => 'This coupon plan has expired and cannot be given.',
            ]);
        }
    }

    /**
     * @return array{term_expiry: ?string, expires_at: ?string}
     */
    public function expiryTerms(
        MembershipPlan $plan,
        CarbonImmutable $startDate,
        ?string $requestedExpiry,
    ): array {
        $isCoupon = $plan->type === 'coupon';
        $termExpiry = $isCoupon ? null : $this->termExpiry($plan, $startDate);
        $planExpiry = $isCoupon && $plan->expiry_date
            ? CarbonImmutable::parse($plan->expiry_date->toDateString(), self::TIMEZONE)
            : null;
        $requestedExpiryDate = $requestedExpiry
            ? CarbonImmutable::createFromFormat('!Y-m-d', $requestedExpiry, self::TIMEZONE)
            : null;

        if ($isCoupon) {
            if ($requestedExpiryDate && $requestedExpiryDate->lt($startDate)) {
                throw ValidationException::withMessages(['expires_at' => 'The expiry date must be today or later.']);
            }

            if ($requestedExpiryDate && $planExpiry && $requestedExpiryDate->gt($planExpiry)) {
                throw ValidationException::withMessages([
                    'expires_at' => 'A coupon cannot expire after the plan expiry date.',
                ]);
            }

            $expiresAt = $planExpiry && $requestedExpiryDate
                ? ($planExpiry->lte($requestedExpiryDate) ? $planExpiry : $requestedExpiryDate)
                : ($planExpiry ?? $requestedExpiryDate);

            if ($expiresAt === null) {
                $this->assertCouponExpiryColumnNullable();
            }
        } else {
            $expiresAt = $requestedExpiryDate ?? $termExpiry;

            if (! $expiresAt || $expiresAt->lt($startDate)) {
                throw ValidationException::withMessages(['expires_at' => 'The expiry date must be today or later.']);
            }

            if ($expiresAt->gt($termExpiry)) {
                throw ValidationException::withMessages([
                    'expires_at' => 'A gifted item cannot expire after the plan term.',
                ]);
            }
        }

        return [
            'term_expiry' => $isCoupon
                ? $planExpiry?->toDateString()
                : $termExpiry?->toDateString(),
            'expires_at' => $expiresAt?->toDateString(),
        ];
    }

    public function assertTokenTerms(array $payload, MembershipPlan $plan): void
    {
        $startDate = CarbonImmutable::createFromFormat('!Y-m-d', $payload['start_date'], self::TIMEZONE);

        if ($plan->type === 'coupon') {
            $planExpiry = $plan->expiry_date?->toDateString();
            $tokenExpiryValue = $payload['expires_at'];
            $tokenExpiry = is_string($tokenExpiryValue)
                ? CarbonImmutable::createFromFormat('!Y-m-d', $tokenExpiryValue, self::TIMEZONE)
                : null;
            $expiryIsValid = $tokenExpiryValue === null
                ? $planExpiry === null
                : $tokenExpiry instanceof CarbonImmutable
                    && $startDate instanceof CarbonImmutable
                    && $tokenExpiry->gte($startDate)
                    && ($planExpiry === null || $tokenExpiry->toDateString() <= $planExpiry);

            if (
                ! $startDate
                || ($payload['term_expiry'] ?? null) !== $planExpiry
                || $this->fingerprint($plan) !== $payload['plan_fingerprint']
                || ! $expiryIsValid
            ) {
                throw ValidationException::withMessages([
                    'confirmation_token' => 'The plan changed. Review the giveaway and confirm again.',
                ]);
            }

            return;
        }

        $termExpiry = $startDate ? $this->termExpiry($plan, $startDate) : null;
        $expiresAt = is_string($payload['expires_at'] ?? null)
            ? CarbonImmutable::parse($payload['expires_at'], self::TIMEZONE)
            : null;

        if (
            ! $termExpiry
            || $termExpiry->toDateString() !== $payload['term_expiry']
            || $this->fingerprint($plan) !== $payload['plan_fingerprint']
            || ! $expiresAt
            || $expiresAt->gt($termExpiry)
        ) {
            throw ValidationException::withMessages([
                'confirmation_token' => 'The plan changed. Review the giveaway and confirm again.',
            ]);
        }
    }

    public function termExpiry(MembershipPlan $plan, CarbonImmutable $startDate): CarbonImmutable
    {
        return MembershipTerm::expiry(
            $plan->expiry_date?->toDateString(),
            (int) $plan->duration_days,
            $startDate,
        );
    }

    public function fingerprint(MembershipPlan $plan): string
    {
        return hash('sha256', json_encode([
            'id' => (int) $plan->id,
            'name' => $plan->name,
            'description' => $plan->description,
            'price' => (string) $plan->price,
            'discount_type' => $plan->discount_type,
            'discount_value' => (string) $plan->discount_value,
            'discount_percent' => (int) $plan->discount_percent,
            'players' => (int) $plan->players,
            'duration_days' => (int) $plan->duration_days,
            'expiry_date' => $plan->expiry_date?->toDateString(),
            'status' => $plan->status,
            'type' => $plan->type,
        ], JSON_THROW_ON_ERROR));
    }

    public function assertCouponExpiryColumnNullable(): void
    {
        $expiryColumn = collect(Schema::getColumns('customer_coupons'))
            ->firstWhere('name', 'expires_at');

        if (! $expiryColumn || ! ($expiryColumn['nullable'] ?? false)) {
            throw ValidationException::withMessages([
                'expires_at' => 'No-expiry coupons require the customer coupon expiry migration. Apply database migrations and try again.',
            ]);
        }
    }
}

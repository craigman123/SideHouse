<?php

namespace App\Services;

use App\Models\CouponRedemption;
use App\Models\CustomerCoupon;
use App\Models\PaymentReference;
use Carbon\CarbonImmutable;
use RuntimeException;

class CouponRedemptionService
{
    private const TIMEZONE = 'Asia/Manila';

    public function reserve(
        CustomerCoupon $coupon,
        PaymentReference $paymentReference,
        float $eligibleSubtotal,
        float $discountAmount,
        bool $redeemImmediately = false,
    ): CouponRedemption {
        $today = CarbonImmutable::now(self::TIMEZONE)->toDateString();
        $reserved = CustomerCoupon::query()
            ->whereKey($coupon->id)
            ->where('user_id', $coupon->user_id)
            ->where('status', CustomerCoupon::STATUS_AVAILABLE)
            ->where(function ($query) use ($today) {
                $query->whereNull('expires_at')
                    ->orWhereDate('expires_at', '>=', $today);
            })
            ->update(['status' => CustomerCoupon::STATUS_RESERVED]);

        if ($reserved !== 1) {
            throw new RuntimeException('This coupon is no longer available. Choose another coupon or remove it.');
        }

        $redemption = CouponRedemption::query()->create([
            'customer_coupon_id' => $coupon->id,
            'payment_reference_id' => $paymentReference->id,
            'status' => CouponRedemption::STATUS_RESERVED,
            'eligible_subtotal' => round($eligibleSubtotal, 2),
            'discount_amount' => round($discountAmount, 2),
            'reserved_at' => now(),
        ]);

        if ($redeemImmediately) {
            $this->redeemForPayment($paymentReference);
        }

        return $redemption->fresh();
    }

    public function redeemForPayment(PaymentReference $paymentReference): bool
    {
        if (! $paymentReference->isConfirmed()) {
            return false;
        }

        $redemption = CouponRedemption::query()
            ->where('payment_reference_id', $paymentReference->id)
            ->where('status', CouponRedemption::STATUS_RESERVED)
            ->lockForUpdate()
            ->first();

        if (! $redemption) {
            return false;
        }

        $coupon = CustomerCoupon::query()
            ->whereKey($redemption->customer_coupon_id)
            ->lockForUpdate()
            ->firstOrFail();
        $redeemed = CustomerCoupon::query()
            ->whereKey($coupon->id)
            ->where('status', CustomerCoupon::STATUS_RESERVED)
            ->update(['status' => CustomerCoupon::STATUS_REDEEMED]);

        if ($redeemed !== 1) {
            throw new RuntimeException('The reserved coupon is no longer available for redemption.');
        }

        $redemption->update([
            'status' => CouponRedemption::STATUS_REDEEMED,
            'redeemed_at' => now(),
        ]);

        return true;
    }

    public function releaseForUnpaidPayment(PaymentReference $paymentReference): bool
    {
        if ($paymentReference->confirmed_at !== null) {
            return false;
        }

        $redemption = CouponRedemption::query()
            ->where('payment_reference_id', $paymentReference->id)
            ->where('status', CouponRedemption::STATUS_RESERVED)
            ->lockForUpdate()
            ->first();

        if (! $redemption) {
            return false;
        }

        $coupon = CustomerCoupon::query()
            ->whereKey($redemption->customer_coupon_id)
            ->lockForUpdate()
            ->firstOrFail();
        if ($coupon->status !== CustomerCoupon::STATUS_RESERVED) {
            return false;
        }

        $currentReservation = CouponRedemption::query()
            ->where('customer_coupon_id', $coupon->id)
            ->where('status', CouponRedemption::STATUS_RESERVED)
            ->lockForUpdate()
            ->first();
        if (! $currentReservation || $currentReservation->id !== $redemption->id) {
            return false;
        }

        $today = CarbonImmutable::now(self::TIMEZONE)->toDateString();
        $nextCouponStatus = $coupon->expires_at !== null
            && $coupon->expires_at->toDateString() < $today
            ? CustomerCoupon::STATUS_EXPIRED
            : CustomerCoupon::STATUS_AVAILABLE;
        $released = CustomerCoupon::query()
            ->whereKey($coupon->id)
            ->where('status', CustomerCoupon::STATUS_RESERVED)
            ->update(['status' => $nextCouponStatus]);

        if ($released !== 1) {
            return false;
        }

        $redemption->update([
            'status' => CouponRedemption::STATUS_RELEASED,
            'released_at' => now(),
        ]);

        return true;
    }
}

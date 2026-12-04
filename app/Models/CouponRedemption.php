<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CouponRedemption extends Model
{
    public const STATUS_RESERVED = 'reserved';

    public const STATUS_REDEEMED = 'redeemed';

    public const STATUS_RELEASED = 'released';

    public const STATUS_REFUNDED = 'refunded';

    protected $fillable = [
        'customer_coupon_id',
        'payment_reference_id',
        'status',
        'eligible_subtotal',
        'discount_amount',
        'reserved_at',
        'redeemed_at',
        'released_at',
        'refunded_at',
    ];

    protected function casts(): array
    {
        return [
            'eligible_subtotal' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'reserved_at' => 'datetime',
            'redeemed_at' => 'datetime',
            'released_at' => 'datetime',
            'refunded_at' => 'datetime',
        ];
    }

    public function coupon(): BelongsTo
    {
        return $this->belongsTo(CustomerCoupon::class, 'customer_coupon_id');
    }

    public function paymentReference(): BelongsTo
    {
        return $this->belongsTo(PaymentReference::class, 'payment_reference_id');
    }
}

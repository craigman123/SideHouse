<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CardPurchase extends Model
{
    protected $fillable = [
        'user_id',
        'membership_plan_id',
        'plan_name',
        'plan_price',
        'discount_type',
        'discount_value',
        'expiry_date',
        'duration_days',
        'credits_applied',
        'amount_due',
        'status',
        'payment_reference_id',
        'credit_hold_id',
        'paid_at',
        'expires_at',
        'membership_id',
    ];

    protected function casts(): array
    {
        return [
            'plan_price' => 'decimal:2',
            'discount_value' => 'decimal:2',
            'expiry_date' => 'date',
            'duration_days' => 'integer',
            'credits_applied' => 'integer',
            'amount_due' => 'decimal:2',
            'paid_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'user_id');
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(MembershipPlan::class, 'membership_plan_id');
    }

    public function paymentReference(): BelongsTo
    {
        return $this->belongsTo(PaymentReference::class, 'payment_reference_id');
    }

    public function creditHold(): BelongsTo
    {
        return $this->belongsTo(CreditPaymentHold::class, 'credit_hold_id');
    }

    public function membership(): BelongsTo
    {
        return $this->belongsTo(Membership::class, 'membership_id');
    }
}

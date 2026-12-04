<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class MembershipGiveaway extends Model
{
    protected $fillable = [
        'batch_id',
        'recipient_user_id',
        'membership_plan_id',
        'membership_id',
        'expires_at',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'date',
        ];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(MembershipGiveawayBatch::class, 'batch_id');
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_user_id', 'user_id');
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(MembershipPlan::class, 'membership_plan_id');
    }

    public function membership(): BelongsTo
    {
        return $this->belongsTo(Membership::class, 'membership_id');
    }

    public function customerCoupon(): HasOne
    {
        return $this->hasOne(CustomerCoupon::class, 'membership_giveaway_id');
    }
}

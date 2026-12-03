<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MembershipGiveawayBatch extends Model
{
    protected $fillable = [
        'idempotency_key',
        'given_by_user_id',
        'membership_plan_id',
        'recipient_mode',
        'requested_count',
        'given_count',
        'skipped_count',
    ];

    protected function casts(): array
    {
        return [
            'requested_count' => 'integer',
            'given_count' => 'integer',
            'skipped_count' => 'integer',
        ];
    }

    public function giver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'given_by_user_id', 'user_id');
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(MembershipPlan::class, 'membership_plan_id');
    }

    public function giveaways(): HasMany
    {
        return $this->hasMany(MembershipGiveaway::class, 'batch_id');
    }
}

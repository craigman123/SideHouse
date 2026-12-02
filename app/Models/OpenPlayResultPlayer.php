<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OpenPlayResultPlayer extends Model
{
    protected $fillable = [
        'open_play_result_id',
        'booking_id',
        'user_id',
        'membership_profile_id',
        'player_type',
        'display_name',
        'guest_email',
        'guest_phone',
        'payment_status',
        'is_active',
        'is_member_at_entry',
        'wins',
        'losses',
        'effective_tokens',
        'placement',
        'manual_tie_order',
        'tie_decision_reason',
        'tie_decided_by_user_id',
        'tie_decided_at',
        'level_before',
        'level_after',
        'podium_progress_before',
        'podium_progress_after',
        'history_cursor_after',
        'needs_manual_review',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'is_member_at_entry' => 'boolean',
        'wins' => 'integer',
        'losses' => 'integer',
        'effective_tokens' => 'integer',
        'placement' => 'integer',
        'manual_tie_order' => 'integer',
        'tie_decided_at' => 'immutable_datetime',
        'podium_progress_before' => 'integer',
        'podium_progress_after' => 'integer',
        'history_cursor_after' => 'integer',
        'needs_manual_review' => 'boolean',
    ];

    public function result(): BelongsTo
    {
        return $this->belongsTo(OpenPlayResult::class, 'open_play_result_id');
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'user_id');
    }

    public function membershipProfile(): BelongsTo
    {
        return $this->belongsTo(MembershipProfile::class);
    }

    public function tokenAdjustments(): HasMany
    {
        return $this->hasMany(OpenPlayResultTokenAdjustment::class);
    }

    public function tieDecider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'tie_decided_by_user_id', 'user_id');
    }
}

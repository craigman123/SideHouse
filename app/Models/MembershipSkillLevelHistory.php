<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MembershipSkillLevelHistory extends Model
{
    protected $table = 'membership_skill_level_history';

    protected $fillable = [
        'membership_profile_id',
        'user_id',
        'open_play_result_id',
        'effect_key',
        'change_type',
        'level_before',
        'level_after',
        'reason',
        'changed_by_user_id',
    ];

    public function profile(): BelongsTo
    {
        return $this->belongsTo(MembershipProfile::class, 'membership_profile_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'user_id');
    }

    public function result(): BelongsTo
    {
        return $this->belongsTo(OpenPlayResult::class, 'open_play_result_id');
    }

    public function changer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by_user_id', 'user_id');
    }
}

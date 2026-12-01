<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OpenPlayResultTokenAdjustment extends Model
{
    protected $fillable = [
        'open_play_result_player_id',
        'delta',
        'reason',
        'created_by_user_id',
    ];

    protected $casts = [
        'delta' => 'integer',
    ];

    public function player(): BelongsTo
    {
        return $this->belongsTo(OpenPlayResultPlayer::class, 'open_play_result_player_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id', 'user_id');
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OpenPlayResult extends Model
{
    protected $fillable = [
        'court_block_id',
        'open_play_title',
        'open_play_date',
        'start_time',
        'end_time',
        'court_label',
        'tokens_per_win',
        'podiums_per_level',
        'minimum_tokens_for_placement',
        'status',
        'finalized_at',
        'finalized_by_user_id',
    ];

    protected $casts = [
        'open_play_date' => 'date:Y-m-d',
        'finalized_at' => 'immutable_datetime',
        'tokens_per_win' => 'integer',
        'podiums_per_level' => 'integer',
        'minimum_tokens_for_placement' => 'integer',
    ];

    public function courtBlock(): BelongsTo
    {
        return $this->belongsTo(CourtBlock::class);
    }

    public function players(): HasMany
    {
        return $this->hasMany(OpenPlayResultPlayer::class);
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(OpenPlayResultRevision::class);
    }

    public function finalizer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'finalized_by_user_id', 'user_id');
    }
}

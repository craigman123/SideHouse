<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OpenPlayResultRevision extends Model
{
    protected $fillable = [
        'open_play_result_id',
        'revision_number',
        'reason',
        'before_snapshot',
        'after_snapshot',
        'needs_manual_review',
        'revised_by_user_id',
    ];

    protected $casts = [
        'revision_number' => 'integer',
        'before_snapshot' => 'array',
        'after_snapshot' => 'array',
        'needs_manual_review' => 'boolean',
    ];

    public function result(): BelongsTo
    {
        return $this->belongsTo(OpenPlayResult::class, 'open_play_result_id');
    }

    public function reviser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revised_by_user_id', 'user_id');
    }
}

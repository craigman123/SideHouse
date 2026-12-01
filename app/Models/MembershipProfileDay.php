<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MembershipProfileDay extends Model
{
    protected $fillable = [
        'profile_id',
        'weekday',
    ];

    protected $casts = [
        'weekday' => 'integer',
    ];

    public function profile(): BelongsTo
    {
        return $this->belongsTo(MembershipProfile::class, 'profile_id');
    }
}

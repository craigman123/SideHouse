<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MembershipProfile extends Model
{
    protected $fillable = [
        'user_id',
        'skill_level',
        'contact_name',
        'contact_email',
        'contact_phone',
        'joined_at',
        'rank',
    ];

    protected $casts = [
        'joined_at' => 'immutable_datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'user_id');
    }

    public function days(): HasMany
    {
        return $this->hasMany(MembershipProfileDay::class, 'profile_id')->orderBy('weekday');
    }
}

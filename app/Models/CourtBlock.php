<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CourtBlock extends Model
{
    protected static function booted(): void
    {
        $invalidate = fn () => app(\App\Services\BookingAvailabilityVersion::class)->bump();
        static::saved($invalidate);
        static::deleted($invalidate);
    }
    protected $fillable = [
        'court_id',
        'type',
        'title',
        'notes',
        'block_date',
        'start_time',
        'end_time',
        'max_players',
        'price_per_player',
        'created_by',
    ];

    protected $casts = [
        'block_date' => 'date:Y-m-d',
        'max_players' => 'integer',
        'price_per_player' => 'decimal:2',
    ];

    public function court()
    {
        return $this->belongsTo(Court::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by', 'user_id');
    }
}

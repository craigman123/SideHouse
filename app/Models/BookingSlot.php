<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BookingSlot extends Model
{
    use HasFactory;

    protected static function booted(): void
    {
        $invalidate = fn () => app(\App\Services\BookingAvailabilityVersion::class)->bump();
        static::saved($invalidate);
        static::deleted($invalidate);
    }

    protected $fillable = [
        'court_id',
        'booking_id',
        'date',
        'start_time',
        'end_time',
        'price',
    ];

    protected $casts = [
        'date'  => 'date:Y-m-d',
        'price' => 'decimal:2',
    ];

    public function booking()
    {
        return $this->belongsTo(Booking::class);
    }
}
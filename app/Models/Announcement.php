<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Announcement extends Model
{
    use HasFactory;

    public const ICON_KEYS = [
        'calendar',
        'calendar-check',
        'calendar-x',
        'clock',
        'court',
        'peso-coin',
        'wallet',
        'trending-up',
        'bar-chart',
        'pie',
        'gauge',
        'people',
        'user',
        'user-badge',
        'shield',
        'padel',
        'bag',
        'receipt',
        'database',
        'alert',
        'hourglass',
    ];

    protected $fillable = [
        'title',
        'body',
        'type',
        'icon',
        'start_date',
        'end_date',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
            'is_active' => 'boolean',
        ];
    }
}

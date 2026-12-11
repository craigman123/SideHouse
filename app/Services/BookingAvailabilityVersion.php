<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

class BookingAvailabilityVersion
{
    private const CACHE_KEY = 'booking-availability-version';

    public function current(): int
    {
        $version = Cache::get(self::CACHE_KEY, 1);
        if (! is_int($version) && ! ctype_digit((string) $version)) {
            Cache::forever(self::CACHE_KEY, 1);
            return 1;
        }
        return (int) $version;
    }

    public function bump(): int
    {
        $version = $this->current() + 1;
        Cache::forever(self::CACHE_KEY, $version);
        return $version;
    }
}

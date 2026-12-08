<?php

namespace App\Support;

use App\Models\SecuritySetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class SecuritySettings
{
    private const CACHE_KEY = 'security_settings.values';

    public function all(): array
    {
        return Cache::rememberForever(self::CACHE_KEY, static function (): array {
            return SecuritySetting::query()->pluck('value', 'key')->all();
        });
    }

    public function saveMany(array $values, int $updatedBy): void
    {
        DB::transaction(static function () use ($values, $updatedBy): void {
            foreach ($values as $key => $value) {
                SecuritySetting::query()->updateOrCreate(
                    ['key' => $key],
                    ['value' => (string) $value, 'updated_by' => $updatedBy],
                );
            }
        });

        Cache::forget(self::CACHE_KEY);
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\LaravelPasskeys\Models\Passkey as SpatiePasskey;
use Spatie\LaravelPasskeys\Support\Config;

class Passkey extends SpatiePasskey
{
    public function authenticatable(): BelongsTo
    {
        $authenticatableModel = Config::getAuthenticatableModel();
        $authenticatable = new $authenticatableModel;

        return $this->belongsTo(
            $authenticatableModel,
            'authenticatable_id',
            $authenticatable->getKeyName(),
        );
    }
}

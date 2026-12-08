<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\LaravelPasskeys\Models\Concerns\HasPasskeys;
use Spatie\LaravelPasskeys\Models\Concerns\InteractsWithPasskeys;

class User extends Authenticatable implements HasPasskeys
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, InteractsWithPasskeys;

    protected $primaryKey = 'user_id';

    public function getPasskeyId(): string
    {
        return (string) $this->getAuthIdentifier();
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'username',
        'email',
        'password',
        'role',
        'phone_number',
        'mfa_enabled',
        'mfa_secret',
        'mfa_recovery_codes',
        'mfa_method',
        'mfa_reenroll_required',
        'mfa_admin_disabled_until',
        'mfa_allowed_methods',
        'mfa_pending_allowed_methods',
        'mfa_last_admin_action_step',
        'permissions',
        'access_version',
        'promoted_by',
        'promoted_at',
        'last_login_at',
        'locked_at',
        'locked_by',
        'locked_reason',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Merged into a single casts() method — having both a $casts property
     * and a casts() method causes the method to silently win in Laravel 10+,
     * dropping mfa_enabled, mfa_recovery_codes, and mfa_secret from casting.
     *
     * mfa_secret uses the 'encrypted' cast so the model handles
     * encryption/decryption automatically — no manual encrypt()/decrypt()
     * needed in controllers.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at'  => 'datetime',
            'password'           => 'hashed',
            'mfa_enabled'        => 'boolean',
            'mfa_secret'         => 'encrypted',
            'mfa_recovery_codes' => 'array',
            'mfa_reenroll_required' => 'boolean',
            'mfa_admin_disabled_until' => 'datetime',
            'mfa_last_admin_action_step' => 'integer',
            'permissions'        => 'array',
            'access_version'     => 'integer',
            'promoted_at'        => 'datetime',
            'last_login_at'      => 'datetime',
            'locked_at'          => 'datetime',
            'locked_by'          => 'integer',
        ];
    }

    public function hasMfaEnabled(): bool
    {
        return $this->mfa_enabled && !empty($this->mfa_secret);
    }

    public function isAdmin(): bool
    {
        return in_array($this->role, ['owner', 'admin'], true);
    }

    public function isStaff(): bool
    {
        return $this->role === 'staff';
    }

    public function requiresMfa(): bool
    {
        return in_array($this->role, ['owner', 'admin', 'staff'], true);
    }

    public function promotedBy()
    {
        return $this->belongsTo(self::class, 'promoted_by', 'user_id');
    }

    public function membershipProfile(): HasOne
    {
        return $this->hasOne(MembershipProfile::class, 'user_id', 'user_id');
    }
}

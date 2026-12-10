<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token', 'avatar_path', 'notification_preferences'])]
class User extends Authenticatable implements MustVerifyEmail
{
    public const OPERATIONAL_ROLES = ['cvale_proagro', 'cvale_vale_do_piquiri', 'cvale_dexis'];

    public const VALID_ROLES = ['superadmin', ...self::OPERATIONAL_ROLES, 'cvale-api'];

    public const INTEGRATION_PORTAL_ROLES = ['cvale-api'];

    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    public function isAccountReady(): bool
    {
        return in_array($this->role, self::VALID_ROLES, true)
            && $this->member_status === 'active'
            && $this->approval_status === 'approved'
            && $this->hasVerifiedEmail();
    }

    public function avatarUrl(): ?string
    {
        if (! $this->avatar_path) {
            return $this->avatar_url;
        }

        return rtrim(config('app.url'), '/')
            .route('account.avatar', ['user' => $this->getKey()], absolute: false)
            .'?v='.substr(hash('sha256', $this->avatar_path), 0, 16);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'approved_at' => 'datetime',
            'last_sign_in_at' => 'datetime',
            'owner_id' => 'integer',
            'password' => 'hashed',
            'notification_preferences' => 'array',
        ];
    }
}

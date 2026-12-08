<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    // BUG-025: 'role' and 'google_id' are deliberately NOT mass-assignable.
    // Trusted code paths (seeders, admin management, Google sign-in) set
    // them explicitly via forceFill() so a future update($request->all())
    // can never escalate privileges or hijack a Google identity link.
    protected $fillable = [
        'name',
        'email',
        'avatar',
        'password',
        'phone',
        'address',
        'city',
        'state',
        'postal_code',
    ];

    /**
     * Attributes that must never be serialised (BUG-012).
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'google_id',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    public function isAdmin(): bool
    {
        // BUG-007 fix: admin status comes from the role column only.
        // A hard-coded email here meant any account with that address was
        // an admin regardless of its role.
        return in_array($this->role, ['admin', 'super_admin']);
    }

    public function isSuperAdmin(): bool
    {
        return $this->role === 'super_admin';
    }

    public function hasPermission(string $module): bool
    {
        return \App\Services\AdminRoleService::hasPermission($this, $module);
    }

    public function getRoleTitleAttribute(): string
    {
        return \App\Services\AdminRoleService::getRoleTitle($this);
    }

    public function getIsDeactivatedAttribute(): bool
    {
        return \App\Services\AdminRoleService::isDeactivated($this->id);
    }

    /**
     * Get the user's avatar URL or default profile image.
     */
    public function getAvatarUrlAttribute(): string
    {
        if (! empty($this->avatar)) {
            if (str_starts_with($this->avatar, 'http://') || str_starts_with($this->avatar, 'https://')) {
                return $this->avatar;
            }
            return asset('storage/' . $this->avatar);
        }

        return asset('images/default-avatar.svg');
    }

    public function orders()
    {
        return $this->hasMany(Order::class);
    }
}

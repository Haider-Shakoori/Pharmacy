<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password', 'is_active', 'last_login_at', 'branch_access_restricted'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class);
    }

    public function branches(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class)->withTimestamps();
    }

    // During schema reconciliation either legacy representation may restrict
    // access. A disagreement must never silently broaden a user's scope.
    public function getBranchAccessModeAttribute(?string $value): string
    {
        if ($value !== null && $value !== 'all') {
            return $value;
        }

        return (bool) ($this->attributes['branch_access_restricted'] ?? false) ? 'assigned' : 'all';
    }

    public function getBranchAccessRestrictedAttribute(mixed $value): bool
    {
        return (bool) $value || ($this->attributes['branch_access_mode'] ?? 'all') !== 'all';
    }

    public function hasPermission(string $permissionCode): bool
    {
        return $this->roles()
            ->whereHas('permissions', fn ($query) => $query->where('code', $permissionCode))
            ->exists();
    }

    public function hasAnyPermission(array $permissionCodes): bool
    {
        return $this->roles()
            ->whereHas('permissions', fn ($query) => $query->whereIn('code', $permissionCodes))
            ->exists();
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'last_login_at' => 'datetime',
        ];
    }
}

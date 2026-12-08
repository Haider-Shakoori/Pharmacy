<?php

namespace App\Services\Access;

use App\Models\StockLocation;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class BranchAccess
{
    public static function restricted(User $user): bool
    {
        return (bool) $user->branch_access_restricted;
    }

    public static function locations(User $user): Builder
    {
        $query = StockLocation::query();

        if (! $user->is_active || ! in_array($user->branch_access_mode, ['all', 'assigned'], true)) {
            return $query->whereRaw('1 = 0');
        }

        if (self::restricted($user)) {
            $query->where('stock_locations.is_active', true)
                ->whereIn('branch_id', $user->branches()->where('branches.is_active', true)->select('branches.id'));
        }

        return $query;
    }

    public static function scope(Builder $query, User $user, string $column = 'stock_location_id'): Builder
    {
        if (! $user->is_active || self::restricted($user)) {
            $query->whereIn($column, self::locations($user)->select('stock_locations.id'));
        }

        return $query;
    }

    public static function demand(User $user, ?string $locationId): void
    {
        abort_unless($user->is_active, 403);
        if (self::restricted($user)) {
            abort_unless($locationId !== null && self::locations($user)->whereKey($locationId)->exists(), 403);
        }
    }
}

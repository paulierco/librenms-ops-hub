<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services;

use App\Models\Device;
use App\Models\Location;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * Enforces LibreNMS Spatie RBAC and per-device/per-location authorization.
 */
final class AccessGuard
{
    public static function isAdmin(mixed $user = null): bool
    {
        $u = $user ?? (function_exists('auth') ? auth()->user() : null);
        if ($u === null || ! is_object($u)) {
            return false;
        }

        try {
            if (method_exists($u, 'hasRole') && $u->hasRole('admin')) {
                return true;
            }
            if (method_exists($u, 'can') && ($u->can('plugin.admin') || $u->can('admin'))) {
                return true;
            }
            if (property_exists($u, 'level') && (int) $u->level >= 10) {
                return true;
            }
        } catch (Throwable) {
            return false;
        }

        return false;
    }

    public static function hasRole(mixed $user, ?string $requiredRole): bool
    {
        $role = trim((string) $requiredRole);
        if ($role === '' || $role === 'all' || $role === 'any') {
            return $user !== null;
        }

        if ($role === 'admin') {
            return self::isAdmin($user);
        }

        if (self::isAdmin($user)) {
            return true;
        }

        if ($user !== null && is_object($user) && method_exists($user, 'hasRole')) {
            try {
                return (bool) $user->hasRole($role);
            } catch (Throwable) {
                return false;
            }
        }

        return false;
    }

    /**
     * Returns authorized LibreNMS location IDs for the given user, or null if user can view all locations.
     *
     * @return array<int, int>|null
     */
    public static function authorizedLocationIds(mixed $user = null): ?array
    {
        $u = $user ?? (function_exists('auth') ? auth()->user() : null);
        if ($u === null) {
            return [];
        }

        if (self::isAdmin($u)) {
            return null;
        }

        try {
            if (class_exists(Gate::class) && class_exists(Location::class) && Gate::forUser($u)->allows('viewAll', Location::class)) {
                return null;
            }

            if (class_exists(Device::class)) {
                return Device::hasAccess($u)
                    ->whereNotNull('location_id')
                    ->distinct()
                    ->pluck('location_id')
                    ->map(static fn ($id): int => (int) $id)
                    ->values()
                    ->all();
            }
        } catch (Throwable) {
            return [];
        }

        return [];
    }

    /**
     * Returns authorized device IDs within a specific LibreNMS location.
     *
     * @return array<int, int>
     */
    public static function authorizedDeviceIdsForLocation(int $locationId, mixed $user = null): array
    {
        if ($locationId <= 0) {
            return [];
        }

        $u = $user ?? (function_exists('auth') ? auth()->user() : null);
        if ($u === null) {
            return [];
        }

        try {
            if (self::isAdmin($u)) {
                return DB::table('devices')
                    ->where('location_id', $locationId)
                    ->pluck('device_id')
                    ->map(static fn ($id): int => (int) $id)
                    ->all();
            }

            if (class_exists(Device::class)) {
                return Device::hasAccess($u)
                    ->where('location_id', $locationId)
                    ->pluck('device_id')
                    ->map(static fn ($id): int => (int) $id)
                    ->all();
            }
        } catch (Throwable) {
            return [];
        }

        return [];
    }
}

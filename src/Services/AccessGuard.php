<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services;

use App\Models\Device;
use App\Models\Location;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * Enforces LibreNMS Spatie RBAC, dedicated Ops Hub permissions, and strict
 * per-device (not merely per-location) authorization so a user with access to
 * a single switch at a site cannot view other switches, incidents, or ARP data.
 */
final class AccessGuard
{
    public const PERM_VIEW = 'ops_hub.view';
    public const PERM_INCIDENTS_MANAGE = 'ops_hub.incidents.manage';
    public const PERM_HANDOVER_MANAGE = 'ops_hub.handover.manage';
    public const PERM_TOPOLOGY_MANAGE = 'ops_hub.topology.manage';
    public const PERM_DIAGNOSTICS_EXECUTE = 'ops_hub.diagnostics.execute';
    public const PERM_SETTINGS_MANAGE = 'ops_hub.settings.manage';

    /** @var array<int, string> */
    public const ALL_PERMISSIONS = [
        self::PERM_VIEW,
        self::PERM_INCIDENTS_MANAGE,
        self::PERM_HANDOVER_MANAGE,
        self::PERM_TOPOLOGY_MANAGE,
        self::PERM_DIAGNOSTICS_EXECUTE,
        self::PERM_SETTINGS_MANAGE,
    ];

    /**
     * Build a unified, immutable OpsHubAccessScope for the current user (4.3).
     */
    public static function scopeFor(mixed $user = null): OpsHubAccessScope
    {
        $isAdmin = self::isAdmin($user);
        $perms = [];
        foreach (self::ALL_PERMISSIONS as $p) {
            if (self::can($user, $p)) {
                $perms[] = $p;
            }
        }

        return new OpsHubAccessScope(
            locationIds: self::authorizedLocationIds($user),
            deviceIds: self::authorizedDeviceIds($user),
            permissions: $perms,
            isAdmin: $isAdmin,
            userId: (int) ($user?->user_id ?? $user?->id ?? 0),
            username: (string) ($user?->username ?? $user?->realname ?? ''),
        );
    }

    /** Permissions restricted to admins unless explicitly granted via Spatie RBAC. */
    private const ADMIN_DEFAULT_PERMS = [
        self::PERM_TOPOLOGY_MANAGE,
        self::PERM_SETTINGS_MANAGE,
    ];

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

    /**
     * Check whether the user holds a dedicated Ops Hub permission.
     * Complements (never replaces) per-device LibreNMS authorization.
     */
    public static function can(mixed $user, string $permission): bool
    {
        $u = $user ?? (function_exists('auth') ? auth()->user() : null);
        if ($u === null || ! is_object($u)) {
            return false;
        }

        if (self::isAdmin($u)) {
            return true;
        }

        // Check explicit Spatie permission / Laravel Gate if defined
        try {
            if (method_exists($u, 'hasPermissionTo')) {
                try {
                    if ($u->hasPermissionTo($permission)) {
                        return true;
                    }
                    // Permission exists in Spatie and user does NOT have it -> deny
                    return false;
                } catch (Throwable) {
                    // Permission does not exist in DB yet -> fall through to safe defaults
                }
            } elseif (method_exists($u, 'can') && $u->can($permission)) {
                return true;
            }
        } catch (Throwable) {
            // Fall through
        }

        // Safe defaults when dedicated permissions have not been seeded in Spatie:
        // Topology/Settings require admin; operational read/triage allowed for authenticated users
        // (still strictly bounded by per-device authorization!)
        if (in_array($permission, self::ADMIN_DEFAULT_PERMS, true)) {
            return false;
        }

        return in_array($permission, self::ALL_PERMISSIONS, true);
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
     * Returns authorized LibreNMS device IDs for the user, or null if user can view ALL devices.
     * Always prefer device-level scoping over location-level scoping for restricted users!
     *
     * @return array<int, int>|null
     */
    public static function authorizedDeviceIds(mixed $user = null): ?array
    {
        $u = $user ?? (function_exists('auth') ? auth()->user() : null);
        if ($u === null) {
            return [];
        }

        if (self::isAdmin($u)) {
            return null;
        }

        try {
            if (class_exists(Gate::class) && class_exists(Device::class) && Gate::forUser($u)->allows('viewAll', Device::class)) {
                return null;
            }

            if (class_exists(Device::class)) {
                return Device::hasAccess($u)
                    ->pluck('device_id')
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

<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services;

/**
 * Immutable per-request authorization scope combining location, device, and permission boundaries (4.3).
 *
 * Every Ops Hub controller, service, cache key, report, and drill-down endpoint should accept
 * an `OpsHubAccessScope` (or its `locationIds` + `deviceIds`) so a restricted user who has
 * access to only one switch at a factory can NEVER view, cache-read, or mutate data for
 * unauthorized devices at that same location.
 */
final class OpsHubAccessScope
{
    /**
     * @param array<int, int>|null $locationIds null = unrestricted global locations; [] = none
     * @param array<int, int>|null $deviceIds null = unrestricted global devices; [] = none
     * @param array<int, string> $permissions Granted Ops Hub permission names
     */
    public function __construct(
        public readonly ?array $locationIds,
        public readonly ?array $deviceIds,
        public readonly array $permissions = [],
        public readonly bool $isAdmin = false,
        public readonly int $userId = 0,
        public readonly string $username = '',
    ) {}

    public function isGlobal(): bool
    {
        return $this->locationIds === null && $this->deviceIds === null;
    }

    public function isDeviceRestricted(): bool
    {
        return $this->deviceIds !== null;
    }

    public function can(string $permission): bool
    {
        return $this->isAdmin || in_array($permission, $this->permissions, true);
    }

    public function canAccessLocation(int $locationId): bool
    {
        if ($this->locationIds === null) {
            return true;
        }

        return in_array($locationId, $this->locationIds, true);
    }

    public function canAccessDevice(int $deviceId): bool
    {
        if ($this->deviceIds === null) {
            return true;
        }

        return in_array($deviceId, $this->deviceIds, true);
    }

    /**
     * Check whether this scope is authorized to access an object referencing a set of device IDs
     * (e.g. a persisted incident or AI investigation). For device-restricted users, EVERY
     * referenced device must be authorized — or if no device list is attached, access is denied
     * to prevent cross-device leakage within the same site!
     *
     * @param array<int, int> $objectDeviceIds
     */
    public function canAccessDeviceSet(array $objectDeviceIds, int $locationId = 0): bool
    {
        if ($locationId > 0 && ! $this->canAccessLocation($locationId)) {
            return false;
        }
        if ($this->deviceIds === null) {
            return true;
        }
        $clean = array_values(array_unique(array_filter(array_map('intval', $objectDeviceIds), static fn (int $id): bool => $id > 0)));
        if ($clean === []) {
            return false; // Restricted user cannot access unattributed site-wide objects
        }

        $allowed = array_flip($this->deviceIds);
        foreach ($clean as $did) {
            if (! isset($allowed[$did])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Deterministic cache key suffix isolating restricted users from global/admin caches.
     */
    public function cacheKeySuffix(): string
    {
        if ($this->isGlobal()) {
            return 'global';
        }
        $locPart = $this->locationIds === null ? 'all' : implode(',', array_map('intval', $this->locationIds));
        $devPart = $this->deviceIds === null ? 'all' : implode(',', array_map('intval', $this->deviceIds));

        return 'scoped_'.substr(md5($locPart.'|'.$devPart), 0, 16);
    }
}

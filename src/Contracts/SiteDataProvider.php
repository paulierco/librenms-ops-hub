<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Contracts;

/**
 * Optional contract for plugins contributing site-level domain telemetry
 * to the Unified Site Operations Dashboard.
 */
interface SiteDataProvider
{
    public function domainKey(): string;

    /**
     * @param array<int, int> $authorizedDeviceIds
     * @return array<string, mixed>
     */
    public function collectForSite(int $locationId, string $locationName, array $authorizedDeviceIds): array;
}

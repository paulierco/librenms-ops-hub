<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Tests;

use LibreNMS\Plugins\OpsHub\Services\NautobotSiteMetadataService;
use LibreNMS\Plugins\OpsHub\Services\SiteAggregatorService;
use LibreNMS\Plugins\OpsHub\Services\SiteLldpTopologyService;
use PHPUnit\Framework\TestCase;

final class NautobotMetadataAndDriftTest extends TestCase
{
    public function testNormalizesNautobotLocationHierarchyAndEnrichesSites(): void
    {
        $nbLocations = [
            ['id' => 'reg-1', 'name' => 'EMEA', 'location_type' => ['name' => 'Region'], 'parent' => null],
            ['id' => 'cty-1', 'name' => 'Romania', 'location_type' => ['name' => 'Country'], 'parent' => ['id' => 'reg-1']],
            [
                'id' => 'site-1',
                'name' => 'Arad',
                'location_type' => ['name' => 'Production plant'],
                'parent' => ['id' => 'cty-1'],
                'tenant' => ['name' => 'Manufacturing'],
                'tags' => [['name' => 'tier1'], ['name' => 'IT'], ['name' => 'OT']],
                'custom_fields' => [],
            ],
        ];

        $map = NautobotSiteMetadataService::normalizeNautobotLocations($nbLocations);
        self::assertArrayHasKey('arad', $map);
        self::assertSame('EMEA', $map['arad']['region']);
        self::assertSame('Romania', $map['arad']['country']);
        self::assertSame('Production plant', $map['arad']['site_type']);
        self::assertSame('Manufacturing', $map['arad']['business_unit']);
        self::assertSame('Tier 1 — Critical', $map['arad']['criticality']);
        self::assertSame('IT / OT', $map['arad']['network_zone']);

        $enriched = NautobotSiteMetadataService::applyMetadata([
            ['location_id' => 1, 'location_name' => 'Arad', 'status' => 'degraded', 'health_score' => 76],
            ['location_id' => 2, 'location_name' => 'Mexico - Plant', 'status' => 'healthy', 'health_score' => 100],
        ], $map);

        self::assertSame('EMEA / Romania / Production plant', $enriched[0]['metadata']['breadcrumb']);
        self::assertSame('nautobot', $enriched[0]['metadata_source']);
        self::assertSame('derived', $enriched[1]['metadata_source']);
        self::assertSame('Production plant', $enriched[1]['site_type']);
        self::assertSame('IT / OT', $enriched[1]['network_zone']);

        // Group heatmap by region and site_type
        $byRegion = SiteAggregatorService::groupSitesForHeatmap($enriched, 'region');
        self::assertArrayHasKey('EMEA', $byRegion);
        self::assertArrayHasKey('Mexico', $byRegion);

        $byZone = SiteAggregatorService::groupSitesForHeatmap($enriched, 'network_zone');
        self::assertCount(2, $byZone['IT / OT']);
    }

    public function testLogicalVsDiscoveredTopologyDriftDetectsUndocumentedAndMissingNodes(): void
    {
        $curated = [
            ['device_id' => 1, 'hostname' => 'core-01'],
            ['device_id' => 2, 'hostname' => 'acc-01'],
            ['device_id' => 9, 'hostname' => 'decommissioned-sw'],
        ];
        $discovered = [
            ['device_id' => 1, 'hostname' => 'core-01', 'external' => false],
            ['device_id' => 2, 'hostname' => 'acc-01', 'external' => false],
            ['device_id' => 3, 'hostname' => 'new-acc-03', 'external' => false],
            ['device_id' => 99, 'hostname' => 'wan-isp-peer', 'external' => true], // external ignored
        ];

        $drift = SiteLldpTopologyService::computeTopologyDrift($curated, $discovered);
        self::assertTrue($drift['has_curated_map']);
        self::assertFalse($drift['in_sync']);
        self::assertSame(50.0, $drift['compliance_pct']); // 2 matched / 4 union
        self::assertCount(1, $drift['undocumented_devices']);
        self::assertSame('new-acc-03', $drift['undocumented_devices'][0]['hostname']);
        self::assertCount(1, $drift['missing_from_discovery']);
        self::assertSame('decommissioned-sw', $drift['missing_from_discovery'][0]['hostname']);
    }
}

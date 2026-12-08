<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Tests;

use LibreNMS\Plugins\OpsHub\Services\EndpointFinderService;
use LibreNMS\Plugins\OpsHub\Services\LanOperationsService;
use PHPUnit\Framework\TestCase;

final class TimelineAndEndpointTest extends TestCase
{
    public function testGroupsNoisyRepetitiveEventsWhilePreservingRawEvents(): void
    {
        $raw = [
            ['time' => '2026-12-08 14:10:00', 'hostname' => 'ms03.bocsig', 'category' => 'Performance', 'type' => 'sensor', 'source' => 'LibreNMS', 'site' => 'Bocsig', 'message' => 'Sensor temperature 52 C over limit 50 C'],
            ['time' => '2026-12-08 14:05:00', 'hostname' => 'ms03.bocsig', 'category' => 'Performance', 'type' => 'sensor', 'source' => 'LibreNMS', 'site' => 'Bocsig', 'message' => 'Sensor temperature 53 C over limit 50 C'],
            ['time' => '2026-12-08 14:00:00', 'hostname' => 'router-manerau.local', 'category' => 'Configuration', 'type' => 'interface', 'source' => 'LibreNMS', 'site' => 'Manerau', 'message' => 'ifAlias changed on Gi0/1'],
        ];

        $groups = LanOperationsService::groupTimelineEvents($raw);

        self::assertCount(2, $groups);
        self::assertSame(2, $groups[0]['count']);
        self::assertCount(2, $groups[0]['events']);
        self::assertSame('Temperature threshold events', $groups[0]['title']);
        self::assertSame(1, $groups[1]['count']);
    }

    public function testNormalizesAndFormatsMacAddressesAcrossVendorFormats(): void
    {
        self::assertSame('001122334455', EndpointFinderService::normalizeMac('00:11:22:33:44:55'));
        self::assertSame('001122334455', EndpointFinderService::normalizeMac('0011.2233.4455'));
        self::assertSame('001122334455', EndpointFinderService::normalizeMac('00-11-22-33-44-55'));
        self::assertNull(EndpointFinderService::normalizeMac('not-a-mac'));
        self::assertSame('00:11:22:33:44:55', EndpointFinderService::formatMac('001122334455'));
    }
}

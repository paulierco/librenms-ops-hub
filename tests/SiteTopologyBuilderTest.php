<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Tests;

use LibreNMS\Plugins\OpsHub\Services\SiteTopologyBuilder;
use PHPUnit\Framework\TestCase;

final class SiteTopologyBuilderTest extends TestCase
{
    public function testBuildsLogicalWanCoreAndZoneTiers(): void
    {
        $devices = [
            ['device_id' => 1, 'hostname' => 'fac-a-fw-01', 'status' => 1, 'type' => 'firewall', 'alerts' => 0],
            ['device_id' => 2, 'hostname' => 'fac-a-core-01', 'status' => 1, 'role' => 'Core Switch', 'alerts' => 0],
            ['device_id' => 3, 'hostname' => 'fac-a-core-02', 'status' => 1, 'role' => 'Core Switch', 'alerts' => 2, 'critical_alerts' => 1],
            ['device_id' => 4, 'hostname' => 'fac-a-prod-sw01', 'status' => 1, 'area' => 'Production', 'alerts' => 0],
            ['device_id' => 5, 'hostname' => 'fac-a-prod-sw02', 'status' => 1, 'area' => 'Production', 'alerts' => 0],
            ['device_id' => 6, 'hostname' => 'fac-a-off-sw01', 'status' => 1, 'area' => 'Office', 'alerts' => 0],
            ['device_id' => 7, 'hostname' => 'fac-a-wh-sw01', 'status' => 0, 'area' => 'Warehouse', 'alerts' => 1],
        ];

        $topo = SiteTopologyBuilder::build($devices, ['total' => 2, 'degraded' => 1, 'down' => 0]);

        self::assertSame('degraded', $topo['wan']['status']);
        self::assertCount(2, $topo['cores']);
        self::assertSame('degraded', $topo['cores'][0]['status']); // degraded sorted first
        self::assertCount(3, $topo['zones']);

        $byZone = [];
        foreach ($topo['zones'] as $z) {
            $byZone[$z['name']] = $z;
        }
        self::assertSame(2, $byZone['Production']['count']);
        self::assertSame('healthy', $byZone['Production']['status']);
        self::assertSame(1, $byZone['Warehouse']['down']);
        self::assertSame('degraded', $byZone['Warehouse']['status']);
    }
}

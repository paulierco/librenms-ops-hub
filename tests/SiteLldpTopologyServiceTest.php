<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Tests;

use LibreNMS\Plugins\OpsHub\Services\SiteLldpTopologyService;
use PHPUnit\Framework\TestCase;

final class SiteLldpTopologyServiceTest extends TestCase
{
    public function testDeduplicatesBidirectionalLinksAggregatesParallelCablesAndLayersHierarchy(): void
    {
        $devices = [
            1 => ['device_id' => 1, 'hostname' => 'arad-fw-01', 'status' => 1, 'type' => 'firewall', 'alerts' => 0],
            2 => ['device_id' => 2, 'hostname' => 'arad-core-01', 'status' => 1, 'type' => 'network', 'alerts' => 0],
            3 => ['device_id' => 3, 'hostname' => 'arad-acc-01', 'status' => 0, 'type' => 'network', 'alerts' => 1],
        ];

        $links = [
            // Parallel 2x10G LAG between fw-01 and core-01 + reverse LLDP duplicate
            ['local_device_id' => 1, 'local_port_id' => 101, 'local_ifName' => 'port1', 'remote_device_id' => 2, 'remote_hostname' => 'arad-core-01', 'remote_port' => '1/1/1', 'protocol' => 'lldp', 'ifSpeed' => 10_000_000_000, 'util_pct' => 22, 'err_discards' => 0, 'ifOperStatus' => 'up'],
            ['local_device_id' => 2, 'local_port_id' => 201, 'local_ifName' => '1/1/1', 'remote_device_id' => 1, 'remote_hostname' => 'arad-fw-01', 'remote_port' => 'port1', 'protocol' => 'lldp', 'ifSpeed' => 10_000_000_000, 'util_pct' => 22, 'err_discards' => 0, 'ifOperStatus' => 'up'],
            ['local_device_id' => 1, 'local_port_id' => 102, 'local_ifName' => 'port2', 'remote_device_id' => 2, 'remote_hostname' => 'arad-core-01', 'remote_port' => '1/1/2', 'protocol' => 'lldp', 'ifSpeed' => 10_000_000_000, 'util_pct' => 18, 'err_discards' => 0, 'ifOperStatus' => 'up'],
            // Down link to access switch
            ['local_device_id' => 2, 'local_port_id' => 203, 'local_ifName' => '1/1/10', 'remote_device_id' => 3, 'remote_hostname' => 'arad-acc-01', 'remote_port' => '1/1/48', 'protocol' => 'lldp', 'ifSpeed' => 1_000_000_000, 'util_pct' => 0, 'err_discards' => 5, 'ifOperStatus' => 'down'],
        ];

        $graph = SiteLldpTopologyService::layoutGraph($devices, $links);

        self::assertCount(3, $graph['nodes']);
        // 2x10G LACP expands into 2 independent physical edges (with reverse duplicate deduplicated!) + 1 core->acc edge = 3
        self::assertCount(3, $graph['edges']);

        $byLabel = [];
        foreach ($graph['nodes'] as $n) {
            $byLabel[$n['label']] = $n;
        }
        // Firewall sits above Core, Core sits above Access
        self::assertLessThan($byLabel['arad-core-01']['y'], $byLabel['arad-fw-01']['y']);
        self::assertLessThan($byLabel['arad-acc-01']['y'], $byLabel['arad-core-01']['y']);

        $fwCoreEdges = array_values(array_filter(
            $graph['edges'],
            static fn (array $e): bool => $e['source'] === 'd:1' && $e['target'] === 'd:2'
        ));
        self::assertCount(2, $fwCoreEdges);
        self::assertSame(2, $fwCoreEdges[0]['lag_member_count']);
        self::assertNotSame($fwCoreEdges[0]['port_id'], $fwCoreEdges[1]['port_id']);
        self::assertNotSame($fwCoreEdges[0]['mx'], $fwCoreEdges[1]['mx']);
        self::assertStringContainsString('10G', $fwCoreEdges[0]['label']);
    }
}

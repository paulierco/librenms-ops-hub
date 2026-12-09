<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Tests;

use LibreNMS\Plugins\OpsHub\Services\SiteLldpTopologyService;
use PHPUnit\Framework\TestCase;

final class CustomMapLayoutTest extends TestCase
{
    public function testBfsLayeringPlacesFirewallCoreAccessAndIsolatedInCleanTiers(): void
    {
        $devices = [
            1 => ['device_id' => 1, 'hostname' => 'fw-plant-01', 'sysName' => 'fw-plant-01', 'status' => 1, 'type' => 'firewall'],
            2 => ['device_id' => 2, 'hostname' => 'sw-core-01', 'sysName' => 'sw-core-01', 'status' => 1, 'type' => 'network'],
            3 => ['device_id' => 3, 'hostname' => 'sw-core-02', 'sysName' => 'sw-core-02', 'status' => 1, 'type' => 'network'],
            4 => ['device_id' => 4, 'hostname' => 'sw-acc-a1', 'sysName' => 'sw-acc-a1', 'status' => 1, 'type' => 'network'],
            5 => ['device_id' => 5, 'hostname' => 'sw-acc-b1', 'sysName' => 'sw-acc-b1', 'status' => 1, 'type' => 'network'],
            6 => ['device_id' => 6, 'hostname' => 'ap-warehouse-01', 'sysName' => 'ap-warehouse-01', 'status' => 1, 'type' => 'wireless'],
            7 => ['device_id' => 7, 'hostname' => 'sw-standalone', 'sysName' => 'sw-standalone', 'status' => 1, 'type' => 'network'],
        ];

        $links = [
            ['local_device_id' => 1, 'local_port_id' => 101, 'remote_device_id' => 2, 'remote_hostname' => 'sw-core-01', 'local_ifName' => 'port1', 'remote_port' => '1/1/49', 'ifSpeed' => 10e9, 'ifOperStatus' => 'up'],
            ['local_device_id' => 1, 'local_port_id' => 102, 'remote_device_id' => 3, 'remote_hostname' => 'sw-core-02', 'local_ifName' => 'port2', 'remote_port' => '1/1/49', 'ifSpeed' => 10e9, 'ifOperStatus' => 'up'],
            ['local_device_id' => 2, 'local_port_id' => 201, 'remote_device_id' => 3, 'remote_hostname' => 'sw-core-02', 'local_ifName' => '1/1/50', 'remote_port' => '1/1/50', 'ifSpeed' => 40e9, 'ifOperStatus' => 'up'],
            ['local_device_id' => 2, 'local_port_id' => 202, 'remote_device_id' => 4, 'remote_hostname' => 'sw-acc-a1', 'local_ifName' => '1/1/1', 'remote_port' => '1/1/49', 'ifSpeed' => 10e9, 'ifOperStatus' => 'up'],
            ['local_device_id' => 3, 'local_port_id' => 301, 'remote_device_id' => 5, 'remote_hostname' => 'sw-acc-b1', 'local_ifName' => '1/1/1', 'remote_port' => '1/1/49', 'ifSpeed' => 10e9, 'ifOperStatus' => 'up'],
            ['local_device_id' => 4, 'local_port_id' => 401, 'remote_device_id' => 6, 'remote_hostname' => 'ap-warehouse-01', 'local_ifName' => '1/1/10', 'remote_port' => 'eth0', 'ifSpeed' => 1e9, 'ifOperStatus' => 'up'],
        ];

        $graph = SiteLldpTopologyService::layoutGraph($devices, $links);
        $byHost = [];
        foreach ($graph['nodes'] as $n) {
            $byHost[$n['hostname']] = $n;
        }

        // Strict top-down tier hierarchy: FW (row 0) < Core (row 1) < Access (row 2) < AP (row 3) < Isolated (row 4)
        $this->assertLessThan($byHost['sw-core-01']['y'], $byHost['fw-plant-01']['y']);
        $this->assertSame($byHost['sw-core-01']['y'], $byHost['sw-core-02']['y']);
        $this->assertLessThan($byHost['sw-acc-a1']['y'], $byHost['sw-core-01']['y']);
        $this->assertLessThan($byHost['ap-warehouse-01']['y'], $byHost['sw-acc-a1']['y']);
        $this->assertGreaterThan($byHost['ap-warehouse-01']['y'], $byHost['sw-standalone']['y']);

        // Role styling assigned properly
        $this->assertSame('firewall', $byHost['fw-plant-01']['role']);
        $this->assertSame('core', $byHost['sw-core-01']['role']);
        $this->assertSame('wireless', $byHost['ap-warehouse-01']['role']);

        // Same-row peer link (Core-01 <-> Core-02) arches UPWARD with curvedCW so it never cuts across boxes
        $corePeerEdge = null;
        foreach ($graph['edges'] as $e) {
            if (($e['source'] === 'd:2' && $e['target'] === 'd:3') || ($e['source'] === 'd:3' && $e['target'] === 'd:2')) {
                $corePeerEdge = $e;
                break;
            }
        }
        $this->assertNotNull($corePeerEdge);
        $this->assertSame('curvedCW', $corePeerEdge['edge_style']);
        $this->assertLessThan($byHost['sw-core-01']['cy'], $corePeerEdge['my']);
        $this->assertStringStartsWith('M ', $corePeerEdge['svg_path']);

        // Canvas centering invariant: node bounding box midpoint matches canvas (width/2, height/2)
        $minX = min(array_column($graph['nodes'], 'x'));
        $maxX = max(array_map(static fn (array $n): int => $n['x'] + $n['w'], $graph['nodes']));
        $minY = min(array_column($graph['nodes'], 'y'));
        $maxY = max(array_map(static fn (array $n): int => $n['y'] + $n['h'], $graph['nodes']));
        $this->assertEqualsWithDelta($graph['width'] / 2, ($minX + $maxX) / 2, 2.0);
        $this->assertEqualsWithDelta($graph['height'] / 2, ($minY + $maxY) / 2, 2.0);
    }

    public function testSugiyamaBarycenterEliminatesAlphabeticalEdgeCrossings(): void
    {
        // Deliberately name children so alphabetical order would CROSS every edge:
        // core-01 (left) connects to z-acc-left; core-02 (right) connects to a-acc-right!
        $devices = [
            1 => ['device_id' => 1, 'hostname' => 'sw-core-01', 'sysName' => 'sw-core-01', 'status' => 1, 'type' => 'network'],
            2 => ['device_id' => 2, 'hostname' => 'sw-core-02', 'sysName' => 'sw-core-02', 'status' => 1, 'type' => 'network'],
            3 => ['device_id' => 3, 'hostname' => 'z-acc-left', 'sysName' => 'z-acc-left', 'status' => 1, 'type' => 'network'],
            4 => ['device_id' => 4, 'hostname' => 'a-acc-right', 'sysName' => 'a-acc-right', 'status' => 1, 'type' => 'network'],
        ];
        $links = [
            ['local_device_id' => 1, 'local_port_id' => 10, 'remote_device_id' => 3, 'remote_hostname' => 'z-acc-left', 'local_ifName' => 'Gi1/0/1', 'remote_port' => 'Gi1/0/49', 'ifSpeed' => 10e9, 'ifOperStatus' => 'up'],
            ['local_device_id' => 2, 'local_port_id' => 20, 'remote_device_id' => 4, 'remote_hostname' => 'a-acc-right', 'local_ifName' => 'Gi1/0/1', 'remote_port' => 'Gi1/0/49', 'ifSpeed' => 10e9, 'ifOperStatus' => 'up'],
        ];

        $graph = SiteLldpTopologyService::layoutGraph($devices, $links);
        $byHost = [];
        foreach ($graph['nodes'] as $n) {
            $byHost[$n['hostname']] = $n;
        }

        // Barycenter ordering must align z-acc-left under sw-core-01 and a-acc-right under sw-core-02 (ZERO crossings!)
        $coreOrder = $byHost['sw-core-01']['cx'] < $byHost['sw-core-02']['cx'];
        $accOrder = $byHost['z-acc-left']['cx'] < $byHost['a-acc-right']['cx'];
        $this->assertSame($coreOrder, $accOrder, 'Children must align under their parent Core switches with zero edge crossings');
    }

    public function testModernLegendPaletteHasNoPitchBlackIdleOrAcidNeonGreen(): void
    {
        $pal = SiteLldpTopologyService::DEFAULT_LEGEND_COLOURS;
        $this->assertArrayHasKey('-2', $pal);
        $this->assertArrayHasKey('0', $pal);
        $this->assertNotSame('#000000', strtolower($pal['0']));
        $this->assertNotSame('#00ff00', strtolower($pal['0']));
    }
}

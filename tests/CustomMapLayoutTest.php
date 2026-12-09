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

        // LibreNMS PR #19973 VIA waypoints: orthogonal U-bridge for same-row peer link
        $this->assertIsArray($corePeerEdge['waypoints']);
        $this->assertSame([[$byHost['sw-core-01']['cx'], $corePeerEdge['my']]], $corePeerEdge['waypoints']['from']);
        $this->assertSame([[$byHost['sw-core-02']['cx'], $corePeerEdge['my']]], $corePeerEdge['waypoints']['to']);

        // Diagonal FW -> Core links get distinct staggered 90-degree orthogonal bus-elbow waypoints
        $fwCore1 = null;
        $fwCore2 = null;
        foreach ($graph['edges'] as $e) {
            if ($e['source'] === 'd:1' && $e['target'] === 'd:2') {
                $fwCore1 = $e;
            }
            if ($e['source'] === 'd:1' && $e['target'] === 'd:3') {
                $fwCore2 = $e;
            }
        }
        $this->assertNotNull($fwCore1);
        $this->assertNotNull($fwCore2);
        $this->assertIsArray($fwCore1['waypoints']);
        $this->assertIsArray($fwCore2['waypoints']);
        $this->assertSame([[$byHost['fw-plant-01']['cx'], $fwCore1['my']]], $fwCore1['waypoints']['from']);
        $this->assertSame([[$byHost['sw-core-01']['cx'], $fwCore1['my']]], $fwCore1['waypoints']['to']);
        $this->assertNotSame($fwCore1['my'], $fwCore2['my'], 'Parallel tier-gap bus lanes must be staggered vertically');

        // Every fallback edge_style must be a valid LibreNMS custom-edge-modal option
        $validLibreNmsStyles = ['dynamic', 'continuous', 'discrete', 'diagonalCross', 'straightCross', 'horizontal', 'vertical', 'curvedCW', 'curvedCCW', 'cubicBezier', 'angled'];
        foreach ($graph['edges'] as $e) {
            $this->assertContains($e['edge_style'], $validLibreNmsStyles);
        }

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

    public function testMultiTierSkipLinkRoutesViaTwoWaypointOuterCorridor(): void
    {
        // 1 Core switch + 10 Access switches -> Access wraps into 2 sub-rows (5 + 5),
        // so Core (row 0) -> second sub-row Access switches (row 2) are true multi-tier skip links (rowDelta = 2).
        $devices = [
            1 => ['device_id' => 1, 'hostname' => 'sw-core-01', 'sysName' => 'sw-core-01', 'status' => 1, 'type' => 'network'],
        ];
        $links = [];
        for ($i = 2; $i <= 11; $i++) {
            $host = sprintf('sw-acc-%02d', $i - 1);
            $devices[$i] = ['device_id' => $i, 'hostname' => $host, 'sysName' => $host, 'status' => 1, 'type' => 'network'];
            $links[] = [
                'local_device_id' => 1,
                'local_port_id' => 100 + $i,
                'remote_device_id' => $i,
                'remote_hostname' => $host,
                'local_ifName' => '1/1/'.$i,
                'remote_port' => '1/1/49',
                'ifSpeed' => 10e9,
                'ifOperStatus' => 'up',
            ];
        }

        $graph = SiteLldpTopologyService::layoutGraph($devices, $links);
        $skipEdges = array_values(array_filter(
            $graph['edges'],
            static fn (array $e): bool => isset($e['via_mx']) && is_array($e['waypoints'] ?? null)
        ));

        $this->assertCount(5, $skipEdges, 'All 5 wrapped second-subrow access links must route via outer-corridor VIA waypoints');
        foreach ($skipEdges as $skipEdge) {
            $this->assertCount(2, $skipEdge['waypoints']['from']);
            $this->assertCount(2, $skipEdge['waypoints']['to']);
            // Both outer-corridor bend points align vertically on via_mx
            $this->assertSame($skipEdge['via_mx'], $skipEdge['waypoints']['from'][1][0]);
            $this->assertSame($skipEdge['via_mx'], $skipEdge['waypoints']['to'][1][0]);
        }
        // Multiple skip links on the same outer side use distinct staggered corridor X tracks
        $corridorXs = array_unique(array_column($skipEdges, 'via_mx'));
        $this->assertGreaterThanOrEqual(4, count($corridorXs));
    }

    public function testPortNumberLabelsShorteningLagCompressionAndAsymmetricLldpMerge(): void
    {
        // Vendor shortening + raw MAC suppression
        $this->assertSame('Gi1/0/49', SiteLldpTopologyService::shortPortName('GigabitEthernet1/0/49'));
        $this->assertSame('Te1/1/1', SiteLldpTopologyService::shortPortName('TenGigabitEthernet1/1/1'));
        $this->assertSame('1/1/49', SiteLldpTopologyService::shortPortName('Alcatel-Lucent OS6860E 1/1/49'));
        $this->assertSame('Po12', SiteLldpTopologyService::shortPortName('Port-channel12'));
        $this->assertSame('', SiteLldpTopologyService::shortPortName('a4:2b:8c:11:22:33'));
        $this->assertSame('', SiteLldpTopologyService::shortPortName('a42b.8c11.2233'));

        // LAG port compression
        $this->assertSame('1/1/49,50', SiteLldpTopologyService::formatPortList(['1/1/50', '1/1/49']));
        $this->assertSame('1/1/1-4', SiteLldpTopologyService::formatPortList(['1/1/1', '1/1/2', '1/1/3', '1/1/4']));
        $this->assertSame('Gi1/0/1,Te1/1/1', SiteLldpTopologyService::formatPortList(['Te1/1/1', 'Gi1/0/1']));

        // Full layout check: bottom-up reported link is re-oriented top-down + asymmetric MAC remote_port merges cleanly
        $devices = [
            1 => ['device_id' => 1, 'hostname' => 'sw-core-01', 'sysName' => 'sw-core-01', 'status' => 1, 'type' => 'network'],
            2 => ['device_id' => 2, 'hostname' => 'sw-core-02', 'sysName' => 'sw-core-02', 'status' => 1, 'type' => 'network'],
            3 => ['device_id' => 3, 'hostname' => 'sw-acc-01', 'sysName' => 'sw-acc-01', 'status' => 1, 'type' => 'network'],
        ];
        $links = [
            // Same-row peer link (Core-1 <-> Core-2)
            ['local_device_id' => 1, 'local_port_id' => 10, 'remote_device_id' => 2, 'remote_hostname' => 'sw-core-02', 'local_ifName' => 'TenGigabitEthernet1/1/1', 'remote_port' => 'TenGigabitEthernet1/1/1', 'ifSpeed' => 10e9, 'ifOperStatus' => 'up'],
            // Asymmetric LLDP: Core-1 sees MAC as remote_port, Acc-01 sees real port names (reported bottom-up!)
            ['local_device_id' => 1, 'local_port_id' => 11, 'remote_device_id' => 3, 'remote_hostname' => 'sw-acc-01', 'local_ifName' => 'GigabitEthernet1/0/24', 'remote_port' => 'aa:bb:cc:dd:ee:ff', 'ifSpeed' => 1e9, 'ifOperStatus' => 'up'],
            ['local_device_id' => 3, 'local_port_id' => 31, 'remote_device_id' => 1, 'remote_hostname' => 'sw-core-01', 'local_ifName' => 'Alcatel-Lucent OS6860E 1/1/49', 'remote_port' => 'Gi1/0/24', 'ifSpeed' => 1e9, 'ifOperStatus' => 'up'],
        ];

        $graph = SiteLldpTopologyService::layoutGraph($devices, $links);
        $this->assertCount(2, $graph['edges']);

        $peerEdge = null;
        $uplinkEdge = null;
        foreach ($graph['edges'] as $e) {
            if ($e['source'] === 'd:1' && $e['target'] === 'd:2') {
                $peerEdge = $e;
            }
            if ($e['source'] === 'd:1' && $e['target'] === 'd:3') {
                $uplinkEdge = $e;
            }
        }
        $this->assertNotNull($peerEdge);
        $this->assertNotNull($uplinkEdge);

        // Same-row peer uses horizontal ↔ arrow
        $this->assertSame('Te1/1/1 ↔ Te1/1/1', $peerEdge['port_label']);
        $this->assertSame("Te1/1/1 ↔ Te1/1/1\n10G", $peerEdge['custom_map_label']);

        // Merged asymmetric vertical link counted ONCE (link_count=1) with top/bottom port indicators
        $this->assertSame(1, $uplinkEdge['link_count']);
        $this->assertSame('↑ Gi1/0/24 · ↓ 1/1/49', $uplinkEdge['port_label']);
        $this->assertSame("↑ Gi1/0/24 · ↓ 1/1/49\n1G", $uplinkEdge['custom_map_label']);
    }
}

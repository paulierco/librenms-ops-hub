<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Tests;

use LibreNMS\Plugins\OpsHub\Services\CustomMapBlueprintKit;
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

        // Canvas centering invariant: horizontally centered at width/2, vertically framed between header (74px) and footer (52px)
        $minX = min(array_column($graph['nodes'], 'x'));
        $maxX = max(array_map(static fn (array $n): int => $n['x'] + $n['w'], $graph['nodes']));
        $minY = min(array_column($graph['nodes'], 'y'));
        $maxY = max(array_map(static fn (array $n): int => $n['y'] + $n['h'], $graph['nodes']));
        $this->assertEqualsWithDelta($graph['width'] / 2, ($minX + $maxX) / 2, 2.0);
        $this->assertGreaterThanOrEqual(86, $minY);
        $this->assertLessThanOrEqual($graph['height'] - 64, $maxY);
        $this->assertNotEmpty($graph['swimlanes']);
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

    public function testDeviceTypeIconsAndNearDeviceEndpointPortPositions(): void
    {
        // Real-world mixed site mirroring RouterOS + OmniSwitch + UniFi APs + macOS + JetDirect
        $devices = [
            1 => ['device_id' => 1, 'hostname' => 'core-tm2.tm', 'sysName' => 'rb5009upr', 'status' => 1, 'type' => 'network', 'os' => 'routeros', 'hardware' => 'RB5009UPr+S+'],
            2 => ['device_id' => 2, 'hostname' => 'ap1-tm2.tm', 'sysName' => 'dormitor-mare2', 'status' => 1, 'type' => 'wireless', 'os' => 'unifi', 'hardware' => 'U6-IW'],
            3 => ['device_id' => 3, 'hostname' => 'ap2-tm2.tm', 'sysName' => 'dormitor-mic2', 'status' => 1, 'type' => 'wireless', 'os' => 'unifi', 'hardware' => 'U6-IW'],
            4 => ['device_id' => 4, 'hostname' => 'subteran-moga.tm', 'sysName' => 'subteran', 'status' => 1, 'type' => 'network', 'os' => 'aos6', 'hardware' => 'OS6450-P10'],
            5 => ['device_id' => 5, 'hostname' => 'ap3-tm2.tm', 'sysName' => 'living', 'status' => 1, 'type' => 'wireless', 'os' => 'unifi', 'hardware' => 'UAP-AC-LR'],
            6 => ['device_id' => 6, 'hostname' => 'srv-mac.tm', 'sysName' => 'macmini', 'status' => 1, 'type' => 'server', 'os' => 'macosx', 'hardware' => ''],
            7 => ['device_id' => 7, 'hostname' => 'prt-01.tm', 'sysName' => 'laserjet', 'status' => 1, 'type' => 'printer', 'os' => 'jetdirect', 'hardware' => 'ColorLaserJet'],
        ];
        $links = [
            ['local_device_id' => 1, 'local_port_id' => 11, 'remote_device_id' => 2, 'remote_hostname' => 'ap1-tm2.tm', 'local_ifName' => 'ether4', 'remote_port' => 'eth0', 'ifSpeed' => 100e6, 'ifOperStatus' => 'up'],
            ['local_device_id' => 1, 'local_port_id' => 12, 'remote_device_id' => 3, 'remote_hostname' => 'ap2-tm2.tm', 'local_ifName' => 'ether2', 'remote_port' => 'eth0', 'ifSpeed' => 1e9, 'ifOperStatus' => 'up'],
            ['local_device_id' => 1, 'local_port_id' => 13, 'remote_device_id' => 4, 'remote_hostname' => 'subteran-moga.tm', 'local_ifName' => 'ether7', 'remote_port' => '1/1/10', 'ifSpeed' => 1e9, 'ifOperStatus' => 'up'],
            ['local_device_id' => 1, 'local_port_id' => 14, 'remote_device_id' => 5, 'remote_hostname' => 'ap3-tm2.tm', 'local_ifName' => 'ether1', 'remote_port' => 'eth0', 'ifSpeed' => 1e9, 'ifOperStatus' => 'up'],
        ];

        $graph = SiteLldpTopologyService::layoutGraph($devices, $links);
        $byLabel = [];
        foreach ($graph['nodes'] as $n) {
            $byLabel[$n['label']] = $n;
        }

        // Device-type roles & native LibreNMS Custom Map icons
        $this->assertSame('router', $byLabel['rb5009upr']['role']);
        $this->assertSame('image', $byLabel['rb5009upr']['role_style']['cm_style']);
        $this->assertSame('router.svg', $byLabel['rb5009upr']['role_style']['cm_image']);

        $this->assertSame('access', $byLabel['subteran']['role']);
        $this->assertSame('image', $byLabel['subteran']['role_style']['cm_style']);
        $this->assertSame('switch-l2.svg', $byLabel['subteran']['role_style']['cm_image']);

        $this->assertSame('wireless', $byLabel['living']['role']);
        $this->assertSame('icon', $byLabel['living']['role_style']['cm_style']);
        $this->assertSame('f1eb', $byLabel['living']['role_style']['cm_icon']);

        $this->assertSame('server', $byLabel['macmini']['role']);
        $this->assertSame('f233', $byLabel['macmini']['role_style']['cm_icon']);

        $this->assertSame('printer', $byLabel['laserjet']['role']);
        $this->assertSame('f02f', $byLabel['laserjet']['role_style']['cm_icon']);

        // Every edge has near-device source_port_pos and target_port_pos, with distinct source port positions on fan-out
        $srcPositions = [];
        foreach ($graph['edges'] as $e) {
            $this->assertIsArray($e['source_port_pos']);
            $this->assertIsArray($e['target_port_pos']);
            $srcPositions[] = $e['source_port_pos']['x'].':'.$e['source_port_pos']['y'];
            // Target port sits directly above the target node (closer to target than midpoint)
            $tNode = null;
            foreach ($graph['nodes'] as $n) {
                if ($n['id'] === $e['target']) {
                    $tNode = $n;
                    break;
                }
            }
            $this->assertNotNull($tNode);
            $this->assertLessThan(35, abs($e['target_port_pos']['y'] - $tNode['y']));
        }
        $this->assertCount(4, array_unique($srcPositions), 'All 4 fan-out source port tags must occupy distinct positions');
    }

    public function testEnterpriseBlueprintBackgroundAndStandardizedIconKit(): void
    {
        $roles = ['firewall', 'firewall_ha', 'router', 'core', 'distribution', 'access', 'industrial', 'stack', 'wireless', 'server', 'storage', 'printer', 'power', 'site', 'external'];
        foreach ($roles as $role) {
            $svg = CustomMapBlueprintKit::iconSvgForRole($role);
            $this->assertStringStartsWith('<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64" viewBox="0 0 64 64">', $svg);
            $this->assertStringEndsWith('</svg>', $svg);
            $this->assertStringNotContainsString('#22c55e', $svg, 'Static icons must not embed green status LEDs');
            $this->assertMatchesRegularExpression('/^#[0-9a-f]{6}$/i', CustomMapBlueprintKit::ringColorForRole($role));
        }

        // Industrial switch & switch-stack detection
        $this->assertSame('industrial', SiteLldpTopologyService::classifyRole(['label' => 'sw-line-01', 'hostname' => 'sw-line-01', 'hardware' => 'OS6465-P12', 'type' => 'network']));
        $this->assertSame('stack', SiteLldpTopologyService::classifyRole(['label' => 'sw-stack-01', 'hostname' => 'sw-stack-01', 'type' => 'network']));

        // Full blueprint background SVG contains header, numbered swimlanes, and utilization legend
        $devices = [
            1 => ['device_id' => 1, 'hostname' => 'fw-01', 'sysName' => 'fw-01', 'status' => 1, 'type' => 'firewall', 'os' => 'fortigate'],
            2 => ['device_id' => 2, 'hostname' => 'sw-core-01', 'sysName' => 'sw-core-01', 'status' => 1, 'type' => 'network'],
            3 => ['device_id' => 3, 'hostname' => 'sw-ind-01', 'sysName' => 'sw-ind-01', 'status' => 1, 'type' => 'network', 'hardware' => 'OS6465-P12'],
        ];
        $links = [
            ['local_device_id' => 1, 'local_port_id' => 1, 'remote_device_id' => 2, 'remote_hostname' => 'sw-core-01', 'local_ifName' => 'port1', 'remote_port' => '1/1/1', 'ifSpeed' => 10e9, 'ifOperStatus' => 'up'],
            ['local_device_id' => 2, 'local_port_id' => 2, 'remote_device_id' => 3, 'remote_hostname' => 'sw-ind-01', 'local_ifName' => '1/1/2', 'remote_port' => '1/1/10', 'ifSpeed' => 1e9, 'ifOperStatus' => 'up'],
        ];
        $graph = SiteLldpTopologyService::layoutGraph($devices, $links);
        $this->assertCount(3, $graph['swimlanes']);
        $this->assertSame('01 WAN & SECURITY', $graph['swimlanes'][0]['label']);
        $this->assertSame('02 CORE NETWORK', $graph['swimlanes'][1]['label']);
        $this->assertSame('03 OT / INDUSTRIAL NETWORK', $graph['swimlanes'][2]['label']);

        $bgSvg = CustomMapBlueprintKit::renderBackgroundSvg('Plant-Alpha', $graph);
        $this->assertStringContainsString('PLANT-ALPHA / SITE NETWORK', $bgSvg);
        $this->assertStringContainsString('01 WAN &amp; SECURITY', $bgSvg);
        $this->assertStringContainsString('03 OT / INDUSTRIAL NETWORK', $bgSvg);
        $this->assertStringContainsString('0–49% Normal', $bgSvg);
        $this->assertStringContainsString('Link Down', $bgSvg);
        $this->assertSame('#dc2626', SiteLldpTopologyService::DEFAULT_LEGEND_COLOURS['-2']);
    }

    public function testDownLacpMemberSynthesizedFromPortsStackAndPreservedInRedOnSync(): void
    {
        $devices = [
            1 => ['device_id' => 1, 'hostname' => 'sw-core-01', 'sysName' => 'sw-core-01', 'status' => 1, 'type' => 'network'],
            2 => ['device_id' => 2, 'hostname' => 'sw-dist-01', 'sysName' => 'sw-dist-01', 'status' => 1, 'type' => 'network'],
        ];

        // After LLDP discovery runs during a fiber break, ONLY the surviving UP member remains in `links`!
        $rawLinks = [
            [
                'local_device_id' => 1,
                'local_port_id' => 101,
                'remote_device_id' => 2,
                'remote_port_id' => 201,
                'remote_hostname' => 'sw-dist-01',
                'local_ifName' => '1/1/20',
                'remote_port' => '1/1/49',
                'ifSpeed' => 10e9,
                'util_pct' => 68,
                'ifOperStatus' => 'up',
                'remote_status' => 1,
            ],
        ];

        // Both switches' `ports_stack` still show the 2-member LAG (plus a 3rd admin-down spare that must be ignored)
        $lacpBundles = [
            [
                'device_id' => 1,
                'lag_port_id' => 500,
                'lag_name' => 'Port-channel1',
                'members' => [
                    ['port_id' => 101, 'ifName' => '1/1/20', 'ifDescr' => '1/1/20', 'ifOperStatus' => 'up', 'ifAdminStatus' => 'up', 'ifSpeed' => 10e9],
                    ['port_id' => 102, 'ifName' => '1/1/21', 'ifDescr' => '1/1/21', 'ifOperStatus' => 'down', 'ifAdminStatus' => 'up', 'ifSpeed' => 10e9],
                    ['port_id' => 103, 'ifName' => '1/1/22', 'ifDescr' => '1/1/22', 'ifOperStatus' => 'down', 'ifAdminStatus' => 'down', 'ifSpeed' => 10e9],
                ],
            ],
            [
                'device_id' => 2,
                'lag_port_id' => 600,
                'lag_name' => 'Port-channel1',
                'members' => [
                    ['port_id' => 201, 'ifName' => '1/1/49', 'ifDescr' => '1/1/49', 'ifOperStatus' => 'up', 'ifAdminStatus' => 'up', 'ifSpeed' => 10e9],
                    ['port_id' => 202, 'ifName' => '1/1/50', 'ifDescr' => '1/1/50', 'ifOperStatus' => 'down', 'ifAdminStatus' => 'up', 'ifSpeed' => 10e9],
                ],
            ],
        ];

        $augmented = SiteLldpTopologyService::augmentDownLacpMembers($rawLinks, $lacpBundles, $devices);
        $this->assertCount(2, $augmented, 'Opposite-side down LACP members must pair 1-to-1 into one synthesized down cable, ignoring admin-down spares');

        $graph = SiteLldpTopologyService::layoutGraph($devices, $augmented);
        $this->assertCount(2, $graph['edges']);

        $byStatus = [];
        foreach ($graph['edges'] as $e) {
            $byStatus[$e['status']] = $e;
        }
        $this->assertArrayHasKey('up', $byStatus);
        $this->assertArrayHasKey('down', $byStatus);
        $this->assertSame('10G · 68%', $byStatus['up']['label']);
        $this->assertSame('10G · DOWN', $byStatus['down']['label']);
        $this->assertSame(102, $byStatus['down']['port_id']);
        $this->assertSame(['1/1/21'], $byStatus['down']['source_ports']);
        $this->assertSame(['1/1/50'], $byStatus['down']['target_ports']);

        // planCustomMapDiff must also preserve operationally-DOWN managed edges even when missing from LLDP
        $diff = SiteLldpTopologyService::planCustomMapDiff(
            [
                ['id' => 1, 'device_id' => 1, 'label' => 'sw-core-01'],
                ['id' => 2, 'device_id' => 2, 'label' => 'sw-dist-01'],
            ],
            [
                ['id' => 10, 'node1_id' => 1, 'node2_id' => 2, 'port_id' => 101], // active UP
                ['id' => 11, 'node1_id' => 1, 'node2_id' => 2, 'port_id' => 102], // DOWN LACP member dropped from LLDP -> PRESERVE!
                ['id' => 12, 'node1_id' => 1, 'node2_id' => 2, 'port_id' => 199], // old removed link (port not down) -> DELETE
            ],
            [1, 2],
            ['1:2:101'],
            ['managed_node_ids' => [1, 2], 'managed_edge_ids' => [10, 11, 12], 'missing_since' => []],
            7,
            time(),
            [102],
        );
        $this->assertSame([11], $diff['preserved_down_edge_ids']);
        $this->assertSame([12], $diff['delete_edge_ids']);
    }

    public function testExternalAndUnmonitoredAccessPointsAndSwitchesGetRealEquipmentIconsAndTiers(): void
    {
        $devices = [
            1 => ['device_id' => 1, 'hostname' => 'fw-site-01', 'sysName' => 'fw-site-01', 'status' => 1, 'type' => 'firewall', 'os' => 'fortigate'],
            2 => ['device_id' => 2, 'hostname' => 'sw6360-1', 'sysName' => 'sw6360-1', 'status' => 1, 'type' => 'network', 'os' => 'aos8'],
        ];
        $links = [
            // Firewall -> site access switch
            ['local_device_id' => 1, 'local_port_id' => 10, 'remote_device_id' => 2, 'remote_hostname' => 'sw6360-1', 'local_ifName' => 'port1', 'remote_port' => '1/1/49', 'ifSpeed' => 10e9, 'ifOperStatus' => 'up'],
            // External-location monitored Core Switch (must get 'core' icon in Tier 0, NOT 'external' WAN cloud!)
            ['local_device_id' => 2, 'local_port_id' => 11, 'remote_device_id' => 50, 'remote_hostname' => 'sw-core-1', 'remote_type' => 'network', 'remote_os' => 'aos8', 'remote_hardware' => 'OS6900', 'local_ifName' => '1/1/50', 'remote_port' => '1/1/1', 'ifSpeed' => 10e9, 'ifOperStatus' => 'up', 'remote_status' => 1],
            // External-location monitored Wireless AP (must get 'wireless' Wi-Fi AP icon BELOW switch, NOT WAN cloud in Tier 0!)
            ['local_device_id' => 2, 'local_port_id' => 12, 'remote_device_id' => 60, 'remote_hostname' => 'paulierco1', 'remote_type' => 'wireless', 'remote_os' => 'unifi', 'remote_hardware' => 'U6-Pro', 'local_ifName' => '1/1/5', 'remote_port' => 'eth0', 'ifSpeed' => 1e9, 'ifOperStatus' => 'up', 'remote_status' => 1],
            // Unmonitored LLDP Wireless AP (must get 'wireless' Wi-Fi AP icon BELOW switch, NOT WAN cloud in Tier 0!)
            ['local_device_id' => 2, 'local_port_id' => 13, 'remote_device_id' => 0, 'remote_hostname' => 'Miki2', 'remote_platform' => 'Alcatel-Lucent OmniAccess Stellar AP1321', 'local_ifName' => '1/1/6', 'remote_port' => 'eth0', 'ifSpeed' => 1e9, 'ifOperStatus' => 'up'],
            // Genuine WAN ISP peer (must get 'external' WAN cloud!)
            ['local_device_id' => 1, 'local_port_id' => 14, 'remote_device_id' => 0, 'remote_hostname' => 'wan-isp-edge', 'remote_platform' => 'ISP Carrier', 'local_ifName' => 'wan1', 'remote_port' => 'ge-0/0/0', 'ifSpeed' => 1e9, 'ifOperStatus' => 'up'],
        ];

        $graph = SiteLldpTopologyService::layoutGraph($devices, $links);
        $byLabel = [];
        foreach ($graph['nodes'] as $n) {
            $byLabel[$n['label']] = $n;
        }

        $this->assertSame('core', $byLabel['sw-core-1']['role']);
        $this->assertSame('wireless', $byLabel['paulierco1']['role']);
        $this->assertSame('wireless', $byLabel['Miki2']['role']);
        $this->assertSame('external', $byLabel['wan-isp-edge']['role']);

        // Access Points must sit BELOW the switch (never hoisted into Tier 0 WAN & Security!)
        $this->assertGreaterThan($byLabel['sw6360-1']['y'], $byLabel['paulierco1']['y']);
        $this->assertGreaterThan($byLabel['sw6360-1']['y'], $byLabel['Miki2']['y']);
        // Core switch & Firewall sit ABOVE the access switch
        $this->assertLessThan($byLabel['sw6360-1']['y'], $byLabel['sw-core-1']['y']);
        $this->assertLessThan($byLabel['sw6360-1']['y'], $byLabel['fw-site-01']['y']);

        // Bottom swimlane must be WIRELESS ACCESS
        $laneLabels = array_column($graph['swimlanes'], 'label');
        $this->assertStringContainsString('WIRELESS ACCESS', implode(' | ', $laneLabels));
    }

    public function testFloodedCdpPortsVirtualDuplicatesHeaderClearanceAndZeroPortLabelOverlap(): void
    {
        // Dense production-like site: 2 routers (with VRRP/VXLAN/bridge duplicates), 1 FW (2-port LACP),
        // 1 Core switch, 3 Access switches, 3 4-NIC servers, 1 CDP hub seeing 15 APs on ONE flooded port, and 10 Cisco APs!
        $devices = [
            1 => ['device_id' => 1, 'hostname' => 'rtr-edge-01', 'sysName' => 'rtr-edge-01', 'status' => 1, 'type' => 'router', 'os' => 'routeros'],
            2 => ['device_id' => 2, 'hostname' => 'rtr-edge-02', 'sysName' => 'rtr-edge-02', 'status' => 1, 'type' => 'router', 'os' => 'routeros'],
            3 => ['device_id' => 3, 'hostname' => 'fw-site-01', 'sysName' => 'fw-site-01', 'status' => 1, 'type' => 'firewall', 'os' => 'fortigate'],
            4 => ['device_id' => 4, 'hostname' => 'sw-core-07', 'sysName' => 'sw-core-07', 'status' => 1, 'type' => 'network', 'os' => 'aos8'],
            5 => ['device_id' => 5, 'hostname' => 'sw-acc-03', 'sysName' => 'sw-acc-03', 'status' => 1, 'type' => 'network', 'os' => 'aos6'],
            6 => ['device_id' => 6, 'hostname' => 'sw-acc-06', 'sysName' => 'sw-acc-06', 'status' => 1, 'type' => 'network', 'os' => 'aos6'],
            7 => ['device_id' => 7, 'hostname' => 'sw-acc-08', 'sysName' => 'sw-acc-08', 'status' => 1, 'type' => 'network', 'os' => 'aos8'],
            8 => ['device_id' => 8, 'hostname' => 'srv-01', 'sysName' => 'srv-01', 'status' => 1, 'type' => 'server', 'os' => 'linux'],
            9 => ['device_id' => 9, 'hostname' => 'srv-02', 'sysName' => 'srv-02', 'status' => 1, 'type' => 'server', 'os' => 'linux'],
            10 => ['device_id' => 10, 'hostname' => 'cdp-gw-01', 'sysName' => 'cdp-gw-01', 'status' => 1, 'type' => 'router', 'os' => 'iosxe'],
        ];
        for ($i = 1; $i <= 10; $i++) {
            $devices[20 + $i] = ['device_id' => 20 + $i, 'hostname' => 'ap-zone-'.$i, 'sysName' => 'ap-zone-'.$i, 'status' => 1, 'type' => 'wireless', 'os' => 'aireos', 'hardware' => 'AIR-CAP2802I'];
        }

        $links = [
            // MikroTik peer links with VRRP + bridge-vxlan duplicates
            ['local_device_id' => 1, 'local_port_id' => 101, 'remote_device_id' => 2, 'remote_hostname' => 'rtr-edge-02', 'local_ifName' => 'ether1', 'remote_port' => 'ether1', 'ifSpeed' => 1e9, 'ifOperStatus' => 'up'],
            ['local_device_id' => 1, 'local_port_id' => 102, 'remote_device_id' => 2, 'remote_hostname' => 'rtr-edge-02', 'local_ifName' => 'vrrp1', 'remote_port' => 'ether1', 'ifSpeed' => 1e9, 'ifOperStatus' => 'up'],
            ['local_device_id' => 1, 'local_port_id' => 103, 'remote_device_id' => 2, 'remote_hostname' => 'rtr-edge-02', 'local_ifName' => 'ether2', 'remote_port' => 'bridge-vxlan-1000/ether2', 'ifSpeed' => 1e9, 'ifOperStatus' => 'up'],
            ['local_device_id' => 2, 'local_port_id' => 203, 'remote_device_id' => 1, 'remote_hostname' => 'rtr-edge-01', 'local_ifName' => 'ether2', 'remote_port' => 'bridge-vxlan-1000/ether2', 'ifSpeed' => 1e9, 'ifOperStatus' => 'up'],
            // Routers & FW -> Core switch
            ['local_device_id' => 1, 'local_port_id' => 104, 'remote_device_id' => 4, 'remote_hostname' => 'sw-core-07', 'local_ifName' => 'ether3', 'remote_port' => '1/1/1', 'ifSpeed' => 10e9, 'ifOperStatus' => 'up'],
            ['local_device_id' => 2, 'local_port_id' => 204, 'remote_device_id' => 4, 'remote_hostname' => 'sw-core-07', 'local_ifName' => 'ether3', 'remote_port' => '2/1/1', 'ifSpeed' => 10e9, 'ifOperStatus' => 'up'],
            ['local_device_id' => 3, 'local_port_id' => 301, 'remote_device_id' => 4, 'remote_hostname' => 'sw-core-07', 'local_ifName' => 'port1', 'remote_port' => '1/1/24', 'ifSpeed' => 10e9, 'ifOperStatus' => 'up'],
            ['local_device_id' => 3, 'local_port_id' => 302, 'remote_device_id' => 4, 'remote_hostname' => 'sw-core-07', 'local_ifName' => 'port2', 'remote_port' => '2/1/24', 'ifSpeed' => 10e9, 'ifOperStatus' => 'up'],
            // Core -> Access switches (with 2-port LACP to sw-acc-08)
            ['local_device_id' => 4, 'local_port_id' => 401, 'remote_device_id' => 5, 'remote_hostname' => 'sw-acc-03', 'local_ifName' => '2/1/3', 'remote_port' => '1/5', 'ifSpeed' => 1e9, 'ifOperStatus' => 'up'],
            ['local_device_id' => 5, 'local_port_id' => 501, 'remote_device_id' => 6, 'remote_hostname' => 'sw-acc-06', 'local_ifName' => '1/4', 'remote_port' => '1/10', 'ifSpeed' => 1e9, 'ifOperStatus' => 'up'],
            ['local_device_id' => 4, 'local_port_id' => 402, 'remote_device_id' => 7, 'remote_hostname' => 'sw-acc-08', 'local_ifName' => '2/1/11', 'remote_port' => '1/1/9', 'ifSpeed' => 1e9, 'ifOperStatus' => 'up'],
            ['local_device_id' => 4, 'local_port_id' => 403, 'remote_device_id' => 7, 'remote_hostname' => 'sw-acc-08', 'local_ifName' => '2/1/13', 'remote_port' => '1/1/10', 'ifSpeed' => 1e9, 'ifOperStatus' => 'up'],
            // Multi-NIC servers (4 NICs each -> condensed into 1 clean trunk per server!)
            ['local_device_id' => 4, 'local_port_id' => 410, 'remote_device_id' => 8, 'remote_hostname' => 'srv-01', 'local_ifName' => '1/1/12', 'remote_port' => 'enp87s0', 'ifSpeed' => 2.5e9, 'ifOperStatus' => 'up'],
            ['local_device_id' => 4, 'local_port_id' => 411, 'remote_device_id' => 8, 'remote_hostname' => 'srv-01', 'local_ifName' => '1/1/20', 'remote_port' => 'enp2s0f0np0', 'ifSpeed' => 10e9, 'ifOperStatus' => 'up'],
            ['local_device_id' => 4, 'local_port_id' => 412, 'remote_device_id' => 8, 'remote_hostname' => 'srv-01', 'local_ifName' => '2/1/14', 'remote_port' => 'enp90s0', 'ifSpeed' => 2.5e9, 'ifOperStatus' => 'up'],
            ['local_device_id' => 4, 'local_port_id' => 413, 'remote_device_id' => 8, 'remote_hostname' => 'srv-01', 'local_ifName' => '2/1/20', 'remote_port' => 'enp2s0f1np1', 'ifSpeed' => 10e9, 'ifOperStatus' => 'up'],
            ['local_device_id' => 4, 'local_port_id' => 420, 'remote_device_id' => 9, 'remote_hostname' => 'srv-02', 'local_ifName' => '1/1/14', 'remote_port' => 'enp87s0', 'ifSpeed' => 2.5e9, 'ifOperStatus' => 'up'],
            ['local_device_id' => 4, 'local_port_id' => 421, 'remote_device_id' => 9, 'remote_hostname' => 'srv-02', 'local_ifName' => '1/1/19', 'remote_port' => 'enp2s0f0np0', 'ifSpeed' => 10e9, 'ifOperStatus' => 'up'],
        ];
        // Direct physical LLDP links from switches to the 10 APs
        for ($i = 1; $i <= 10; $i++) {
            $swDev = $i <= 6 ? 4 : ($i <= 8 ? 6 : 7);
            $links[] = [
                'local_device_id' => $swDev,
                'local_port_id' => 700 + $i,
                'remote_device_id' => 20 + $i,
                'remote_hostname' => 'ap-zone-'.$i,
                'local_ifName' => '1/1/'.(30 + $i),
                'remote_port' => 'Gi0',
                'protocol' => 'LLDP',
                'ifSpeed' => 1e9,
                'ifOperStatus' => 'up',
            ];
            // PLUS simulate CDP flood on ONE single port `cdp-gw-01 : Gi0/0/2` hearing ALL 10 APs + 2 routers!
            $links[] = [
                'local_device_id' => 10,
                'local_port_id' => 999,
                'remote_device_id' => 20 + $i,
                'remote_hostname' => 'ap-zone-'.$i,
                'local_ifName' => 'GigabitEthernet0/0/2',
                'remote_port' => 'GigabitEthernet0',
                'protocol' => 'CDP',
                'ifSpeed' => 1e9,
                'ifOperStatus' => 'up',
            ];
        }
        $links[] = ['local_device_id' => 10, 'local_port_id' => 999, 'remote_device_id' => 1, 'remote_hostname' => 'rtr-edge-01', 'local_ifName' => 'GigabitEthernet0/0/2', 'remote_port' => 'bridge-vxlan-1000/ether2', 'protocol' => 'CDP', 'ifSpeed' => 1e9, 'ifOperStatus' => 'up'];
        $links[] = ['local_device_id' => 10, 'local_port_id' => 999, 'remote_device_id' => 2, 'remote_hostname' => 'rtr-edge-02', 'local_ifName' => 'GigabitEthernet0/0/2', 'remote_port' => 'bridge-vxlan-1000/ether2', 'protocol' => 'CDP', 'ifSpeed' => 1e9, 'ifOperStatus' => 'up'];

        $this->assertSame('ether2', SiteLldpTopologyService::shortPortName('bridge-vxlan-1000/ether2'));

        $graph = SiteLldpTopologyService::layoutGraph($devices, $links);

        // 1. All raw links remain in adjacencies table, while flooded CDP spaghetti is suppressed from diagram cables!
        $this->assertCount(count($links), $graph['adjacencies']);
        $cdpHubEdges = array_filter($graph['edges'], static fn (array $e): bool => $e['source'] === 'd:10' || $e['target'] === 'd:10');
        $this->assertCount(1, $cdpHubEdges, 'Flooded CDP hub port must retain only 1 anchor link instead of 12 spaghetti cables');

        // 2. Virtual duplicate vrrp1 dropped; rtr-edge-01 <-> rtr-edge-02 has exactly 2 clean physical cables (ether1, ether2)
        $rtrPeerEdges = array_filter($graph['edges'], static fn (array $e): bool => ($e['source'] === 'd:1' && $e['target'] === 'd:2') || ($e['source'] === 'd:2' && $e['target'] === 'd:1'));
        $this->assertCount(2, $rtrPeerEdges);
        foreach ($rtrPeerEdges as $pe) {
            $this->assertGreaterThanOrEqual(106, $pe['my'], 'Top-row peer U-bridge must NEVER cross into the dark navy header (y <= 74)');
        }

        // 3. Multi-NIC servers condense into 1 clean trunk per server, while FW <-> Core LACP stays 2 parallel physical cables!
        $srv1Edges = array_filter($graph['edges'], static fn (array $e): bool => $e['source'] === 'd:8' || $e['target'] === 'd:8');
        $this->assertCount(1, $srv1Edges);
        $fwCoreEdges = array_filter($graph['edges'], static fn (array $e): bool => ($e['source'] === 'd:3' && $e['target'] === 'd:4') || ($e['source'] === 'd:4' && $e['target'] === 'd:3'));
        $this->assertCount(2, $fwCoreEdges);

        // 4. Zero overlapping placed port-label boxes across the entire dense topology!
        $placedBoxes = [];
        foreach ($graph['edges'] as $e) {
            foreach ([['source_port_label', 'source_port_pos'], ['target_port_label', 'target_port_pos']] as [$lf, $pf]) {
                $txt = trim((string) ($e[$lf] ?? ''));
                $pos = $e[$pf] ?? null;
                if ($txt === '' || ! is_array($pos)) {
                    continue;
                }
                $hw = (int) ceil(max(34, min(92, mb_strlen($txt) * 5.6 + 10)) / 2);
                $hh = 8;
                $box = [$pos['x'] - $hw, $pos['y'] - $hh, $pos['x'] + $hw, $pos['y'] + $hh, $txt];
                foreach ($placedBoxes as $pb) {
                    $hit = $box[0] < $pb[2] && $box[2] > $pb[0] && $box[1] < $pb[3] && $box[3] > $pb[1];
                    $this->assertFalse($hit, sprintf('Port tags "%s" and "%s" overlapped!', $box[4], $pb[4]));
                }
                $placedBoxes[] = $box;
            }
        }
    }

    public function testParallelLacpMembersShowIndependentDownStatusAndFilterUnmonitoredLeafEndpoints(): void
    {
        $devices = [
            1 => ['device_id' => 1, 'hostname' => 'fw-01', 'sysName' => 'fortigate1', 'status' => 1, 'type' => 'firewall', 'os' => 'fortigate'],
            2 => ['device_id' => 2, 'hostname' => 'sw-access-01', 'sysName' => 'sw-access-01', 'status' => 1, 'type' => 'network', 'os' => 'aos6'],
        ];
        // Add 8 standalone unlinked devices to verify compact wrapped standalone row spacing
        for ($i = 10; $i <= 17; $i++) {
            $devices[$i] = ['device_id' => $i, 'hostname' => 'srv-'.$i, 'sysName' => 'srv-'.$i, 'status' => 1, 'type' => 'server', 'os' => 'linux'];
        }

        $links = [
            // 2-member LACP where member 1 is UP and member 2 is DOWN (must render 2 separate cables with distinct status & port_id!)
            ['local_device_id' => 1, 'local_port_id' => 101, 'remote_device_id' => 2, 'remote_hostname' => 'sw-access-01', 'local_ifName' => 'port1', 'remote_port' => '1/1/49', 'ifSpeed' => 1e9, 'util_pct' => 12, 'ifOperStatus' => 'up'],
            ['local_device_id' => 1, 'local_port_id' => 102, 'remote_device_id' => 2, 'remote_hostname' => 'sw-access-01', 'local_ifName' => 'port2', 'remote_port' => '1/1/50', 'ifSpeed' => 1e9, 'util_pct' => 0, 'ifOperStatus' => 'down'],
        ];
        // Add 12 noisy unmonitored leaf endpoints (Pod1..Pod12) connected to sw-access-01
        for ($p = 1; $p <= 12; $p++) {
            $links[] = [
                'local_device_id' => 2,
                'local_port_id' => 200 + $p,
                'remote_device_id' => 0,
                'remote_hostname' => 'Pod'.$p,
                'remote_port' => 'eth0',
                'remote_platform' => 'VoIP Phone',
                'local_ifName' => '1/1/'.$p,
                'ifSpeed' => 100e6,
                'ifOperStatus' => 'up',
            ];
        }

        $graph = SiteLldpTopologyService::layoutGraph($devices, $links);

        // Noisy unmonitored Pod1..Pod12 leaf endpoints must NOT flood diagram nodes (still preserved in adjacencies!)
        $nodeLabels = array_column($graph['nodes'], 'label');
        $this->assertNotContains('Pod1', $nodeLabels);
        $this->assertNotContains('Pod12', $nodeLabels);
        $this->assertGreaterThanOrEqual(14, count($graph['adjacencies']));

        // 2-member LACP renders as 2 independent physical edges with distinct port_id, parallel mx, and independent UP/DOWN status
        $this->assertCount(2, $graph['edges']);
        $statuses = array_column($graph['edges'], 'status');
        sort($statuses);
        $this->assertSame(['down', 'up'], $statuses);
        $this->assertNotSame($graph['edges'][0]['mx'], $graph['edges'][1]['mx']);
        $this->assertNotSame($graph['edges'][0]['source_port_pos']['x'], $graph['edges'][1]['source_port_pos']['x']);

        // Wrapped standalone rows use compact vertical gap (nodeH + 92 = 146px instead of nodeH + 215 = 269px)
        $standaloneYs = [];
        foreach ($graph['nodes'] as $n) {
            if (str_starts_with($n['label'], 'srv-')) {
                $standaloneYs[] = $n['y'];
            }
        }
        $uniqueYs = array_values(array_unique($standaloneYs));
        sort($uniqueYs);
        $this->assertCount(2, $uniqueYs);
        $this->assertSame(146, $uniqueYs[1] - $uniqueYs[0]);
    }

    public function test_nautobot_subtitle_dark_theme_and_regional_menu_groups(): void
    {
        $meta = [
            'region' => 'EMEA',
            'country' => 'Romania',
            'site_type' => 'Manufacturing',
            'network_zone' => 'IT/OT',
        ];
        $sub = CustomMapBlueprintKit::formatSiteSubtitle($meta);
        $this->assertSame('EMEA · Romania · Manufacturing · IT/OT Infrastructure', $sub);
        $this->assertSame('LibreNMS Ops Hub · Auto-Synced LLDP/CDP Topology', CustomMapBlueprintKit::formatSiteSubtitle(null));
        $this->assertSame('LibreNMS Ops Hub · Auto-Synced LLDP/CDP Topology', CustomMapBlueprintKit::formatSiteSubtitle(['region' => 'Unassigned', 'country' => 'Unassigned']));

        // Regional menu groups sort cleanly for 600-site deployments
        $this->assertSame('01 - EMEA', SiteLldpTopologyService::resolveMenuGroupForSite(['region' => 'EMEA']));
        $this->assertSame('02 - Americas', SiteLldpTopologyService::resolveMenuGroupForSite(['region' => 'North America']));
        $this->assertSame('03 - APAC', SiteLldpTopologyService::resolveMenuGroupForSite(['region' => 'APAC']));
        $this->assertSame('04 - LATAM', SiteLldpTopologyService::resolveMenuGroupForSite(['region' => 'LATAM']));
        $this->assertSame('05 - MEA', SiteLldpTopologyService::resolveMenuGroupForSite(['region' => 'Middle East']));
        $this->assertSame('Ops Hub · Nordic', SiteLldpTopologyService::resolveMenuGroupForSite(['region' => 'Nordic']));
        $this->assertSame('Ops Hub Sites', SiteLldpTopologyService::resolveMenuGroupForSite(['region' => 'Unassigned']));
        $this->assertSame('Ops Hub Sites', SiteLldpTopologyService::resolveMenuGroupForSite(null));

        // Dark theme blueprint renders dark canvas, Nautobot subtitle, and remapped dark swimlanes
        $graph = [
            'width' => 1280,
            'height' => 720,
            'swimlanes' => [
                ['label' => '01 WAN & SECURITY', 'x' => 28, 'y' => 92, 'w' => 1224, 'h' => 140, 'fill' => '#f1f5f9', 'stroke' => '#cbd5e1', 'label_color' => '#334155'],
                ['label' => '02 OT / INDUSTRIAL NETWORK', 'x' => 28, 'y' => 260, 'w' => 1224, 'h' => 140, 'fill' => '#fff7ed', 'stroke' => '#fed7aa', 'label_color' => '#9a3412'],
            ],
            'header_right' => 'OT SECURITY TOPOLOGY',
        ];
        $darkSvg = CustomMapBlueprintKit::renderBackgroundSvg('Plant-Alpha', $graph, $sub, 'dark');
        $this->assertStringContainsString('#0b1220', $darkSvg);
        $this->assertStringContainsString('#162a47', $darkSvg);
        $this->assertStringContainsString('#2b1d12', $darkSvg);
        $this->assertStringContainsString('EMEA · Romania · Manufacturing · IT/OT Infrastructure', $darkSvg);
        $this->assertStringContainsString('OT SECURITY TOPOLOGY', $darkSvg);

        $lightSvg = CustomMapBlueprintKit::renderBackgroundSvg('Plant-Alpha', $graph, $sub, 'light');
        $this->assertStringContainsString('#f8fafc', $lightSvg);
        $this->assertStringContainsString('#fff7ed', $lightSvg);
    }

    public function test_firewall_ha_detection_and_side_by_side_it_ot_zone_columns(): void
    {
        $devices = [
            1 => ['device_id' => 1, 'hostname' => 'fg-ha-cluster-01', 'sysName' => 'fg-ha-cluster-01', 'status' => 1, 'type' => 'firewall', 'os' => 'fortigate', 'hardware' => 'FortiGate 201F HA'],
            2 => ['device_id' => 2, 'hostname' => 'core-01', 'sysName' => 'core-01', 'status' => 1, 'type' => 'network', 'os' => 'aos8'],
            3 => ['device_id' => 3, 'hostname' => 'office-sw-01', 'sysName' => 'office-sw-01', 'status' => 1, 'type' => 'network', 'os' => 'ios'],
            4 => ['device_id' => 4, 'hostname' => 'office-sw-02', 'sysName' => 'office-sw-02', 'status' => 1, 'type' => 'network', 'os' => 'ios'],
            5 => ['device_id' => 5, 'hostname' => 'ot-plc-sw-01', 'sysName' => 'ot-plc-sw-01', 'status' => 1, 'type' => 'network', 'os' => 'aos6', 'hardware' => 'OS6465'],
            6 => ['device_id' => 6, 'hostname' => 'mfg-line-sw-02', 'sysName' => 'mfg-line-sw-02', 'status' => 1, 'type' => 'network', 'os' => 'ios', 'hardware' => 'IE-4000'],
        ];
        $links = [
            ['local_device_id' => 1, 'local_port_id' => 11, 'remote_device_id' => 2, 'remote_hostname' => 'core-01', 'local_ifName' => 'port1', 'remote_port' => '1/1/1', 'ifSpeed' => 10e9, 'ifOperStatus' => 'up'],
            ['local_device_id' => 2, 'local_port_id' => 21, 'remote_device_id' => 3, 'remote_hostname' => 'office-sw-01', 'local_ifName' => '1/1/10', 'remote_port' => 'Gi1/0/49', 'ifSpeed' => 10e9, 'ifOperStatus' => 'up'],
            ['local_device_id' => 2, 'local_port_id' => 22, 'remote_device_id' => 4, 'remote_hostname' => 'office-sw-02', 'local_ifName' => '1/1/11', 'remote_port' => 'Gi1/0/49', 'ifSpeed' => 10e9, 'ifOperStatus' => 'up'],
            ['local_device_id' => 2, 'local_port_id' => 23, 'remote_device_id' => 5, 'remote_hostname' => 'ot-plc-sw-01', 'local_ifName' => '1/1/20', 'remote_port' => '1/1/25', 'ifSpeed' => 1e9, 'ifOperStatus' => 'up'],
            ['local_device_id' => 2, 'local_port_id' => 24, 'remote_device_id' => 6, 'remote_hostname' => 'mfg-line-sw-02', 'local_ifName' => '1/1/21', 'remote_port' => 'Gi1/1', 'ifSpeed' => 1e9, 'ifOperStatus' => 'up'],
        ];

        $graph = SiteLldpTopologyService::layoutGraph($devices, $links);

        // HA firewall detected cleanly as firewall_ha role
        $byHost = [];
        foreach ($graph['nodes'] as $n) {
            $byHost[$n['hostname']] = $n;
        }
        $this->assertSame('firewall_ha', $byHost['fg-ha-cluster-01']['role']);
        $this->assertSame('FW-HA', $byHost['fg-ha-cluster-01']['role_style']['badge']);

        // Mixed IT + OT access tier splits into side-by-side OFFICE / IT LAN (left) and OT / INDUSTRIAL NETWORK (right)
        $itLane = null;
        $otLane = null;
        foreach ($graph['swimlanes'] as $sl) {
            if (str_contains($sl['label'], 'OFFICE / IT LAN')) {
                $itLane = $sl;
            }
            if (str_contains($sl['label'], 'OT / INDUSTRIAL NETWORK')) {
                $otLane = $sl;
            }
        }
        $this->assertNotNull($itLane, 'Expected side-by-side OFFICE / IT LAN swimlane');
        $this->assertNotNull($otLane, 'Expected side-by-side OT / INDUSTRIAL NETWORK swimlane');
        $this->assertSame($itLane['y'], $otLane['y']);
        $this->assertLessThan($otLane['x'], $itLane['x'] + $itLane['w']);

        // Office switches sit left of OT switches
        $this->assertLessThan($byHost['ot-plc-sw-01']['x'], $byHost['office-sw-01']['x']);
        $this->assertLessThan($byHost['mfg-line-sw-02']['x'], $byHost['office-sw-02']['x']);
    }

    public function test_ot_purdue_template_and_logical_lacp_mode(): void
    {
        $devices = [
            1 => ['device_id' => 1, 'hostname' => 'it-core-01', 'sysName' => 'it-core-01', 'status' => 1, 'type' => 'network', 'os' => 'ios'],
            2 => ['device_id' => 2, 'hostname' => 'ot-fw-ha-01', 'sysName' => 'ot-fw-ha-01', 'status' => 1, 'type' => 'firewall', 'os' => 'fortigate', 'hardware' => 'FortiGate 100F HA'],
            3 => ['device_id' => 3, 'hostname' => 'ot-core-01', 'sysName' => 'ot-core-01', 'status' => 1, 'type' => 'network', 'os' => 'aos8'],
            4 => ['device_id' => 4, 'hostname' => 'plc-cell-sw-01', 'sysName' => 'plc-cell-sw-01', 'status' => 1, 'type' => 'network', 'os' => 'aos6', 'hardware' => 'OS6465'],
        ];
        $links = [
            ['local_device_id' => 1, 'local_port_id' => 10, 'remote_device_id' => 2, 'remote_hostname' => 'ot-fw-ha-01', 'local_ifName' => 'Te1/0/1', 'remote_port' => 'port1', 'ifSpeed' => 10e9, 'util_pct' => 14, 'ifOperStatus' => 'up'],
            // 2-member LACP bundle (Po1 / lag_port_id = 900) between Firewall and OT Core (both UP)
            ['local_device_id' => 2, 'local_port_id' => 20, 'remote_device_id' => 3, 'remote_hostname' => 'ot-core-01', 'local_ifName' => 'port2', 'remote_port' => '1/1/49', 'ifSpeed' => 10e9, 'util_pct' => 32, 'ifOperStatus' => 'up'],
            ['local_device_id' => 2, 'local_port_id' => 21, 'remote_device_id' => 3, 'remote_hostname' => 'ot-core-01', 'local_ifName' => 'port3', 'remote_port' => '1/1/50', 'ifSpeed' => 10e9, 'util_pct' => 36, 'ifOperStatus' => 'up'],
            // 2-member LACP bundle between OT Core and PLC switch where 1 member is DOWN (degraded 1/2 UP)
            ['local_device_id' => 3, 'local_port_id' => 30, 'remote_device_id' => 4, 'remote_hostname' => 'plc-cell-sw-01', 'local_ifName' => '1/1/1', 'remote_port' => '1/1/25', 'ifSpeed' => 1e9, 'util_pct' => 25, 'ifOperStatus' => 'up'],
            ['local_device_id' => 3, 'local_port_id' => 31, 'remote_device_id' => 4, 'remote_hostname' => 'plc-cell-sw-01', 'local_ifName' => '1/1/2', 'remote_port' => '1/1/26', 'ifSpeed' => 1e9, 'util_pct' => 0, 'ifOperStatus' => 'down'],
        ];
        $lacpBundles = [
            [
                'device_id' => 2,
                'lag_port_id' => 900,
                'lag_name' => 'Port-channel1',
                'lag_speed' => 20e9,
                'lag_oper' => 'up',
                'lag_util' => 34.0,
                'members' => [
                    ['port_id' => 20, 'ifName' => 'port2', 'ifDescr' => 'port2', 'ifOperStatus' => 'up', 'ifAdminStatus' => 'up', 'ifSpeed' => 10e9],
                    ['port_id' => 21, 'ifName' => 'port3', 'ifDescr' => 'port3', 'ifOperStatus' => 'up', 'ifAdminStatus' => 'up', 'ifSpeed' => 10e9],
                ],
            ],
        ];

        $graph = SiteLldpTopologyService::layoutGraph($devices, $links, null, [
            'template' => 'ot-purdue',
            'lacp_mode' => 'logical',
            'lacp_bundles' => $lacpBundles,
        ]);

        // OT Purdue banner and tier labels: IT NETWORK -> INDUSTRIAL DMZ -> OT CORE / DISTRIBUTION -> OT / PRODUCTION NETWORK
        $this->assertSame('OT SECURITY TOPOLOGY', $graph['header_right']);
        $laneLabels = array_column($graph['swimlanes'], 'label');
        $this->assertSame('01 IT NETWORK', $laneLabels[0]);
        $this->assertSame('02 INDUSTRIAL DMZ', $laneLabels[1]);
        $this->assertSame('03 OT CORE / DISTRIBUTION', $laneLabels[2]);
        $this->assertSame('04 OT / PRODUCTION NETWORK', $laneLabels[3]);

        // Logical LACP mode collapses each multi-link pair to 1 bundled edge (3 total edges instead of 5)
        $this->assertCount(3, $graph['edges']);

        $byPair = [];
        foreach ($graph['edges'] as $e) {
            $byPair[$e['source'].'->'.$e['target']] = $e;
        }
        $fwToOt = $byPair['d:2->d:3'];
        $this->assertSame(900, $fwToOt['port_id'], 'Logical LAG must bind to parent Port-channel port_id');
        $this->assertSame('Po1 · 20G · 34%', $fwToOt['label']);
        $this->assertSame('up', $fwToOt['status']);
        $this->assertSame(2, $fwToOt['link_count']);

        $otToPlc = $byPair['d:3->d:4'];
        $this->assertSame('degraded', $otToPlc['status']);
        $this->assertStringContainsString('1/2 UP', $otToPlc['label']);
    }

    public function test_hierarchy_navigation_map_layout_for_global_and_regional_rollout(): void
    {
        $layout = SiteLldpTopologyService::buildHierarchyMapLayout('01 - EMEA', [
            'Germany' => [
                ['label' => 'Munich Plant', 'map_id' => 101],
                ['label' => 'Stuttgart Lab', 'map_id' => 102],
            ],
            'Romania' => [
                ['label' => 'Arad Plant', 'map_id' => 201],
                ['label' => 'Timisoara DC', 'map_id' => 202],
                ['label' => 'Cluj Office', 'map_id' => 203],
            ],
        ]);

        $this->assertSame('HIERARCHY NAVIGATION', $layout['header_right']);
        $this->assertCount(5, $layout['nodes']);
        $this->assertCount(2, $layout['swimlanes']);
        $this->assertSame('01 GERMANY', $layout['swimlanes'][0]['label']);
        $this->assertSame('02 ROMANIA', $layout['swimlanes'][1]['label']);
        foreach ($layout['nodes'] as $n) {
            $this->assertSame('site', $n['role']);
            $this->assertGreaterThan(100, $n['linked_custom_map_id']);
        }
        // Swimlanes do not overlap vertically
        $this->assertGreaterThan(
            $layout['swimlanes'][0]['y'] + $layout['swimlanes'][0]['h'],
            $layout['swimlanes'][1]['y']
        );
    }

    public function test_bridged_degree_two_ap_consolidates_into_single_wireless_lane_and_clears_showpct_labels(): void
    {
        $devices = [
            1 => ['device_id' => 1, 'hostname' => 'gw-rtr-01', 'sysName' => 'gw-rtr-01', 'status' => 1, 'type' => 'router', 'os' => 'routeros'],
            2 => ['device_id' => 2, 'hostname' => 'peer-rtr-02', 'sysName' => 'peer-rtr-02', 'status' => 1, 'type' => 'router', 'os' => 'routeros'],
            3 => ['device_id' => 3, 'hostname' => 'sw-floor-01', 'sysName' => 'sw-floor-01', 'status' => 1, 'type' => 'network', 'os' => 'aos6'],
            4 => ['device_id' => 4, 'hostname' => 'ap-bridge-01', 'sysName' => 'ap-bridge-01', 'status' => 1, 'type' => 'wireless', 'os' => 'unifi'],
            5 => ['device_id' => 5, 'hostname' => 'ap-west-01', 'sysName' => 'ap-west-01', 'status' => 1, 'type' => 'wireless', 'os' => 'unifi'],
            6 => ['device_id' => 6, 'hostname' => 'ap-east-01', 'sysName' => 'ap-east-01', 'status' => 1, 'type' => 'wireless', 'os' => 'unifi'],
            7 => ['device_id' => 7, 'hostname' => 'ap-north-01', 'sysName' => 'ap-north-01', 'status' => 1, 'type' => 'wireless', 'os' => 'unifi'],
            8 => ['device_id' => 8, 'hostname' => 'ap-south-01', 'sysName' => 'ap-south-01', 'status' => 1, 'type' => 'wireless', 'os' => 'unifi'],
            9 => ['device_id' => 9, 'hostname' => 'srv-box-01', 'sysName' => 'srv-box-01', 'status' => 1, 'type' => 'server', 'os' => 'linux'],
        ];
        // ap-bridge-01 hears LLDP from BOTH gw-rtr-01 and sw-floor-01 on eth0 (degree 2 AP)
        $links = [
            ['local_device_id' => 1, 'local_port_id' => 10, 'remote_device_id' => 2, 'remote_hostname' => 'peer-rtr-02', 'local_ifName' => 'vxlan2', 'remote_port' => 'vxlan-1200', 'ifSpeed' => 0, 'ifOperStatus' => 'up'],
            ['local_device_id' => 1, 'local_port_id' => 11, 'remote_device_id' => 4, 'remote_hostname' => 'ap-bridge-01', 'local_ifName' => 'ether7', 'remote_port' => 'eth0', 'ifSpeed' => 100e6, 'util_pct' => 29.4, 'ifOperStatus' => 'up'],
            ['local_device_id' => 1, 'local_port_id' => 12, 'remote_device_id' => 5, 'remote_hostname' => 'ap-west-01', 'local_ifName' => 'ether4', 'remote_port' => 'eth0', 'ifSpeed' => 100e6, 'util_pct' => 0.3, 'ifOperStatus' => 'up'],
            ['local_device_id' => 1, 'local_port_id' => 13, 'remote_device_id' => 6, 'remote_hostname' => 'ap-east-01', 'local_ifName' => 'ether2', 'remote_port' => 'eth0', 'ifSpeed' => 1e9, 'util_pct' => 0.1, 'ifOperStatus' => 'up'],
            ['local_device_id' => 1, 'local_port_id' => 14, 'remote_device_id' => 7, 'remote_hostname' => 'ap-north-01', 'local_ifName' => 'ether1', 'remote_port' => 'eth0', 'ifSpeed' => 1e9, 'util_pct' => 2.5, 'ifOperStatus' => 'up'],
            ['local_device_id' => 3, 'local_port_id' => 31, 'remote_device_id' => 4, 'remote_hostname' => 'ap-bridge-01', 'local_ifName' => '1/1', 'remote_port' => 'eth0', 'ifSpeed' => 1e9, 'util_pct' => 2.7, 'ifOperStatus' => 'up'],
            ['local_device_id' => 3, 'local_port_id' => 35, 'remote_device_id' => 8, 'remote_hostname' => 'ap-south-01', 'local_ifName' => '1/5', 'remote_port' => 'eth0', 'ifSpeed' => 1e9, 'util_pct' => 0.1, 'ifOperStatus' => 'up'],
        ];

        $graph = SiteLldpTopologyService::layoutGraph($devices, $links);

        // Must have strictly ONE WIRELESS ACCESS swimlane (never 02 + 04 split!)
        $wirelessLanes = array_values(array_filter(
            $graph['swimlanes'],
            static fn (array $sl): bool => str_contains($sl['label'], 'WIRELESS ACCESS')
        ));
        $this->assertCount(1, $wirelessLanes, 'All APs (including degree-2 bridged APs) must consolidate into ONE WIRELESS ACCESS band');

        $byHost = [];
        foreach ($graph['nodes'] as $n) {
            $byHost[$n['hostname']] = $n;
        }
        // Switch sits strictly ABOVE all 5 APs, and all 5 APs share the exact same Y row
        foreach (['ap-bridge-01', 'ap-west-01', 'ap-east-01', 'ap-north-01', 'ap-south-01'] as $apHost) {
            $this->assertGreaterThan($byHost['sw-floor-01']['y'], $byHost[$apHost]['y'], "{$apHost} must sit below switch");
            $this->assertSame($byHost['ap-bridge-01']['y'], $byHost[$apHost]['y'], 'All 5 APs must share the unified WIRELESS ACCESS row');
        }

        // Verify LibreNMS live showpct % label positions clear switch hostname (cy + 44) AND every port tag
        foreach ($graph['edges'] as $e) {
            $wp = is_array($e['waypoints'] ?? null) ? $e['waypoints'] : null;
            if ($wp !== null && ! empty($wp['from'][0]) && (int) $e['x1'] === (int) $wp['from'][0][0] && (int) $wp['from'][0][1] > (int) $e['y1']) {
                $pctY = (int) round(((int) $e['y1'] + (int) $wp['from'][0][1]) / 2);
                $this->assertGreaterThanOrEqual((int) $e['y1'] + 45, $pctY, 'Downward showpct label must clear circularImage hostname below node');
            }
            foreach (['source_port_pos', 'target_port_pos'] as $pf) {
                $pos = $e[$pf] ?? null;
                if (! is_array($pos)) {
                    continue;
                }
                if ($wp !== null && ! empty($wp['from'][0])) {
                    $pctX = (int) round(((int) $e['x1'] + (int) $wp['from'][0][0]) / 2);
                    $pctY = (int) round(((int) $e['y1'] + (int) $wp['from'][0][1]) / 2);
                    $this->assertTrue(abs((int) $pos['x'] - $pctX) >= 24 || abs((int) $pos['y'] - $pctY) >= 11, 'Port tag must not overlap from-side showpct label');
                }
                if ($wp !== null && ! empty($wp['to'][0])) {
                    $pctX = (int) round(((int) $e['x2'] + (int) $wp['to'][0][0]) / 2);
                    $pctY = (int) round(((int) $e['y2'] + (int) $wp['to'][0][1]) / 2);
                    $this->assertTrue(abs((int) $pos['x'] - $pctX) >= 24 || abs((int) $pos['y'] - $pctY) >= 11, 'Port tag must not overlap to-side showpct label');
                }
            }
        }
    }

    public function test_large_site_single_port_dedup_mixed_speed_compact_nic_and_ghost_cleanup(): void
    {
        $devices = [
            1 => ['device_id' => 1, 'hostname' => 'fw-01', 'sysName' => 'fw-01', 'status' => 1, 'type' => 'firewall', 'os' => 'fortigate'],
            2 => ['device_id' => 2, 'hostname' => 'core-01', 'sysName' => 'core-01', 'status' => 1, 'type' => 'network', 'os' => 'aos8'],
            3 => ['device_id' => 3, 'hostname' => 'sw-acc-01', 'sysName' => 'sw-acc-01', 'status' => 1, 'type' => 'network', 'os' => 'aos6'],
            4 => ['device_id' => 4, 'hostname' => 'sw-edge-02', 'sysName' => 'sw-edge-02', 'status' => 1, 'type' => 'network', 'os' => 'aos6'],
            5 => ['device_id' => 5, 'hostname' => 'host-01', 'sysName' => 'host-01', 'status' => 1, 'type' => 'server', 'os' => 'linux'],
        ];
        $links = [
            // Single local firewall port (pid=301) seeing 2 stack ports -> must condense to 1 clean edge (zero duplicate signatures!)
            ['local_device_id' => 1, 'local_port_id' => 301, 'remote_device_id' => 2, 'remote_hostname' => 'core-01', 'local_ifName' => 'port1', 'remote_port' => '1/1/24', 'ifSpeed' => 10e9, 'ifOperStatus' => 'up'],
            ['local_device_id' => 1, 'local_port_id' => 301, 'remote_device_id' => 2, 'remote_hostname' => 'core-01', 'local_ifName' => 'port1', 'remote_port' => '2/1/24', 'ifSpeed' => 10e9, 'ifOperStatus' => 'up'],
            // Two-tier access switch cascade
            ['local_device_id' => 2, 'local_port_id' => 201, 'remote_device_id' => 3, 'remote_hostname' => 'sw-acc-01', 'local_ifName' => '1/1/1', 'remote_port' => '1/5', 'ifSpeed' => 1e9, 'ifOperStatus' => 'up'],
            ['local_device_id' => 3, 'local_port_id' => 305, 'remote_device_id' => 4, 'remote_hostname' => 'sw-edge-02', 'local_ifName' => '1/4', 'remote_port' => '1/10', 'ifSpeed' => 1e9, 'ifOperStatus' => 'up'],
            // Mixed-speed 4-NIC server (2x 10G + 2x 2.5G = 25G) with long Linux predictable NIC names
            ['local_device_id' => 2, 'local_port_id' => 211, 'remote_device_id' => 5, 'remote_hostname' => 'host-01', 'local_ifName' => '1/1/20', 'remote_port' => 'enp2s0f0np0', 'ifSpeed' => 10e9, 'ifOperStatus' => 'up'],
            ['local_device_id' => 2, 'local_port_id' => 212, 'remote_device_id' => 5, 'remote_hostname' => 'host-01', 'local_ifName' => '2/1/20', 'remote_port' => 'enp2s0f1np1', 'ifSpeed' => 10e9, 'ifOperStatus' => 'up'],
            ['local_device_id' => 2, 'local_port_id' => 213, 'remote_device_id' => 5, 'remote_hostname' => 'host-01', 'local_ifName' => '1/1/12', 'remote_port' => 'enp87s0', 'ifSpeed' => 2.5e9, 'ifOperStatus' => 'up'],
            ['local_device_id' => 2, 'local_port_id' => 214, 'remote_device_id' => 5, 'remote_hostname' => 'host-01', 'local_ifName' => '2/1/14', 'remote_port' => 'enp90s0', 'ifSpeed' => 2.5e9, 'ifOperStatus' => 'up'],
        ];

        $graph = SiteLldpTopologyService::layoutGraph($devices, $links);

        // Zero duplicate (source, target, port_id) edge signatures
        $seenSigs = [];
        $fwCoreEdges = [];
        $hostEdge = null;
        foreach ($graph['edges'] as $e) {
            $a = min($e['source'], $e['target']);
            $b = max($e['source'], $e['target']);
            $sig = $a.':'.$b.':'.((int) ($e['port_id'] ?? 0));
            $this->assertArrayNotHasKey($sig, $seenSigs, "Duplicate edge signature detected: {$sig}");
            $seenSigs[$sig] = true;
            if ($a === 'd:1' && $b === 'd:2') {
                $fwCoreEdges[] = $e;
            }
            if ($b === 'd:5') {
                $hostEdge = $e;
            }
        }
        $this->assertCount(1, $fwCoreEdges, 'Single firewall port seeing 2 stack ports must render as 1 condensed edge');
        $this->assertSame('port1', $fwCoreEdges[0]['source_port_label']);
        $this->assertSame('1/1/24,2/1/24', $fwCoreEdges[0]['target_port_label']);

        // Mixed-speed 4-NIC server shows aggregate "4x (25G)" instead of averaged "4x 6.3G" and compact "enp2s0f0np0 +3"
        $this->assertNotNull($hostEdge);
        $this->assertSame('4x (25G)', $hostEdge['speed_label']);
        $this->assertSame('enp2s0f0np0 +3', $hostEdge['target_port_label']);

        // Consecutive access tiers distinguish EDGE / CASCADE SWITCHES instead of repeating ACCESS & SWITCHING twice
        $laneLabels = array_column($graph['swimlanes'], 'label');
        $this->assertContains('03 ACCESS & SWITCHING', $laneLabels);
        $this->assertContains('04 EDGE / CASCADE SWITCHES', $laneLabels);

        // planCustomMapDiff: unmonitored ghosts & zombie duplicate edges deleted immediately, manual nodes 100% preserved
        $diff = SiteLldpTopologyService::planCustomMapDiff(
            existingNodes: [
                ['id' => 10, 'device_id' => 1, 'label' => 'fw-01'],
                ['id' => 20, 'device_id' => 2, 'label' => 'core-01'],
                ['id' => 30, 'device_id' => null, 'label' => 'GhostLeaf1'],   // Old auto-managed unmonitored ghost
                ['id' => 40, 'device_id' => 99, 'label' => 'temp-offline'],   // Monitored switch temporarily missing
                ['id' => 50, 'device_id' => null, 'label' => 'Manual WAN'],   // Manually added by user (NOT in managed_node_ids)
            ],
            existingEdges: [
                ['id' => 100, 'node1_id' => 10, 'node2_id' => 20, 'port_id' => 301], // Active matched edge
                ['id' => 101, 'node1_id' => 10, 'node2_id' => 20, 'port_id' => 301], // Stale duplicate-signature zombie edge!
                ['id' => 102, 'node1_id' => 10, 'node2_id' => 50, 'port_id' => null], // Manual edge (NOT in managed_edge_ids)
            ],
            activeDiscoveredNodeIds: [10, 20],
            activeEdgeSignatures: ['10:20:301'],
            manifest: [
                'managed_node_ids' => [10, 20, 30, 40],
                'managed_edge_ids' => [100, 101],
            ],
            retentionDays: 7,
            now: 1700000000,
            downPortIds: [],
            activeManagedEdgeIds: [100],
            pruneMissingNodes: false,
        );
        $this->assertSame([50], $diff['preserved_manual_node_ids']);
        $this->assertSame([102], $diff['preserved_manual_edge_ids']);
        $this->assertSame([30], $diff['delete_node_ids'], 'Unmonitored auto-managed ghost nodes must be deleted immediately');
        $this->assertSame([40], $diff['mark_missing_node_ids'], 'Monitored missing switch still uses 7-day retention on gentle sync');
        $this->assertSame([101], $diff['delete_edge_ids'], 'Duplicate-signature zombie managed edge must be deleted');

        // On explicit Re-Layout (pruneMissingNodes=true), even stale missing managed nodes are pruned (manual node 50 still untouched!)
        $diffReset = SiteLldpTopologyService::planCustomMapDiff(
            existingNodes: [
                ['id' => 10, 'device_id' => 1, 'label' => 'fw-01'],
                ['id' => 40, 'device_id' => 99, 'label' => 'temp-offline'],
                ['id' => 50, 'device_id' => null, 'label' => 'Manual WAN'],
            ],
            existingEdges: [],
            activeDiscoveredNodeIds: [10],
            activeEdgeSignatures: ['10:20:301'],
            manifest: ['managed_node_ids' => [10, 40], 'managed_edge_ids' => []],
            retentionDays: 7,
            now: 1700000000,
            downPortIds: [],
            activeManagedEdgeIds: [],
            pruneMissingNodes: true,
        );
        $this->assertSame([50], $diffReset['preserved_manual_node_ids']);
        $this->assertSame([40], $diffReset['delete_node_ids']);
        $this->assertSame([], $diffReset['mark_missing_node_ids']);
    }

    public function test_fdb_and_arp_fallback_links_non_lldp_devices_while_blocking_trunks_and_virtual_macs(): void
    {
        // MAC validation guards
        $this->assertTrue(SiteLldpTopologyService::isValidUnicastEndpointMac('aabbccddeef1'));
        $this->assertFalse(SiteLldpTopologyService::isValidUnicastEndpointMac('000000000000'));
        $this->assertFalse(SiteLldpTopologyService::isValidUnicastEndpointMac('ffffffffffff'));
        $this->assertFalse(SiteLldpTopologyService::isValidUnicastEndpointMac('01005e000001')); // Multicast
        $this->assertFalse(SiteLldpTopologyService::isValidUnicastEndpointMac('00005e00010a')); // VRRP
        $this->assertFalse(SiteLldpTopologyService::isValidUnicastEndpointMac('00000c07ac01')); // HSRP

        // Virtual switch port guards
        $this->assertTrue(SiteLldpTopologyService::isVirtualSwitchPortName('Vlan10'));
        $this->assertTrue(SiteLldpTopologyService::isVirtualSwitchPortName('bridge-lan'));
        $this->assertFalse(SiteLldpTopologyService::isVirtualSwitchPortName('1/1/14'));
        $this->assertFalse(SiteLldpTopologyService::isVirtualSwitchPortName('ether5'));

        $devices = [
            1 => ['device_id' => 1, 'hostname' => 'rtr-01', 'sysName' => 'rtr-01', 'status' => 1, 'type' => 'router', 'os' => 'routeros'],
            2 => ['device_id' => 2, 'hostname' => 'sw-access-01', 'sysName' => 'sw-access-01', 'status' => 1, 'type' => 'network', 'os' => 'aos6'],
            3 => ['device_id' => 3, 'hostname' => 'srv-workstation', 'sysName' => 'srv-workstation', 'status' => 1, 'type' => 'server', 'os' => 'macosx'],
            4 => ['device_id' => 4, 'hostname' => 'prt-office', 'sysName' => 'prt-office', 'status' => 1, 'type' => 'printer', 'os' => 'jetdirect'],
            5 => ['device_id' => 5, 'hostname' => 'ups-rack', 'sysName' => 'ups-rack', 'status' => 1, 'type' => 'power', 'os' => 'apc'],
            6 => ['device_id' => 6, 'hostname' => 'trunk-only-box', 'sysName' => 'trunk-only-box', 'status' => 1, 'type' => 'server', 'os' => 'linux'],
        ];

        // Only rtr-01 <-> sw-access-01 has LLDP (devices 3, 4, 5, 6 have NO LLDP!)
        $existingLinks = [
            [
                'local_device_id' => 1,
                'local_port_id' => 101,
                'remote_device_id' => 2,
                'remote_port_id' => 249,
                'remote_hostname' => 'sw-access-01',
                'local_ifName' => 'ether1',
                'remote_port' => '1/1/49',
                'protocol' => 'LLDP',
                'ifSpeed' => 10e9,
                'ifOperStatus' => 'up',
            ],
        ];

        $unlinkedMacs = [
            3 => [
                'aabbccddeef1' => ['source' => 'FDB', 'remote_port' => 'en0'],
                '00005e000105' => ['source' => 'FDB', 'remote_port' => 'vrrp0'], // Must be ignored
            ],
            4 => ['aa:bb:cc:dd:ee:f2' => ['source' => 'ARP+FDB', 'remote_port' => '']],
            6 => ['aabbccddeef6' => ['source' => 'FDB', 'remote_port' => 'eth0']],
        ];

        $fdbRows = [
            // srv-workstation seen on LLDP trunk (pid=101), bridge0 (virtual), AND true access port 1/1/14 (pid=214)
            ['device_id' => 1, 'port_id' => 101, 'mac_address' => 'aabbccddeef1', 'ifName' => 'ether1', 'ifDescr' => 'ether1', 'ifOperStatus' => 'up', 'ifSpeed' => 10e9, 'util_pct' => 5.0],
            ['device_id' => 2, 'port_id' => 299, 'mac_address' => 'aabbccddeef1', 'ifName' => 'bridge0', 'ifDescr' => 'bridge0', 'ifOperStatus' => 'up', 'ifSpeed' => 1e9, 'util_pct' => 0.0],
            ['device_id' => 2, 'port_id' => 214, 'mac_address' => 'aabbccddeef1', 'ifName' => '1/1/14', 'ifDescr' => '1/1/14', 'ifOperStatus' => 'up', 'ifSpeed' => 1e9, 'util_pct' => 4.2],
            // prt-office seen on access port 1/1/8 (pid=208) via ARP+FDB
            ['device_id' => 2, 'port_id' => 208, 'mac_address' => 'aa:bb:cc:dd:ee:f2', 'ifName' => '1/1/8', 'ifDescr' => '1/1/8', 'ifOperStatus' => 'up', 'ifSpeed' => 100e6, 'util_pct' => 0.1],
            // trunk-only-box ONLY seen on LLDP trunk port pid=101 -> MUST NOT create a bogus uplink attachment!
            ['device_id' => 1, 'port_id' => 101, 'mac_address' => 'aabbccddeef6', 'ifName' => 'ether1', 'ifDescr' => 'ether1', 'ifOperStatus' => 'up', 'ifSpeed' => 10e9, 'util_pct' => 5.0],
        ];
        $portMacCounts = [101 => 35, 299 => 1, 214 => 1, 208 => 2];

        // ups-rack has no FDB match: seen on shared Vlan10 SVI (40 hosts, rejected) AND direct physical rtr-01:ether5 (1 host, accepted!)
        $directArpRows = [
            ['device_id' => 1, 'port_id' => 110, 'mac_address' => 'aabbccddeef5', 'unlinked_device_id' => 5, 'ifName' => 'Vlan10', 'ifDescr' => 'Vlan10', 'ifOperStatus' => 'up', 'ifSpeed' => 1e9, 'util_pct' => 0.0],
            ['device_id' => 1, 'port_id' => 105, 'mac_address' => 'aabbccddeef5', 'unlinked_device_id' => 5, 'ifName' => 'ether5', 'ifDescr' => 'ether5', 'ifOperStatus' => 'up', 'ifSpeed' => 1e9, 'util_pct' => 0.2],
        ];
        $arpPortCounts = [110 => 40, 105 => 1];

        $inferred = SiteLldpTopologyService::inferFdbArpFallbackLinks(
            $devices,
            $existingLinks,
            $unlinkedMacs,
            $fdbRows,
            $portMacCounts,
            $directArpRows,
            $arpPortCounts,
        );

        $this->assertCount(3, $inferred, 'Devices 3 (FDB), 4 (ARP+FDB), and 5 (direct ARP) must link; device 6 (trunk-only) must stay unlinked');

        $byRemote = [];
        foreach ($inferred as $il) {
            $byRemote[$il['remote_device_id']] = $il;
        }
        $this->assertSame(2, $byRemote[3]['local_device_id']);
        $this->assertSame(214, $byRemote[3]['local_port_id']);
        $this->assertSame('FDB', $byRemote[3]['protocol']);
        $this->assertSame('en0', $byRemote[3]['remote_port']);
        $this->assertTrue($byRemote[3]['inferred']);

        $this->assertSame(2, $byRemote[4]['local_device_id']);
        $this->assertSame(208, $byRemote[4]['local_port_id']);
        $this->assertSame('ARP+FDB', $byRemote[4]['protocol']);

        $this->assertSame(1, $byRemote[5]['local_device_id']);
        $this->assertSame(105, $byRemote[5]['local_port_id']);
        $this->assertSame('ARP', $byRemote[5]['protocol']);
        $this->assertArrayNotHasKey(6, $byRemote, 'Device only seen on LLDP inter-switch trunk must NOT be misattached');

        // Verify layoutGraph preserves inferred flags, clean `· FDB` / `· ARP` labels, and moves devices out of STANDALONE
        $graph = SiteLldpTopologyService::layoutGraph($devices, array_merge($existingLinks, $inferred));
        $inferredEdges = array_values(array_filter($graph['edges'], static fn (array $e): bool => ! empty($e['inferred'])));
        $this->assertCount(3, $inferredEdges);
        $inferredLabels = array_column($inferredEdges, 'speed_label');
        $this->assertContains('1G · FDB', $inferredLabels);
        $this->assertContains('100M · FDB', $inferredLabels);
        $this->assertContains('1G · ARP', $inferredLabels);

        // Only device 6 (trunk-only-box) remains isolated (degree 0)
        $isolated = array_values(array_filter($graph['nodes'], static fn (array $n): bool => (int) $n['degree'] === 0));
        $this->assertCount(1, $isolated);
        $this->assertSame('trunk-only-box', $isolated[0]['hostname']);
    }

    public function test_fdb_identical_candidates_with_different_port_ids_produce_ambiguous_attachment(): void
    {
        $now = strtotime('2026-06-01 10:01:00');
        $devices = [
            1 => ['device_id' => 1, 'hostname' => 'SW01', 'sysName' => 'SW01', 'status' => 1, 'type' => 'network', 'os' => 'aos8'],
            2 => ['device_id' => 2, 'hostname' => 'SW02', 'sysName' => 'SW02', 'status' => 1, 'type' => 'network', 'os' => 'aos8'],
            3 => ['device_id' => 3, 'hostname' => 'plc-line-04', 'sysName' => 'plc-line-04', 'status' => 1, 'type' => 'appliance', 'os' => 'generic'],
        ];
        $existingLinks = [
            ['local_device_id' => 1, 'local_port_id' => 149, 'remote_device_id' => 2, 'remote_port_id' => 249, 'remote_hostname' => 'SW02', 'local_ifName' => '1/1/49', 'remote_port' => '1/1/49', 'protocol' => 'LLDP', 'ifSpeed' => 10e9, 'ifOperStatus' => 'up'],
        ];
        $unlinkedMacs = [
            3 => ['aabbccddeeff' => ['source' => 'FDB', 'remote_port' => 'eth0']],
        ];
        // Two completely identical physical candidates differing ONLY by database port_id (1001 vs 9999)
        $fdbRows = [
            ['device_id' => 1, 'port_id' => 1001, 'mac_address' => 'aabbccddeeff', 'ifName' => '1/1/12', 'ifDescr' => '1/1/12', 'ifOperStatus' => 'up', 'ifSpeed' => 1e9, 'util_pct' => 1.0, 'updated_at' => '2026-06-01 10:00:00'],
            ['device_id' => 2, 'port_id' => 9999, 'mac_address' => 'aabbccddeeff', 'ifName' => '1/1/17', 'ifDescr' => '1/1/17', 'ifOperStatus' => 'up', 'ifSpeed' => 1e9, 'util_pct' => 1.0, 'updated_at' => '2026-06-01 10:00:00'],
        ];
        $portMacCounts = [1001 => 1, 9999 => 1];

        $analysis = SiteLldpTopologyService::analyzeFdbArpFallback(
            $devices,
            $existingLinks,
            $unlinkedMacs,
            $fdbRows,
            $portMacCounts,
            [],
            [],
            [],
            ['now' => $now, 'polling_interval_seconds' => 300, 'validity_seconds' => 3600],
        );

        // Must NOT draw a guessed physical wire via lower port_id tie-breaker!
        $this->assertSame([], $analysis['links'], 'Tied candidates differing only by port_id must NOT draw an arbitrary physical link');
        $this->assertCount(1, $analysis['ambiguous']);
        $amb = $analysis['ambiguous'][0];
        $this->assertSame(3, $amb['device_id']);
        $this->assertSame('plc-line-04', $amb['hostname']);
        $this->assertSame('ambiguous', $amb['confidence']);
        $this->assertSame(0, $amb['score_delta']);
        $this->assertSame('current', $amb['freshness']);
        $this->assertNotNull($amb['best']);
        $this->assertNotNull($amb['second_best']);
        $this->assertSame($amb['best']['score'], $amb['second_best']['score']);
        $this->assertStringContainsString('Ambiguous', $amb['selection_reason']);
        $this->assertCount(2, $amb['candidates']);

        // Backward-compatible wrapper also withholds the guessed link
        $this->assertSame([], SiteLldpTopologyService::inferFdbArpFallbackLinks(
            $devices,
            $existingLinks,
            $unlinkedMacs,
            $fdbRows,
            $portMacCounts,
            [],
            [],
            [],
            ['now' => $now],
        ));
    }

    public function test_fdb_freshness_weights_score_and_excludes_expired_into_historical_observations(): void
    {
        $now = strtotime('2026-06-01 12:00:00');

        // Verify explicit 4-tier freshness classification + unknown schema fallback
        $cur = SiteLldpTopologyService::classifyObservationFreshness('2026-06-01 11:57:00', $now, 300, 3600);
        $red = SiteLldpTopologyService::classifyObservationFreshness('2026-06-01 11:48:00', $now, 300, 3600);
        $stl = SiteLldpTopologyService::classifyObservationFreshness('2026-06-01 11:25:00', $now, 300, 3600);
        $exp = SiteLldpTopologyService::classifyObservationFreshness('2026-06-01 09:00:00', $now, 300, 3600);
        $unk = SiteLldpTopologyService::classifyObservationFreshness(null, $now, 300, 3600);

        $this->assertSame('current', $cur['tier']);
        $this->assertSame(15, $cur['score_delta']);
        $this->assertFalse($cur['excluded']);

        $this->assertSame('reduced', $red['tier']);
        $this->assertSame(0, $red['score_delta']);
        $this->assertFalse($red['excluded']);

        $this->assertSame('stale', $stl['tier']);
        $this->assertSame(-25, $stl['score_delta']);
        $this->assertFalse($stl['excluded']);

        $this->assertSame('expired', $exp['tier']);
        $this->assertTrue($exp['excluded']);

        $this->assertSame('unknown', $unk['tier']);
        $this->assertSame(0, $unk['score_delta']);
        $this->assertFalse($unk['excluded']);

        // Current observation on distribution switch MUST beat stale observation on access switch
        $devices = [
            1 => ['device_id' => 1, 'hostname' => 'sw-dist-01', 'sysName' => 'sw-dist-01', 'status' => 1, 'type' => 'network', 'os' => 'aos8'],
            2 => ['device_id' => 2, 'hostname' => 'sw-acc-01', 'sysName' => 'sw-acc-01', 'status' => 1, 'type' => 'network', 'os' => 'aos6'],
            3 => ['device_id' => 3, 'hostname' => 'cam-gate-01', 'sysName' => 'cam-gate-01', 'status' => 1, 'type' => 'appliance', 'os' => 'generic'],
            4 => ['device_id' => 4, 'hostname' => 'old-scanner-02', 'sysName' => 'old-scanner-02', 'status' => 1, 'type' => 'appliance', 'os' => 'generic'],
        ];
        $existingLinks = [
            ['local_device_id' => 1, 'local_port_id' => 101, 'remote_device_id' => 2, 'remote_port_id' => 201, 'remote_hostname' => 'sw-acc-01', 'local_ifName' => '1/1/1', 'remote_port' => '1/1/49', 'protocol' => 'LLDP', 'ifSpeed' => 10e9, 'ifOperStatus' => 'up'],
        ];
        $unlinkedMacs = [
            3 => ['aabbccdd0003' => ['source' => 'FDB', 'remote_port' => 'eth0']],
            4 => ['aabbccdd0004' => ['source' => 'FDB', 'remote_port' => 'eth0']],
        ];
        $fdbRows = [
            // cam-gate-01: stale (35m old) on access switch (+12 role, -25 stale) vs current (2m old) on dist switch (+6 role, +15 current)
            ['device_id' => 2, 'port_id' => 212, 'mac_address' => 'aabbccdd0003', 'ifName' => '1/1/12', 'ifDescr' => '1/1/12', 'ifOperStatus' => 'up', 'ifSpeed' => 1e9, 'updated_at' => '2026-06-01 11:25:00'],
            ['device_id' => 1, 'port_id' => 112, 'mac_address' => 'aabbccdd0003', 'ifName' => '1/1/12', 'ifDescr' => '1/1/12', 'ifOperStatus' => 'up', 'ifSpeed' => 1e9, 'updated_at' => '2026-06-01 11:58:00'],
            // old-scanner-02: 3 hours old (> 3600s validity window) -> MUST be excluded from current links, retained in historical!
            ['device_id' => 2, 'port_id' => 215, 'mac_address' => 'aabbccdd0004', 'ifName' => '1/1/15', 'ifDescr' => '1/1/15', 'ifOperStatus' => 'up', 'ifSpeed' => 1e9, 'updated_at' => '2026-06-01 09:00:00'],
        ];

        $res = SiteLldpTopologyService::analyzeFdbArpFallback(
            $devices,
            $existingLinks,
            $unlinkedMacs,
            $fdbRows,
            [212 => 1, 112 => 1, 215 => 1],
            [],
            [],
            [],
            ['now' => $now, 'polling_interval_seconds' => 300, 'validity_seconds' => 3600],
        );

        $this->assertCount(1, $res['links'], 'Only cam-gate-01 should produce a current link; expired old-scanner-02 must be excluded');
        $this->assertSame(1, $res['links'][0]['local_device_id'], 'Current observation on sw-dist-01 must beat stale observation on sw-acc-01');
        $this->assertSame('high', $res['links'][0]['inferred_confidence']);
        $this->assertSame('current', $res['links'][0]['inferred_freshness']);
        $this->assertGreaterThanOrEqual(30, $res['links'][0]['inferred_score_delta']);

        // Expired sighting must remain available in historical for incident troubleshooting!
        $this->assertCount(1, $res['historical']);
        $this->assertSame(4, $res['historical'][0]['device_id']);
        $this->assertSame('old-scanner-02', $res['historical'][0]['hostname']);
        $this->assertSame('sw-acc-01', $res['historical'][0]['switch_hostname']);
        $this->assertSame('1/1/15', $res['historical'][0]['port']);
        $this->assertSame('expired', $res['historical'][0]['freshness']);
        $this->assertSame(10800, $res['historical'][0]['age_seconds']);
    }

    public function test_fdb_and_arp_unknown_port_state_stays_unknown_without_up_bonus(): void
    {
        $this->assertSame('up', SiteLldpTopologyService::classifyPortOperState('up'));
        $this->assertSame('down', SiteLldpTopologyService::classifyPortOperState('down'));
        $this->assertSame('down', SiteLldpTopologyService::classifyPortOperState('lowerLayerDown'));
        $this->assertSame('unknown', SiteLldpTopologyService::classifyPortOperState(null));
        $this->assertSame('unknown', SiteLldpTopologyService::classifyPortOperState(''));
        $this->assertSame('unknown', SiteLldpTopologyService::classifyPortOperState('unknown'));

        $now = strtotime('2026-06-01 10:01:00');
        $devices = [
            1 => ['device_id' => 1, 'hostname' => 'sw-acc-01', 'sysName' => 'sw-acc-01', 'status' => 1, 'type' => 'network', 'os' => 'aos8'],
            2 => ['device_id' => 2, 'hostname' => 'sw-acc-02', 'sysName' => 'sw-acc-02', 'status' => 1, 'type' => 'network', 'os' => 'aos8'],
            3 => ['device_id' => 3, 'hostname' => 'sensor-a', 'sysName' => 'sensor-a', 'status' => 1, 'type' => 'appliance', 'os' => 'generic'],
            4 => ['device_id' => 4, 'hostname' => 'sensor-b', 'sysName' => 'sensor-b', 'status' => 1, 'type' => 'appliance', 'os' => 'generic'],
            5 => ['device_id' => 5, 'hostname' => 'ups-arp-unk', 'sysName' => 'ups-arp-unk', 'status' => 1, 'type' => 'power', 'os' => 'apc'],
        ];
        $existingLinks = [
            ['local_device_id' => 1, 'local_port_id' => 149, 'remote_device_id' => 2, 'remote_port_id' => 249, 'remote_hostname' => 'sw-acc-02', 'local_ifName' => '1/1/49', 'remote_port' => '1/1/49', 'protocol' => 'LLDP', 'ifSpeed' => 10e9, 'ifOperStatus' => 'up'],
        ];
        $unlinkedMacs = [
            3 => ['aabbccdd1111' => ['source' => 'FDB', 'remote_port' => 'eth0']],
            4 => ['aabbccdd2222' => ['source' => 'FDB', 'remote_port' => 'eth0']],
        ];
        $fdbRows = [
            // sensor-a: SW1 has missing ifOperStatus (unknown -> 0) vs SW2 has confirmed UP (+20) -> SW2 must win by +20!
            ['device_id' => 1, 'port_id' => 101, 'mac_address' => 'aabbccdd1111', 'ifName' => '1/1/1', 'ifDescr' => '1/1/1', 'ifOperStatus' => null, 'ifSpeed' => 1e9, 'updated_at' => '2026-06-01 10:00:00'],
            ['device_id' => 2, 'port_id' => 201, 'mac_address' => 'aabbccdd1111', 'ifName' => '1/1/1', 'ifDescr' => '1/1/1', 'ifOperStatus' => 'up', 'ifSpeed' => 1e9, 'updated_at' => '2026-06-01 10:00:00'],
            // sensor-b: only seen on port with missing ifOperStatus -> state must stay 'unknown', NOT 'up' (and confidence != 'high')!
            ['device_id' => 1, 'port_id' => 102, 'mac_address' => 'aabbccdd2222', 'ifName' => '1/1/2', 'ifDescr' => '1/1/2', 'ifSpeed' => 1e9, 'updated_at' => '2026-06-01 10:00:00'],
        ];
        // ups-arp-unk: direct ARP port has missing/null ifOperStatus -> must NOT be assumed UP!
        $directArpRows = [
            ['device_id' => 1, 'port_id' => 105, 'mac_address' => 'aabbccdd5555', 'unlinked_device_id' => 5, 'ifName' => 'ether5', 'ifDescr' => 'ether5', 'ifOperStatus' => null, 'ifSpeed' => 1e9],
        ];

        $res = SiteLldpTopologyService::analyzeFdbArpFallback(
            $devices,
            $existingLinks,
            $unlinkedMacs,
            $fdbRows,
            [101 => 1, 201 => 1, 102 => 1],
            $directArpRows,
            [105 => 1],
            [],
            ['now' => $now],
        );

        $byRemote = [];
        foreach ($res['links'] as $l) {
            $byRemote[$l['remote_device_id']] = $l;
        }
        // Confirmed UP beats missing/unknown by exactly +20 pts (no arbitrary tie!)
        $this->assertArrayHasKey(3, $byRemote);
        $this->assertSame(2, $byRemote[3]['local_device_id']);
        $this->assertSame(20, $byRemote[3]['inferred_score_delta']);
        $this->assertSame('up', $byRemote[3]['inferred_port_state']);
        $this->assertSame('unknown', $byRemote[3]['inferred_second_best']['port_state']);

        // Missing port state stays explicitly 'unknown' (no +20 UP bonus, medium confidence instead of high)
        $this->assertArrayHasKey(4, $byRemote);
        $this->assertSame('unknown', $byRemote[4]['inferred_port_state']);
        $this->assertSame('unknown', $byRemote[4]['ifOperStatus']);
        $this->assertSame('medium', $byRemote[4]['inferred_confidence']);
        $this->assertSame($byRemote[3]['inferred_score'] - 20, $byRemote[4]['inferred_score']);

        // Direct physical ARP with unknown port state is rejected (not assumed UP)
        $this->assertArrayNotHasKey(5, $byRemote);

        // layoutGraph marks unknown-state inferred adjacency explicitly as 'unknown' (neither 'up' nor 'down')
        $graph = SiteLldpTopologyService::layoutGraph($devices, array_merge($existingLinks, $res['links']));
        $sensorBAdj = array_values(array_filter($graph['adjacencies'], static fn (array $a): bool => (int) ($a['remote_device_id'] ?? 0) === 4));
        $this->assertCount(1, $sensorBAdj);
        $this->assertSame('unknown', $sensorBAdj[0]['status']);
    }
}

<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Tests;

use LibreNMS\Plugins\OpsHub\Services\LanPathExplorerService;
use PHPUnit\Framework\TestCase;

final class LanPathExplorerServiceTest extends TestCase
{
    public function testReconstructsValidatedL2PathAvoidingStpBlockedLinkAndFlagsDegradedLag(): void
    {
        // Access A (10) -> Core 1 (20) -> Access B (30) [forwarding + FDB confirmed]
        // Access A (10) -> Core 2 (21) -> Access B (30) [STP blocking on port 102]
        $links = [
            ['local_device_id' => 10, 'local_port_id' => 101, 'remote_device_id' => 20, 'remote_port_id' => 201],
            ['local_device_id' => 20, 'local_port_id' => 202, 'remote_device_id' => 30, 'remote_port_id' => 301],
            ['local_device_id' => 10, 'local_port_id' => 102, 'remote_device_id' => 21, 'remote_port_id' => 211],
            ['local_device_id' => 21, 'local_port_id' => 212, 'remote_device_id' => 30, 'remote_port_id' => 302],
        ];
        $fdbPorts = [
            10 => [101],
            20 => [202],
        ];
        $stp = [
            101 => 'forwarding',
            202 => 'forwarding',
            102 => 'blocking',
        ];

        $path = LanPathExplorerService::computeShortestPath(10, 30, $links, $fdbPorts, $stp);
        self::assertTrue($path['found']);
        self::assertTrue($path['fdb_validated']);
        self::assertSame([10, 20, 30], $path['device_ids']);
        self::assertCount(2, $path['segments']);

        $trace = LanPathExplorerService::assembleDiagnosticTrace(
            source: ['query' => '192.168.10.45', 'label' => '192.168.10.45', 'ip' => '192.168.10.45', 'mac' => 'AA:BB:CC:DD:EE:01', 'device_id' => 10, 'switch' => 'access-sw-a', 'port_id' => 1001, 'interface' => '1/1/12', 'vlan' => '611', 'nac_status' => 'MAC authenticated'],
            destination: ['query' => '192.168.10.100', 'label' => '192.168.10.100', 'ip' => '192.168.10.100', 'mac' => 'AA:BB:CC:DD:EE:99', 'device_id' => 30, 'switch' => 'access-sw-b', 'port_id' => 3001, 'interface' => '1/1/24', 'vlan' => '611'],
            pathResult: $path,
            deviceInfo: [
                10 => ['hostname' => 'access-sw-a'],
                20 => ['hostname' => 'core-sw-01'],
                30 => ['hostname' => 'access-sw-b'],
            ],
            portInfo: [
                1001 => ['ifName' => '1/1/12', 'ifOperStatus' => 'up', 'ifSpeed' => 1e9, 'ifInOctets_rate' => 1000, 'ifOutOctets_rate' => 1000, 'err_discards' => 0],
                101 => ['ifName' => '1/1/49', 'ifOperStatus' => 'up', 'ifSpeed' => 10e9, 'ifInOctets_rate' => 1e7, 'ifOutOctets_rate' => 1e7, 'err_discards' => 0],
                202 => ['ifName' => '1/1/50', 'ifOperStatus' => 'up', 'ifSpeed' => 10e9, 'ifInOctets_rate' => 1e7, 'ifOutOctets_rate' => 1e7, 'err_discards' => 0],
                3001 => ['ifName' => '1/1/24', 'ifOperStatus' => 'up', 'ifSpeed' => 1e9, 'ifInOctets_rate' => 1000, 'ifOutOctets_rate' => 1000, 'err_discards' => 0],
            ],
            lagHealth: [
                202 => ['lag_name' => 'LAG 10', 'total_members' => 2, 'up_members' => 1, 'speed_bps' => 20e9],
            ],
            stpByPort: $stp,
            vlansByPort: [101 => [611], 202 => [611]],
            opticsByDev: [],
            crossVlan: false,
            srcVlan: 611,
            dstVlan: 611,
        );

        self::assertTrue($trace['ok']);
        self::assertSame('validated_l2', $trace['verification']);
        self::assertCount(6, $trace['hops']); // Src EP -> Access A -> A->Core -> Core->B (LAG 10 Degraded) -> Access B -> Dst EP
        self::assertSame('degraded', $trace['hops'][3]['status']);
        self::assertStringContainsString('LAG 10', $trace['hops'][3]['title']);
        self::assertCount(1, $trace['bottlenecks']);
        self::assertStringContainsString('Reduced redundancy', $trace['bottlenecks'][0]['title']);
    }

    public function testDistinguishesInferredLldpAndCrossVlanL3Boundary(): void
    {
        $links = [
            ['local_device_id' => 1, 'local_port_id' => 11, 'remote_device_id' => 2, 'remote_port_id' => 21],
        ];
        // No FDB entries observed on intermediate hop -> must be labeled inferred_lldp (or cross_vlan_l3 if VLANs differ)
        $path = LanPathExplorerService::computeShortestPath(1, 2, $links, [], []);
        self::assertTrue($path['found']);
        self::assertFalse($path['fdb_validated']);

        $inferred = LanPathExplorerService::assembleDiagnosticTrace(
            source: ['label' => '10.1.1.10', 'device_id' => 1, 'switch' => 'sw1', 'port_id' => 100, 'interface' => 'Gi1/0/1', 'vlan' => '100'],
            destination: ['label' => '10.1.1.20', 'device_id' => 2, 'switch' => 'sw2', 'port_id' => 200, 'interface' => 'Gi1/0/2', 'vlan' => '100'],
            pathResult: $path,
            deviceInfo: [1 => ['hostname' => 'sw1'], 2 => ['hostname' => 'sw2']],
            portInfo: [11 => ['ifName' => 'Te1/1/1', 'ifOperStatus' => 'up', 'ifSpeed' => 10e9, 'err_discards' => 0]],
            lagHealth: [],
            stpByPort: [],
            vlansByPort: [],
            opticsByDev: [1 => ['te1/1/1 rx power' => -21.5]],
            crossVlan: false,
            srcVlan: 100,
            dstVlan: 100,
        );
        self::assertSame('inferred_lldp', $inferred['verification']);
        self::assertCount(1, $inferred['bottlenecks']);
        self::assertStringContainsString('Low optical RX', $inferred['bottlenecks'][0]['title']);

        $crossVlan = LanPathExplorerService::assembleDiagnosticTrace(
            source: ['label' => '10.1.1.10', 'device_id' => 1, 'switch' => 'sw1', 'port_id' => 100, 'interface' => 'Gi1/0/1', 'vlan' => '100'],
            destination: ['label' => '10.2.2.20', 'device_id' => 2, 'switch' => 'sw2', 'port_id' => 200, 'interface' => 'Gi1/0/2', 'vlan' => '200'],
            pathResult: $path,
            deviceInfo: [1 => ['hostname' => 'sw1'], 2 => ['hostname' => 'sw2']],
            portInfo: [11 => ['ifName' => 'Te1/1/1', 'ifOperStatus' => 'up', 'ifSpeed' => 10e9, 'err_discards' => 0]],
            lagHealth: [],
            stpByPort: [],
            vlansByPort: [],
            opticsByDev: [],
            crossVlan: true,
            srcVlan: 100,
            dstVlan: 200,
        );
        self::assertSame('cross_vlan_l3', $crossVlan['verification']);
        self::assertStringContainsString('Cross-VLAN L3', $crossVlan['bottlenecks'][0]['title']);
    }
}

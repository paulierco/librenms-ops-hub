<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * LAN Path Explorer (5.1):
 * Reconstructs the Layer 2 forwarding / LLDP-CDP topology path between two endpoints
 * (IPv4, IPv6, MAC, 802.1X username, or LibreNMS device hostname), combining:
 *  - ARP / IPv6 ND & FDB (via EndpointFinderService)
 *  - LLDP/CDP adjacency graph (`links`)
 *  - VLAN membership (`ports_vlans`)
 *  - STP forwarding state (`ports_stp`)
 *  - LACP / LAG bundle member health (`ports_stack` + `ports`)
 *  - Interface utilization & error/discard counters (`ports` + `ports_statistics`)
 *  - Optical RX dBm sensors (`sensors`)
 *  - 802.1X / NAC status (`ports_nac`)
 *
 * Explicitly distinguishes `validated_l2` forwarding paths from `inferred_lldp`
 * topology paths and `cross_vlan_l3` boundaries, and highlights every bottleneck/anomaly.
 */
final class LanPathExplorerService
{
    public function __construct(
        private readonly EndpointFinderService $endpointFinder = new EndpointFinderService(),
    ) {
    }

    /**
     * Trace the LAN path between `$sourceQuery` and `$destQuery`.
     *
     * @param array<int, int>|null $allowedLocationIds
     * @param array<int, int>|null $allowedDeviceIds
     * @param array{location_id?:?int, vrf?:?string} $filters
     * @return array<string, mixed>
     */
    public function trace(
        string $sourceQuery,
        string $destQuery,
        ?array $allowedLocationIds = null,
        ?array $allowedDeviceIds = null,
        array $filters = [],
    ): array {
        $srcQ = trim($sourceQuery);
        $dstQ = trim($destQuery);

        if ($srcQ === '' || $dstQ === '' || $allowedLocationIds === [] || $allowedDeviceIds === []) {
            return [
                'ok' => false,
                'error' => 'Provide both a Source and Destination endpoint (IP, MAC, 802.1X username, or hostname).',
                'source_query' => $srcQ,
                'dest_query' => $dstQ,
                'verification' => 'unresolved',
                'hops' => [],
                'bottlenecks' => [],
            ];
        }

        $srcRes = $this->resolveEndpointCandidates($srcQ, $allowedLocationIds, $allowedDeviceIds, $filters, 'src');
        $dstRes = $this->resolveEndpointCandidates($dstQ, $allowedLocationIds, $allowedDeviceIds, $filters, 'dst');

        if ($srcRes['ambiguous'] || $dstRes['ambiguous']) {
            return [
                'ok' => false,
                'needs_disambiguation' => true,
                'error' => 'Multiple credible endpoints matched your query. Select the exact source/destination endpoint below.',
                'source_query' => $srcQ,
                'dest_query' => $dstQ,
                'source' => $srcRes['selected'],
                'destination' => $dstRes['selected'],
                'source_candidates' => $srcRes['candidates'],
                'destination_candidates' => $dstRes['candidates'],
                'verification' => 'ambiguous',
                'verification_label' => 'Endpoint disambiguation required',
                'hops' => [],
                'bottlenecks' => [],
            ];
        }

        $src = $srcRes['selected'];
        $dst = $dstRes['selected'];

        if ($src === null || $dst === null) {
            $missing = [];
            if ($src === null) {
                $missing[] = "Source \"{$srcQ}\"";
            }
            if ($dst === null) {
                $missing[] = "Destination \"{$dstQ}\"";
            }

            return [
                'ok' => false,
                'needs_disambiguation' => false,
                'error' => implode(' and ', $missing).' could not be resolved in LibreNMS ARP/FDB/NAC/Devices within your permitted scope.',
                'source_query' => $srcQ,
                'dest_query' => $dstQ,
                'source' => $src,
                'destination' => $dst,
                'verification' => 'unresolved',
                'hops' => [],
                'bottlenecks' => [],
            ];
        }

        $srcDevId = (int) $src['device_id'];
        $dstDevId = (int) $dst['device_id'];
        $srcVlan = self::extractVlanId($src['vlan'] ?? null);
        $dstVlan = self::extractVlanId($dst['vlan'] ?? null);
        $crossVlan = $srcVlan !== null && $dstVlan !== null && $srcVlan !== $dstVlan;

        // Scope LLDP graph search to the involved site(s) + authorized devices
        $graphLocIds = array_values(array_unique(array_filter([
            (int) ($src['location_id'] ?? 0),
            (int) ($dst['location_id'] ?? 0),
            ! empty($filters['location_id']) ? (int) $filters['location_id'] : 0,
        ])));

        $links = $this->loadCandidateLinks($graphLocIds, $allowedDeviceIds);
        // Preserve MAC identity! Forward path src -> dst validates destination MAC FDB egress, not merged src+dst FDB.
        $dstMacNorm = $dst['mac_norm'] ?? null;
        $fdbByMac = $this->loadFdbPortsByMac(
            array_values(array_filter([$dstMacNorm])),
            $allowedDeviceIds,
        );
        $dstFdbDevs = ($dstMacNorm !== null && isset($fdbByMac[$dstMacNorm])) ? $fdbByMac[$dstMacNorm] : [];
        $linkPortIds = array_values(array_unique(array_filter(array_map(static fn (array $l): int => (int) ($l['local_port_id'] ?? 0), $links))));
        $stpByPort = $this->loadStpStates($linkPortIds);

        $pathResult = self::computeShortestPath($srcDevId, $dstDevId, $links, $dstFdbDevs, $stpByPort);

        // Collect all involved device IDs & port IDs along the path for deep telemetry enrichment
        $pathDeviceIds = array_values(array_unique(array_merge([$srcDevId, $dstDevId], $pathResult['device_ids'])));
        $pathPortIds = array_values(array_unique(array_filter(array_merge(
            [(int) ($src['port_id'] ?? 0), (int) ($dst['port_id'] ?? 0)],
            $pathResult['port_ids'],
        ))));

        $deviceInfo = $this->loadDevicesById($pathDeviceIds);
        $portInfo = $this->loadPortsById($pathPortIds);
        $lagHealth = $this->loadLagHealthForPorts($pathPortIds);
        $stpPath = $this->loadStpStates($pathPortIds);
        $vlansByPort = $this->loadPortVlans($pathPortIds);
        $opticsByDev = $this->loadOpticsForDevices($pathDeviceIds);

        return self::assembleDiagnosticTrace(
            source: $src,
            destination: $dst,
            pathResult: $pathResult,
            deviceInfo: $deviceInfo,
            portInfo: $portInfo,
            lagHealth: $lagHealth,
            stpByPort: $stpPath,
            vlansByPort: $vlansByPort,
            opticsByDev: $opticsByDev,
            crossVlan: $crossVlan,
            srcVlan: $srcVlan,
            dstVlan: $dstVlan,
        );
    }

    /**
     * Pure STP-aware & FDB-aware shortest-path BFS between two switch device IDs (unit-testable).
     *
     * @param array<int, array<string, mixed>> $links
     * @param array<int, array<int, int>> $fdbPortsByDevice [device_id => [port_id, ...]]
     * @param array<int, string> $stpStateByPort [port_id => 'forwarding'|'blocking'|...]
     * @return array{
     *   found: bool,
     *   same_device: bool,
     *   fdb_validated: bool,
     *   device_ids: array<int, int>,
     *   port_ids: array<int, int>,
     *   segments: array<int, array{from_device_id:int, to_device_id:int, egress_port_id:int, ingress_port_id:?int, parallel_ports:array<int,int>, fdb_confirmed:bool, stp_blocked:bool}>
     * }
     */
    public static function computeShortestPath(
        int $srcDeviceId,
        int $dstDeviceId,
        array $links,
        array $fdbPortsByDevice = [],
        array $stpStateByPort = [],
    ): array {
        if ($srcDeviceId === $dstDeviceId) {
            return [
                'found' => true,
                'same_device' => true,
                'fdb_validated' => true,
                'device_ids' => [$srcDeviceId],
                'port_ids' => [],
                'segments' => [],
            ];
        }

        // Build bidirectional adjacency grouped by neighbor pair (aggregating parallel links)
        $adj = [];
        foreach ($links as $l) {
            $a = (int) ($l['local_device_id'] ?? 0);
            $b = (int) ($l['remote_device_id'] ?? 0);
            $pa = (int) ($l['local_port_id'] ?? 0);
            $pb = isset($l['remote_port_id']) && is_numeric($l['remote_port_id']) ? (int) $l['remote_port_id'] : null;
            if ($a <= 0 || $b <= 0 || $a === $b) {
                continue;
            }

            if (! isset($adj[$a][$b])) {
                $adj[$a][$b] = ['ports' => [], 'remote_ports' => []];
            }
            if ($pa > 0) {
                $adj[$a][$b]['ports'][$pa] = $pa;
            }
            if ($pb !== null && $pb > 0) {
                $adj[$a][$b]['remote_ports'][$pb] = $pb;
            }

            // Reverse direction if not explicitly recorded
            if (! isset($adj[$b][$a])) {
                $adj[$b][$a] = ['ports' => [], 'remote_ports' => []];
            }
            if ($pb !== null && $pb > 0) {
                $adj[$b][$a]['ports'][$pb] = $pb;
            }
            if ($pa > 0) {
                $adj[$b][$a]['remote_ports'][$pa] = $pa;
            }
        }

        // Pass 1: Strict forwarding search — EXCLUDE STP-blocked links completely.
        // Pass 2 (only if no unblocked path exists): Allow blocked links so we can report the blocked physical path explicitly.
        $res = self::runPathDijkstra($srcDeviceId, $dstDeviceId, $adj, $fdbPortsByDevice, $stpStateByPort, false);
        if (! $res['found']) {
            $blockedRes = self::runPathDijkstra($srcDeviceId, $dstDeviceId, $adj, $fdbPortsByDevice, $stpStateByPort, true);
            if ($blockedRes['found']) {
                return $blockedRes;
            }
        }

        return $res;
    }

    /**
     * @param array<int, array<int, array{ports:array<int, int>, remote_ports:array<int, int>}>> $adj
     * @param array<int, array<int, int>> $fdbPortsByDevice
     * @param array<int, string> $stpStateByPort
     * @return array<string, mixed>
     */
    private static function runPathDijkstra(
        int $srcDeviceId,
        int $dstDeviceId,
        array $adj,
        array $fdbPortsByDevice,
        array $stpStateByPort,
        bool $allowBlockedLinks,
    ): array {
        $dist = [$srcDeviceId => 0];
        $prev = [];
        $visited = [];
        $queue = [$srcDeviceId => 0];

        while ($queue !== []) {
            asort($queue);
            $u = (int) array_key_first($queue);
            $du = (int) $queue[$u];
            unset($queue[$u]);

            if (isset($visited[$u])) {
                continue;
            }
            $visited[$u] = true;
            if ($u === $dstDeviceId) {
                break;
            }
            if ($du > 120) {
                continue;
            }

            foreach (($adj[$u] ?? []) as $v => $edgeMeta) {
                if (isset($visited[$v])) {
                    continue;
                }
                $ports = array_values($edgeMeta['ports']);
                $hasExplicitForwarding = false;
                $hasNonBlocked = false;
                $allBlocked = $ports !== [];
                $fdbMatch = false;
                $devFdb = $fdbPortsByDevice[$u] ?? [];

                foreach ($ports as $pid) {
                    // Missing STP data is 'unknown', NEVER assumed 'forwarding'!
                    $st = strtolower((string) ($stpStateByPort[$pid] ?? 'unknown'));
                    $isBlocked = in_array($st, ['blocking', 'discarding', 'disabled', 'broken'], true);
                    if (! $isBlocked) {
                        $hasNonBlocked = true;
                        $allBlocked = false;
                        if ($st === 'forwarding') {
                            $hasExplicitForwarding = true;
                        }
                        if (in_array($pid, $devFdb, true)) {
                            $fdbMatch = true;
                        }
                    }
                }

                $edgeBlocked = $allBlocked && ! $hasNonBlocked;
                if ($edgeBlocked && ! $allowBlockedLinks) {
                    continue; // Strictly exclude STP-blocked links from usable forwarding paths
                }

                $cost = 10 + ($edgeBlocked ? 50 : 0) - ($fdbMatch ? 2 : 0) - ($hasExplicitForwarding ? 1 : 0);
                $alt = $du + $cost;
                if (! isset($dist[$v]) || $alt < $dist[$v]) {
                    $dist[$v] = $alt;
                    $prev[$v] = [
                        'from' => $u,
                        'ports' => $ports,
                        'remote_ports' => array_values($edgeMeta['remote_ports']),
                        'fdb_confirmed' => $fdbMatch,
                        'stp_confirmed_forwarding' => $hasExplicitForwarding,
                        'stp_blocked' => $edgeBlocked,
                    ];
                    $queue[$v] = $alt;
                }
            }
        }

        if (! isset($prev[$dstDeviceId])) {
            return [
                'found' => false,
                'same_device' => false,
                'fdb_validated' => false,
                'stp_validated' => false,
                'any_fdb_confirmed' => false,
                'any_stp_blocked' => false,
                'device_ids' => [$srcDeviceId, $dstDeviceId],
                'port_ids' => [],
                'segments' => [],
            ];
        }

        $segments = [];
        $deviceIds = [];
        $portIds = [];
        $cur = $dstDeviceId;
        $allFdbConfirmed = true;
        $allStpConfirmed = true;
        $anyFdbConfirmed = false;
        $anyStpBlocked = false;

        while ($cur !== $srcDeviceId && isset($prev[$cur])) {
            $step = $prev[$cur];
            $from = (int) $step['from'];
            $pList = $step['ports'];
            $rpList = $step['remote_ports'];
            $primaryPort = $pList[0] ?? 0;
            $remotePort = $rpList[0] ?? null;

            if (! $step['fdb_confirmed']) {
                $allFdbConfirmed = false;
            } else {
                $anyFdbConfirmed = true;
            }
            if (! $step['stp_confirmed_forwarding']) {
                $allStpConfirmed = false;
            }
            if (! empty($step['stp_blocked'])) {
                $anyStpBlocked = true;
            }

            array_unshift($segments, [
                'from_device_id' => $from,
                'to_device_id' => $cur,
                'egress_port_id' => $primaryPort,
                'ingress_port_id' => $remotePort,
                'parallel_ports' => $pList,
                'fdb_confirmed' => (bool) $step['fdb_confirmed'],
                'stp_confirmed_forwarding' => (bool) $step['stp_confirmed_forwarding'],
                'stp_blocked' => (bool) $step['stp_blocked'],
            ]);
            array_unshift($deviceIds, $cur);
            foreach ($pList as $pid) {
                $portIds[] = $pid;
            }
            if ($remotePort !== null) {
                $portIds[] = $remotePort;
            }
            $cur = $from;
        }
        array_unshift($deviceIds, $srcDeviceId);

        return [
            'found' => true,
            'same_device' => false,
            'fdb_validated' => $allFdbConfirmed && $segments !== [] && ! $anyStpBlocked,
            'stp_validated' => $allStpConfirmed && $segments !== [] && ! $anyStpBlocked,
            'any_fdb_confirmed' => $anyFdbConfirmed,
            'any_stp_blocked' => $anyStpBlocked,
            'device_ids' => array_values(array_unique($deviceIds)),
            'port_ids' => array_values(array_unique(array_filter($portIds))),
            'segments' => $segments,
        ];
    }

    /**
     * Assemble the final hop-by-hop diagnostic trace, verification label, and bottleneck callouts (unit-testable).
     *
     * @param array<string, mixed> $source
     * @param array<string, mixed> $destination
     * @param array<string, mixed> $pathResult
     * @param array<int, array<string, mixed>> $deviceInfo
     * @param array<int, array<string, mixed>> $portInfo
     * @param array<int, array{lag_name:string, total_members:int, up_members:int, speed_bps:float}> $lagHealth
     * @param array<int, string> $stpByPort
     * @param array<int, array<int, int>> $vlansByPort
     * @param array<int, array<string, float>> $opticsByDev
     * @return array<string, mixed>
     */
    public static function assembleDiagnosticTrace(
        array $source,
        array $destination,
        array $pathResult,
        array $deviceInfo,
        array $portInfo,
        array $lagHealth,
        array $stpByPort,
        array $vlansByPort,
        array $opticsByDev,
        bool $crossVlan,
        ?int $srcVlan,
        ?int $dstVlan,
    ): array {
        $hops = [];
        $bottlenecks = [];
        $stepNum = 1;

        // Hop 1: Source Endpoint
        $srcMetaBits = array_values(array_filter([
            $srcVlan !== null ? 'VLAN '.$srcVlan : null,
            ! empty($source['vrf']) ? 'VRF '.$source['vrf'] : null,
            ! empty($source['mac']) ? $source['mac'] : null,
            ! empty($source['vendor']) ? $source['vendor'] : null,
        ]));
        $hops[] = [
            'step' => $stepNum++,
            'role' => 'endpoint_source',
            'title' => (string) ($source['label'] ?? $source['ip'] ?? $source['switch']),
            'subtitle' => implode(' · ', $srcMetaBits),
            'status' => 'ok',
            'status_label' => 'Source',
            'device_id' => null,
            'port_id' => null,
            'metrics' => [],
        ];

        // Hop 2: Source Access Switchport (if endpoint resolved to a switchport)
        $srcPortId = (int) ($source['port_id'] ?? 0);
        $srcDevId = (int) $source['device_id'];
        $srcAccessHop = self::buildPortHop(
            step: $stepNum++,
            role: 'access_ingress',
            deviceId: $srcDevId,
            hostname: (string) ($deviceInfo[$srcDevId]['hostname'] ?? $source['switch']),
            portId: $srcPortId,
            portRow: $portInfo[$srcPortId] ?? ['ifName' => $source['interface'] ?? '', 'ifOperStatus' => strtolower((string) ($source['port_status'] ?? 'up'))],
            lag: $lagHealth[$srcPortId] ?? null,
            stpState: $stpByPort[$srcPortId] ?? null,
            nacStatus: $source['nac_status'] ?? null,
            nacUser: $source['nac_user'] ?? null,
            opticsDbm: self::matchOptics($opticsByDev[$srcDevId] ?? [], (string) ($portInfo[$srcPortId]['ifName'] ?? $source['interface'] ?? '')),
            expectedVlan: $srcVlan,
            portVlans: $vlansByPort[$srcPortId] ?? [],
            bottlenecks: $bottlenecks,
        );
        $hops[] = $srcAccessHop;

        // Intermediate inter-switch hops along reconstructed path
        if (! empty($pathResult['found']) && empty($pathResult['same_device'])) {
            foreach ($pathResult['segments'] as $seg) {
                $fromId = (int) $seg['from_device_id'];
                $toId = (int) $seg['to_device_id'];
                $egressPid = (int) $seg['egress_port_id'];
                $egressPort = $portInfo[$egressPid] ?? [];
                $fromHost = (string) ($deviceInfo[$fromId]['hostname'] ?? ('device-'.$fromId));
                $toHost = (string) ($deviceInfo[$toId]['hostname'] ?? ('device-'.$toId));

                $hop = self::buildPortHop(
                    step: $stepNum++,
                    role: 'transit_trunk',
                    deviceId: $fromId,
                    hostname: $fromHost.' → '.$toHost,
                    portId: $egressPid,
                    portRow: $egressPort,
                    lag: $lagHealth[$egressPid] ?? null,
                    stpState: $stpByPort[$egressPid] ?? null,
                    nacStatus: null,
                    nacUser: null,
                    opticsDbm: self::matchOptics($opticsByDev[$fromId] ?? [], (string) ($egressPort['ifName'] ?? '')),
                    expectedVlan: (! $crossVlan && $srcVlan !== null) ? $srcVlan : null,
                    portVlans: $vlansByPort[$egressPid] ?? [],
                    bottlenecks: $bottlenecks,
                    parallelCount: count($seg['parallel_ports'] ?? []),
                    fdbConfirmed: ! empty($seg['fdb_confirmed']),
                );
                $hops[] = $hop;
            }
        }

        // Destination Access Switchport (if different from source port)
        $dstPortId = (int) ($destination['port_id'] ?? 0);
        $dstDevId = (int) $destination['device_id'];
        if ($dstDevId !== $srcDevId || $dstPortId !== $srcPortId) {
            $dstAccessHop = self::buildPortHop(
                step: $stepNum++,
                role: 'access_egress',
                deviceId: $dstDevId,
                hostname: (string) ($deviceInfo[$dstDevId]['hostname'] ?? $destination['switch']),
                portId: $dstPortId,
                portRow: $portInfo[$dstPortId] ?? ['ifName' => $destination['interface'] ?? '', 'ifOperStatus' => strtolower((string) ($destination['port_status'] ?? 'up'))],
                lag: $lagHealth[$dstPortId] ?? null,
                stpState: $stpByPort[$dstPortId] ?? null,
                nacStatus: $destination['nac_status'] ?? null,
                nacUser: $destination['nac_user'] ?? null,
                opticsDbm: self::matchOptics($opticsByDev[$dstDevId] ?? [], (string) ($portInfo[$dstPortId]['ifName'] ?? $destination['interface'] ?? '')),
                expectedVlan: $dstVlan,
                portVlans: $vlansByPort[$dstPortId] ?? [],
                bottlenecks: $bottlenecks,
            );
            $hops[] = $dstAccessHop;
        }

        // Final Hop: Destination Endpoint
        $dstMetaBits = array_values(array_filter([
            $dstVlan !== null ? 'VLAN '.$dstVlan : null,
            ! empty($destination['vrf']) ? 'VRF '.$destination['vrf'] : null,
            ! empty($destination['mac']) ? $destination['mac'] : null,
            ! empty($destination['vendor']) ? $destination['vendor'] : null,
        ]));
        $hops[] = [
            'step' => $stepNum,
            'role' => 'endpoint_destination',
            'title' => (string) ($destination['label'] ?? $destination['ip'] ?? $destination['switch']),
            'subtitle' => implode(' · ', $dstMetaBits),
            'status' => 'ok',
            'status_label' => 'Destination',
            'device_id' => null,
            'port_id' => null,
            'metrics' => [],
        ];

        // Cross-VLAN L3 notice
        if ($crossVlan) {
            $bottlenecks[] = [
                'severity' => 'info',
                'title' => sprintf('Cross-VLAN L3 routing boundary (VLAN %d → VLAN %d)', $srcVlan, $dstVlan),
                'detail' => 'Endpoints are on different VLANs; traffic must traverse an L3 SVI gateway or firewall policy (verify firewall ACLs and routing).',
            ];
        }

        // Detect any forwarding-blocking condition along the path (STP blocked, port down, VLAN missing)
        $hasForwardingBlocker = ! empty($pathResult['any_stp_blocked']);
        foreach ($hops as $h) {
            if (($h['status'] ?? '') === 'critical') {
                $hasForwardingBlocker = true;
                break;
            }
        }
        foreach ($bottlenecks as $bn) {
            $tLower = strtolower((string) ($bn['title'] ?? ''));
            if (str_contains($tLower, 'stp') || str_contains($tLower, 'down') || str_contains($tLower, 'vlan')) {
                $hasForwardingBlocker = true;
                break;
            }
        }

        $srcPortId = (int) ($source['port_id'] ?? 0);
        $dstPortId = (int) ($destination['port_id'] ?? 0);
        $srcPortUp = $srcPortId === 0 || strtolower((string) ($portInfo[$srcPortId]['ifOperStatus'] ?? 'up')) === 'up';
        $dstPortUp = $dstPortId === 0 || strtolower((string) ($portInfo[$dstPortId]['ifOperStatus'] ?? 'up')) === 'up';
        $sameSwitchStpOk = ($srcPortId > 0 && strtolower((string) ($stpByPort[$srcPortId] ?? '')) === 'forwarding')
            && ($dstPortId > 0 && strtolower((string) ($stpByPort[$dstPortId] ?? '')) === 'forwarding');
        $sameSwitchVlanOk = $srcVlan !== null && $dstVlan !== null && $srcVlan === $dstVlan;

        if (empty($pathResult['found'])) {
            $verification = 'no_path_found';
            $verificationLabel = 'No continuous LLDP/CDP path found between switches';
            $bottlenecks[] = [
                'severity' => 'warning',
                'title' => 'Disjoint L2 topology between source and destination switches',
                'detail' => 'Both endpoints were located, but no continuous active LLDP/CDP link chain connects their switches in LibreNMS. Traffic may traverse an unmanaged switch, WAN/MPLS tunnel, or firewall without LLDP.',
            ];
        } elseif ($crossVlan) {
            $verification = 'cross_vlan_l3';
            $verificationLabel = 'Layer 3 routed boundary (cross-VLAN — end-to-end L2 trace stops at SVI/router)';
        } elseif ($hasForwardingBlocker || ! $srcPortUp || ! $dstPortUp) {
            $verification = 'blocked_inconsistent';
            $verificationLabel = 'Blocked / inconsistent forwarding path (STP, VLAN, or operational interface state prevents forwarding)';
        } elseif (! empty($pathResult['same_device'])) {
            if ($sameSwitchVlanOk && $sameSwitchStpOk && ! empty($destination['mac'])) {
                $verification = 'validated_l2';
                $verificationLabel = 'Validated local L2 path (same switch · MAC, VLAN & STP forwarding confirmed)';
            } else {
                $verification = 'partially_validated';
                $verificationLabel = 'Partially validated local L2 path (same switch — STP or VLAN telemetry incomplete)';
            }
        } elseif (! empty($pathResult['fdb_validated']) && ! empty($pathResult['stp_validated']) && ! empty($destination['mac'])) {
            $verification = 'validated_l2';
            $verificationLabel = 'Validated L2 forwarding path (Destination MAC FDB + VLAN + STP forwarding + operational links confirmed)';
        } elseif (! empty($pathResult['any_fdb_confirmed']) || ! empty($pathResult['stp_validated'])) {
            $verification = 'partially_validated';
            $verificationLabel = 'Partially validated L2 path (partial FDB/STP evidence; not all transit hops confirmed)';
        } else {
            $verification = 'inferred_lldp';
            $verificationLabel = 'Inferred LLDP/CDP topology path (topology only — FDB & STP forwarding not confirmed)';
        }

        return [
            'ok' => true,
            'source_query' => $source['query'] ?? '',
            'dest_query' => $destination['query'] ?? '',
            'source' => $source,
            'destination' => $destination,
            'verification' => $verification,
            'verification_label' => $verificationLabel,
            'same_switch' => ! empty($pathResult['same_device']),
            'cross_vlan' => $crossVlan,
            'hops' => $hops,
            'bottlenecks' => $bottlenecks,
        ];
    }

    /**
     * Build one enriched switch/port hop and record any detected bottleneck/anomaly.
     *
     * @param array<string, mixed> $portRow
     * @param array{lag_name:string, total_members:int, up_members:int, speed_bps:float}|null $lag
     * @param array<int, int> $portVlans
     * @param array<int, array{severity:string, title:string, detail:string}> $bottlenecks
     * @return array<string, mixed>
     */
    private static function buildPortHop(
        int $step,
        string $role,
        int $deviceId,
        string $hostname,
        int $portId,
        array $portRow,
        ?array $lag,
        ?string $stpState,
        ?string $nacStatus,
        ?string $nacUser,
        ?float $opticsDbm,
        ?int $expectedVlan,
        array $portVlans,
        array &$bottlenecks,
        int $parallelCount = 0,
        bool $fdbConfirmed = false,
    ): array {
        $ifName = (string) ($portRow['ifName'] ?? ($lag['lag_name'] ?? ''));
        $displayPort = $lag !== null ? $lag['lag_name'] : $ifName;
        $oper = strtolower((string) ($portRow['ifOperStatus'] ?? 'up'));
        $speed = (float) ($portRow['ifSpeed'] ?? ($lag['speed_bps'] ?? 0));
        $inBps = (float) ($portRow['ifInOctets_rate'] ?? 0) * 8.0;
        $outBps = (float) ($portRow['ifOutOctets_rate'] ?? 0) * 8.0;
        $utilPct = $speed > 0 ? round((max($inBps, $outBps) / $speed) * 100.0, 1) : 0.0;
        $errDiscards = (int) ($portRow['err_discards'] ?? 0);

        $status = 'ok';
        $statusLabel = 'Up';
        $notes = [];

        if ($speed > 0) {
            $notes[] = self::formatSpeed($speed);
        }
        if ($parallelCount > 1 && $lag === null) {
            $notes[] = $parallelCount.' parallel links';
        }
        if ($fdbConfirmed) {
            $notes[] = 'FDB verified';
        }
        if ($nacStatus !== null) {
            $notes[] = 'NAC: '.$nacStatus.($nacUser ? ' ('.$nacUser.')' : '');
            if (preg_match('/fail|reject|unauth/i', $nacStatus)) {
                $status = 'critical';
                $statusLabel = 'NAC Failed';
                $bottlenecks[] = [
                    'severity' => 'critical',
                    'title' => "802.1X / NAC authentication failure on {$hostname} {$displayPort}",
                    'detail' => "Port NAC status is \"{$nacStatus}\" — endpoint may be quarantined or blocked.",
                ];
            }
        }

        if ($oper !== 'up' && $portId > 0) {
            $status = 'critical';
            $statusLabel = 'Down';
            $bottlenecks[] = [
                'severity' => 'critical',
                'title' => "Interface down on {$hostname} — {$displayPort}",
                'detail' => 'Operational link status is '.strtoupper($oper).'.',
            ];
        }

        if ($lag !== null && $lag['total_members'] > 0 && $lag['up_members'] < $lag['total_members']) {
            $downMembers = $lag['total_members'] - $lag['up_members'];
            $status = $lag['up_members'] === 0 ? 'critical' : ($status === 'critical' ? 'critical' : 'degraded');
            $statusLabel = $lag['up_members'] === 0 ? 'Down' : 'Degraded';
            $msg = sprintf('%d of %d LACP links unavailable', $downMembers, $lag['total_members']);
            $notes[] = $msg;
            $bottlenecks[] = [
                'severity' => $lag['up_members'] === 0 ? 'critical' : 'warning',
                'title' => "Reduced redundancy and bandwidth on {$hostname} {$lag['lag_name']}",
                'detail' => $msg.' ('.$lag['up_members'].'/'.$lag['total_members'].' bundle members up).',
            ];
        }

        if ($stpState !== null) {
            $stpLower = strtolower($stpState);
            $notes[] = 'STP: '.ucfirst($stpLower);
            if (in_array($stpLower, ['blocking', 'discarding', 'broken', 'disabled'], true)) {
                $status = 'critical';
                $statusLabel = 'STP Blocked';
                $bottlenecks[] = [
                    'severity' => 'critical',
                    'title' => "STP {$stpLower} on {$hostname} {$displayPort}",
                    'detail' => "Spanning Tree is not forwarding traffic on {$displayPort} (state: {$stpLower}).",
                ];
            }
        }

        if ($errDiscards > 0) {
            if ($status === 'ok') {
                $status = 'degraded';
                $statusLabel = 'Degraded';
            }
            $notes[] = $errDiscards.' err/discards';
            $bottlenecks[] = [
                'severity' => 'warning',
                'title' => "Interface errors/discards on {$hostname} {$displayPort}",
                'detail' => "{$errDiscards} error/discard counter increments in the latest poll interval (check cabling/SFP/duplex).",
            ];
        }

        if ($utilPct >= 80.0) {
            if ($status === 'ok') {
                $status = 'degraded';
                $statusLabel = 'Saturated';
            }
            $notes[] = $utilPct.'% util';
            $bottlenecks[] = [
                'severity' => 'warning',
                'title' => "High link utilization ({$utilPct}%) on {$hostname} {$displayPort}",
                'detail' => 'Link saturation may introduce queuing latency or packet drops.',
            ];
        } elseif ($utilPct > 0) {
            $notes[] = $utilPct.'% util';
        }

        if ($opticsDbm !== null) {
            $notes[] = sprintf('RX %.1f dBm', $opticsDbm);
            if ($opticsDbm <= -18.0 && $opticsDbm > -40.0) {
                if ($status === 'ok') {
                    $status = 'degraded';
                    $statusLabel = 'Low RX';
                }
                $bottlenecks[] = [
                    'severity' => 'warning',
                    'title' => "Low optical RX power ({$opticsDbm} dBm) on {$hostname} {$displayPort}",
                    'detail' => 'Fiber attenuation or failing SFP transceiver detected.',
                ];
            }
        }

        if ($role === 'transit_trunk' && $expectedVlan !== null && $portVlans !== [] && ! in_array($expectedVlan, $portVlans, true)) {
            if ($status === 'ok') {
                $status = 'degraded';
                $statusLabel = 'VLAN Missing';
            }
            $bottlenecks[] = [
                'severity' => 'warning',
                'title' => "VLAN {$expectedVlan} not observed on trunk {$hostname} {$displayPort}",
                'detail' => "LibreNMS ports_vlans does not list VLAN {$expectedVlan} as allowed on this inter-switch link.",
            ];
        }

        return [
            'step' => $step,
            'role' => $role,
            'title' => $hostname.($displayPort !== '' ? ' — '.$displayPort : ''),
            'subtitle' => implode(' · ', $notes),
            'status' => $status,
            'status_label' => $statusLabel,
            'device_id' => $deviceId,
            'port_id' => $portId > 0 ? $portId : null,
            'metrics' => [
                'speed_bps' => $speed,
                'util_pct' => $utilPct,
                'err_discards' => $errDiscards,
                'optics_dbm' => $opticsDbm,
                'stp_state' => $stpState,
            ],
        ];
    }

    /**
     * Pure endpoint disambiguator (unit-testable, 4.2).
     * Never silently picks `$candidates[0]` when multiple credible endpoints match across
     * different sites, VRFs, or MAC addresses (e.g. overlapping industrial OT IPs).
     *
     * @param array<int, array<string, mixed>> $candidates
     * @return array{ambiguous:bool, selected:?array<string, mixed>, candidates:array<int, array<string, mixed>>}
     */
    public static function disambiguateCandidates(
        array $candidates,
        ?int $selectedDeviceId = null,
        ?int $selectedPortId = null,
        ?string $selectedMac = null,
    ): array {
        if ($candidates === []) {
            return ['ambiguous' => false, 'selected' => null, 'candidates' => []];
        }

        if ($selectedDeviceId !== null && $selectedDeviceId > 0) {
            $normSelMac = $selectedMac !== null ? EndpointFinderService::normalizeMac($selectedMac) : null;
            foreach ($candidates as $c) {
                $devOk = (int) ($c['device_id'] ?? 0) === $selectedDeviceId;
                $portOk = $selectedPortId === null || $selectedPortId <= 0 || (int) ($c['port_id'] ?? 0) === $selectedPortId;
                $macOk = $normSelMac === null || EndpointFinderService::normalizeMac((string) ($c['mac'] ?? '')) === $normSelMac;
                if ($devOk && $portOk && $macOk) {
                    return ['ambiguous' => false, 'selected' => $c, 'candidates' => [$c]];
                }
            }
        }

        $distinct = [];
        foreach ($candidates as $c) {
            $locId = (int) ($c['location_id'] ?? 0);
            $vrf = strtolower(trim((string) ($c['vrf'] ?? '')));
            $mac = EndpointFinderService::normalizeMac((string) ($c['mac'] ?? '')) ?? '';
            $key = $locId.'|'.$vrf.'|'.$mac;
            if (! isset($distinct[$key])) {
                $distinct[$key] = $c;
            }
        }

        $uniqueList = array_values($distinct);
        if (count($uniqueList) > 1) {
            return [
                'ambiguous' => true,
                'selected' => null,
                'candidates' => array_slice($uniqueList, 0, 12),
            ];
        }

        return [
            'ambiguous' => false,
            'selected' => $uniqueList[0],
            'candidates' => $uniqueList,
        ];
    }

    /**
     * @param array<int, int>|null $allowedLocs
     * @param array<int, int>|null $allowedDevs
     * @param array<string, mixed> $filters
     * @return array{ambiguous:bool, selected:?array<string, mixed>, candidates:array<int, array<string, mixed>>}
     */
    private function resolveEndpointCandidates(string $query, ?array $allowedLocs, ?array $allowedDevs, array $filters, string $rolePrefix): array
    {
        $ep = $this->endpointFinder->find($query, $allowedLocs, $allowedDevs, $filters);
        $rawResults = (array) ($ep['results'] ?? []);

        if ($rawResults !== []) {
            $enriched = [];
            foreach ($rawResults as $r) {
                $r['query'] = $query;
                $r['mac_norm'] = EndpointFinderService::normalizeMac((string) ($r['mac'] ?? ''));
                $r['label'] = trim((string) (($r['ip'] ?? '') ?: ($r['mac'] ?? '') ?: $query));
                $enriched[] = $r;
            }

            $selDev = isset($filters[$rolePrefix.'_device_id']) && is_numeric($filters[$rolePrefix.'_device_id'])
                ? (int) $filters[$rolePrefix.'_device_id'] : null;
            $selPort = isset($filters[$rolePrefix.'_port_id']) && is_numeric($filters[$rolePrefix.'_port_id'])
                ? (int) $filters[$rolePrefix.'_port_id'] : null;
            $selMac = isset($filters[$rolePrefix.'_mac']) && is_string($filters[$rolePrefix.'_mac']) && trim($filters[$rolePrefix.'_mac']) !== ''
                ? trim($filters[$rolePrefix.'_mac']) : null;

            return self::disambiguateCandidates($enriched, $selDev, $selPort, $selMac);
        }

        // Fallback: resolve directly as a LibreNMS device hostname or IP
        try {
            $dq = DB::table('devices as d')
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->where('d.disabled', 0)
                ->where(static function ($w) use ($query): void {
                    $w->where('d.hostname', $query)
                        ->orWhere('d.sysName', $query)
                        ->orWhere('d.ip', $query)
                        ->orWhere('d.hostname', 'like', $query.'%');
                });
            if ($allowedLocs !== null) {
                $dq->whereIn('d.location_id', $allowedLocs);
            }
            if ($allowedDevs !== null) {
                $dq->whereIn('d.device_id', $allowedDevs);
            }
            if (! empty($filters['location_id'])) {
                $dq->where('d.location_id', (int) $filters['location_id']);
            }
            $dev = $dq->first(['d.device_id', 'd.hostname', 'd.ip', 'd.location_id', 'l.location as site_name', 'd.status']);
            if ($dev !== null) {
                $sel = [
                    'query' => $query,
                    'label' => (string) $dev->hostname,
                    'ip' => (string) ($dev->ip ?? $dev->hostname),
                    'mac' => null,
                    'mac_norm' => null,
                    'vendor' => null,
                    'vrf' => null,
                    'site' => (string) ($dev->site_name ?? 'Unassigned'),
                    'location_id' => (int) ($dev->location_id ?? 0),
                    'switch' => (string) $dev->hostname,
                    'device_id' => (int) $dev->device_id,
                    'interface' => '',
                    'port_id' => 0,
                    'vlan' => null,
                    'nac_status' => null,
                    'nac_user' => null,
                    'port_status' => ((int) ($dev->status ?? 0)) === 1 ? 'Up' : 'Down',
                ];

                return ['ambiguous' => false, 'selected' => $sel, 'candidates' => [$sel]];
            }
        } catch (Throwable) {
            // Non-fatal
        }

        return ['ambiguous' => false, 'selected' => null, 'candidates' => []];
    }

    /** @param array<int, int> $locIds @param array<int, int>|null $allowedDevs @return array<int, array<string, mixed>> */
    private function loadCandidateLinks(array $locIds, ?array $allowedDevs): array
    {
        try {
            if (! Schema::hasTable('links')) {
                return [];
            }
            $q = DB::table('links as lk')
                ->join('devices as ld', 'ld.device_id', '=', 'lk.local_device_id')
                ->join('devices as rd', 'rd.device_id', '=', 'lk.remote_device_id')
                ->where('lk.active', 1)
                ->where('ld.disabled', 0)
                ->where('rd.disabled', 0)
                ->where('lk.remote_device_id', '>', 0);

            if ($locIds !== []) {
                $q->where(static function ($w) use ($locIds): void {
                    $w->whereIn('ld.location_id', $locIds)->orWhereIn('rd.location_id', $locIds);
                });
            }
            if ($allowedDevs !== null) {
                $q->whereIn('lk.local_device_id', $allowedDevs)->whereIn('lk.remote_device_id', $allowedDevs);
            }

            return $q->limit(2500)
                ->get(['lk.local_device_id', 'lk.local_port_id', 'lk.remote_device_id', 'lk.remote_port_id'])
                ->map(static fn ($r): array => (array) $r)
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Load FDB egress ports keyed by normalized MAC address so source and destination MACs
     * are NEVER mixed together (4.1).
     *
     * @param array<int, string> $macNorms
     * @param array<int, int>|null $allowedDevs
     * @return array<string, array<int, array<int, int>>> [mac_norm => [device_id => [port_id, ...]]]
     */
    private function loadFdbPortsByMac(array $macNorms, ?array $allowedDevs): array
    {
        if ($macNorms === [] || ! Schema::hasTable('ports_fdb')) {
            return [];
        }
        try {
            $variants = [];
            foreach ($macNorms as $m) {
                $variants = array_merge($variants, EndpointFinderService::macVariants($m));
            }
            $q = DB::table('ports_fdb')->whereIn('mac_address', array_values(array_unique($variants)));
            if ($allowedDevs !== null) {
                $q->whereIn('device_id', $allowedDevs === [] ? [-1] : $allowedDevs);
            }
            $out = [];
            foreach ($q->limit(500)->get(['mac_address', 'device_id', 'port_id']) as $r) {
                $norm = EndpointFinderService::normalizeMac((string) ($r->mac_address ?? ''));
                if ($norm === null) {
                    continue;
                }
                $out[$norm][(int) $r->device_id][] = (int) $r->port_id;
            }

            return $out;
        } catch (Throwable) {
            return [];
        }
    }

    /** @param array<int, int> $deviceIds @return array<int, array<string, mixed>> */
    private function loadDevicesById(array $deviceIds): array
    {
        if ($deviceIds === []) {
            return [];
        }
        try {
            $out = [];
            foreach (DB::table('devices')->whereIn('device_id', $deviceIds)->get(['device_id', 'hostname', 'status', 'os', 'type']) as $d) {
                $out[(int) $d->device_id] = (array) $d;
            }

            return $out;
        } catch (Throwable) {
            return [];
        }
    }

    /** @param array<int, int> $portIds @return array<int, array<string, mixed>> */
    private function loadPortsById(array $portIds): array
    {
        if ($portIds === []) {
            return [];
        }
        try {
            $out = [];
            $rows = DB::table('ports as p')
                ->leftJoin('ports_statistics as ps', 'ps.port_id', '=', 'p.port_id')
                ->whereIn('p.port_id', $portIds)
                ->selectRaw(
                    'p.port_id, p.device_id, p.ifName, p.ifAlias, p.ifOperStatus, p.ifSpeed, p.ifType, '
                    .'p.ifInOctets_rate, p.ifOutOctets_rate, '
                    .'(COALESCE(p.ifInErrors_delta,0) + COALESCE(p.ifOutErrors_delta,0) + COALESCE(ps.ifInDiscards_delta,0) + COALESCE(ps.ifOutDiscards_delta,0)) as err_discards'
                )
                ->get();
            foreach ($rows as $r) {
                $out[(int) $r->port_id] = (array) $r;
            }

            return $out;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Resolve LACP / LAG bundle parent & member up/down health via LibreNMS `ports_stack`.
     *
     * @param array<int, int> $portIds
     * @return array<int, array{lag_name:string, total_members:int, up_members:int, speed_bps:float}>
     */
    private function loadLagHealthForPorts(array $portIds): array
    {
        if ($portIds === []) {
            return [];
        }
        try {
            if (! Schema::hasTable('ports_stack')) {
                return [];
            }

            // Find LAG parent port_id for any physical member port in $portIds
            $parents = DB::table('ports_stack as ps')
                ->join('ports as hp', 'hp.port_id', '=', 'ps.high_port_id')
                ->whereIn('ps.low_port_id', $portIds)
                ->where('hp.ifType', 'ieee8023adLag')
                ->get(['ps.low_port_id', 'ps.high_port_id', 'hp.ifName as lag_name', 'hp.ifSpeed as lag_speed']);

            $lagByChild = [];
            $lagIds = [];
            foreach ($parents as $p) {
                $lagId = (int) $p->high_port_id;
                $lagByChild[(int) $p->low_port_id] = [
                    'lag_id' => $lagId,
                    'lag_name' => (string) $p->lag_name,
                    'speed_bps' => (float) ($p->lag_speed ?? 0),
                ];
                $lagIds[$lagId] = $lagId;
            }
            if ($lagIds === []) {
                return [];
            }

            $members = DB::table('ports_stack as ps')
                ->join('ports as lp', 'lp.port_id', '=', 'ps.low_port_id')
                ->whereIn('ps.high_port_id', array_values($lagIds))
                ->where('lp.deleted', 0)
                ->get(['ps.high_port_id', 'lp.ifOperStatus']);

            $counts = [];
            foreach ($members as $m) {
                $lid = (int) $m->high_port_id;
                if (! isset($counts[$lid])) {
                    $counts[$lid] = ['total' => 0, 'up' => 0];
                }
                $counts[$lid]['total']++;
                if (strtolower((string) ($m->ifOperStatus ?? '')) === 'up') {
                    $counts[$lid]['up']++;
                }
            }

            $out = [];
            foreach ($lagByChild as $childPortId => $info) {
                $lid = $info['lag_id'];
                $out[$childPortId] = [
                    'lag_name' => $info['lag_name'],
                    'total_members' => $counts[$lid]['total'] ?? 0,
                    'up_members' => $counts[$lid]['up'] ?? 0,
                    'speed_bps' => $info['speed_bps'],
                ];
            }

            return $out;
        } catch (Throwable) {
            return [];
        }
    }

    /** @param array<int, int> $portIds @return array<int, string> */
    private function loadStpStates(array $portIds): array
    {
        if ($portIds === [] || ! Schema::hasTable('ports_stp')) {
            return [];
        }
        try {
            $out = [];
            foreach (DB::table('ports_stp')->whereIn('port_id', $portIds)->get(['port_id', 'state']) as $r) {
                if (! empty($r->state)) {
                    $out[(int) $r->port_id] = (string) $r->state;
                }
            }

            return $out;
        } catch (Throwable) {
            return [];
        }
    }

    /** @param array<int, int> $portIds @return array<int, array<int, int>> */
    private function loadPortVlans(array $portIds): array
    {
        if ($portIds === [] || ! Schema::hasTable('ports_vlans')) {
            return [];
        }
        try {
            $out = [];
            foreach (DB::table('ports_vlans')->whereIn('port_id', $portIds)->get(['port_id', 'vlan']) as $r) {
                $out[(int) $r->port_id][] = (int) $r->vlan;
            }

            return $out;
        } catch (Throwable) {
            return [];
        }
    }

    /** @param array<int, int> $deviceIds @return array<int, array<string, float>> */
    private function loadOpticsForDevices(array $deviceIds): array
    {
        if ($deviceIds === []) {
            return [];
        }
        try {
            $out = [];
            $rows = DB::table('sensors')
                ->whereIn('device_id', $deviceIds)
                ->where('sensor_class', 'dbm')
                ->get(['device_id', 'sensor_descr', 'sensor_current']);
            foreach ($rows as $r) {
                $descr = strtolower((string) ($r->sensor_descr ?? ''));
                if ($descr !== '' && is_numeric($r->sensor_current)) {
                    $out[(int) $r->device_id][$descr] = (float) $r->sensor_current;
                }
            }

            return $out;
        } catch (Throwable) {
            return [];
        }
    }

    /** @param array<string, float> $devOptics */
    private static function matchOptics(array $devOptics, string $ifName): ?float
    {
        if ($devOptics === [] || trim($ifName) === '') {
            return null;
        }
        $needle = strtolower(trim($ifName));
        foreach ($devOptics as $descr => $val) {
            if (str_contains($descr, $needle) && (str_contains($descr, 'rx') || str_contains($descr, 'receive') || ! str_contains($descr, 'tx'))) {
                return $val;
            }
        }

        return null;
    }

    private static function extractVlanId(mixed $vlan): ?int
    {
        if ($vlan === null || $vlan === '') {
            return null;
        }
        if (preg_match('/^(\d+)/', trim((string) $vlan), $m)) {
            return (int) $m[1];
        }

        return null;
    }

    private static function formatSpeed(float $bps): string
    {
        if ($bps >= 1e9) {
            $g = $bps / 1e9;

            return (fmod($g, 1.0) === 0.0 ? (string) (int) $g : number_format($g, 1)).' Gbps';
        }
        if ($bps >= 1e6) {
            return round($bps / 1e6).' Mbps';
        }

        return round($bps / 1e3).' kbps';
    }
}

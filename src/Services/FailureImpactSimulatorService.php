<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Network Failure Impact & Blast-Radius Simulator.
 *
 * Allows engineers (and Semaphore deployment planning) to select any device, uplink, or LAG member
 * and preview potential downstream impact before maintenance or during troubleshooting:
 *  - Redundant failover (e.g. Core switch 1 -> 0 isolated switches)
 *  - Downstream isolation (e.g. Distribution switch 2 -> 12 isolated switches)
 *  - Reduced capacity (e.g. LAG 10 member 1 -> 50% capacity loss, 0 isolated switches)
 *  - Endpoint blast radius (e.g. Production uplink -> 342 potentially affected endpoints)
 *
 * Always reports explicit topology completeness & confidence caveats rather than presenting
 * incomplete discovery as guaranteed blast-radius truth.
 */
final class FailureImpactSimulatorService
{
    private const ROOT_ROLES = ['external', 'firewall', 'firewall_ha', 'router'];
    private const INFRA_SWITCH_ROLES = ['core', 'distribution', 'access', 'industrial', 'stack'];

    /**
     * List selectable devices and links from a site topology graph for UI dropdowns & Semaphore prechecks.
     *
     * @param array<string, mixed> $graph
     * @return array{
     *   devices: array<int, array{id:string, device_id:?int, label:string, role:string}>,
     *   links: array<int, array{id:string, label:string, is_lag_member:bool, status:string}>
     * }
     */
    public static function listSimulatableTargets(array $graph): array
    {
        $nodes = array_values((array) ($graph['nodes'] ?? []));
        $edges = array_values((array) ($graph['edges'] ?? []));
        $nodeLabelById = [];

        $devices = [];
        foreach ($nodes as $n) {
            $id = (string) ($n['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $lbl = (string) ($n['label'] ?? $n['hostname'] ?? $id);
            $nodeLabelById[$id] = $lbl;
            $devices[] = [
                'id' => $id,
                'device_id' => isset($n['device_id']) && $n['device_id'] !== null ? (int) $n['device_id'] : null,
                'label' => $lbl,
                'role' => (string) ($n['role'] ?? 'access'),
            ];
        }

        $links = [];
        foreach ($edges as $idx => $e) {
            $u = (string) ($e['source'] ?? '');
            $v = (string) ($e['target'] ?? '');
            $uLbl = $nodeLabelById[$u] ?? $u;
            $vLbl = $nodeLabelById[$v] ?? $v;
            $sp = implode(',', (array) ($e['source_ports'] ?? []));
            $tp = implode(',', (array) ($e['target_ports'] ?? []));
            $isLagMember = ((int) ($e['lag_member_count'] ?? 1) > 1) || ((int) ($e['link_count'] ?? 1) > 1);
            $suffix = $sp !== '' ? " ({$sp}".($tp !== '' ? " ↔ {$tp}" : '').')' : '';
            $links[] = [
                'id' => 'e:'.$idx,
                'label' => "{$uLbl} ↔ {$vLbl}{$suffix}",
                'is_lag_member' => $isLagMember,
                'status' => (string) ($e['status'] ?? 'up'),
            ];
        }

        return ['devices' => $devices, 'links' => $links];
    }

    /**
     * Run a pure, deterministic failure impact simulation on a site topology graph (unit-testable).
     *
     * @param array<string, mixed> $graph SiteLldpTopologyService graph (`nodes`, `edges`, `ambiguous_attachments`, ...)
     * @param 'device'|'link' $targetType
     * @param string $targetId Device node ID (`d:12`, `12`, or hostname) or edge selector (`e:0`, `pairKey`, or `port_id`)
     * @param array{
     *   endpoints_by_device?: array<int, int>,
     *   endpoints_by_port?: array<int, int>,
     *   monitored_total?: int
     * } $telemetryContext
     * @return array<string, mixed>
     */
    public static function simulate(
        array $graph,
        string $targetType,
        string $targetId,
        array $telemetryContext = [],
    ): array {
        $nodes = array_values((array) ($graph['nodes'] ?? []));
        $edges = array_values((array) ($graph['edges'] ?? []));
        $ambiguousCount = count((array) ($graph['ambiguous_attachments'] ?? []));

        $nodeById = [];
        foreach ($nodes as $n) {
            $id = (string) ($n['id'] ?? '');
            if ($id !== '') {
                $nodeById[$id] = $n;
            }
        }

        $confidence = self::assessTopologyConfidence($nodes, $edges, $ambiguousCount, $telemetryContext);

        // Identify active (currently UP) edges and root gateway/core anchors
        $activeEdgeIndices = [];
        foreach ($edges as $idx => $e) {
            $u = (string) ($e['source'] ?? '');
            $v = (string) ($e['target'] ?? '');
            if ($u === '' || $v === '' || $u === $v || ! isset($nodeById[$u], $nodeById[$v])) {
                continue;
            }
            if (strtolower((string) ($e['status'] ?? 'up')) === 'down') {
                continue;
            }
            $activeEdgeIndices[] = $idx;
        }

        // Resolve target device or target link/LAG member
        $removedNodeId = null;
        $removedEdgeIdx = null;
        $targetLabel = $targetId;
        $reducedLagMemberOnly = false;
        $lagBeforeMembers = 1;
        $lagAfterMembers = 0;
        $lagBeforeBps = 0.0;
        $lagAfterBps = 0.0;

        if ($targetType === 'device') {
            foreach ($nodeById as $nid => $n) {
                if (
                    $nid === $targetId
                    || (isset($n['device_id']) && (string) $n['device_id'] === $targetId)
                    || strcasecmp((string) ($n['hostname'] ?? ''), $targetId) === 0
                    || strcasecmp((string) ($n['label'] ?? ''), $targetId) === 0
                ) {
                    $removedNodeId = $nid;
                    $targetLabel = (string) ($n['label'] ?? $n['hostname'] ?? $nid);
                    break;
                }
            }
            if ($removedNodeId === null) {
                return ['ok' => false, 'error' => "Device '{$targetId}' not found in site topology.", 'topology_confidence' => $confidence];
            }
        } else {
            // Link or LAG member target
            foreach ($edges as $idx => $e) {
                $u = (string) ($e['source'] ?? '');
                $v = (string) ($e['target'] ?? '');
                $pk = strcmp($u, $v) <= 0 ? ($u.'|'.$v) : ($v.'|'.$u);
                $pid = isset($e['port_id']) ? (string) $e['port_id'] : '';
                if ($targetId === ('e:'.$idx) || $targetId === $pk || ($pid !== '' && $targetId === $pid)) {
                    $removedEdgeIdx = $idx;
                    $uLbl = (string) ($nodeById[$u]['label'] ?? $u);
                    $vLbl = (string) ($nodeById[$v]['label'] ?? $v);
                    $sp = implode(',', (array) ($e['source_ports'] ?? []));
                    $targetLabel = "{$uLbl} ↔ {$vLbl}".($sp !== '' ? " ({$sp})" : '');
                    break;
                }
            }
            if ($removedEdgeIdx === null) {
                return ['ok' => false, 'error' => "Link '{$targetId}' not found in site topology.", 'topology_confidence' => $confidence];
            }

            // Check if the target is a single member of a multi-member LAG (logical or parallel physical cables!)
            $te = $edges[$removedEdgeIdx];
            $teU = (string) ($te['source'] ?? '');
            $teV = (string) ($te['target'] ?? '');
            $tePairKey = strcmp($teU, $teV) <= 0 ? ($teU.'|'.$teV) : ($teV.'|'.$teU);

            $activeParallelCount = 0;
            $totalParallelBps = 0.0;
            foreach ($activeEdgeIndices as $aIdx) {
                $ae = $edges[$aIdx];
                $au = (string) ($ae['source'] ?? '');
                $av = (string) ($ae['target'] ?? '');
                $apk = strcmp($au, $av) <= 0 ? ($au.'|'.$av) : ($av.'|'.$au);
                if ($apk === $tePairKey) {
                    $activeParallelCount += max(1, (int) ($ae['link_count'] ?? 1));
                    $totalParallelBps += (float) ($ae['speed_bps'] ?? 0);
                }
            }

            $edgeLinkCount = max(1, (int) ($te['link_count'] ?? 1));
            $isLogicalLag = $edgeLinkCount > 1;
            $isPhysicalLagMember = $activeParallelCount > 1 && $edgeLinkCount === 1;

            if ($isLogicalLag || $isPhysicalLagMember) {
                $reducedLagMemberOnly = true;
                $lagBeforeMembers = $activeParallelCount;
                $lagAfterMembers = $activeParallelCount - 1;
                $memberBps = $isLogicalLag
                    ? (((float) ($te['speed_bps'] ?? 0)) / max(1, $edgeLinkCount))
                    : (float) ($te['speed_bps'] ?? 0);
                $lagBeforeBps = $totalParallelBps;
                $lagAfterBps = max(0.0, $totalParallelBps - $memberBps);
            }
        }

        // Determine root gateway / upstream anchors (excluding the failed node itself if there are peer roots)
        $roots = self::selectRootAnchors($nodeById, $edges, $activeEdgeIndices);
        $baselineReachable = self::bfsReachable($roots, $nodeById, $edges, $activeEdgeIndices, null, null);

        $postRoots = array_values(array_filter($roots, static fn (string $r): bool => $r !== $removedNodeId));
        if ($postRoots === [] && $removedNodeId !== null) {
            // Failed the ONLY gateway/root in the site -> everything downstream loses upstream connectivity!
            $postReachable = [];
        } else {
            // If simulating 1 member of a logical multi-link edge (`link_count >= 2`), the pair stays connected at reduced capacity
            $skipEdgeIdx = ($removedEdgeIdx !== null && ! ($reducedLagMemberOnly && max(1, (int) ($edges[$removedEdgeIdx]['link_count'] ?? 1)) > 1))
                ? $removedEdgeIdx
                : null;
            $postReachable = self::bfsReachable($postRoots, $nodeById, $edges, $activeEdgeIndices, $removedNodeId, $skipEdgeIdx);
        }

        // Compute newly isolated devices (reachable before failure, unreachable after failure, excluding the failed target itself)
        $isolatedDevices = [];
        $isolatedSwitches = 0;
        $isolatedEndpointsDirect = 0;
        $fdbEndpointsByDev = (array) ($telemetryContext['endpoints_by_device'] ?? []);
        $fdbEndpointsByPort = (array) ($telemetryContext['endpoints_by_port'] ?? []);
        $fdbEstimatedEndpoints = 0;

        foreach (array_keys($baselineReachable) as $nid) {
            if ($nid === $removedNodeId || isset($postReachable[$nid])) {
                continue;
            }
            $n = $nodeById[$nid];
            $role = (string) ($n['role'] ?? 'access');
            $devId = isset($n['device_id']) && $n['device_id'] !== null ? (int) $n['device_id'] : null;
            $isSwitch = in_array($role, self::INFRA_SWITCH_ROLES, true);
            if ($isSwitch) {
                $isolatedSwitches++;
            } elseif (! in_array($role, self::ROOT_ROLES, true)) {
                $isolatedEndpointsDirect++;
            }
            if ($devId !== null && isset($fdbEndpointsByDev[$devId])) {
                $fdbEstimatedEndpoints += max(0, (int) $fdbEndpointsByDev[$devId]);
            }
            $isolatedDevices[] = [
                'id' => $nid,
                'device_id' => $devId,
                'hostname' => (string) ($n['hostname'] ?? $n['label'] ?? $nid),
                'label' => (string) ($n['label'] ?? $n['hostname'] ?? $nid),
                'role' => $role,
                'is_switch' => $isSwitch,
                'fdb_endpoints' => $devId !== null ? (int) ($fdbEndpointsByDev[$devId] ?? 0) : 0,
            ];
        }

        // Also count endpoints directly learned on the failed device or failed access/uplink port itself
        if ($removedNodeId !== null) {
            $rDevId = isset($nodeById[$removedNodeId]['device_id']) ? (int) $nodeById[$removedNodeId]['device_id'] : 0;
            if ($rDevId > 0 && isset($fdbEndpointsByDev[$rDevId])) {
                $fdbEstimatedEndpoints += max(0, (int) $fdbEndpointsByDev[$rDevId]);
            }
        } elseif ($removedEdgeIdx !== null && ! $reducedLagMemberOnly) {
            $rPortId = (int) ($edges[$removedEdgeIdx]['port_id'] ?? 0);
            if ($rPortId > 0 && isset($fdbEndpointsByPort[$rPortId]) && $fdbEstimatedEndpoints === 0) {
                $fdbEstimatedEndpoints += max(0, (int) $fdbEndpointsByPort[$rPortId]);
            }
        }

        $potentiallyAffectedEndpoints = max($fdbEstimatedEndpoints, $isolatedEndpointsDirect);
        $totalIsolated = count($isolatedDevices);

        // Classify impact type, headline & severity
        $capacityLossPct = 0.0;
        if ($reducedLagMemberOnly && $totalIsolated === 0) {
            $impactType = 'reduced_capacity';
            $capacityLossPct = $lagBeforeMembers > 0 ? round((1 / $lagBeforeMembers) * 100, 1) : 50.0;
            $headline = sprintf('Reduced capacity (%d/%d LAG members remaining · -%s%% capacity)', $lagAfterMembers, $lagBeforeMembers, $capacityLossPct);
            $severity = $lagAfterMembers <= 1 ? 'medium' : 'low';
        } elseif ($totalIsolated === 0 && $potentiallyAffectedEndpoints === 0) {
            $impactType = 'redundant_failover';
            $headline = '0 isolated switches (alternate redundant path absorbs traffic)';
            $severity = 'low';
        } elseif ($totalIsolated === 0 && $potentiallyAffectedEndpoints > 0) {
            $impactType = 'endpoint_impact';
            $headline = sprintf('0 isolated switches · %d potentially affected endpoint%s', $potentiallyAffectedEndpoints, $potentiallyAffectedEndpoints === 1 ? '' : 's');
            $severity = $potentiallyAffectedEndpoints >= 100 ? 'high' : 'medium';
        } else {
            $impactType = 'downstream_isolation';
            if ($isolatedSwitches > 0 && $potentiallyAffectedEndpoints > 0) {
                $headline = sprintf('%d isolated switch%s · %d potentially affected endpoint%s', $isolatedSwitches, $isolatedSwitches === 1 ? '' : 'es', $potentiallyAffectedEndpoints, $potentiallyAffectedEndpoints === 1 ? '' : 's');
            } elseif ($isolatedSwitches > 0) {
                $headline = sprintf('%d isolated switch%s', $isolatedSwitches, $isolatedSwitches === 1 ? '' : 'es');
            } else {
                $headline = sprintf('%d isolated device%s · %d potentially affected endpoint%s', $totalIsolated, $totalIsolated === 1 ? '' : 's', $potentiallyAffectedEndpoints, $potentiallyAffectedEndpoints === 1 ? '' : 's');
            }
            $severity = ($isolatedSwitches >= 5 || $potentiallyAffectedEndpoints >= 100 || ($postRoots === [] && $totalIsolated > 0))
                ? 'critical'
                : ($isolatedSwitches >= 1 || $potentiallyAffectedEndpoints >= 20 ? 'high' : 'medium');
        }

        // Semaphore deployment planning guidance
        $requiresWindow = in_array($severity, ['critical', 'high'], true) || $totalIsolated > 0 || $potentiallyAffectedEndpoints > 0;
        $prechecks = [
            'Capture a pre-change Topology Time Travel snapshot before executing Semaphore playbooks',
            'Verify LACP partner state, STP root bridge, and redundant uplink operational status',
        ];
        if ($impactType === 'reduced_capacity') {
            $prechecks[] = 'Confirm peak link utilization stays below 75% on remaining LAG member(s)';
        }
        if ($requiresWindow) {
            $prechecks[] = 'Schedule a LibreNMS Planned Maintenance window and notify local site IT contact';
        }

        return [
            'ok' => true,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'target_label' => $targetLabel,
            'impact_type' => $impactType,
            'severity' => $severity,
            'headline' => $headline,
            'isolated_switches' => $isolatedSwitches,
            'isolated_devices_count' => $totalIsolated,
            'isolated_devices' => $isolatedDevices,
            'potentially_affected_endpoints' => $potentiallyAffectedEndpoints,
            'endpoint_estimate_source' => $fdbEstimatedEndpoints > 0 ? 'switch_fdb_mac_table' : 'topology_leaf_nodes',
            'capacity_loss_pct' => $capacityLossPct,
            'lag_members_before' => $reducedLagMemberOnly ? $lagBeforeMembers : null,
            'lag_members_after' => $reducedLagMemberOnly ? $lagAfterMembers : null,
            'remaining_capacity_bps' => $reducedLagMemberOnly ? $lagAfterBps : null,
            'root_anchors' => array_values(array_map(static fn (string $r): string => (string) ($nodeById[$r]['label'] ?? $r), $roots)),
            'topology_confidence' => $confidence,
            'semaphore_plan' => [
                'risk_level' => $severity,
                'requires_maintenance_window' => $requiresWindow,
                'recommended_prechecks' => $prechecks,
            ],
        ];
    }

    /**
     * Query current distinct learned MAC counts per site switch and per port from `ports_fdb`
     * (used to estimate potentially affected endpoints in live failure simulations).
     *
     * @param array<int, int> $deviceIds
     * @return array{endpoints_by_device:array<int,int>, endpoints_by_port:array<int,int>}
     */
    public function queryEndpointCountsForDevices(array $deviceIds): array
    {
        $empty = ['endpoints_by_device' => [], 'endpoints_by_port' => []];
        if ($deviceIds === []) {
            return $empty;
        }

        try {
            if (! Schema::hasTable('ports_fdb')) {
                return $empty;
            }
            $byDev = [];
            $rows = DB::table('ports_fdb')
                ->whereIn('device_id', $deviceIds)
                ->groupBy('device_id')
                ->selectRaw('device_id, COUNT(DISTINCT mac_address) as cnt')
                ->get();
            foreach ($rows as $r) {
                $byDev[(int) $r->device_id] = (int) $r->cnt;
            }

            $byPort = [];
            $pRows = DB::table('ports_fdb')
                ->whereIn('device_id', $deviceIds)
                ->groupBy('port_id')
                ->selectRaw('port_id, COUNT(DISTINCT mac_address) as cnt')
                ->limit(1500)
                ->get();
            foreach ($pRows as $pr) {
                $byPort[(int) $pr->port_id] = (int) $pr->cnt;
            }

            return ['endpoints_by_device' => $byDev, 'endpoints_by_port' => $byPort];
        } catch (Throwable) {
            return $empty;
        }
    }

    /**
     * Evaluate explicit completeness and confidence metrics for the topology backing a simulation.
     *
     * @param array<int, array<string, mixed>> $nodes
     * @param array<int, array<string, mixed>> $edges
     * @param array<string, mixed> $telemetryContext
     * @return array<string, mixed>
     */
    public static function assessTopologyConfidence(array $nodes, array $edges, int $ambiguousCount, array $telemetryContext = []): array
    {
        $monitoredNodes = array_values(array_filter($nodes, static fn (array $n): bool => empty($n['external'])));
        $monitoredCount = max(count($monitoredNodes), (int) ($telemetryContext['monitored_total'] ?? 0));
        $linkedCount = 0;
        $unlinkedCount = 0;
        foreach ($monitoredNodes as $n) {
            if ((int) ($n['degree'] ?? 0) > 0) {
                $linkedCount++;
            } else {
                $unlinkedCount++;
            }
        }

        $totalEdges = count($edges);
        $inferredEdges = 0;
        $confirmedEdges = 0;
        foreach ($edges as $e) {
            if (! empty($e['inferred'])) {
                $inferredEdges++;
            } else {
                $confirmedEdges++;
            }
        }

        $completenessPct = $monitoredCount > 0 ? round(($linkedCount / $monitoredCount) * 100, 1) : 0.0;
        $confirmedLinksPct = $totalEdges > 0 ? round(($confirmedEdges / $totalEdges) * 100, 1) : 0.0;
        $hasFdbCounts = ! empty($telemetryContext['endpoints_by_device']) || ! empty($telemetryContext['endpoints_by_port']);

        $caveats = [];
        if ($unlinkedCount > 0) {
            $caveats[] = "{$unlinkedCount} monitored site device(s) have no discovered links and are outside graph blast-radius tracing";
        }
        if ($ambiguousCount > 0) {
            $caveats[] = "{$ambiguousCount} device(s) have ambiguous FDB attachments (physical links withheld)";
        }
        if ($inferredEdges > 0) {
            $caveats[] = "{$inferredEdges} link(s) are inferred via FDB/ARP rather than confirmed LLDP/CDP";
        }
        $caveats[] = $hasFdbCounts
            ? 'Endpoint counts reflect learned MACs in switch FDB tables (potentially affected; dual-homed hosts or dynamic failover may keep connectivity)'
            : 'No switch FDB MAC table counts supplied — endpoint impact reflects topology leaf nodes only';

        if ($completenessPct >= 85.0 && $confirmedLinksPct >= 80.0 && $ambiguousCount === 0 && $totalEdges > 0) {
            $level = 'high';
        } elseif ($completenessPct >= 55.0 && $totalEdges > 0) {
            $level = 'medium';
        } else {
            $level = 'low';
        }

        return [
            'confidence' => $level,
            'completeness_pct' => $completenessPct,
            'confirmed_links_pct' => $confirmedLinksPct,
            'monitored_devices' => $monitoredCount,
            'linked_devices' => $linkedCount,
            'unlinked_devices' => $unlinkedCount,
            'confirmed_links' => $confirmedEdges,
            'inferred_links' => $inferredEdges,
            'ambiguous_devices' => $ambiguousCount,
            'fdb_endpoint_coverage' => $hasFdbCounts,
            'caveats' => $caveats,
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $nodeById
     * @param array<int, array<string, mixed>> $edges
     * @param array<int, int> $activeEdgeIndices
     * @return array<int, string>
     */
    private static function selectRootAnchors(array $nodeById, array $edges, array $activeEdgeIndices): array
    {
        $connected = [];
        foreach ($activeEdgeIndices as $idx) {
            $connected[(string) $edges[$idx]['source']] = true;
            $connected[(string) $edges[$idx]['target']] = true;
        }

        // Priority 1: External / Firewall / Router gateways
        $roots = [];
        foreach ($nodeById as $nid => $n) {
            if (isset($connected[$nid]) && in_array((string) ($n['role'] ?? ''), self::ROOT_ROLES, true)) {
                $roots[] = $nid;
            }
        }
        if ($roots !== []) {
            return $roots;
        }

        // Priority 2: Core / Stack switches
        foreach ($nodeById as $nid => $n) {
            if (isset($connected[$nid]) && in_array((string) ($n['role'] ?? ''), ['core', 'stack'], true)) {
                $roots[] = $nid;
            }
        }
        if ($roots !== []) {
            return $roots;
        }

        // Priority 3: Highest-degree connected node(s)
        $maxDeg = 0;
        foreach ($nodeById as $nid => $n) {
            if (isset($connected[$nid])) {
                $maxDeg = max($maxDeg, (int) ($n['degree'] ?? 0));
            }
        }
        foreach ($nodeById as $nid => $n) {
            if (isset($connected[$nid]) && (int) ($n['degree'] ?? 0) === $maxDeg) {
                $roots[] = $nid;
            }
        }

        return $roots;
    }

    /**
     * @param array<int, string> $roots
     * @param array<string, array<string, mixed>> $nodeById
     * @param array<int, array<string, mixed>> $edges
     * @param array<int, int> $activeEdgeIndices
     * @return array<string, bool>
     */
    private static function bfsReachable(
        array $roots,
        array $nodeById,
        array $edges,
        array $activeEdgeIndices,
        ?string $removedNodeId,
        ?int $removedEdgeIdx,
    ): array {
        if ($roots === []) {
            return [];
        }

        $adj = [];
        foreach ($activeEdgeIndices as $idx) {
            if ($idx === $removedEdgeIdx) {
                continue;
            }
            $u = (string) $edges[$idx]['source'];
            $v = (string) $edges[$idx]['target'];
            if ($u === $removedNodeId || $v === $removedNodeId) {
                continue;
            }
            $adj[$u][] = $v;
            $adj[$v][] = $u;
        }

        $visited = [];
        $queue = [];
        foreach ($roots as $r) {
            if ($r !== $removedNodeId && isset($nodeById[$r]) && ! isset($visited[$r])) {
                $visited[$r] = true;
                $queue[] = $r;
            }
        }

        while ($queue !== []) {
            $cur = array_shift($queue);
            foreach ($adj[$cur] ?? [] as $nxt) {
                if (! isset($visited[$nxt])) {
                    $visited[$nxt] = true;
                    $queue[] = $nxt;
                }
            }
        }

        return $visited;
    }
}

<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Topology Time Travel Engine.
 *
 * Captures periodic & event-tagged site topology snapshots (MySQL `ops_hub_topology_snapshots`
 * with automatic JSON file fallback and configurable retention), resolves operational presets
 * (`current`, `before_incident`, `during_incident`, `after_remediation`, `before_change`),
 * and computes rich structural diffs highlighting:
 *  - Disappeared connections
 *  - New connections
 *  - Changed neighbors (same local switch:port connected to a different neighbor/port)
 *  - LAG membership changes (member count / port set delta)
 *  - Devices that became unreachable
 *  - Changed endpoint attachments (inferred FDB/ARP switch:port moves)
 */
final class TopologyTimeTravelService
{
    public const TABLE = 'ops_hub_topology_snapshots';
    public const DEFAULT_RETENTION_DAYS = 30;

    /** @var array<string, string> */
    public const PRESETS = [
        'current' => 'Current topology',
        'before_incident' => 'Before an incident',
        'during_incident' => 'During an incident',
        'after_remediation' => 'After remediation',
        'before_change' => 'Before a planned change',
    ];

    public function __construct(
        private readonly SnapshotStore $snapshots = new SnapshotStore(),
    ) {
    }

    /**
     * Extract a compact, canonical, diffable snapshot payload from a full SiteLldpTopologyService graph.
     *
     * @param array<string, mixed> $graph
     * @return array{
     *   nodes: array<int, array{id:string, device_id:?int, hostname:string, label:string, status:string, role:string}>,
     *   edges: array<int, array{source:string, target:string, source_host:string, target_host:string, source_ports:array<int,string>, target_ports:array<int,string>, link_count:int, protocol:string, inferred:bool, status:string}>,
     *   endpoint_attachments: array<int, array{device_id:int, hostname:string, switch_id:int, switch_host:string, port:string, protocol:string, mac:string}>,
     *   hash: string
     * }
     */
    public static function compactGraphSnapshot(array $graph): array
    {
        $nodeMap = [];
        $nodes = [];
        foreach ((array) ($graph['nodes'] ?? []) as $n) {
            $id = (string) ($n['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $entry = [
                'id' => $id,
                'device_id' => isset($n['device_id']) && $n['device_id'] !== null ? (int) $n['device_id'] : null,
                'hostname' => (string) ($n['hostname'] ?? $n['label'] ?? $id),
                'label' => (string) ($n['label'] ?? $n['hostname'] ?? $id),
                'status' => strtolower((string) ($n['status'] ?? 'healthy')),
                'role' => (string) ($n['role'] ?? 'access'),
            ];
            $nodeMap[$id] = $entry;
            $nodes[] = $entry;
        }
        usort($nodes, static fn (array $a, array $b): int => strcmp($a['id'], $b['id']));

        // Collapse parallel physical LAG member edges between the same device pair into a pair record for clean diffing
        $pairAgg = [];
        $endpointAttachments = [];
        foreach ((array) ($graph['edges'] ?? []) as $e) {
            $u = (string) ($e['source'] ?? '');
            $v = (string) ($e['target'] ?? '');
            if ($u === '' || $v === '' || $u === $v) {
                continue;
            }
            $flip = strcmp($u, $v) > 0;
            $a = $flip ? $v : $u;
            $b = $flip ? $u : $v;
            $srcPorts = array_values(array_filter(array_map('strval', (array) ($flip ? ($e['target_ports'] ?? []) : ($e['source_ports'] ?? [])))));
            $dstPorts = array_values(array_filter(array_map('strval', (array) ($flip ? ($e['source_ports'] ?? []) : ($e['target_ports'] ?? [])))));
            $pk = $a.'|'.$b;
            $isInferred = ! empty($e['inferred']);
            $proto = $isInferred ? (string) ($e['inferred_protocol'] ?? 'FDB') : 'LLDP';

            if (! isset($pairAgg[$pk])) {
                $pairAgg[$pk] = [
                    'source' => $a,
                    'target' => $b,
                    'source_host' => (string) ($nodeMap[$a]['hostname'] ?? $a),
                    'target_host' => (string) ($nodeMap[$b]['hostname'] ?? $b),
                    'source_ports' => [],
                    'target_ports' => [],
                    'link_count' => 0,
                    'protocol' => $proto,
                    'inferred' => $isInferred,
                    'status' => (string) ($e['status'] ?? 'up'),
                ];
            }
            $pairAgg[$pk]['source_ports'] = array_values(array_unique(array_merge($pairAgg[$pk]['source_ports'], $srcPorts)));
            $pairAgg[$pk]['target_ports'] = array_values(array_unique(array_merge($pairAgg[$pk]['target_ports'], $dstPorts)));
            $pairAgg[$pk]['link_count'] += max(1, (int) ($e['link_count'] ?? 1));
            if (! $isInferred) {
                $pairAgg[$pk]['inferred'] = false;
                $pairAgg[$pk]['protocol'] = 'LLDP';
            }
            if (($e['status'] ?? 'up') === 'down') {
                $pairAgg[$pk]['status'] = 'down';
            }

            if ($isInferred) {
                // Record inferred endpoint attachment (switch -> endpoint)
                $nU = $nodeMap[$u] ?? [];
                $nV = $nodeMap[$v] ?? [];
                $uIsInfra = in_array($nU['role'] ?? '', ['core', 'distribution', 'access', 'industrial', 'stack', 'router', 'firewall', 'firewall_ha'], true);
                $swNode = $uIsInfra ? $nU : $nV;
                $epNode = $uIsInfra ? $nV : $nU;
                $swPorts = $uIsInfra ? (array) ($e['source_ports'] ?? []) : (array) ($e['target_ports'] ?? []);
                if (! empty($epNode['device_id']) && ! empty($swNode['device_id'])) {
                    $endpointAttachments[(int) $epNode['device_id']] = [
                        'device_id' => (int) $epNode['device_id'],
                        'hostname' => (string) ($epNode['hostname'] ?? ''),
                        'switch_id' => (int) $swNode['device_id'],
                        'switch_host' => (string) ($swNode['hostname'] ?? ''),
                        'port' => (string) ($swPorts[0] ?? ''),
                        'protocol' => $proto,
                        'mac' => (string) ($e['inferred_mac'] ?? ''),
                    ];
                }
            }
        }

        foreach ($pairAgg as &$pe) {
            sort($pe['source_ports'], SORT_NATURAL | SORT_FLAG_CASE);
            sort($pe['target_ports'], SORT_NATURAL | SORT_FLAG_CASE);
        }
        unset($pe);
        ksort($pairAgg);
        ksort($endpointAttachments);

        $edges = array_values($pairAgg);
        $epList = array_values($endpointAttachments);

        $hash = hash('sha256', (string) json_encode([
            'n' => array_map(static fn (array $x): array => [$x['id'], $x['status']], $nodes),
            'e' => array_map(static fn (array $x): array => [$x['source'], $x['target'], $x['source_ports'], $x['target_ports'], $x['link_count'], $x['status'], $x['inferred']], $edges),
            'ep' => $epList,
        ]));

        return [
            'nodes' => $nodes,
            'edges' => $edges,
            'endpoint_attachments' => $epList,
            'hash' => $hash,
        ];
    }

    /**
     * Compute a comprehensive structural diff between two canonical topology snapshots (pure & unit-testable).
     *
     * Highlights all 6 operational change dimensions:
     *  1. disappeared_connections
     *  2. new_connections
     *  3. changed_neighbors (same local device:port pointing to a different peer/port)
     *  4. lag_membership_changes (link count or member port set changed on a pair)
     *  5. unreachable_devices (devices that transitioned to down/critical or vanished)
     *  6. changed_endpoint_attachments (endpoints that moved to a different switch or port)
     *
     * @param array<string, mixed> $before Compact snapshot (or raw graph, auto-compacted)
     * @param array<string, mixed> $after Compact snapshot (or raw graph, auto-compacted)
     * @return array<string, mixed>
     */
    public static function diffSnapshots(array $before, array $after): array
    {
        $b = isset($before['hash'], $before['endpoint_attachments']) ? $before : self::compactGraphSnapshot($before);
        $a = isset($after['hash'], $after['endpoint_attachments']) ? $after : self::compactGraphSnapshot($after);

        $bNodes = [];
        foreach ($b['nodes'] as $n) {
            $bNodes[$n['id']] = $n;
        }
        $aNodes = [];
        foreach ($a['nodes'] as $n) {
            $aNodes[$n['id']] = $n;
        }

        // 1. Devices that became unreachable (up -> down/critical, or disappeared while previously monitored)
        $unreachableDevices = [];
        $recoveredDevices = [];
        foreach ($bNodes as $nid => $bn) {
            $wasUp = ! in_array($bn['status'], ['critical', 'down'], true);
            if (! isset($aNodes[$nid])) {
                if ($wasUp) {
                    $unreachableDevices[] = [
                        'id' => $nid,
                        'device_id' => $bn['device_id'],
                        'hostname' => $bn['hostname'],
                        'previous_status' => $bn['status'],
                        'current_status' => 'missing',
                        'reason' => 'Device disappeared from site topology',
                    ];
                }
                continue;
            }
            $an = $aNodes[$nid];
            $nowDown = in_array($an['status'], ['critical', 'down'], true);
            if ($wasUp && $nowDown) {
                $unreachableDevices[] = [
                    'id' => $nid,
                    'device_id' => $an['device_id'],
                    'hostname' => $an['hostname'],
                    'previous_status' => $bn['status'],
                    'current_status' => $an['status'],
                    'reason' => 'Device became unreachable',
                ];
            } elseif (! $wasUp && ! $nowDown) {
                $recoveredDevices[] = [
                    'id' => $nid,
                    'device_id' => $an['device_id'],
                    'hostname' => $an['hostname'],
                    'previous_status' => $bn['status'],
                    'current_status' => $an['status'],
                ];
            }
        }

        // Index edges by canonical pair key AND build local-port -> remote-neighbor map for confirmed (non-inferred) links
        $bEdges = [];
        $bPortPeer = [];
        foreach ($b['edges'] as $e) {
            $pk = $e['source'].'|'.$e['target'];
            $bEdges[$pk] = $e;
            if (! empty($e['inferred'])) {
                continue;
            }
            foreach ($e['source_ports'] as $idx => $sp) {
                if ($sp === '') {
                    continue;
                }
                $bPortPeer[$e['source'].':'.$sp] = [
                    'local_id' => $e['source'],
                    'local_host' => $e['source_host'],
                    'local_port' => $sp,
                    'remote_id' => $e['target'],
                    'remote_host' => $e['target_host'],
                    'remote_port' => (string) ($e['target_ports'][$idx] ?? ($e['target_ports'][0] ?? '')),
                ];
            }
            foreach ($e['target_ports'] as $idx => $tp) {
                if ($tp === '') {
                    continue;
                }
                $bPortPeer[$e['target'].':'.$tp] = [
                    'local_id' => $e['target'],
                    'local_host' => $e['target_host'],
                    'local_port' => $tp,
                    'remote_id' => $e['source'],
                    'remote_host' => $e['source_host'],
                    'remote_port' => (string) ($e['source_ports'][$idx] ?? ($e['source_ports'][0] ?? '')),
                ];
            }
        }

        $aEdges = [];
        $aPortPeer = [];
        foreach ($a['edges'] as $e) {
            $pk = $e['source'].'|'.$e['target'];
            $aEdges[$pk] = $e;
            if (! empty($e['inferred'])) {
                continue;
            }
            foreach ($e['source_ports'] as $idx => $sp) {
                if ($sp === '') {
                    continue;
                }
                $aPortPeer[$e['source'].':'.$sp] = [
                    'local_id' => $e['source'],
                    'local_host' => $e['source_host'],
                    'local_port' => $sp,
                    'remote_id' => $e['target'],
                    'remote_host' => $e['target_host'],
                    'remote_port' => (string) ($e['target_ports'][$idx] ?? ($e['target_ports'][0] ?? '')),
                ];
            }
            foreach ($e['target_ports'] as $idx => $tp) {
                if ($tp === '') {
                    continue;
                }
                $aPortPeer[$e['target'].':'.$tp] = [
                    'local_id' => $e['target'],
                    'local_host' => $e['target_host'],
                    'local_port' => $tp,
                    'remote_id' => $e['source'],
                    'remote_host' => $e['source_host'],
                    'remote_port' => (string) ($e['source_ports'][$idx] ?? ($e['source_ports'][0] ?? '')),
                ];
            }
        }

        // 2. Disappeared connections, 3. New connections, 4. LAG membership changes
        $disappearedConnections = [];
        $newConnections = [];
        $lagMembershipChanges = [];

        foreach ($bEdges as $pk => $be) {
            if (! isset($aEdges[$pk])) {
                $disappearedConnections[] = [
                    'pair_key' => $pk,
                    'source_host' => $be['source_host'],
                    'target_host' => $be['target_host'],
                    'source_ports' => $be['source_ports'],
                    'target_ports' => $be['target_ports'],
                    'protocol' => $be['protocol'],
                    'link_count' => $be['link_count'],
                ];
                continue;
            }
            $ae = $aEdges[$pk];
            $wasLag = $be['link_count'] > 1 || $ae['link_count'] > 1;
            $portsChanged = $be['source_ports'] !== $ae['source_ports'] || $be['target_ports'] !== $ae['target_ports'];
            if ($be['link_count'] !== $ae['link_count'] || ($wasLag && $portsChanged)) {
                $removedPorts = array_values(array_diff($be['source_ports'], $ae['source_ports']));
                $addedPorts = array_values(array_diff($ae['source_ports'], $be['source_ports']));
                $lagMembershipChanges[] = [
                    'pair_key' => $pk,
                    'source_host' => $ae['source_host'],
                    'target_host' => $ae['target_host'],
                    'before_count' => $be['link_count'],
                    'after_count' => $ae['link_count'],
                    'before_ports' => $be['source_ports'],
                    'after_ports' => $ae['source_ports'],
                    'removed_ports' => $removedPorts,
                    'added_ports' => $addedPorts,
                    'summary' => sprintf('%s <-> %s: %d -> %d member(s)', $ae['source_host'], $ae['target_host'], $be['link_count'], $ae['link_count']),
                ];
            }
        }

        foreach ($aEdges as $pk => $ae) {
            if (! isset($bEdges[$pk])) {
                $newConnections[] = [
                    'pair_key' => $pk,
                    'source_host' => $ae['source_host'],
                    'target_host' => $ae['target_host'],
                    'source_ports' => $ae['source_ports'],
                    'target_ports' => $ae['target_ports'],
                    'protocol' => $ae['protocol'],
                    'link_count' => $ae['link_count'],
                ];
            }
        }

        // 5. Changed neighbors on the same local switch:port
        $changedNeighbors = [];
        foreach ($bPortPeer as $portKey => $bp) {
            if (! isset($aPortPeer[$portKey])) {
                continue;
            }
            $ap = $aPortPeer[$portKey];
            if ($bp['remote_id'] !== $ap['remote_id'] || ($bp['remote_port'] !== '' && $ap['remote_port'] !== '' && $bp['remote_port'] !== $ap['remote_port'])) {
                $changedNeighbors[] = [
                    'local_host' => $bp['local_host'],
                    'local_port' => $bp['local_port'],
                    'before_neighbor' => $bp['remote_host'].($bp['remote_port'] !== '' ? ':'.$bp['remote_port'] : ''),
                    'after_neighbor' => $ap['remote_host'].($ap['remote_port'] !== '' ? ':'.$ap['remote_port'] : ''),
                ];
            }
        }

        // 6. Changed endpoint attachments (FDB/ARP switch:port moves)
        $bEp = [];
        foreach ($b['endpoint_attachments'] as $ep) {
            $bEp[(int) $ep['device_id']] = $ep;
        }
        $changedEndpointAttachments = [];
        foreach ($a['endpoint_attachments'] as $ep) {
            $did = (int) $ep['device_id'];
            if (! isset($bEp[$did])) {
                continue;
            }
            $prev = $bEp[$did];
            if ((int) $prev['switch_id'] !== (int) $ep['switch_id'] || (string) $prev['port'] !== (string) $ep['port']) {
                $changedEndpointAttachments[] = [
                    'device_id' => $did,
                    'hostname' => $ep['hostname'],
                    'mac' => $ep['mac'] ?: $prev['mac'],
                    'before_attachment' => $prev['switch_host'].':'.$prev['port'],
                    'after_attachment' => $ep['switch_host'].':'.$ep['port'],
                ];
            }
        }

        $totalChanges = count($disappearedConnections)
            + count($newConnections)
            + count($changedNeighbors)
            + count($lagMembershipChanges)
            + count($unreachableDevices)
            + count($changedEndpointAttachments);

        return [
            'has_changes' => $totalChanges > 0,
            'total_changes' => $totalChanges,
            'disappeared_connections' => $disappearedConnections,
            'new_connections' => $newConnections,
            'changed_neighbors' => $changedNeighbors,
            'lag_membership_changes' => $lagMembershipChanges,
            'unreachable_devices' => $unreachableDevices,
            'recovered_devices' => $recoveredDevices,
            'changed_endpoint_attachments' => $changedEndpointAttachments,
        ];
    }

    /**
     * Resolve operational time-travel presets (`before_incident`, `during_incident`, `after_remediation`, `before_change`)
     * from a chronological list of stored snapshots and site event timestamps (pure & unit-testable).
     *
     * @param array<int, array<string, mixed>> $snapshots Ordered newest-first or arbitrary (`id`, `captured_at`, `trigger_type`, `label`)
     * @param array{incident_start?:?string, incident_end?:?string, change_time?:?string} $anchors
     * @return array<string, ?array<string, mixed>>
     */
    public static function resolveOperationalPresets(array $snapshots, array $anchors = []): array
    {
        // Sort ascending by captured_at for deterministic boundary selection
        usort($snapshots, static fn (array $a, array $b): int => strcmp((string) ($a['captured_at'] ?? ''), (string) ($b['captured_at'] ?? '')));

        $incStartTs = ! empty($anchors['incident_start']) ? strtotime((string) $anchors['incident_start']) : false;
        $incEndTs = ! empty($anchors['incident_end']) ? strtotime((string) $anchors['incident_end']) : false;
        $chgTs = ! empty($anchors['change_time']) ? strtotime((string) $anchors['change_time']) : false;

        $beforeIncident = null;
        $duringIncident = null;
        $afterRemediation = null;
        $beforeChange = null;

        foreach ($snapshots as $s) {
            $ts = ! empty($s['captured_at']) ? strtotime((string) $s['captured_at']) : false;
            $trig = (string) ($s['trigger_type'] ?? 'periodic');
            if ($trig === 'before_incident') {
                $beforeIncident = $s;
            } elseif ($trig === 'during_incident' || $trig === 'incident_start') {
                $duringIncident = $s;
            } elseif ($trig === 'after_remediation' || $trig === 'remediation') {
                $afterRemediation = $s;
            } elseif ($trig === 'before_change' || $trig === 'pre_change') {
                $beforeChange = $s;
            }

            if ($ts === false) {
                continue;
            }
            if ($incStartTs !== false && $ts < $incStartTs) {
                $beforeIncident = $s;
            }
            if ($incStartTs !== false && $ts >= $incStartTs && ($incEndTs === false || $ts <= $incEndTs)) {
                $duringIncident = $s;
            }
            if ($incEndTs !== false && $ts > $incEndTs && $afterRemediation === null) {
                $afterRemediation = $s;
            }
            if ($chgTs !== false && $ts < $chgTs) {
                $beforeChange = $s;
            }
        }

        // Fall back to earliest / previous snapshot when explicit event timestamps aren't set yet
        $cnt = count($snapshots);
        if ($beforeIncident === null && $cnt >= 2) {
            $beforeIncident = $snapshots[0];
        }
        if ($beforeChange === null && $cnt >= 1) {
            $beforeChange = $snapshots[$cnt - 1];
        }

        return [
            'before_incident' => $beforeIncident,
            'during_incident' => $duringIncident,
            'after_remediation' => $afterRemediation,
            'before_change' => $beforeChange,
        ];
    }

    /**
     * Capture and persist a topology snapshot (DB when migrated, else JSON file storage).
     * Deduplicates unchanged `periodic` snapshots unless `$forceStore` is true.
     *
     * @param array<string, mixed> $graph
     * @return array{stored:bool, id:int|string|null, changed:bool, hash:string, diff_summary:array<string,int>}
     */
    public function captureSnapshot(
        int $locationId,
        array $graph,
        string $triggerType = 'periodic',
        ?string $label = null,
        ?string $referenceId = null,
        bool $forceStore = false,
    ): array {
        $compact = self::compactGraphSnapshot($graph);
        $latest = $this->listSnapshots($locationId, 1)[0] ?? null;

        $diffSummary = ['total_changes' => 0];
        $changed = true;
        if ($latest !== null) {
            $prevCompact = $this->loadSnapshotPayload($locationId, $latest['id']);
            if ($prevCompact !== null) {
                if (($prevCompact['hash'] ?? '') === $compact['hash']) {
                    $changed = false;
                } else {
                    $diff = self::diffSnapshots($prevCompact, $compact);
                    $diffSummary = [
                        'total_changes' => (int) $diff['total_changes'],
                        'disappeared' => count($diff['disappeared_connections']),
                        'new' => count($diff['new_connections']),
                        'changed_neighbors' => count($diff['changed_neighbors']),
                        'lag_changes' => count($diff['lag_membership_changes']),
                        'unreachable' => count($diff['unreachable_devices']),
                        'moved_endpoints' => count($diff['changed_endpoint_attachments']),
                    ];
                }
            }
        }

        if (! $changed && ! $forceStore && $triggerType === 'periodic' && $latest !== null) {
            return ['stored' => false, 'id' => $latest['id'], 'changed' => false, 'hash' => $compact['hash'], 'diff_summary' => $diffSummary];
        }

        $nowSql = gmdate('Y-m-d H:i:s');
        $nowIso = gmdate('c');
        $safeTrigger = preg_replace('/[^a-z0-9_]/', '', strtolower($triggerType)) ?: 'periodic';
        $safeLabel = $label !== null && trim($label) !== '' ? mb_substr(trim($label), 0, 160) : ucfirst(str_replace('_', ' ', $safeTrigger));

        if ($this->hasTable()) {
            try {
                $id = (int) DB::table(self::TABLE)->insertGetId([
                    'location_id' => $locationId,
                    'trigger_type' => $safeTrigger,
                    'label' => $safeLabel,
                    'reference_id' => $referenceId !== null ? mb_substr($referenceId, 0, 96) : null,
                    'graph_hash' => $compact['hash'],
                    'node_count' => count($compact['nodes']),
                    'edge_count' => count($compact['edges']),
                    'snapshot_json' => (string) json_encode($compact, JSON_UNESCAPED_SLASHES),
                    'diff_summary_json' => (string) json_encode($diffSummary, JSON_UNESCAPED_SLASHES),
                    'captured_at' => $nowSql,
                    'created_at' => $nowSql,
                    'updated_at' => $nowSql,
                ]);

                return ['stored' => true, 'id' => $id, 'changed' => $changed, 'hash' => $compact['hash'], 'diff_summary' => $diffSummary];
            } catch (Throwable) {
                // Fall back to file storage below
            }
        }

        // File-backed fallback (atomic JSON ring buffer per site)
        $path = $this->filePath($locationId);
        $list = $this->readFileSnapshots($path);
        $newId = 'fs_'.substr(md5($nowIso.$compact['hash']), 0, 12);
        array_unshift($list, [
            'id' => $newId,
            'location_id' => $locationId,
            'trigger_type' => $safeTrigger,
            'label' => $safeLabel,
            'reference_id' => $referenceId,
            'graph_hash' => $compact['hash'],
            'node_count' => count($compact['nodes']),
            'edge_count' => count($compact['edges']),
            'diff_summary' => $diffSummary,
            'captured_at' => $nowIso,
            'snapshot' => $compact,
        ]);
        $retentionDays = max(1, (int) (SettingsStore::all()['topology_snapshot_retention_days'] ?? self::DEFAULT_RETENTION_DAYS));
        $cutoffTs = time() - ($retentionDays * 86400);
        $list = array_slice(array_values(array_filter(
            $list,
            static fn (array $r): bool => (strtotime((string) ($r['captured_at'] ?? '')) ?: time()) >= $cutoffTs
        )), 0, 120);
        @mkdir(dirname($path), 0775, true);
        @file_put_contents($path, (string) json_encode($list, JSON_UNESCAPED_SLASHES), LOCK_EX);

        return ['stored' => true, 'id' => $newId, 'changed' => $changed, 'hash' => $compact['hash'], 'diff_summary' => $diffSummary];
    }

    /**
     * List stored snapshot metadata (newest first) for a site.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listSnapshots(int $locationId, int $limit = 30): array
    {
        if ($locationId <= 0) {
            return [];
        }

        if ($this->hasTable()) {
            try {
                return DB::table(self::TABLE)
                    ->where('location_id', $locationId)
                    ->orderByDesc('captured_at')
                    ->orderByDesc('id')
                    ->limit($limit)
                    ->get(['id', 'location_id', 'trigger_type', 'label', 'reference_id', 'graph_hash', 'node_count', 'edge_count', 'diff_summary_json', 'captured_at'])
                    ->map(static function ($r): array {
                        $ds = is_string($r->diff_summary_json ?? null) ? json_decode($r->diff_summary_json, true) : null;

                        return [
                            'id' => (int) $r->id,
                            'location_id' => (int) $r->location_id,
                            'trigger_type' => (string) $r->trigger_type,
                            'label' => (string) ($r->label ?? ''),
                            'reference_id' => $r->reference_id !== null ? (string) $r->reference_id : null,
                            'graph_hash' => (string) $r->graph_hash,
                            'node_count' => (int) $r->node_count,
                            'edge_count' => (int) $r->edge_count,
                            'diff_summary' => is_array($ds) ? $ds : ['total_changes' => 0],
                            'captured_at' => (string) $r->captured_at,
                        ];
                    })
                    ->all();
            } catch (Throwable) {
                // Fall back to file
            }
        }

        $items = $this->readFileSnapshots($this->filePath($locationId));
        $out = [];
        foreach (array_slice($items, 0, $limit) as $it) {
            unset($it['snapshot']);
            $out[] = $it;
        }

        return $out;
    }

    /** @return array<string, mixed>|null */
    public function loadSnapshotPayload(int $locationId, int|string $snapshotId): ?array
    {
        if ($this->hasTable() && is_numeric($snapshotId)) {
            try {
                $row = DB::table(self::TABLE)
                    ->where('location_id', $locationId)
                    ->where('id', (int) $snapshotId)
                    ->first(['snapshot_json']);
                if ($row !== null && is_string($row->snapshot_json)) {
                    $decoded = json_decode($row->snapshot_json, true);

                    return is_array($decoded) ? $decoded : null;
                }
            } catch (Throwable) {
                // Fallback
            }
        }

        foreach ($this->readFileSnapshots($this->filePath($locationId)) as $it) {
            if ((string) ($it['id'] ?? '') === (string) $snapshotId && is_array($it['snapshot'] ?? null)) {
                return $it['snapshot'];
            }
        }

        return null;
    }

    /**
     * Prune expired topology snapshots older than configured retention window.
     */
    public function pruneExpiredSnapshots(?int $retentionDays = null): int
    {
        $days = max(1, $retentionDays ?? (int) (SettingsStore::all()['topology_snapshot_retention_days'] ?? self::DEFAULT_RETENTION_DAYS));
        $deleted = 0;

        if ($this->hasTable()) {
            try {
                $cutoff = gmdate('Y-m-d H:i:s', time() - ($days * 86400));
                $deleted += (int) DB::table(self::TABLE)->where('captured_at', '<', $cutoff)->delete();
            } catch (Throwable) {
                // Non-fatal
            }
        }

        return $deleted;
    }

    private function hasTable(): bool
    {
        try {
            return class_exists(Schema::class) && Schema::hasTable(self::TABLE);
        } catch (Throwable) {
            return false;
        }
    }

    private function filePath(int $locationId): string
    {
        return $this->snapshots->storageDirectory().'/topology_history/site_'.$locationId.'.json';
    }

    /** @return array<int, array<string, mixed>> */
    private function readFileSnapshots(string $path): array
    {
        if (! is_file($path)) {
            return [];
        }
        $decoded = json_decode((string) @file_get_contents($path), true);

        return is_array($decoded) ? $decoded : [];
    }
}

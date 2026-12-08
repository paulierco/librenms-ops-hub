<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services;

use App\Models\CustomMap;
use App\Models\CustomMapEdge;
use App\Models\CustomMapNode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Site-Scoped Hierarchical LLDP/CDP Topology & 1-Click LibreNMS Custom Map Generator.
 *
 * Solves the unreadability of LibreNMS's global force-directed `/map/` by:
 *  1. Querying `links` + `ports` strictly scoped to a single site's devices (+ direct upstream peers)
 *  2. Deduplicating bidirectional A<->B LLDP/CDP links and aggregating parallel LAG/multi-cable links
 *  3. Computing a clean, readable top-down hierarchical layout (Upstream/FW -> Core -> Access -> Edge)
 *  4. Allowing 1-click generation of a native LibreNMS Custom Map pre-laid-out from these coordinates
 */
final class SiteLldpTopologyService
{
    /**
     * Build the site-scoped LLDP/CDP graph + searchable adjacency list.
     *
     * @param array<int, array<string, mixed>> $siteDevices
     * @return array{
     *   width: int,
     *   height: int,
     *   nodes: array<int, array<string, mixed>>,
     *   edges: array<int, array<string, mixed>>,
     *   adjacencies: array<int, array<string, mixed>>,
     *   dependencies: array<int, array{parent_id:int, parent_host:string, child_id:int, child_host:string, child_status:int}>
     * }
     */
    public function buildForSite(array $siteDevices, ?array $authorizedDeviceIds = null): array
    {
        $monitored = array_values(array_filter(
            $siteDevices,
            static fn (array $d): bool => (int) ($d['disabled'] ?? 0) === 0 && (int) ($d['ignore'] ?? 0) === 0
        ));

        $deviceMap = [];
        foreach ($monitored as $d) {
            $deviceMap[(int) $d['device_id']] = $d;
        }
        $deviceIds = array_keys($deviceMap);

        if ($deviceIds === []) {
            return ['width' => 900, 'height' => 200, 'nodes' => [], 'edges' => [], 'adjacencies' => [], 'dependencies' => []];
        }

        $rawLinks = $this->querySiteLinks($deviceIds);
        $deps = $this->querySiteDependencies($deviceIds);

        return array_merge(self::layoutGraph($deviceMap, $rawLinks, $authorizedDeviceIds), ['dependencies' => $deps]);
    }

    /**
     * Pure hierarchical layout + bidirectional deduplication & parallel link aggregation (unit-testable).
     * When `$authorizedDeviceIds` is non-null (restricted user), external connected LibreNMS devices
     * outside the user's permission scope are redacted instead of leaking hostnames/IDs.
     *
     * @param array<int, array<string, mixed>> $deviceMap Keyed by device_id
     * @param array<int, array<string, mixed>> $rawLinks
     * @param array<int, int>|null $authorizedDeviceIds
     * @return array{
     *   width: int,
     *   height: int,
     *   nodes: array<int, array<string, mixed>>,
     *   edges: array<int, array<string, mixed>>,
     *   adjacencies: array<int, array<string, mixed>>
     * }
     */
    public static function layoutGraph(array $deviceMap, array $rawLinks, ?array $authorizedDeviceIds = null): array
    {
        $authLookup = $authorizedDeviceIds !== null ? array_fill_keys($authorizedDeviceIds, true) : null;
        $nodes = [];
        foreach ($deviceMap as $did => $d) {
            if ($authLookup !== null && ! isset($authLookup[(int) $did])) {
                continue; // Strict RBAC: never expose unauthorized site devices in graph nodes
            }
            $nodes['d:'.$did] = [
                'id' => 'd:'.$did,
                'device_id' => $did,
                'label' => self::shortName((string) (($d['sysName'] ?? '') ?: ($d['hostname'] ?? 'dev-'.$did))),
                'hostname' => (string) ($d['hostname'] ?? ''),
                'status' => ((int) ($d['status'] ?? 0)) === 1 ? 'healthy' : 'critical',
                'alerts' => (int) ($d['alerts'] ?? 0),
                'type' => (string) ($d['type'] ?? ''),
                'external' => false,
                'degree' => 0,
            ];
            if ($nodes['d:'.$did]['status'] === 'healthy' && $nodes['d:'.$did]['alerts'] > 0) {
                $nodes['d:'.$did]['status'] = 'degraded';
            }
        }

        $edgeBuckets = [];
        $adjacencies = [];

        foreach ($rawLinks as $l) {
            $srcId = (int) ($l['local_device_id'] ?? 0);
            $dstId = (int) ($l['remote_device_id'] ?? 0);
            $srcKey = 'd:'.$srcId;
            if (! isset($nodes[$srcKey])) {
                continue;
            }

            $dstHost = trim((string) ($l['remote_hostname'] ?? ''));
            if ($dstId > 0 && isset($nodes['d:'.$dstId])) {
                $dstKey = 'd:'.$dstId;
                $dstLabel = $nodes[$dstKey]['label'];
            } elseif ($dstId > 0) {
                // RBAC (3.12): Redact unauthorized external LibreNMS neighbors for restricted users
                if ($authLookup !== null && ! isset($authLookup[$dstId])) {
                    $dstKey = 'restricted:'.$dstId;
                    $dstLabel = 'External Neighbor (restricted)';
                    if (! isset($nodes[$dstKey])) {
                        $nodes[$dstKey] = [
                            'id' => $dstKey,
                            'device_id' => null,
                            'label' => $dstLabel,
                            'hostname' => '',
                            'status' => 'unknown',
                            'alerts' => 0,
                            'type' => 'upstream',
                            'external' => true,
                            'degree' => 0,
                        ];
                    }
                } else {
                    $dstKey = 'd:'.$dstId;
                    $dstLabel = self::shortName($dstHost !== '' ? $dstHost : ('device-'.$dstId));
                    if (! isset($nodes[$dstKey])) {
                        $nodes[$dstKey] = [
                            'id' => $dstKey,
                            'device_id' => $dstId,
                            'label' => $dstLabel,
                            'hostname' => $dstHost,
                            'status' => ((int) ($l['remote_status'] ?? 1)) === 1 ? 'healthy' : 'critical',
                            'alerts' => 0,
                            'type' => 'upstream',
                            'external' => true,
                            'degree' => 0,
                        ];
                    }
                }
            } elseif ($dstHost !== '') {
                $dstKey = 'ext:'.strtolower($dstHost);
                $dstLabel = self::shortName($dstHost);
                if (! isset($nodes[$dstKey])) {
                    $nodes[$dstKey] = [
                        'id' => $dstKey,
                        'device_id' => null,
                        'label' => $dstLabel,
                        'hostname' => $dstHost,
                        'status' => 'external',
                        'alerts' => 0,
                        'type' => 'external',
                        'external' => true,
                        'degree' => 0,
                    ];
                }
            } else {
                continue;
            }

            if ($srcKey === $dstKey) {
                continue;
            }

            $localPort = (string) ($l['local_ifName'] ?? 'port');
            $remotePort = (string) ($l['remote_port'] ?? '');
            $speedBps = (float) ($l['ifSpeed'] ?? 0);
            $utilPct = (float) ($l['util_pct'] ?? 0);
            $errors = (int) ($l['err_discards'] ?? 0);
            $operUp = strtolower((string) ($l['ifOperStatus'] ?? 'up')) === 'up';

            $linkStatus = ! $operUp ? 'down' : ($errors > 0 || $utilPct >= 80.0 ? 'degraded' : 'up');
            $pairA = strcmp($srcKey, $dstKey) <= 0 ? $srcKey : $dstKey;
            $pairB = strcmp($srcKey, $dstKey) <= 0 ? $dstKey : $srcKey;
            $bucketKey = $pairA.'|'.$pairB;

            // Avoid counting exact reverse port duplicate twice
            $portSig = $srcKey < $dstKey ? ($localPort.'|'.$remotePort) : ($remotePort.'|'.$localPort);

            if (! isset($edgeBuckets[$bucketKey])) {
                $edgeBuckets[$bucketKey] = [
                    'source' => $pairA,
                    'target' => $pairB,
                    'port_id' => ! empty($l['local_port_id']) ? (int) $l['local_port_id'] : null,
                    'link_count' => 0,
                    'seen_ports' => [],
                    'max_util' => 0.0,
                    'total_speed_bps' => 0.0,
                    'errors' => 0,
                    'status' => 'up',
                    'pairs' => [],
                ];
            }

            if (! isset($edgeBuckets[$bucketKey]['seen_ports'][$portSig])) {
                $edgeBuckets[$bucketKey]['seen_ports'][$portSig] = true;
                $edgeBuckets[$bucketKey]['link_count']++;
                $edgeBuckets[$bucketKey]['total_speed_bps'] += $speedBps;
                $edgeBuckets[$bucketKey]['max_util'] = max($edgeBuckets[$bucketKey]['max_util'], $utilPct);
                $edgeBuckets[$bucketKey]['errors'] += $errors;
                if ($linkStatus === 'down') {
                    $edgeBuckets[$bucketKey]['status'] = 'down';
                } elseif ($linkStatus === 'degraded' && $edgeBuckets[$bucketKey]['status'] === 'up') {
                    $edgeBuckets[$bucketKey]['status'] = 'degraded';
                }
                $edgeBuckets[$bucketKey]['pairs'][] = $nodes[$srcKey]['label'].':'.$localPort.' <-> '.$dstLabel.':'.$remotePort;
            }

            $adjacencies[] = [
                'local_device_id' => $srcId,
                'local_host' => $nodes[$srcKey]['label'],
                'local_port' => $localPort,
                'remote_device_id' => $dstId > 0 ? $dstId : null,
                'remote_host' => $dstLabel,
                'remote_port' => $remotePort,
                'protocol' => strtoupper((string) ($l['protocol'] ?? 'LLDP')),
                'speed_label' => self::formatSpeed($speedBps),
                'util_pct' => round($utilPct, 1),
                'errors' => $errors,
                'status' => $linkStatus,
                'external' => $nodes[$dstKey]['external'],
            ];
        }

        // Compute node degrees
        $edges = [];
        foreach ($edgeBuckets as $eb) {
            $nodes[$eb['source']]['degree']++;
            $nodes[$eb['target']]['degree']++;
            $spd = self::formatSpeed($eb['total_speed_bps']);
            $cntPrefix = $eb['link_count'] > 1 ? ($eb['link_count'].'x ') : '';
            $utilTxt = $eb['max_util'] > 0 ? (' · '.round($eb['max_util'], 0).'%') : '';
            $edges[] = [
                'source' => $eb['source'],
                'target' => $eb['target'],
                'port_id' => $eb['port_id'],
                'link_count' => $eb['link_count'],
                'label' => trim($cntPrefix.$spd.$utilTxt),
                'tooltip' => implode("\n", $eb['pairs']),
                'status' => $eb['status'],
                'errors' => $eb['errors'],
            ];
        }

        // Keep only connected nodes if > 16 total devices; otherwise show all site devices
        $activeNodes = $nodes;
        if (count($nodes) > 16 && $edges !== []) {
            $activeNodes = array_filter($nodes, static fn (array $n): bool => $n['degree'] > 0);
        }

        // Assign clean hierarchical tiers (0 = Upstream/FW, 1 = Core/Dist, 2 = Access, 3 = Leaf/Edge)
        $tiers = [0 => [], 1 => [], 2 => [], 3 => []];
        $maxDegree = max(1, ...array_values(array_map(static fn (array $n): int => (int) $n['degree'], $activeNodes ?: [['degree' => 1]])));

        foreach ($activeNodes as $key => $n) {
            $tier = self::assignTier($n, $maxDegree);
            $tiers[$tier][] = $key;
        }

        // Compact empty tiers so there are no vertical gaps
        $nonEmptyTiers = array_values(array_filter($tiers, static fn (array $t): bool => $t !== []));

        // Layout coordinates with sub-row wrapping (max 6 nodes per row for crisp readability)
        $nodeW = 166;
        $nodeH = 44;
        $gapX = 24;
        $rowGapY = 96;
        $padX = 36;
        $padY = 30;
        $maxPerRow = 6;

        $rows = [];
        foreach ($nonEmptyTiers as $tKeys) {
            usort($tKeys, static fn (string $a, string $b): int => $activeNodes[$b]['degree'] <=> $activeNodes[$a]['degree']
                ?: strcmp($activeNodes[$a]['label'], $activeNodes[$b]['label']));
            foreach (array_chunk($tKeys, $maxPerRow) as $chunk) {
                $rows[] = $chunk;
            }
        }

        $maxCols = max(1, ...array_map('count', $rows ?: [[]]));
        $svgW = max(760, ($padX * 2) + ($maxCols * $nodeW) + (($maxCols - 1) * $gapX));
        $svgH = max(240, ($padY * 2) + (count($rows) * $nodeH) + (max(0, count($rows) - 1) * $rowGapY));

        $positionedNodes = [];
        foreach ($rows as $rIdx => $rowKeys) {
            $rowCount = count($rowKeys);
            $rowW = ($rowCount * $nodeW) + (($rowCount - 1) * $gapX);
            $startX = (int) round(($svgW - $rowW) / 2);
            $y = $padY + $rIdx * ($nodeH + $rowGapY);

            foreach ($rowKeys as $cIdx => $nKey) {
                $x = $startX + $cIdx * ($nodeW + $gapX);
                $node = $activeNodes[$nKey];
                $node['x'] = $x;
                $node['y'] = $y;
                $node['cx'] = $x + (int) ($nodeW / 2);
                $node['cy'] = $y + (int) ($nodeH / 2);
                $node['w'] = $nodeW;
                $node['h'] = $nodeH;
                $positionedNodes[$nKey] = $node;
            }
        }

        // Attach endpoint coordinates to each edge
        $finalEdges = [];
        foreach ($edges as $e) {
            if (! isset($positionedNodes[$e['source']], $positionedNodes[$e['target']])) {
                continue;
            }
            $s = $positionedNodes[$e['source']];
            $t = $positionedNodes[$e['target']];
            $e['x1'] = $s['cx'];
            $e['y1'] = $s['cy'];
            $e['x2'] = $t['cx'];
            $e['y2'] = $t['cy'];
            $e['mx'] = (int) round(($s['cx'] + $t['cx']) / 2);
            $e['my'] = (int) round(($s['cy'] + $t['cy']) / 2);
            $finalEdges[] = $e;
        }

        return [
            'width' => $svgW,
            'height' => $svgH,
            'nodes' => array_values($positionedNodes),
            'edges' => $finalEdges,
            'adjacencies' => $adjacencies,
        ];
    }

    /**
     * Backward-compatible wrapper calling idempotent syncLibreNmsCustomMap().
     *
     * @param array<int, array<string, mixed>> $siteDevices
     */
    public function generateLibreNmsCustomMap(int $locationId, string $locationName, array $siteDevices): ?int
    {
        $res = $this->syncLibreNmsCustomMap($locationId, $locationName, $siteDevices, true);

        return $res['map_id'];
    }

    /**
     * Idempotently create OR update a native LibreNMS Custom Map from a site's LLDP/CDP topology.
     *
     * When `$preserveLayout` is true (default), any node whose `device_id` already exists on the map
     * KEEPS its manually adjusted `(x_pos, y_pos)` coordinates — while new switches and updated LLDP
     * links are synced automatically.
     *
     * @param array<int, array<string, mixed>> $siteDevices
     * @return array{map_id:?int, action:'created'|'updated'|'skipped', nodes:int, edges:int}
     */
    /**
     * Compare Curated Logical Map (Custom Map) vs Live Discovered LLDP/CDP Topology
     * to surface documentation drift as an actionable compliance check (4.3).
     *
     * @param array<int, array{device_id:int, hostname:string}> $curatedDevices
     * @param array<int, array<string, mixed>> $discoveredNodes
     * @return array{
     *   has_curated_map: bool,
     *   in_sync: bool,
     *   compliance_pct: ?float,
     *   undocumented_devices: array<int, array{device_id:int, hostname:string}>,
     *   missing_from_discovery: array<int, array{device_id:int, hostname:string}>
     * }
     */
    public static function computeTopologyDrift(array $curatedDevices, array $discoveredNodes): array
    {
        if ($curatedDevices === []) {
            return [
                'has_curated_map' => false,
                'in_sync' => false,
                'compliance_pct' => null,
                'undocumented_devices' => [],
                'missing_from_discovery' => [],
            ];
        }

        $curatedById = [];
        foreach ($curatedDevices as $cd) {
            $id = (int) ($cd['device_id'] ?? 0);
            if ($id > 0) {
                $curatedById[$id] = (string) ($cd['hostname'] ?? ('device-'.$id));
            }
        }

        $discoveredById = [];
        foreach ($discoveredNodes as $dn) {
            if (! empty($dn['external'])) {
                continue;
            }
            $id = (int) ($dn['device_id'] ?? 0);
            if ($id > 0) {
                $discoveredById[$id] = (string) (($dn['hostname'] ?? '') ?: ($dn['label'] ?? 'device-'.$id));
            }
        }

        $undocumented = [];
        foreach ($discoveredById as $id => $host) {
            if (! isset($curatedById[$id])) {
                $undocumented[] = ['device_id' => $id, 'hostname' => $host];
            }
        }

        $missing = [];
        foreach ($curatedById as $id => $host) {
            if (! isset($discoveredById[$id])) {
                $missing[] = ['device_id' => $id, 'hostname' => $host];
            }
        }

        $unionCount = count($curatedById + $discoveredById);
        $matchedCount = count(array_intersect_key($curatedById, $discoveredById));
        $pct = $unionCount > 0 ? round(($matchedCount / $unionCount) * 100.0, 1) : 100.0;

        return [
            'has_curated_map' => true,
            'in_sync' => $undocumented === [] && $missing === [],
            'compliance_pct' => $pct,
            'undocumented_devices' => $undocumented,
            'missing_from_discovery' => $missing,
        ];
    }

    /**
     * Load device IDs currently placed on a site's primary Custom Map for drift comparison.
     *
     * @return array<int, array{device_id:int, hostname:string}>
     */
    public function getCustomMapDevices(int $customMapId): array
    {
        if ($customMapId <= 0) {
            return [];
        }
        try {
            if (! Schema::hasTable('custom_map_nodes')) {
                return [];
            }

            return DB::table('custom_map_nodes as n')
                ->leftJoin('devices as d', 'd.device_id', '=', 'n.device_id')
                ->where('n.custom_map_id', $customMapId)
                ->whereNotNull('n.device_id')
                ->get(['n.device_id', 'd.hostname', 'n.label'])
                ->map(static fn ($r): array => [
                    'device_id' => (int) $r->device_id,
                    'hostname' => (string) (($r->hostname ?? '') ?: ($r->label ?? 'device-'.$r->device_id)),
                ])
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Pure non-destructive diff planner for LibreNMS Custom Map synchronization (unit-testable).
     *
     * Rules enforced (3.10):
     *  - Manually created nodes (not in `$manifest['managed_node_ids']`) are NEVER modified or deleted.
     *  - Manually created edges (not in `$manifest['managed_edge_ids']`) are NEVER deleted.
     *  - Temporarily missing managed nodes (< `$retentionDays`) are marked as missing rather than deleted.
     *  - Only managed nodes missing >= `$retentionDays` (or whose device was decommissioned) are pruned.
     *
    /**
     * Resolve immutable `location_id -> custom_map_id` binding when syncing a site
     * (handles site renames by updating the existing map in place rather than duplicating it).
     *
     * @param array<int, array{location_id:int, custom_map_id:int, map_name:string}> $existingBindings
     * @return array{action:'update'|'create', custom_map_id:?int, next_map_name:string}
     */
    public static function resolveMapBindingForSite(int $locationId, string $currentSiteName, array $existingBindings): array
    {
        $cleanName = trim($currentSiteName) !== '' ? trim($currentSiteName) : 'Site #'.$locationId;
        $nextName = 'OpsHub - '.$cleanName;

        foreach ($existingBindings as $b) {
            if ((int) ($b['location_id'] ?? 0) === $locationId && (int) ($b['custom_map_id'] ?? 0) > 0) {
                return [
                    'action' => 'update',
                    'custom_map_id' => (int) $b['custom_map_id'],
                    'next_map_name' => $nextName,
                ];
            }
        }

        return [
            'action' => 'create',
            'custom_map_id' => null,
            'next_map_name' => $nextName,
        ];
    }

    /**
     * @param array<int, array{id:int, device_id:?int, label:string}> $existingNodes
     * @param array<int, array{id:int, node1_id:int, node2_id:int, port_id:?int}> $existingEdges
     * @param array<int, int> $activeDiscoveredNodeIds Existing CustomMapNode IDs matched in current LLDP run.
     * @param array<int, string> $activeEdgeSignatures Canonical `"min(n1,n2):max(n1,n2):port_id"` of current LLDP edges.
     * @param array{managed_node_ids?:array<int,int>, managed_edge_ids?:array<int,int>, missing_since?:array<string,string>} $manifest
     * @return array{
     *   preserved_manual_node_ids: array<int, int>,
     *   preserved_manual_edge_ids: array<int, int>,
     *   mark_missing_node_ids: array<int, int>,
     *   delete_node_ids: array<int, int>,
     *   delete_edge_ids: array<int, int>,
     *   next_missing_since: array<string, string>
     * }
     */
    public static function planCustomMapDiff(
        array $existingNodes,
        array $existingEdges,
        array $activeDiscoveredNodeIds,
        array $activeEdgeSignatures,
        array $manifest,
        int $retentionDays = 7,
        ?int $now = null,
    ): array {
        $nowTs = $now ?? time();
        $nowIso = gmdate('c', $nowTs);
        $retentionSec = max(1, $retentionDays) * 86400;

        $managedNodeSet = array_fill_keys(array_map('intval', $manifest['managed_node_ids'] ?? []), true);
        $managedEdgeSet = array_fill_keys(array_map('intval', $manifest['managed_edge_ids'] ?? []), true);
        $missingSince = is_array($manifest['missing_since'] ?? null) ? $manifest['missing_since'] : [];
        $activeNodeSet = array_fill_keys($activeDiscoveredNodeIds, true);
        $activeEdgeSet = array_fill_keys($activeEdgeSignatures, true);

        $manualNodes = [];
        $markMissing = [];
        $deleteNodes = [];
        $nextMissing = [];

        foreach ($existingNodes as $en) {
            $nid = (int) $en['id'];
            if (isset($activeNodeSet[$nid])) {
                continue; // Active discovered node -> clear any missing timestamp
            }
            if (! isset($managedNodeSet[$nid])) {
                $manualNodes[] = $nid; // Manually created node (WAN cloud, unmanaged switch, OT) -> NEVER touch!
                continue;
            }

            $key = (string) $nid;
            $firstMissing = isset($missingSince[$key]) ? strtotime((string) $missingSince[$key]) : false;
            if ($firstMissing !== false && ($nowTs - $firstMissing) >= $retentionSec) {
                $deleteNodes[] = $nid;
            } else {
                $markMissing[] = $nid;
                $nextMissing[$key] = $firstMissing !== false ? (string) $missingSince[$key] : $nowIso;
            }
        }

        $manualEdges = [];
        $deleteEdges = [];
        $hasCurrentEdges = $activeEdgeSignatures !== [];

        foreach ($existingEdges as $ee) {
            $eid = (int) $ee['id'];
            if (! isset($managedEdgeSet[$eid])) {
                $manualEdges[] = $eid; // Manually drawn fiber/WAN edge -> NEVER delete!
                continue;
            }
            // If current discovery returned 0 edges temporarily, do not wipe existing managed edges
            if (! $hasCurrentEdges) {
                continue;
            }
            $a = min((int) $ee['node1_id'], (int) $ee['node2_id']);
            $b = max((int) $ee['node1_id'], (int) $ee['node2_id']);
            $sig = $a.':'.$b.':'.((int) ($ee['port_id'] ?? 0));
            if (! isset($activeEdgeSet[$sig])) {
                $deleteEdges[] = $eid;
            }
        }

        return [
            'preserved_manual_node_ids' => $manualNodes,
            'preserved_manual_edge_ids' => $manualEdges,
            'mark_missing_node_ids' => $markMissing,
            'delete_node_ids' => $deleteNodes,
            'delete_edge_ids' => $deleteEdges,
            'next_missing_since' => $nextMissing,
        ];
    }

    /**
     * Non-destructive, idempotent sync of a site's LLDP/CDP topology into a native LibreNMS Custom Map.
     *
     * - Identifies maps by immutable `location_id -> custom_map_id` (site renames never duplicate maps).
     * - Preserves manually positioned coordinates, manually created nodes, and manually drawn edges.
     * - Marks temporarily missing managed devices instead of deleting them immediately (7-day retention).
     *
     * @param array<int, array<string, mixed>> $siteDevices
     * @return array{map_id:?int, action:'created'|'updated'|'skipped', nodes:int, edges:int}
     */
    public function syncLibreNmsCustomMap(
        int $locationId,
        string $locationName,
        array $siteDevices,
        bool $preserveLayout = true,
        int $minLinks = 0,
        int $retentionDays = 7,
    ): array {
        if (! class_exists(CustomMap::class) || ! Schema::hasTable('custom_maps')) {
            return ['map_id' => null, 'action' => 'skipped', 'nodes' => 0, 'edges' => 0];
        }

        $graph = $this->buildForSite($siteDevices);
        if ($graph['nodes'] === [] || count($graph['edges']) < $minLinks) {
            return ['map_id' => null, 'action' => 'skipped', 'nodes' => count($graph['nodes']), 'edges' => count($graph['edges'])];
        }

        $mapName = mb_substr($locationName.' — Auto LLDP', 0, 96);
        $manifests = $this->readMapManifests();
        $locManifest = $manifests[(string) $locationId] ?? [];

        return DB::transaction(function () use ($locationId, $locationName, $mapName, $graph, $preserveLayout, $retentionDays, $locManifest, &$manifests): array {
            // 1. Identify map by immutable location_id -> custom_map_id first (survives site renames!)
            $existing = null;
            if (! empty($locManifest['custom_map_id'])) {
                $existing = CustomMap::query()->where('custom_map_id', (int) $locManifest['custom_map_id'])->first();
            }
            if ($existing === null) {
                $existing = CustomMap::query()
                    ->where('name', $mapName)
                    ->where('menu_group', 'Ops Hub Sites')
                    ->first();
            }

            $action = $existing !== null ? 'updated' : 'created';
            $map = $existing ?? new CustomMap();

            if ($existing === null) {
                $map->name = $mapName;
                $map->menu_group = 'Ops Hub Sites';
                $map->width = max(1200, $graph['width'] + 120).'px';
                $map->height = max(700, $graph['height'] + 120).'px';
                $map->node_align = 10;
                $map->edge_separation = 10;
                $map->reverse_arrows = 0;
                $map->background_type = 'none';
                $map->options = [
                    'interaction' => ['dragNodes' => true, 'dragView' => true, 'zoomView' => true],
                    'manipulation' => ['enabled' => false],
                    'physics' => ['enabled' => false],
                ];
                $map->newnodeconfig = [
                    'borderWidth' => 2,
                    'font' => ['color' => '#f8fafc', 'size' => 14, 'face' => 'arial'],
                    'shape' => 'box',
                    'size' => 25,
                    'label' => true,
                ];
                $map->newedgeconfig = [
                    'arrows' => ['to' => ['enabled' => false]],
                    'smooth' => ['type' => 'dynamic'],
                    'font' => ['color' => '#94a3b8', 'size' => 11, 'face' => 'arial', 'align' => 'horizontal'],
                    'label' => true,
                ];
                $map->save();
            } elseif ($map->name !== $mapName && $map->menu_group === 'Ops Hub Sites') {
                // Keep name synced if site was renamed, without creating a duplicate map
                $map->name = $mapName;
                $map->save();
            }

            $existingNodeModels = $existing !== null
                ? CustomMapNode::query()->where('custom_map_id', $map->custom_map_id)->get()
                : collect();
            $existingEdgeModels = $existing !== null
                ? CustomMapEdge::query()->where('custom_map_id', $map->custom_map_id)->get()
                : collect();

            $existingByDevice = [];
            $existingByLabel = [];
            $existingNodeSummary = [];
            foreach ($existingNodeModels as $en) {
                $existingNodeSummary[] = [
                    'id' => (int) $en->custom_map_node_id,
                    'device_id' => $en->device_id !== null ? (int) $en->device_id : null,
                    'label' => (string) $en->label,
                ];
                if ($en->device_id !== null) {
                    $existingByDevice[(int) $en->device_id] = $en;
                } else {
                    $existingByLabel[strtolower((string) $en->label)] = $en;
                }
            }

            $nodeIdByKey = [];
            $activeManagedNodeIds = [];
            foreach ($graph['nodes'] as $n) {
                $devId = isset($n['device_id']) && is_numeric($n['device_id']) ? (int) $n['device_id'] : null;
                $label = mb_substr((string) $n['label'], 0, 50);

                $cmNode = ($devId !== null && isset($existingByDevice[$devId]))
                    ? $existingByDevice[$devId]
                    : ($existingByLabel[strtolower($label)] ?? new CustomMapNode());

                $isNew = ! $cmNode->exists;
                $cmNode->custom_map_id = $map->custom_map_id;
                $cmNode->device_id = $devId;
                $cmNode->label = $label;
                if ($isNew || ! $preserveLayout) {
                    $cmNode->style = 'box';
                    $cmNode->size = 25;
                    $cmNode->border_width = 2;
                    $cmNode->text_face = 'arial';
                    $cmNode->text_size = 14;
                    $cmNode->text_colour = '#f8fafc';
                    $cmNode->colour_bg = ! empty($n['external']) ? '#334155' : '#1e3a5f';
                    $cmNode->colour_bdr = ! empty($n['external']) ? '#64748b' : '#3b82f6';
                    $cmNode->x_pos = (int) $n['cx'];
                    $cmNode->y_pos = (int) $n['cy'];
                } else {
                    // Restore normal border if previously marked missing
                    $cmNode->colour_bdr = ! empty($n['external']) ? '#64748b' : '#3b82f6';
                }
                $cmNode->save();

                $nid = (int) $cmNode->custom_map_node_id;
                $nodeIdByKey[(string) $n['id']] = $nid;
                $activeManagedNodeIds[] = $nid;
            }

            // Index existing edges so manually drawn edges are NEVER deleted and active edges are reused
            $existingEdgeBySig = [];
            $existingEdgeSummary = [];
            foreach ($existingEdgeModels as $ee) {
                $a = min((int) $ee->custom_map_node1_id, (int) $ee->custom_map_node2_id);
                $b = max((int) $ee->custom_map_node1_id, (int) $ee->custom_map_node2_id);
                $sig = $a.':'.$b.':'.((int) ($ee->port_id ?? 0));
                $existingEdgeBySig[$sig] = $ee;
                $existingEdgeSummary[] = [
                    'id' => (int) $ee->custom_map_edge_id,
                    'node1_id' => (int) $ee->custom_map_node1_id,
                    'node2_id' => (int) $ee->custom_map_node2_id,
                    'port_id' => $ee->port_id !== null ? (int) $ee->port_id : null,
                ];
            }

            $activeEdgeSigs = [];
            $activeManagedEdgeIds = [];
            foreach ($graph['edges'] as $e) {
                $n1 = $nodeIdByKey[(string) $e['source']] ?? null;
                $n2 = $nodeIdByKey[(string) $e['target']] ?? null;
                if ($n1 === null || $n2 === null) {
                    continue;
                }
                $portId = $e['port_id'] ?? null;
                $sig = min($n1, $n2).':'.max($n1, $n2).':'.((int) ($portId ?? 0));
                $activeEdgeSigs[] = $sig;

                if (isset($existingEdgeBySig[$sig])) {
                    $activeManagedEdgeIds[] = (int) $existingEdgeBySig[$sig]->custom_map_edge_id;
                    continue;
                }

                $cmEdge = new CustomMapEdge();
                $cmEdge->custom_map_id = $map->custom_map_id;
                $cmEdge->custom_map_node1_id = $n1;
                $cmEdge->custom_map_node2_id = $n2;
                $cmEdge->port_id = $portId;
                $cmEdge->reverse = false;
                $cmEdge->style = 'dynamic';
                $cmEdge->showpct = true;
                $cmEdge->text_face = 'arial';
                $cmEdge->text_size = 11;
                $cmEdge->text_colour = '#94a3b8';
                $cmEdge->mid_x = (int) $e['mx'];
                $cmEdge->mid_y = (int) $e['my'];
                $cmEdge->save();
                $activeManagedEdgeIds[] = (int) $cmEdge->custom_map_edge_id;
            }

            // Apply non-destructive diff: NEVER remove manual nodes or manual edges!
            $diff = self::planCustomMapDiff(
                $existingNodeSummary,
                $existingEdgeSummary,
                $activeManagedNodeIds,
                $activeEdgeSigs,
                $locManifest,
                $retentionDays,
            );

            if ($diff['delete_edge_ids'] !== []) {
                CustomMapEdge::query()->whereIn('custom_map_edge_id', $diff['delete_edge_ids'])->delete();
            }
            if ($diff['mark_missing_node_ids'] !== []) {
                CustomMapNode::query()
                    ->whereIn('custom_map_node_id', $diff['mark_missing_node_ids'])
                    ->update(['colour_bdr' => '#f59e0b']);
            }
            if ($diff['delete_node_ids'] !== []) {
                CustomMapNode::query()->whereIn('custom_map_node_id', $diff['delete_node_ids'])->delete();
            }

            // Persist managed node/edge IDs + missing timestamps keyed by immutable location_id
            $allManagedNodes = array_values(array_unique(array_merge($activeManagedNodeIds, $diff['mark_missing_node_ids'])));
            $manifests[(string) $locationId] = [
                'custom_map_id' => (int) $map->custom_map_id,
                'managed_node_ids' => $allManagedNodes,
                'managed_edge_ids' => array_values(array_unique($activeManagedEdgeIds)),
                'missing_since' => $diff['next_missing_since'],
                'updated_at' => gmdate('c'),
            ];
            $this->writeMapManifests($manifests);

            (new SiteAggregatorService())->linkCustomMapToSite($locationId, (int) $map->custom_map_id, $locationName.' (Auto LLDP)');

            return [
                'map_id' => (int) $map->custom_map_id,
                'action' => $action,
                'nodes' => count($activeManagedNodeIds),
                'edges' => count($activeManagedEdgeIds),
            ];
        });
    }

    /** @return array<string, array<string, mixed>> */
    private function readMapManifests(): array
    {
        $path = (new SnapshotStore())->storageDirectory().'/custom_map_sync_manifest.json';
        if (! is_file($path)) {
            return [];
        }
        $decoded = json_decode((string) @file_get_contents($path), true);

        return is_array($decoded) ? $decoded : [];
    }

    /** @param array<string, array<string, mixed>> $manifests */
    private function writeMapManifests(array $manifests): void
    {
        $path = (new SnapshotStore())->storageDirectory().'/custom_map_sync_manifest.json';
        @file_put_contents($path, json_encode($manifests, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}');
    }

    /** @param array<int, int> $deviceIds @return array<int, array<string, mixed>> */
    private function querySiteLinks(array $deviceIds): array
    {
        try {
            if (! Schema::hasTable('links')) {
                return [];
            }

            return DB::table('links as lk')
                ->leftJoin('ports as p', 'p.port_id', '=', 'lk.local_port_id')
                ->leftJoin('ports_statistics as ps', 'ps.port_id', '=', 'p.port_id')
                ->leftJoin('devices as rd', 'rd.device_id', '=', 'lk.remote_device_id')
                ->whereIn('lk.local_device_id', $deviceIds)
                ->where('lk.active', 1)
                ->limit(400)
                ->get([
                    'lk.local_device_id',
                    'lk.local_port_id',
                    'lk.remote_device_id',
                    'lk.remote_hostname',
                    'lk.remote_port',
                    'lk.protocol',
                    'p.ifName as local_ifName',
                    'p.ifOperStatus',
                    'p.ifSpeed',
                    'rd.status as remote_status',
                    DB::raw('CASE WHEN p.ifSpeed > 0 THEN GREATEST(COALESCE(p.ifInOctets_rate,0), COALESCE(p.ifOutOctets_rate,0)) * 8 / p.ifSpeed * 100 ELSE 0 END as util_pct'),
                    DB::raw('(COALESCE(p.ifInErrors_delta,0) + COALESCE(p.ifOutErrors_delta,0) + COALESCE(ps.ifInDiscards_delta,0) + COALESCE(ps.ifOutDiscards_delta,0)) as err_discards'),
                ])
                ->map(static fn ($r): array => (array) $r)
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    /** @param array<int, int> $deviceIds @return array<int, array{parent_id:int, parent_host:string, child_id:int, child_host:string, child_status:int}> */
    private function querySiteDependencies(array $deviceIds): array
    {
        try {
            if (! Schema::hasTable('device_relationships')) {
                return [];
            }

            return DB::table('device_relationships as dr')
                ->join('devices as p', 'p.device_id', '=', 'dr.parent_device_id')
                ->join('devices as c', 'c.device_id', '=', 'dr.child_device_id')
                ->where(function ($w) use ($deviceIds): void {
                    $w->whereIn('dr.parent_device_id', $deviceIds)->orWhereIn('dr.child_device_id', $deviceIds);
                })
                ->limit(100)
                ->get(['p.device_id as parent_id', 'p.hostname as parent_host', 'c.device_id as child_id', 'c.hostname as child_host', 'c.status as child_status'])
                ->map(static fn ($r): array => [
                    'parent_id' => (int) $r->parent_id,
                    'parent_host' => (string) $r->parent_host,
                    'child_id' => (int) $r->child_id,
                    'child_host' => (string) $r->child_host,
                    'child_status' => (int) $r->child_status,
                ])
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    /** @param array<string, mixed> $node */
    private static function assignTier(array $node, int $maxDegree): int
    {
        $name = strtolower((string) ($node['label'] ?? '').' '.(string) ($node['hostname'] ?? ''));
        $type = strtolower((string) ($node['type'] ?? ''));

        if (! empty($node['external']) || $type === 'firewall' || preg_match('/\b(fw|fgt|wan|edge|rtr|router|gw|border)\b/i', $name)) {
            return 0;
        }
        if (preg_match('/(core|cr|dist|spine)/i', $name) || ($maxDegree >= 3 && (int) $node['degree'] >= max(3, (int) ceil($maxDegree * 0.6)))) {
            return 1;
        }
        if ((int) $node['degree'] >= 2) {
            return 2;
        }

        return 3;
    }

    private static function shortName(string $host): string
    {
        $short = explode('.', trim($host))[0];

        return mb_substr($short !== '' ? $short : $host, 0, 20);
    }

    private static function formatSpeed(float $bps): string
    {
        if ($bps >= 1_000_000_000) {
            return round($bps / 1_000_000_000, 1).'G';
        }
        if ($bps >= 1_000_000) {
            return round($bps / 1_000_000, 0).'M';
        }

        return '';
    }
}

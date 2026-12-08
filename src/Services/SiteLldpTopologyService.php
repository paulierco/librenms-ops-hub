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
    public function buildForSite(array $siteDevices): array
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

        return array_merge(self::layoutGraph($deviceMap, $rawLinks), ['dependencies' => $deps]);
    }

    /**
     * Pure hierarchical layout + bidirectional deduplication & parallel link aggregation (unit-testable).
     *
     * @param array<int, array<string, mixed>> $deviceMap Keyed by device_id
     * @param array<int, array<string, mixed>> $rawLinks
     * @return array{
     *   width: int,
     *   height: int,
     *   nodes: array<int, array<string, mixed>>,
     *   edges: array<int, array<string, mixed>>,
     *   adjacencies: array<int, array<string, mixed>>
     * }
     */
    public static function layoutGraph(array $deviceMap, array $rawLinks): array
    {
        $nodes = [];
        foreach ($deviceMap as $did => $d) {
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
                // Directly connected upstream/remote LibreNMS device in another location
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
    public function syncLibreNmsCustomMap(
        int $locationId,
        string $locationName,
        array $siteDevices,
        bool $preserveLayout = true,
        int $minLinks = 0,
    ): array {
        if (! class_exists(CustomMap::class) || ! Schema::hasTable('custom_maps')) {
            return ['map_id' => null, 'action' => 'skipped', 'nodes' => 0, 'edges' => 0];
        }

        $graph = $this->buildForSite($siteDevices);
        if ($graph['nodes'] === [] || count($graph['edges']) < $minLinks) {
            return ['map_id' => null, 'action' => 'skipped', 'nodes' => count($graph['nodes']), 'edges' => count($graph['edges'])];
        }

        $mapName = mb_substr($locationName.' — Auto LLDP', 0, 96);

        return DB::transaction(function () use ($locationId, $locationName, $mapName, $graph, $preserveLayout): array {
            $existing = CustomMap::query()
                ->where('name', $mapName)
                ->where('menu_group', 'Ops Hub Sites')
                ->first();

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
            }

            // Index existing nodes by device_id (or label) so manual coordinates are preserved
            $existingByDevice = [];
            $existingByLabel = [];
            if ($existing !== null) {
                foreach (CustomMapNode::query()->where('custom_map_id', $map->custom_map_id)->get() as $en) {
                    if ($en->device_id !== null) {
                        $existingByDevice[(int) $en->device_id] = $en;
                    } else {
                        $existingByLabel[strtolower((string) $en->label)] = $en;
                    }
                }
            }

            $nodeIdByKey = [];
            $keptNodeIds = [];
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
                }
                $cmNode->save();

                $nid = (int) $cmNode->custom_map_node_id;
                $nodeIdByKey[(string) $n['id']] = $nid;
                $keptNodeIds[] = $nid;
            }

            // Refresh edges to reflect current LLDP/CDP links
            CustomMapEdge::query()->where('custom_map_id', $map->custom_map_id)->delete();

            // Remove nodes for devices no longer present in this site's topology
            if ($keptNodeIds !== []) {
                CustomMapNode::query()
                    ->where('custom_map_id', $map->custom_map_id)
                    ->whereNotIn('custom_map_node_id', $keptNodeIds)
                    ->delete();
            }

            $edgeCount = 0;
            foreach ($graph['edges'] as $e) {
                $n1 = $nodeIdByKey[(string) $e['source']] ?? null;
                $n2 = $nodeIdByKey[(string) $e['target']] ?? null;
                if ($n1 === null || $n2 === null) {
                    continue;
                }
                $cmEdge = new CustomMapEdge();
                $cmEdge->custom_map_id = $map->custom_map_id;
                $cmEdge->custom_map_node1_id = $n1;
                $cmEdge->custom_map_node2_id = $n2;
                $cmEdge->port_id = $e['port_id'] ?? null;
                $cmEdge->reverse = false;
                $cmEdge->style = 'dynamic';
                $cmEdge->showpct = true;
                $cmEdge->text_face = 'arial';
                $cmEdge->text_size = 11;
                $cmEdge->text_colour = '#94a3b8';
                $cmEdge->mid_x = (int) $e['mx'];
                $cmEdge->mid_y = (int) $e['my'];
                $cmEdge->save();
                $edgeCount++;
            }

            (new SiteAggregatorService())->linkCustomMapToSite($locationId, (int) $map->custom_map_id, $locationName.' (Auto LLDP)');

            return [
                'map_id' => (int) $map->custom_map_id,
                'action' => $action,
                'nodes' => count($keptNodeIds),
                'edges' => $edgeCount,
            ];
        });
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

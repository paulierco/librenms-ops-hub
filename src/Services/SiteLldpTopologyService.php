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
     * Modern, high-contrast link utilization color palette for native LibreNMS Custom Maps.
     * Replaces LibreNMS's pitch-black 0% and neon-green low-traffic defaults with calm NOC colors.
     *
     * @var array<string, string>
     */
    public const DEFAULT_LEGEND_COLOURS = [
        '-2' => '#dc2626',
        '-1' => '#94a3b8',
        '0' => '#3b82f6',
        '10' => '#22c55e',
        '40' => '#84cc16',
        '65' => '#f59e0b',
        '85' => '#ef4444',
    ];

    /**
     * Role-distinct high-contrast node styles compatible with BOTH Light & Dark LibreNMS canvases
     * AND LibreNMS's `darkred` (down) / `darkorange` (warning) status text overrides.
     *
     * @return array{bg:string, border:string, text:string, border_width:int, font_size:int, badge:string}
     */
    public static function nodeStyleForRole(string $role): array
    {
        return match ($role) {
            'firewall' => ['bg' => '#eef2ff', 'border' => '#4f46e5', 'text' => '#1e1b4b', 'border_width' => 3, 'font_size' => 14, 'badge' => 'FW / WAN'],
            'core' => ['bg' => '#dbeafe', 'border' => '#2563eb', 'text' => '#1e3a8a', 'border_width' => 3, 'font_size' => 14, 'badge' => 'CORE'],
            'distribution' => ['bg' => '#ecfeff', 'border' => '#0891b2', 'text' => '#164e63', 'border_width' => 2, 'font_size' => 13, 'badge' => 'DIST'],
            'access' => ['bg' => '#f0fdf4', 'border' => '#16a34a', 'text' => '#14532d', 'border_width' => 2, 'font_size' => 13, 'badge' => 'SW'],
            'wireless' => ['bg' => '#fefce8', 'border' => '#ca8a04', 'text' => '#713f12', 'border_width' => 2, 'font_size' => 12, 'badge' => 'AP'],
            'server' => ['bg' => '#faf5ff', 'border' => '#9333ea', 'text' => '#581c87', 'border_width' => 2, 'font_size' => 12, 'badge' => 'SRV'],
            default => ['bg' => '#f1f5f9', 'border' => '#64748b', 'text' => '#334155', 'border_width' => 2, 'font_size' => 13, 'badge' => 'EXT'],
        };
    }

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

            $rawLocalPort = trim((string) (($l['local_ifName'] ?? '') ?: ($l['local_ifDescr'] ?? '')));
            $rawRemotePort = trim((string) (($l['remote_ifName'] ?? '') ?: ($l['remote_port'] ?? '') ?: ($l['remote_ifDescr'] ?? '')));
            $localPort = $rawLocalPort !== '' ? $rawLocalPort : 'port';
            $remotePort = $rawRemotePort;
            $shortLocal = self::shortPortName($rawLocalPort);
            $shortRemote = self::shortPortName($rawRemotePort);
            $speedBps = (float) ($l['ifSpeed'] ?? 0);
            $utilPct = (float) ($l['util_pct'] ?? 0);
            $errors = (int) ($l['err_discards'] ?? 0);
            $operUp = strtolower((string) ($l['ifOperStatus'] ?? 'up')) === 'up';

            $linkStatus = ! $operUp ? 'down' : ($errors > 0 || $utilPct >= 80.0 ? 'degraded' : 'up');
            $pairA = strcmp($srcKey, $dstKey) <= 0 ? $srcKey : $dstKey;
            $pairB = strcmp($srcKey, $dstKey) <= 0 ? $dstKey : $srcKey;
            $bucketKey = $pairA.'|'.$pairB;

            // Align port names with canonical bucket direction (pairA -> pairB)
            $pSrc = $srcKey === $pairA ? $shortLocal : $shortRemote;
            $pDst = $srcKey === $pairA ? $shortRemote : $shortLocal;
            $rawSrc = $srcKey === $pairA ? $localPort : $remotePort;
            $rawDst = $srcKey === $pairA ? $remotePort : $localPort;
            $portSig = strtolower(($pSrc !== '' ? $pSrc : $rawSrc).'|'.($pDst !== '' ? $pDst : $rawDst));

            if (! isset($edgeBuckets[$bucketKey])) {
                $edgeBuckets[$bucketKey] = [
                    'source' => $pairA,
                    'target' => $pairB,
                    'port_id' => ! empty($l['local_port_id']) ? (int) $l['local_port_id'] : null,
                    'link_count' => 0,
                    'seen_ports' => [],
                    'port_pairs' => [],
                    'max_util' => 0.0,
                    'total_speed_bps' => 0.0,
                    'errors' => 0,
                    'status' => 'up',
                    'pairs' => [],
                ];
            }

            // Merge asymmetric LLDP duplicate (e.g. one side sent MAC as remote_port, reverse side sent real port name)
            $mergedExisting = false;
            if (! isset($edgeBuckets[$bucketKey]['seen_ports'][$portSig])) {
                foreach ($edgeBuckets[$bucketKey]['port_pairs'] as $ppIdx => $pp) {
                    $srcMatch = $pSrc !== '' && $pp['src'] !== '' && strcasecmp($pSrc, $pp['src']) === 0;
                    $dstMatch = $pDst !== '' && $pp['dst'] !== '' && strcasecmp($pDst, $pp['dst']) === 0;
                    if (($srcMatch && ($pDst === '' || $pp['dst'] === '')) || ($dstMatch && ($pSrc === '' || $pp['src'] === ''))) {
                        if ($pp['src'] === '' && $pSrc !== '') {
                            $edgeBuckets[$bucketKey]['port_pairs'][$ppIdx]['src'] = $pSrc;
                        }
                        if ($pp['dst'] === '' && $pDst !== '') {
                            $edgeBuckets[$bucketKey]['port_pairs'][$ppIdx]['dst'] = $pDst;
                        }
                        $edgeBuckets[$bucketKey]['seen_ports'][$portSig] = true;
                        $mergedExisting = true;
                        break;
                    }
                }
            }

            if (! $mergedExisting && ! isset($edgeBuckets[$bucketKey]['seen_ports'][$portSig])) {
                $edgeBuckets[$bucketKey]['seen_ports'][$portSig] = true;
                $edgeBuckets[$bucketKey]['port_pairs'][] = ['src' => $pSrc, 'dst' => $pDst];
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

        // Compute node degrees & undirected adjacency
        $edges = [];
        $adj = [];
        foreach ($edgeBuckets as $eb) {
            $u = $eb['source'];
            $v = $eb['target'];
            $nodes[$u]['degree']++;
            $nodes[$v]['degree']++;
            $adj[$u][$v] = true;
            $adj[$v][$u] = true;
            $perLinkSpd = self::formatSpeed($eb['total_speed_bps'] / max(1, $eb['link_count']));
            $cntPrefix = $eb['link_count'] > 1 ? ($eb['link_count'].'x ') : '';
            $speedLabel = trim($cntPrefix.$perLinkSpd);
            $utilTxt = $eb['max_util'] > 0 ? (' · '.round($eb['max_util'], 0).'%') : '';
            $edgeWidth = ($eb['total_speed_bps'] >= 10_000_000_000 || $eb['link_count'] > 1)
                ? 3.5
                : ($eb['total_speed_bps'] >= 1_000_000_000 ? 2.5 : 1.5);
            $srcPorts = array_values(array_unique(array_filter(array_column($eb['port_pairs'], 'src'), static fn (string $p): bool => $p !== '')));
            $dstPorts = array_values(array_unique(array_filter(array_column($eb['port_pairs'], 'dst'), static fn (string $p): bool => $p !== '')));
            $edges[] = [
                'source' => $u,
                'target' => $v,
                'source_ports' => $srcPorts,
                'target_ports' => $dstPorts,
                'port_id' => $eb['port_id'],
                'link_count' => $eb['link_count'],
                'speed_bps' => $eb['total_speed_bps'],
                'speed_label' => $speedLabel,
                'edge_width' => $edgeWidth,
                'label' => trim($speedLabel.$utilTxt),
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

        $maxDegree = max(1, ...array_values(array_map(static fn (array $n): int => (int) $n['degree'], $activeNodes ?: [['degree' => 1]])));
        foreach ($activeNodes as $key => &$n) {
            $n['role'] = self::classifyRole($n, $maxDegree);
            $n['role_style'] = self::nodeStyleForRole($n['role']);
        }
        unset($n);

        // 1. True BFS topological layering from Firewall/Upstream/Core roots (+ dedicated isolated bottom tray)
        $rawTiers = self::assignTopologicalTiers($activeNodes, $adj);

        // 2. Sugiyama barycenter crossing minimization (4 alternating top-down / bottom-up sweeps)
        $orderedTiers = self::orderTiersByBarycenter($rawTiers, $activeNodes, $adj);

        // 3. Balanced sub-row wrapping (max 7 per row, split evenly so 9 becomes 5+4 instead of 7+2)
        $maxPerRow = 7;
        $rows = [];
        foreach ($orderedTiers as $tKeys) {
            $cnt = count($tKeys);
            if ($cnt <= $maxPerRow) {
                $rows[] = $tKeys;
            } else {
                $numSubRows = (int) ceil($cnt / $maxPerRow);
                $chunkSize = (int) ceil($cnt / $numSubRows);
                foreach (array_chunk($tKeys, $chunkSize) as $chunk) {
                    $rows[] = $chunk;
                }
            }
        }

        // 4. Generous breathing room + mathematically centered canvas (matches LibreNMS moveTo(w/2, h/2))
        $nodeW = 190;
        $nodeH = 50;
        $gapX = 88;
        $rowGapY = 185;
        $padX = 115;
        $padY = 115;

        $maxCols = max(1, ...array_map('count', $rows ?: [[]]));
        $contentW = ($maxCols * $nodeW) + (($maxCols - 1) * $gapX);
        $contentH = (count($rows) * $nodeH) + (max(0, count($rows) - 1) * $rowGapY);
        $svgW = max(1280, $contentW + ($padX * 2));
        $svgH = max(700, $contentH + ($padY * 2));
        $startY = (int) round(($svgH - $contentH) / 2);

        $positionedNodes = [];
        foreach ($rows as $rIdx => $rowKeys) {
            $rowCount = count($rowKeys);
            $rowW = ($rowCount * $nodeW) + (($rowCount - 1) * $gapX);
            $startX = (int) round(($svgW - $rowW) / 2);
            $y = $startY + $rIdx * ($nodeH + $rowGapY);

            foreach ($rowKeys as $cIdx => $nKey) {
                $x = $startX + $cIdx * ($nodeW + $gapX);
                $node = $activeNodes[$nKey];
                $node['x'] = $x;
                $node['y'] = $y;
                $node['cx'] = $x + (int) ($nodeW / 2);
                $node['cy'] = $y + (int) ($nodeH / 2);
                $node['w'] = $nodeW;
                $node['h'] = $nodeH;
                $node['row_idx'] = $rIdx;
                $node['col_idx'] = $cIdx;
                $positionedNodes[$nKey] = $node;
            }
        }

        // 5. Compute non-overlapping edge midpoints, PR #19973 staggered orthogonal VIA waypoints,
        //    and smooth cubic Bezier SVG paths so links never overlap or slice through switches.
        $oriented = [];
        $gapDiagonalGroups = [];
        $gapHasVertical = [];
        $skipSideGroups = ['left' => [], 'right' => []];
        $canvasMidX = $svgW / 2.0;

        foreach ($edges as $idx => $e) {
            if (! isset($positionedNodes[$e['source']], $positionedNodes[$e['target']])) {
                continue;
            }
            $s = $positionedNodes[$e['source']];
            $t = $positionedNodes[$e['target']];

            // Orient source above target (or left-to-right on same row) for consistent routing & port labels
            if ($s['row_idx'] > $t['row_idx'] || ($s['row_idx'] === $t['row_idx'] && $s['col_idx'] > $t['col_idx'])) {
                [$s, $t] = [$t, $s];
                $tmpSrc = $e['source'];
                $e['source'] = $e['target'];
                $e['target'] = $tmpSrc;
                $tmpPorts = $e['source_ports'] ?? [];
                $e['source_ports'] = $e['target_ports'] ?? [];
                $e['target_ports'] = $tmpPorts;
            }

            $rowDelta = abs($t['row_idx'] - $s['row_idx']);
            $colSpan = abs($t['col_idx'] - $s['col_idx']);

            $oriented[$idx] = [
                'edge' => $e,
                's' => $s,
                't' => $t,
                'row_delta' => $rowDelta,
                'col_span' => $colSpan,
            ];

            if ($rowDelta === 1 && abs($s['cx'] - $t['cx']) >= 12) {
                $gapKey = $s['row_idx'].':'.$t['row_idx'];
                $gapDiagonalGroups[$gapKey][] = [
                    'idx' => $idx,
                    's_col' => $s['col_idx'],
                    't_col' => $t['col_idx'],
                ];
            } elseif ($rowDelta === 1) {
                $gapKey = $s['row_idx'].':'.$t['row_idx'];
                $gapHasVertical[$gapKey] = true;
            } elseif ($rowDelta >= 2) {
                $midX = (int) round(($s['cx'] + $t['cx']) / 2);
                $sideKey = $midX >= $canvasMidX ? 'right' : 'left';
                $skipSideGroups[$sideKey][] = $idx;
            }
        }

        // Assign staggered horizontal bus lanes inside each tier gap so diagonal edges never overlap
        $busLaneByEdgeIdx = [];
        $busCountByEdgeIdx = [];
        foreach ($gapDiagonalGroups as $items) {
            usort($items, static fn (array $a, array $b): int => [$a['s_col'], $a['t_col'], $a['idx']] <=> [$b['s_col'], $b['t_col'], $b['idx']]);
            $count = count($items);
            foreach ($items as $lane => $item) {
                $busLaneByEdgeIdx[$item['idx']] = $lane;
                $busCountByEdgeIdx[$item['idx']] = $count;
            }
        }

        $skipLaneByEdgeIdx = [];
        foreach ($skipSideGroups as $sideIndices) {
            foreach ($sideIndices as $lane => $edgeIdx) {
                $skipLaneByEdgeIdx[$edgeIdx] = $lane;
            }
        }

        $finalEdges = [];
        foreach ($oriented as $idx => $entry) {
            $e = $entry['edge'];
            $s = $entry['s'];
            $t = $entry['t'];
            $rowDelta = $entry['row_delta'];
            $colSpan = $entry['col_span'];

            $e['x1'] = $s['cx'];
            $e['y1'] = $s['cy'];
            $e['x2'] = $t['cx'];
            $e['y2'] = $t['cy'];

            // Build orientation-aware port number labels (top/left port first, bottom/right port second)
            $srcPortTxt = self::formatPortList(is_array($e['source_ports'] ?? null) ? $e['source_ports'] : []);
            $dstPortTxt = self::formatPortList(is_array($e['target_ports'] ?? null) ? $e['target_ports'] : []);
            $e['source_port_label'] = $srcPortTxt;
            $e['target_port_label'] = $dstPortTxt;
            if ($rowDelta === 0) {
                if ($srcPortTxt !== '' && $dstPortTxt !== '') {
                    $portLabel = $srcPortTxt.' ↔ '.$dstPortTxt;
                } else {
                    $portLabel = $srcPortTxt !== '' ? $srcPortTxt : $dstPortTxt;
                }
            } else {
                if ($srcPortTxt !== '' && $dstPortTxt !== '') {
                    $portLabel = '↑ '.$srcPortTxt.' · ↓ '.$dstPortTxt;
                } elseif ($srcPortTxt !== '') {
                    $portLabel = '↑ '.$srcPortTxt;
                } elseif ($dstPortTxt !== '') {
                    $portLabel = '↓ '.$dstPortTxt;
                } else {
                    $portLabel = '';
                }
            }
            $e['port_label'] = $portLabel;
            $spdTxt = trim((string) ($e['speed_label'] ?? ''));
            $e['custom_map_label'] = $portLabel !== '' && $spdTxt !== ''
                ? $portLabel."\n".$spdTxt
                : ($portLabel !== '' ? $portLabel : $spdTxt);

            if ($rowDelta === 0) {
                // Same-row peer link (e.g. Core-1 <-> Core-2 or non-adjacent horizontal link): arch neatly above boxes
                $archLift = $colSpan <= 1 ? 66 : (70 + ($colSpan * 28));
                $bridgeY = max(26, (int) ($s['cy'] - $archLift));
                $e['mx'] = (int) round(($s['cx'] + $t['cx']) / 2);
                $e['my'] = $bridgeY;
                $e['edge_style'] = 'curvedCW';
                // PR #19973 VIA orthogonal U-bridge waypoints (node1 -> [x1, bridgeY] -> mid <- [x2, bridgeY] <- node2)
                $e['waypoints'] = [
                    'from' => [[(int) $s['cx'], $bridgeY]],
                    'to' => [[(int) $t['cx'], $bridgeY]],
                ];
                $topY1 = $s['y'];
                $topY2 = $t['y'];
                $ctrlY = max(18, (int) ($topY1 - ($archLift * 1.15)));
                $e['svg_path'] = sprintf('M %d %d Q %d %d %d %d', $s['cx'], $topY1, $e['mx'], $ctrlY, $t['cx'], $topY2);
                $e['label_x'] = $e['mx'];
                $e['label_y'] = (int) round(($topY1 + $ctrlY) / 2);
            } elseif ($rowDelta >= 2) {
                // Multi-tier skip link: step into clear row gap, route down outer corridor, avoid all intermediate boxes
                $midX = (int) round(($s['cx'] + $t['cx']) / 2);
                $midY = (int) round(($s['cy'] + $t['cy']) / 2);
                $side = $midX >= $canvasMidX ? 1 : -1;
                $skipLane = $skipLaneByEdgeIdx[$idx] ?? 0;
                $offsetX = $side * (55 + ($rowDelta * 18));
                $corridorBase = $side > 0
                    ? max($midX + $offsetX, (int) ($svgW - 86))
                    : min($midX + $offsetX, 86);
                $corridorX = $side > 0
                    ? min($svgW - 18, $corridorBase + ($skipLane * 14))
                    : max(18, $corridorBase - ($skipLane * 14));
                $y1Clear = (int) ($s['y'] + $s['h'] + min(64, 16 + ($skipLane * 12)));
                $y2Clear = (int) ($t['y'] - min(64, 16 + ($skipLane * 12)));
                $e['mx'] = $midX + $offsetX;
                $e['my'] = $midY;
                $e['edge_style'] = 'curvedCW';
                $e['via_mx'] = $corridorX;
                $e['via_my'] = $midY;
                $e['waypoints'] = [
                    'from' => [[(int) $s['cx'], $y1Clear], [$corridorX, $y1Clear]],
                    'to' => [[(int) $t['cx'], $y2Clear], [$corridorX, $y2Clear]],
                ];
                $y1Edge = $s['y'] + $s['h'];
                $y2Edge = $t['y'];
                $e['svg_path'] = sprintf('M %d %d Q %d %d %d %d', $s['cx'], $y1Edge, $e['mx'], $midY, $t['cx'], $y2Edge);
                $e['label_x'] = (int) round(($s['cx'] + (2 * $e['mx']) + $t['cx']) / 4);
                $e['label_y'] = $midY;
            } else {
                // Adjacent tier link: staggered orthogonal bus-elbow VIA waypoints when PR #19973 is available
                $e['mx'] = (int) round(($s['cx'] + $t['cx']) / 2);
                $y1Edge = $s['y'] + $s['h'];
                $y2Edge = $t['y'];
                $defaultMidY = (int) round(($y1Edge + $y2Edge) / 2);
                $e['edge_style'] = 'continuous';

                $gapKey = $s['row_idx'].':'.$t['row_idx'];
                $mixedGap = ! empty($gapHasVertical[$gapKey]) && ! empty($gapDiagonalGroups[$gapKey]);

                if (abs($s['cx'] - $t['cx']) >= 12) {
                    $laneCount = $busCountByEdgeIdx[$idx] ?? 1;
                    $laneIdx = $busLaneByEdgeIdx[$idx] ?? 0;
                    // Reserve lower band for vertical-drop labels when a tier gap mixes vertical & diagonal links
                    $topClear = $y1Edge + 26;
                    $botClear = $mixedGap ? ($defaultMidY + 6) : ($y2Edge - 26);
                    $bandCenter = (int) round(($topClear + $botClear) / 2);
                    if ($laneCount <= 1) {
                        $busY = $mixedGap ? $bandCenter : $defaultMidY;
                    } else {
                        $band = max(0, $botClear - $topClear);
                        $step = min(30, max(16, (int) floor($band / max(1, $laneCount - 1))));
                        $busY = (int) round($bandCenter + (($laneIdx - (($laneCount - 1) / 2)) * $step));
                        $busY = max($topClear, min($botClear, $busY));
                    }
                    $e['my'] = $busY;
                    $e['waypoints'] = [
                        'from' => [[(int) $s['cx'], $busY]],
                        'to' => [[(int) $t['cx'], $busY]],
                    ];
                } else {
                    $busY = $mixedGap ? ($y2Edge - 48) : $defaultMidY;
                    $e['my'] = $busY;
                    $e['waypoints'] = null;
                }

                $e['svg_path'] = sprintf('M %d %d C %d %d, %d %d, %d %d', $s['cx'], $y1Edge, $s['cx'], $busY, $t['cx'], $busY, $t['cx'], $y2Edge);
                $e['label_x'] = $e['mx'];
                $e['label_y'] = $busY;
            }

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

            $hasLegendColours = Schema::hasColumn('custom_maps', 'legend_colours');
            $hasLegendX = Schema::hasColumn('custom_maps', 'legend_x');
            $hasEdgeLabel = Schema::hasColumn('custom_map_edges', 'label');
            $hasEdgeShowBps = Schema::hasColumn('custom_map_edges', 'showbps');
            $hasEdgeFixedWidth = Schema::hasColumn('custom_map_edges', 'fixed_width');
            $hasEdgeTextAlign = Schema::hasColumn('custom_map_edges', 'text_align');
            $hasEdgeWaypoints = Schema::hasColumn('custom_map_edges', 'waypoints');
            $hasEdgeArrowType = Schema::hasColumn('custom_map_edges', 'arrow_type');
            $hasEdgeArrowScale = Schema::hasColumn('custom_map_edges', 'arrow_scale');

            if ($existing === null || ! $preserveLayout) {
                $map->name = $mapName;
                $map->menu_group = 'Ops Hub Sites';
                // Exact logical dimensions matching centered node bounding box (LibreNMS centers at w/2, h/2)
                $map->width = $graph['width'].'px';
                $map->height = $graph['height'].'px';
                $map->node_align = 20;
                $map->edge_separation = 20;
                $map->reverse_arrows = 0;
                $map->background_type = $existing === null ? 'none' : ($map->background_type ?: 'none');
                if ($hasLegendX) {
                    $map->legend_x = -1;
                    $map->legend_y = -1;
                }
                if ($hasLegendColours) {
                    $map->legend_colours = self::DEFAULT_LEGEND_COLOURS;
                    $map->legend_steps = count(self::DEFAULT_LEGEND_COLOURS) - 2;
                }
                $map->options = [
                    'interaction' => ['dragNodes' => false, 'dragView' => true, 'zoomView' => true],
                    'manipulation' => ['enabled' => false],
                    'physics' => ['enabled' => false],
                ];
                $map->newnodeconfig = [
                    'borderWidth' => 2,
                    'color' => ['background' => '#f0fdf4', 'border' => '#16a34a'],
                    'font' => ['color' => '#14532d', 'size' => 13, 'face' => 'arial'],
                    'shape' => 'box',
                    'size' => 25,
                    'label' => true,
                ];
                $map->newedgeconfig = [
                    'arrows' => ['to' => $hasEdgeArrowType ? ['enabled' => true, 'type' => 'vee', 'scaleFactor' => 0.4] : ['enabled' => true]],
                    'smooth' => $hasEdgeWaypoints ? ['enabled' => false, 'type' => 'angled'] : ['type' => 'continuous'],
                    'font' => ['color' => '#334155', 'size' => 11, 'face' => 'arial', 'align' => 'horizontal'],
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

                $roleStyle = is_array($n['role_style'] ?? null)
                    ? $n['role_style']
                    : self::nodeStyleForRole((string) ($n['role'] ?? 'access'));

                $isNew = ! $cmNode->exists;
                $cmNode->custom_map_id = $map->custom_map_id;
                $cmNode->device_id = $devId;
                $cmNode->label = $label;
                if ($isNew || ! $preserveLayout) {
                    $cmNode->style = 'box';
                    $cmNode->size = 25;
                    $cmNode->border_width = (int) $roleStyle['border_width'];
                    $cmNode->text_face = 'arial';
                    $cmNode->text_size = (int) $roleStyle['font_size'];
                    $cmNode->text_colour = (string) $roleStyle['text'];
                    $cmNode->colour_bg = (string) $roleStyle['bg'];
                    $cmNode->colour_bdr = (string) $roleStyle['border'];
                    $cmNode->x_pos = (int) $n['cx'];
                    $cmNode->y_pos = (int) $n['cy'];
                } else {
                    // Restore role border color if previously marked missing
                    $cmNode->colour_bdr = (string) $roleStyle['border'];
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

                $applyEdgeStyle = static function (CustomMapEdge $cmEdge) use (
                    $n1,
                    $n2,
                    $e,
                    $hasEdgeShowBps,
                    $hasEdgeLabel,
                    $hasEdgeFixedWidth,
                    $hasEdgeTextAlign,
                    $hasEdgeWaypoints,
                    $hasEdgeArrowType,
                    $hasEdgeArrowScale,
                ): void {
                    $cmEdge->custom_map_node1_id = $n1;
                    $cmEdge->custom_map_node2_id = $n2;
                    $waypoints = is_array($e['waypoints'] ?? null) ? $e['waypoints'] : null;
                    $useVia = $hasEdgeWaypoints && $waypoints !== null;
                    $cmEdge->style = $hasEdgeWaypoints ? 'angled' : (string) ($e['edge_style'] ?? 'continuous');
                    $cmEdge->text_face = 'arial';
                    $cmEdge->text_size = 10;
                    $cmEdge->text_colour = '#334155';
                    $cmEdge->showpct = true;
                    $cmEdge->mid_x = (int) ($useVia && isset($e['via_mx']) ? $e['via_mx'] : $e['mx']);
                    $cmEdge->mid_y = (int) ($useVia && isset($e['via_my']) ? $e['via_my'] : $e['my']);
                    if ($hasEdgeShowBps) {
                        $cmEdge->showbps = false;
                    }
                    if ($hasEdgeLabel) {
                        $cmEdge->label = mb_substr((string) ($e['custom_map_label'] ?? $e['speed_label'] ?? ''), 0, 200);
                    }
                    if ($hasEdgeFixedWidth) {
                        $cmEdge->fixed_width = (float) ($e['edge_width'] ?? 2.5);
                    }
                    if ($hasEdgeTextAlign) {
                        $cmEdge->text_align = 'horizontal';
                    }
                    if ($hasEdgeWaypoints) {
                        $cmEdge->waypoints = $waypoints;
                    }
                    if ($hasEdgeArrowType) {
                        $cmEdge->arrow_type = ! empty($e['port_id']) ? 'vee' : 'none';
                    }
                    if ($hasEdgeArrowScale) {
                        $cmEdge->arrow_scale = 0.4;
                    }
                };

                if (isset($existingEdgeBySig[$sig])) {
                    $cmEdge = $existingEdgeBySig[$sig];
                    if (! $preserveLayout) {
                        $applyEdgeStyle($cmEdge);
                        $cmEdge->save();
                    }
                    $activeManagedEdgeIds[] = (int) $cmEdge->custom_map_edge_id;
                    continue;
                }

                $cmEdge = new CustomMapEdge();
                $cmEdge->custom_map_id = $map->custom_map_id;
                $cmEdge->port_id = $portId;
                $cmEdge->reverse = false;
                $applyEdgeStyle($cmEdge);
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
                ->leftJoin('ports as rp', 'rp.port_id', '=', 'lk.remote_port_id')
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
                    'p.ifDescr as local_ifDescr',
                    'rp.ifName as remote_ifName',
                    'rp.ifDescr as remote_ifDescr',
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

    /**
     * Classify a node's semantic network role for tier seeding and crisp visual styling.
     *
     * @param array<string, mixed> $node
     */
    public static function classifyRole(array $node, int $maxDegree = 1): string
    {
        if (! empty($node['external'])) {
            return 'external';
        }
        $name = strtolower((string) ($node['label'] ?? '').' '.(string) ($node['hostname'] ?? ''));
        $type = strtolower((string) ($node['type'] ?? ''));

        if ($type === 'firewall' || preg_match('/(?:^|[-_.\s])(fw|fgt|fg|asa|palo|pan|wan|rtr|router|gw|border|edge)(?:$|[-_.\s\d])/i', $name) === 1) {
            return 'firewall';
        }
        if ($type === 'wireless' || preg_match('/(?:^|[-_.\s])(ap|wap|wlc|wifi|wlan)(?:$|[-_.\s\d])/i', $name) === 1) {
            return 'wireless';
        }
        if (in_array($type, ['server', 'storage', 'workstation', 'printer'], true)) {
            return 'server';
        }
        if (preg_match('/(?:^|[-_.\s])(core|cr|spine|cs)(?:$|[-_.\s\d])/i', $name) === 1) {
            return 'core';
        }
        if (preg_match('/(?:^|[-_.\s])(dist|ds|agg|aggr)(?:$|[-_.\s\d])/i', $name) === 1) {
            return 'distribution';
        }
        if ($maxDegree >= 3 && (int) ($node['degree'] ?? 0) >= max(3, (int) ceil($maxDegree * 0.7))) {
            return 'core';
        }

        return 'access';
    }

    /**
     * Assign true topological tiers via BFS shortest-hop traversal from Firewall/Upstream/Core roots,
     * placing isolated (unlinked) devices neatly in a dedicated bottom row.
     *
     * @param array<string, array<string, mixed>> $activeNodes
     * @param array<string, array<string, bool>> $adj
     * @return array<int, array<int, string>>
     */
    private static function assignTopologicalTiers(array $activeNodes, array $adj): array
    {
        if ($activeNodes === []) {
            return [];
        }

        $connectedKeys = [];
        $isolatedKeys = [];
        foreach ($activeNodes as $k => $n) {
            if (! empty($adj[$k])) {
                $connectedKeys[] = $k;
            } else {
                $isolatedKeys[] = $k;
            }
        }

        $tierOf = [];
        $queue = [];

        // Seed Tier 0: External upstream peers & Firewalls/WAN routers
        $hasTier0 = false;
        foreach ($connectedKeys as $k) {
            $role = (string) ($activeNodes[$k]['role'] ?? 'access');
            if ($role === 'external' || $role === 'firewall') {
                $tierOf[$k] = 0;
                $queue[] = $k;
                $hasTier0 = true;
            }
        }

        // Seed Core switches (Tier 1 if Firewall/External exists, else Tier 0)
        $coreTier = $hasTier0 ? 1 : 0;
        foreach ($connectedKeys as $k) {
            if (isset($tierOf[$k])) {
                continue;
            }
            if ((string) ($activeNodes[$k]['role'] ?? '') === 'core') {
                $tierOf[$k] = $coreTier;
                $queue[] = $k;
            }
        }

        // Fallback root if no firewall/external/core exists: highest-degree connected switch
        if ($queue === [] && $connectedKeys !== []) {
            usort($connectedKeys, static fn (string $a, string $b): int => ($activeNodes[$b]['degree'] ?? 0) <=> ($activeNodes[$a]['degree'] ?? 0)
                ?: strcmp((string) $activeNodes[$a]['label'], (string) $activeNodes[$b]['label']));
            $root = $connectedKeys[0];
            $tierOf[$root] = 0;
            $queue[] = $root;
        }

        // BFS shortest-hop layering across connected nodes
        $runBfs = static function (array &$q, array &$tiers) use ($adj, $activeNodes): void {
            $head = 0;
            while ($head < count($q)) {
                $u = $q[$head++];
                $ut = $tiers[$u];
                foreach (array_keys($adj[$u] ?? []) as $v) {
                    if (! isset($activeNodes[$v]) || isset($tiers[$v])) {
                        continue;
                    }
                    $tiers[$v] = min(4, $ut + 1);
                    $q[] = $v;
                }
            }
        };
        $runBfs($queue, $tierOf);

        // Handle any remaining disconnected components cleanly
        foreach ($connectedKeys as $k) {
            if (isset($tierOf[$k])) {
                continue;
            }
            // Pick highest-degree node in this unvisited component as its top anchor
            $compQueue = [$k];
            $seen = [$k => true];
            $best = $k;
            for ($i = 0; $i < count($compQueue); $i++) {
                $u = $compQueue[$i];
                if (($activeNodes[$u]['degree'] ?? 0) > ($activeNodes[$best]['degree'] ?? 0)) {
                    $best = $u;
                }
                foreach (array_keys($adj[$u] ?? []) as $v) {
                    if (isset($activeNodes[$v]) && ! isset($seen[$v]) && ! isset($tierOf[$v])) {
                        $seen[$v] = true;
                        $compQueue[] = $v;
                    }
                }
            }
            $tierOf[$best] = $hasTier0 ? 1 : 0;
            $subQ = [$best];
            $runBfs($subQ, $tierOf);
        }

        $buckets = [];
        $maxTier = -1;
        foreach ($tierOf as $k => $t) {
            $buckets[$t][] = $k;
            $maxTier = max($maxTier, $t);
        }
        ksort($buckets);

        // Place isolated (no LLDP links) devices neatly in a dedicated bottom tray
        if ($isolatedKeys !== []) {
            usort($isolatedKeys, static fn (string $a, string $b): int => strcmp((string) $activeNodes[$a]['label'], (string) $activeNodes[$b]['label']));
            $buckets[$maxTier + 1] = $isolatedKeys;
        }

        return array_values($buckets);
    }

    /**
     * Sugiyama barycenter heuristic (4 alternating top-down / bottom-up sweeps) to minimize edge crossings.
     *
     * @param array<int, array<int, string>> $tiers
     * @param array<string, array<string, mixed>> $activeNodes
     * @param array<string, array<string, bool>> $adj
     * @return array<int, array<int, string>>
     */
    private static function orderTiersByBarycenter(array $tiers, array $activeNodes, array $adj): array
    {
        $tierCount = count($tiers);
        if ($tierCount === 0) {
            return [];
        }

        // Initial deterministic sort per tier (highest degree first, then label)
        foreach ($tiers as &$row) {
            usort($row, static fn (string $a, string $b): int => ($activeNodes[$b]['degree'] ?? 0) <=> ($activeNodes[$a]['degree'] ?? 0)
                ?: strcmp((string) $activeNodes[$a]['label'], (string) $activeNodes[$b]['label']));
        }
        unset($row);

        if ($tierCount < 2) {
            return $tiers;
        }

        $sortByReference = static function (array $currentRow, array $refRow) use ($adj, $activeNodes): array {
            $refCount = count($refRow);
            $refPos = [];
            foreach ($refRow as $idx => $key) {
                $refPos[$key] = $refCount > 1 ? ($idx / ($refCount - 1)) : 0.5;
            }
            $curCount = count($currentRow);
            $bary = [];
            foreach ($currentRow as $idx => $key) {
                $sum = 0.0;
                $hits = 0;
                foreach (array_keys($adj[$key] ?? []) as $nbr) {
                    if (isset($refPos[$nbr])) {
                        $sum += $refPos[$nbr];
                        $hits++;
                    }
                }
                // Nodes with no neighbor in reference tier retain their normalized current slot
                $bary[$key] = $hits > 0 ? ($sum / $hits) : ($curCount > 1 ? ($idx / ($curCount - 1)) : 0.5);
            }

            usort($currentRow, static function (string $a, string $b) use ($bary, $activeNodes): int {
                $cmp = $bary[$a] <=> $bary[$b];
                if ($cmp !== 0) {
                    return $cmp;
                }

                return strcmp((string) $activeNodes[$a]['label'], (string) $activeNodes[$b]['label']);
            });

            return $currentRow;
        };

        // 4 alternating sweeps (Top-Down, Bottom-Up, Top-Down, Bottom-Up)
        for ($pass = 0; $pass < 2; $pass++) {
            for ($r = 1; $r < $tierCount; $r++) {
                $tiers[$r] = $sortByReference($tiers[$r], $tiers[$r - 1]);
            }
            for ($r = $tierCount - 2; $r >= 0; $r--) {
                $tiers[$r] = $sortByReference($tiers[$r], $tiers[$r + 1]);
            }
        }

        return $tiers;
    }

    private static function shortName(string $host): string
    {
        $short = explode('.', trim($host))[0];

        return mb_substr($short !== '' ? $short : $host, 0, 26);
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

    /**
     * Shorten verbose vendor interface names to clean, readable port numbers (e.g.
     * GigabitEthernet1/0/49 -> Gi1/0/49, Alcatel-Lucent OS6860E 1/1/49 -> 1/1/49).
     * Suppresses raw MAC addresses and generic placeholders so diagrams stay uncluttered.
     */
    public static function shortPortName(string $raw): string
    {
        $p = trim(preg_replace('/\s+/', ' ', $raw) ?? '');
        if ($p === '' || strcasecmp($p, 'port') === 0) {
            return '';
        }

        // Suppress raw MAC addresses advertised as LLDP port IDs (e.g. aa:bb:cc:dd:ee:ff or aabb.ccdd.eeff)
        if (
            preg_match('/^([0-9a-f]{2}[:-]){5}[0-9a-f]{2}$/i', $p) === 1
            || preg_match('/^[0-9a-f]{4}\.[0-9a-f]{4}\.[0-9a-f]{4}$/i', $p) === 1
            || preg_match('/^[0-9a-f]{12}$/i', $p) === 1
        ) {
            return '';
        }

        // Strip vendor/model text preceding a numeric slot/port (e.g. "Alcatel-Lucent OS6860E 1/1/49" -> "1/1/49")
        if (preg_match('/^(?:Alcatel-Lucent|ALE|OmniSwitch|Aruba|HPE|HP|ProCurve|Extreme|Cisco|Dynamic|Interface)\b.*?(\d+\/\d+(?:\/\d+)*)$/i', $p, $m) === 1) {
            $p = $m[1];
        }

        // Standard Cisco / Arista / HPE / Nexus interface abbreviations
        $replacements = [
            '/^HundredGig(?:abit)?E(?:thernet)?\s*/i' => 'Hu',
            '/^FortyGig(?:abit)?E(?:thernet)?\s*/i' => 'Fo',
            '/^TwentyFiveGig(?:abit)?E(?:thernet)?\s*/i' => 'Tw',
            '/^Ten-?Gig(?:abit)?E(?:thernet)?\s*/i' => 'Te',
            '/^FiveGig(?:abit)?E(?:thernet)?\s*/i' => 'Fi',
            '/^TwoGig(?:abit)?E(?:thernet)?\s*/i' => 'Two',
            '/^GigabitEthernet\s*/i' => 'Gi',
            '/^FastEthernet\s*/i' => 'Fa',
            '/^Ethernet\s*/i' => 'Eth',
            '/^Port-?channel\s*/i' => 'Po',
            '/^Bridge-Aggregation\s*/i' => 'BAGG',
            '/^Management\s*/i' => 'Mgmt',
        ];
        foreach ($replacements as $pattern => $short) {
            $next = preg_replace($pattern, $short, $p, 1);
            if ($next !== null && $next !== $p) {
                $p = $next;
                break;
            }
        }

        return mb_substr($p, 0, 18);
    }

    /**
     * Format one or more member ports on an endpoint compactly (e.g. 1/1/49,50 or 1/1/49-52).
     *
     * @param array<int, string> $ports
     */
    public static function formatPortList(array $ports): string
    {
        $clean = [];
        foreach ($ports as $p) {
            $p = trim($p);
            if ($p !== '' && ! in_array($p, $clean, true)) {
                $clean[] = $p;
            }
        }
        $count = count($clean);
        if ($count === 0) {
            return '';
        }
        if ($count === 1) {
            return $clean[0];
        }

        // Group sequential or shared-prefix numeric ports (e.g. Gi1/0/49 + Gi1/0/50 -> Gi1/0/49,50)
        $prefix = null;
        $nums = [];
        $allSharedPrefix = true;
        foreach ($clean as $p) {
            if (preg_match('/^(.*?)(\d+)$/', $p, $m) !== 1) {
                $allSharedPrefix = false;
                break;
            }
            if ($prefix === null) {
                $prefix = $m[1];
            } elseif ($prefix !== $m[1]) {
                $allSharedPrefix = false;
                break;
            }
            $nums[] = (int) $m[2];
        }

        if ($allSharedPrefix && $prefix !== null) {
            sort($nums, SORT_NUMERIC);
            $contiguous = true;
            for ($i = 1; $i < $count; $i++) {
                if ($nums[$i] !== $nums[$i - 1] + 1) {
                    $contiguous = false;
                    break;
                }
            }
            if ($contiguous && $count >= 3) {
                return $prefix.$nums[0].'-'.$nums[$count - 1];
            }
            if ($count === 2) {
                return $prefix.$nums[0].','.$nums[1];
            }

            return $prefix.$nums[0].','.$nums[1].' +'.($count - 2);
        }

        natsort($clean);
        $clean = array_values($clean);
        if ($count === 2) {
            return $clean[0].','.$clean[1];
        }

        return $clean[0].','.$clean[1].' +'.($count - 2);
    }
}

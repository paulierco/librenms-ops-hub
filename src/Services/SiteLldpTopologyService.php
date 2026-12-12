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
    public const DEFAULT_FDB_POLLING_INTERVAL_SECONDS = 300;

    public const DEFAULT_FDB_VALIDITY_SECONDS = 3600;

    public const DEFAULT_FDB_AMBIGUITY_MARGIN = 5;

    /**
     * Standardized NOC link utilization color palette for native LibreNMS Custom Maps
     * (-2 Link/Device Down in bright red, -1 Unknown Speed in slate grey,
     *  0–49% Normal, 50–74% Moderate, 75–89% High, 90–99% Critical, 100%+ Saturated).
     *
     * @var array<string, string>
     */
    public const DEFAULT_LEGEND_COLOURS = [
        '-2' => '#dc2626',
        '-1' => '#94a3b8',
        '0' => '#16a34a',
        '50' => '#eab308',
        '75' => '#f97316',
        '90' => '#e11d48',
        '100' => '#9333ea',
    ];

    /**
     * Role-distinct high-contrast node styles + native LibreNMS Custom Map icons (`image` SVG or FA `icon`)
     * compatible with BOTH Light & Dark LibreNMS canvases and `darkred`/`darkorange` status text overrides.
     *
     * @return array{
     *   bg:string, border:string, text:string, border_width:int, font_size:int, badge:string,
     *   cm_style:'image'|'icon'|'box', cm_image:string, cm_icon:string, cm_size:int
     * }
     */
    public static function nodeStyleForRole(string $role): array
    {
        return match ($role) {
            'firewall', 'firewall_ha' => [
                'bg' => '#eef2ff', 'border' => '#4f46e5', 'text' => '#1e1b4b', 'border_width' => 3, 'font_size' => 13, 'badge' => $role === 'firewall_ha' ? 'FW-HA' : 'FW',
                'cm_style' => 'image', 'cm_image' => 'firewall.svg', 'cm_icon' => 'f3ed', 'cm_size' => 28,
            ],
            'router' => [
                'bg' => '#dbeafe', 'border' => '#2563eb', 'text' => '#1e3a8a', 'border_width' => 3, 'font_size' => 13, 'badge' => 'RTR',
                'cm_style' => 'image', 'cm_image' => 'router.svg', 'cm_icon' => 'f4d7', 'cm_size' => 28,
            ],
            'core' => [
                'bg' => '#dbeafe', 'border' => '#1d4ed8', 'text' => '#1e3a8a', 'border_width' => 3, 'font_size' => 13, 'badge' => 'CORE',
                'cm_style' => 'image', 'cm_image' => 'switch-l3.svg', 'cm_icon' => 'f6ff', 'cm_size' => 28,
            ],
            'distribution' => [
                'bg' => '#ecfeff', 'border' => '#0891b2', 'text' => '#164e63', 'border_width' => 2, 'font_size' => 13, 'badge' => 'DIST',
                'cm_style' => 'image', 'cm_image' => 'switch-l3.svg', 'cm_icon' => 'f6ff', 'cm_size' => 26,
            ],
            'access' => [
                'bg' => '#f0fdf4', 'border' => '#16a34a', 'text' => '#14532d', 'border_width' => 2, 'font_size' => 12, 'badge' => 'SW',
                'cm_style' => 'image', 'cm_image' => 'switch-l2.svg', 'cm_icon' => 'f796', 'cm_size' => 26,
            ],
            'industrial' => [
                'bg' => '#ecfdf5', 'border' => '#0f766e', 'text' => '#134e4a', 'border_width' => 2, 'font_size' => 12, 'badge' => 'IND',
                'cm_style' => 'image', 'cm_image' => 'switch-l2.svg', 'cm_icon' => 'f796', 'cm_size' => 26,
            ],
            'stack' => [
                'bg' => '#eff6ff', 'border' => '#1d4ed8', 'text' => '#1e3a8a', 'border_width' => 3, 'font_size' => 13, 'badge' => 'STACK',
                'cm_style' => 'image', 'cm_image' => 'switch-l3.svg', 'cm_icon' => 'f6ff', 'cm_size' => 28,
            ],
            'wireless' => [
                'bg' => '#fefce8', 'border' => '#ca8a04', 'text' => '#713f12', 'border_width' => 2, 'font_size' => 12, 'badge' => 'AP',
                'cm_style' => 'icon', 'cm_image' => '', 'cm_icon' => 'f1eb', 'cm_size' => 34,
            ],
            'server' => [
                'bg' => '#faf5ff', 'border' => '#9333ea', 'text' => '#581c87', 'border_width' => 2, 'font_size' => 12, 'badge' => 'SRV',
                'cm_style' => 'icon', 'cm_image' => '', 'cm_icon' => 'f233', 'cm_size' => 34,
            ],
            'storage' => [
                'bg' => '#f0f9ff', 'border' => '#0284c7', 'text' => '#0c4a6e', 'border_width' => 2, 'font_size' => 12, 'badge' => 'NAS',
                'cm_style' => 'icon', 'cm_image' => '', 'cm_icon' => 'f1c0', 'cm_size' => 34,
            ],
            'printer' => [
                'bg' => '#f8fafc', 'border' => '#475569', 'text' => '#1e293b', 'border_width' => 2, 'font_size' => 12, 'badge' => 'PRT',
                'cm_style' => 'icon', 'cm_image' => '', 'cm_icon' => 'f02f', 'cm_size' => 34,
            ],
            'power' => [
                'bg' => '#fff7ed', 'border' => '#ea580c', 'text' => '#7c2d12', 'border_width' => 2, 'font_size' => 12, 'badge' => 'UPS',
                'cm_style' => 'icon', 'cm_image' => '', 'cm_icon' => 'f240', 'cm_size' => 34,
            ],
            default => [
                'bg' => '#f1f5f9', 'border' => '#64748b', 'text' => '#334155', 'border_width' => 2, 'font_size' => 12, 'badge' => 'EXT',
                'cm_style' => 'icon', 'cm_image' => '', 'cm_icon' => 'f0c2', 'cm_size' => 36,
            ],
        };
    }

    /**
     * Build the site-scoped LLDP/CDP (+ optional FDB/ARP fallback) graph + searchable adjacency list.
     *
     * @param array<int, array<string, mixed>> $siteDevices
     * @param array<int, int>|null $authorizedDeviceIds
     * @param array{lacp_mode?:string, template?:string, fdb_fallback?:bool} $options
     * @return array{
     *   width: int,
     *   height: int,
     *   nodes: array<int, array<string, mixed>>,
     *   edges: array<int, array<string, mixed>>,
     *   adjacencies: array<int, array<string, mixed>>,
     *   dependencies: array<int, array{parent_id:int, parent_host:string, child_id:int, child_host:string, child_status:int}>
     * }
     */
    public function buildForSite(array $siteDevices, ?array $authorizedDeviceIds = null, array $options = []): array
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
            return [
                'width' => 900,
                'height' => 200,
                'nodes' => [],
                'edges' => [],
                'adjacencies' => [],
                'dependencies' => [],
                'ambiguous_attachments' => [],
                'historical_fdb_observations' => [],
            ];
        }

        $rawLinks = $this->querySiteLinks($deviceIds);
        $lacpBundles = $this->queryLacpMemberGroups($deviceIds);
        if ($lacpBundles !== []) {
            $rawLinks = self::augmentDownLacpMembers($rawLinks, $lacpBundles, $deviceMap);
        }
        $fdbFallbackEnabled = array_key_exists('fdb_fallback', $options) ? (bool) $options['fdb_fallback'] : true;
        $ambiguousAttachments = [];
        $historicalFdbObservations = [];
        if ($fdbFallbackEnabled) {
            $fallback = $this->queryFdbArpFallbackAnalysis($deviceMap, $rawLinks, $lacpBundles, $options);
            if ($fallback['links'] !== []) {
                $rawLinks = array_merge($rawLinks, $fallback['links']);
            }
            $ambiguousAttachments = $fallback['ambiguous'];
            $historicalFdbObservations = $fallback['historical'];
        }
        if ($authorizedDeviceIds !== null) {
            $authLookup = array_fill_keys($authorizedDeviceIds, true);
            $ambiguousAttachments = array_values(array_filter(
                array_map(static function (array $item) use ($authLookup): ?array {
                    if (! isset($authLookup[(int) ($item['device_id'] ?? 0)])) {
                        return null;
                    }
                    $cands = array_values(array_filter(
                        (array) ($item['candidates'] ?? []),
                        static fn (array $c): bool => isset($authLookup[(int) ($c['device_id'] ?? 0)])
                    ));
                    if (count($cands) < 2) {
                        return null;
                    }
                    $item['candidates'] = $cands;
                    $item['best'] = $cands[0];
                    $item['second_best'] = $cands[1];

                    return $item;
                }, $ambiguousAttachments)
            ));
            $historicalFdbObservations = array_values(array_filter(
                $historicalFdbObservations,
                static fn (array $h): bool => isset($authLookup[(int) ($h['device_id'] ?? 0)])
                    && isset($authLookup[(int) ($h['switch_device_id'] ?? 0)])
            ));
        }
        $deps = $this->querySiteDependencies($deviceIds);
        $options['lacp_bundles'] = $lacpBundles;

        return array_merge(
            self::layoutGraph($deviceMap, $rawLinks, $authorizedDeviceIds, $options),
            [
                'dependencies' => $deps,
                'ambiguous_attachments' => $ambiguousAttachments,
                'historical_fdb_observations' => $historicalFdbObservations,
            ]
        );
    }

    /**
     * Pure hierarchical layout + bidirectional deduplication & parallel/logical LACP aggregation (unit-testable).
     * When `$authorizedDeviceIds` is non-null (restricted user), external connected LibreNMS devices
     * outside the user's permission scope are redacted instead of leaking hostnames/IDs.
     *
     * @param array<int, array<string, mixed>> $deviceMap Keyed by device_id
     * @param array<int, array<string, mixed>> $rawLinks
     * @param array<int, int>|null $authorizedDeviceIds
     * @param array{lacp_mode?:string, template?:string, lacp_bundles?:array<int, array<string, mixed>>} $options
     * @return array{
     *   width: int,
     *   height: int,
     *   nodes: array<int, array<string, mixed>>,
     *   edges: array<int, array<string, mixed>>,
     *   adjacencies: array<int, array<string, mixed>>,
     *   swimlanes?: array<int, array<string, mixed>>,
     *   header_right?: string
     * }
     */
    public static function layoutGraph(array $deviceMap, array $rawLinks, ?array $authorizedDeviceIds = null, array $options = []): array
    {
        $lacpMode = strtolower(trim((string) ($options['lacp_mode'] ?? 'physical'))) === 'logical' ? 'logical' : 'physical';
        $template = strtolower(trim((string) ($options['template'] ?? 'auto'))) === 'ot-purdue' ? 'ot-purdue' : 'auto';
        $lacpBundles = is_array($options['lacp_bundles'] ?? null) ? $options['lacp_bundles'] : [];

        // Index member port_id -> parent logical LAG metadata for `--lacp-mode=logical`
        $lagByMemberPortId = [];
        foreach ($lacpBundles as $lb) {
            foreach ((array) ($lb['members'] ?? []) as $lm) {
                $mpid = (int) ($lm['port_id'] ?? 0);
                if ($mpid > 0) {
                    $lagByMemberPortId[$mpid] = $lb;
                }
            }
        }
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
                'os' => (string) ($d['os'] ?? ''),
                'hardware' => (string) ($d['hardware'] ?? ''),
                'external' => false,
                'degree' => 0,
            ];
            if ($nodes['d:'.$did]['status'] === 'healthy' && $nodes['d:'.$did]['alerts'] > 0) {
                $nodes['d:'.$did]['status'] = 'degraded';
            }
        }

        // Pre-pass: detect L2 broadcast-domain flooded ports (e.g. a single CDP port hearing 20 APs through a non-CDP switch)
        // so transitive flooded sightings stay in `adjacencies[]` without turning the visual diagram into spaghetti.
        $suppressedVisualLinkIdx = self::detectFloodedMultiNeighborLinks($rawLinks, $nodes);

        $edgeBuckets = [];
        $adjacencies = [];

        foreach ($rawLinks as $rawIdx => $l) {
            $srcId = (int) ($l['local_device_id'] ?? 0);
            $dstId = (int) ($l['remote_device_id'] ?? 0);
            $srcKey = 'd:'.$srcId;
            if (! isset($nodes[$srcKey])) {
                continue;
            }

            $isFloodedVisual = ! empty($suppressedVisualLinkIdx[$rawIdx]);

            $dstHost = trim((string) ($l['remote_hostname'] ?? ''));
            $dstKey = '';
            $dstLabel = '';
            $dstExternal = false;
            if ($dstId > 0 && isset($nodes['d:'.$dstId])) {
                $dstKey = 'd:'.$dstId;
                $dstLabel = $nodes[$dstKey]['label'];
                $dstExternal = ! empty($nodes[$dstKey]['external']);
            } elseif ($dstId > 0) {
                if ($authLookup !== null && ! isset($authLookup[$dstId])) {
                    $dstKey = 'restricted:'.$dstId;
                    $dstLabel = 'External Neighbor (restricted)';
                    $dstExternal = true;
                    if (! $isFloodedVisual && ! isset($nodes[$dstKey])) {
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
                    $dstExternal = true;
                    if (! $isFloodedVisual && ! isset($nodes[$dstKey])) {
                        $nodes[$dstKey] = [
                            'id' => $dstKey,
                            'device_id' => $dstId,
                            'label' => $dstLabel,
                            'hostname' => $dstHost,
                            'status' => ((int) ($l['remote_status'] ?? 1)) === 1 ? 'healthy' : 'critical',
                            'alerts' => 0,
                            'type' => (string) (($l['remote_type'] ?? '') ?: 'upstream'),
                            'os' => (string) ($l['remote_os'] ?? ''),
                            'hardware' => (string) ($l['remote_hardware'] ?? ''),
                            'remote_platform' => (string) ($l['remote_platform'] ?? ''),
                            'external' => true,
                            'degree' => 0,
                        ];
                    }
                }
            } elseif ($dstHost !== '') {
                $dstKey = 'ext:'.strtolower($dstHost);
                $dstLabel = self::shortName($dstHost);
                $dstExternal = true;
                if (! $isFloodedVisual && ! isset($nodes[$dstKey])) {
                    $nodes[$dstKey] = [
                        'id' => $dstKey,
                        'device_id' => null,
                        'label' => $dstLabel,
                        'hostname' => $dstHost,
                        'remote_platform' => (string) ($l['remote_platform'] ?? ''),
                        'status' => 'external',
                        'alerts' => 0,
                        'type' => 'external',
                        'external' => true,
                        'unmonitored' => true,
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
            $localPortState = array_key_exists('ifOperStatus', $l)
                ? self::classifyPortOperState($l['ifOperStatus'] !== null ? (string) $l['ifOperStatus'] : null)
                : 'up';
            $remotePortState = ! empty($l['remote_ifOperStatus'])
                ? self::classifyPortOperState((string) $l['remote_ifOperStatus'])
                : 'up';
            $operDown = $localPortState === 'down' || $remotePortState === 'down';

            $linkStatus = $operDown
                ? 'down'
                : ($errors > 0 || $utilPct >= 80.0 ? 'degraded' : ($localPortState === 'unknown' && ! empty($l['inferred']) ? 'unknown' : 'up'));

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
                'external' => $dstExternal,
                'inferred' => ! empty($l['inferred']),
                'inferred_confidence' => (string) ($l['inferred_confidence'] ?? ''),
                'inferred_freshness' => (string) ($l['inferred_freshness'] ?? ''),
                'inferred_port_state' => (string) ($l['inferred_port_state'] ?? ''),
                'inferred_reason' => (string) ($l['inferred_reason'] ?? ''),
            ];

            if ($isFloodedVisual) {
                continue; // Keep in adjacencies table above, but do not draw fake flooded L2 cable spaghetti
            }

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
                    'members' => [],
                    'max_util' => 0.0,
                    'total_speed_bps' => 0.0,
                    'errors' => 0,
                    'status' => 'up',
                    'pairs' => [],
                    'inferred' => ! empty($l['inferred']),
                    'inferred_protocol' => ! empty($l['inferred']) ? strtoupper((string) ($l['protocol'] ?? 'FDB')) : '',
                    'inferred_mac' => (string) ($l['inferred_mac'] ?? ''),
                    'inferred_confidence' => (string) ($l['inferred_confidence'] ?? ''),
                    'inferred_freshness' => (string) ($l['inferred_freshness'] ?? ''),
                    'inferred_port_state' => (string) ($l['inferred_port_state'] ?? ''),
                    'inferred_reason' => (string) ($l['inferred_reason'] ?? ''),
                ];
            } elseif (empty($l['inferred'])) {
                $edgeBuckets[$bucketKey]['inferred'] = false;
                $edgeBuckets[$bucketKey]['inferred_protocol'] = '';
                $edgeBuckets[$bucketKey]['inferred_confidence'] = '';
                $edgeBuckets[$bucketKey]['inferred_freshness'] = '';
                $edgeBuckets[$bucketKey]['inferred_port_state'] = '';
                $edgeBuckets[$bucketKey]['inferred_reason'] = '';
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
                            if (isset($edgeBuckets[$bucketKey]['members'][$ppIdx])) {
                                $edgeBuckets[$bucketKey]['members'][$ppIdx]['src'] = $pSrc;
                            }
                        }
                        if ($pp['dst'] === '' && $pDst !== '') {
                            $edgeBuckets[$bucketKey]['port_pairs'][$ppIdx]['dst'] = $pDst;
                            if (isset($edgeBuckets[$bucketKey]['members'][$ppIdx])) {
                                $edgeBuckets[$bucketKey]['members'][$ppIdx]['dst'] = $pDst;
                            }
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
                $pairText = $nodes[$srcKey]['label'].':'.$localPort.' <-> '.$dstLabel.':'.$remotePort;
                $edgeBuckets[$bucketKey]['members'][] = [
                    'port_id' => ! empty($l['local_port_id']) ? (int) $l['local_port_id'] : null,
                    'src' => $pSrc,
                    'dst' => $pDst,
                    'speed_bps' => $speedBps,
                    'util_pct' => $utilPct,
                    'errors' => $errors,
                    'status' => $linkStatus,
                    'pair_text' => $pairText,
                    'virtual' => self::isVirtualInterfaceName($pSrc) || self::isVirtualInterfaceName($pDst),
                ];
                $edgeBuckets[$bucketKey]['link_count']++;
                $edgeBuckets[$bucketKey]['total_speed_bps'] += $speedBps;
                $edgeBuckets[$bucketKey]['max_util'] = max($edgeBuckets[$bucketKey]['max_util'], $utilPct);
                $edgeBuckets[$bucketKey]['errors'] += $errors;
                if ($linkStatus === 'down') {
                    $edgeBuckets[$bucketKey]['status'] = 'down';
                } elseif ($linkStatus === 'degraded' && $edgeBuckets[$bucketKey]['status'] === 'up') {
                    $edgeBuckets[$bucketKey]['status'] = 'degraded';
                }
                $edgeBuckets[$bucketKey]['pairs'][] = $pairText;
            }
        }

        // Compute preliminary degrees so we can filter out noisy unmonitored leaf endpoints (e.g. Pod1..Pod14, phones, PCs)
        // from the visual diagram while keeping all monitored peers, bridging switches, and full adjacency table rows.
        $prelimDegree = [];
        foreach ($edgeBuckets as $eb) {
            $prelimDegree[$eb['source']] = ($prelimDegree[$eb['source']] ?? 0) + 1;
            $prelimDegree[$eb['target']] = ($prelimDegree[$eb['target']] ?? 0) + 1;
        }
        foreach ($nodes as $k => $n) {
            if (empty($n['unmonitored'])) {
                continue;
            }
            $deg = $prelimDegree[$k] ?? 0;
            $hint = strtolower(((string) ($n['hostname'] ?? '')).' '.((string) ($n['remote_platform'] ?? '')));
            $isInfra = preg_match('/(?:^|[-_.\s])(sw|switch|core|dist|fw|fgt|firewall|rtr|router|gw|wan|isp|ap|wap|wlc|oaw|uap|u6|u7|eap|cisco|alcatel|omniswitch|omniaccess|stellar|aruba|mikrotik|forti|unifi|ubiquiti|meraki|ruckus|omada|plume|wireless|access\s*point|juniper|nexus|catalyst)(?:$|[-_.\s\d])/i', $hint) === 1;
            if ($deg < 2 && ! $isInfra) {
                unset($nodes[$k]);
            }
        }

        // Compute node degrees, undirected adjacency & expand 2–4 member LACP trunks into parallel physical edges
        $edges = [];
        $adj = [];
        foreach ($edgeBuckets as $bKey => $eb) {
            $u = $eb['source'];
            $v = $eb['target'];
            if (! isset($nodes[$u], $nodes[$v])) {
                continue;
            }
            $nodes[$u]['degree']++;
            $nodes[$v]['degree']++;
            $adj[$u][$v] = true;
            $adj[$v][$u] = true;

            $members = is_array($eb['members'] ?? null) ? $eb['members'] : [];
            // Drop redundant virtual/overlay duplicates (vrrp1, vxlan-1200, vlan1200) whenever real physical cables exist on this pair
            $physicalMembers = array_values(array_filter($members, static fn (array $m): bool => empty($m['virtual'])));
            if ($physicalMembers !== [] && count($physicalMembers) < count($members)) {
                $members = $physicalMembers;
                $eb['link_count'] = count($members);
                $eb['port_pairs'] = array_map(static fn (array $m): array => ['src' => $m['src'], 'dst' => $m['dst']], $members);
                $eb['total_speed_bps'] = array_sum(array_column($members, 'speed_bps'));
                $eb['max_util'] = max(array_map(static fn (array $m): float => (float) $m['util_pct'], $members));
                $eb['status'] = in_array('down', array_column($members, 'status'), true)
                    ? 'down'
                    : (in_array('degraded', array_column($members, 'status'), true) ? 'degraded' : 'up');
            }

            $uRolePre = self::classifyRole($nodes[$u], 1);
            $vRolePre = self::classifyRole($nodes[$v], 1);
            $endpointRoles = ['server', 'storage', 'printer', 'power', 'wireless'];
            $isHostBundle = in_array($uRolePre, $endpointRoles, true) || in_array($vRolePre, $endpointRoles, true);
            $hasDownMember = in_array('down', array_column($members, 'status'), true);

            $memberCnt = count($members);
            // If multiple LLDP/CDP sightings share ONE single local port_id (e.g. a VM firewall port1 seeing 2 stack ports,
            // or a router trunk carrying both VLAN + VXLAN to the same peer), condense into 1 link instead of duplicate edges!
            $distinctMemberPids = array_values(array_unique(array_filter(
                array_map(static fn (array $m): int => (int) ($m['port_id'] ?? 0), $members),
                static fn (int $p): bool => $p > 0
            )));
            $sameLocalPort = $memberCnt > 1 && count($distinctMemberPids) === 1;

            // Logical LAG mode (`--lacp-mode=logical`): condense 2+ member LACP bundle into 1 clean logical LAG edge
            // bound directly to the parent Port-channel / LAG `port_id` (when available from `ports_stack`)
            if ($lacpMode === 'logical' && $memberCnt >= 2 && ! $sameLocalPort) {
                $matchedLag = null;
                foreach ($members as $m) {
                    $mpid = (int) ($m['port_id'] ?? 0);
                    if ($mpid > 0 && isset($lagByMemberPortId[$mpid])) {
                        $matchedLag = $lagByMemberPortId[$mpid];
                        break;
                    }
                }
                $upCnt = count(array_filter($members, static fn (array $m): bool => ($m['status'] ?? 'up') !== 'down'));
                $lagPortId = $matchedLag !== null ? (int) ($matchedLag['lag_port_id'] ?? 0) : 0;
                $lagName = $matchedLag !== null ? self::shortPortName((string) ($matchedLag['lag_name'] ?? '')) : '';
                $lagSpeed = $matchedLag !== null && (float) ($matchedLag['lag_speed'] ?? 0) > 0
                    ? (float) $matchedLag['lag_speed']
                    : (float) $eb['total_speed_bps'];
                $lagUtil = $matchedLag !== null && isset($matchedLag['lag_util'])
                    ? (float) $matchedLag['lag_util']
                    : (float) $eb['max_util'];
                $lagOperDown = ($matchedLag !== null && strtolower((string) ($matchedLag['lag_oper'] ?? 'up')) !== 'up') || $upCnt === 0;
                $lagStatus = $lagOperDown ? 'down' : ($upCnt < $memberCnt ? 'degraded' : 'up');
                $spdStr = self::formatSpeed($lagSpeed);
                $prefix = $lagName !== '' ? $lagName : 'LAG';
                $speedLabel = trim($prefix.($spdStr !== '' ? (' · '.$spdStr) : ''));
                $suffix = $lagOperDown
                    ? ' · DOWN'
                    : ($upCnt < $memberCnt
                        ? (' · '.$upCnt.'/'.$memberCnt.' UP')
                        : ($lagUtil > 0 ? (' · '.round($lagUtil, 0).'%') : ''));
                $srcPorts = array_values(array_unique(array_filter(array_column($eb['port_pairs'], 'src'), static fn (string $p): bool => $p !== '')));
                $dstPorts = array_values(array_unique(array_filter(array_column($eb['port_pairs'], 'dst'), static fn (string $p): bool => $p !== '')));
                $edges[] = [
                    'source' => $u,
                    'target' => $v,
                    'source_ports' => $lagName !== '' ? [$lagName] : $srcPorts,
                    'target_ports' => $dstPorts,
                    'port_id' => $lagPortId > 0 ? $lagPortId : $eb['port_id'],
                    'link_count' => $memberCnt,
                    'lag_member_index' => 0,
                    'lag_member_count' => 1,
                    'lag_logical' => true,
                    'lag_group_key' => $bKey,
                    'speed_bps' => $lagSpeed,
                    'speed_label' => $speedLabel,
                    'util_pct' => round($lagUtil, 1),
                    'edge_width' => 3.5,
                    'label' => trim($speedLabel.$suffix),
                    'tooltip' => implode("\n", $eb['pairs']).' (Logical '.$prefix.' · '.$upCnt.'/'.$memberCnt.' members UP)',
                    'status' => $lagStatus,
                    'errors' => $eb['errors'],
                ];
                continue;
            }

            if ($memberCnt >= 2 && $memberCnt <= 4 && (! $isHostBundle || $hasDownMember) && ! $sameLocalPort) {
                // Separate parallel physical member cables (each bound to its own port_id for independent up/down & traffic %)
                usort($members, static fn (array $a, array $b): int => strnatcasecmp($a['src'].'|'.$a['dst'], $b['src'].'|'.$b['dst']));
                foreach ($members as $mIdx => $m) {
                    $mSpd = self::formatSpeed((float) $m['speed_bps']);
                    $mIsDown = $m['status'] === 'down';
                    $mUtilTxt = $mIsDown
                        ? ($mSpd !== '' ? ' · DOWN' : 'DOWN')
                        : (((float) $m['util_pct']) > 0 ? (' · '.round((float) $m['util_pct'], 0).'%') : '');
                    $mWidth = ((float) $m['speed_bps']) >= 10_000_000_000 ? 3.0 : (((float) $m['speed_bps']) >= 1_000_000_000 ? 2.2 : 1.5);
                    $edges[] = [
                        'source' => $u,
                        'target' => $v,
                        'source_ports' => $m['src'] !== '' ? [$m['src']] : [],
                        'target_ports' => $m['dst'] !== '' ? [$m['dst']] : [],
                        'port_id' => $m['port_id'],
                        'link_count' => 1,
                        'lag_member_index' => $mIdx,
                        'lag_member_count' => $memberCnt,
                        'lag_group_key' => $bKey,
                        'speed_bps' => (float) $m['speed_bps'],
                        'speed_label' => $mSpd,
                        'util_pct' => round((float) $m['util_pct'], 1),
                        'edge_width' => $mWidth,
                        'label' => trim($mSpd.$mUtilTxt),
                        'tooltip' => $m['pair_text'].' (LAG member '.($mIdx + 1).'/'.$memberCnt.($mIsDown ? ' · DOWN' : '').')',
                        'status' => $m['status'],
                        'errors' => (int) $m['errors'],
                    ];
                }
                continue;
            }

            $memberSpeeds = array_values(array_unique(array_filter(
                array_map(static fn (array $m): float => (float) ($m['speed_bps'] ?? 0), $members),
                static fn (float $spd): bool => $spd > 0
            )));
            if ($eb['link_count'] > 1 && count($memberSpeeds) > 1 && $eb['total_speed_bps'] > 0) {
                // Mixed-speed host/trunk bundle (e.g. 2x 10G + 2x 2.5G = 25G) -> show clean total instead of bogus average (6.3G)
                $speedLabel = $eb['link_count'].'x ('.self::formatSpeed($eb['total_speed_bps']).')';
            } else {
                $perLinkSpd = self::formatSpeed($eb['total_speed_bps'] / max(1, $eb['link_count']));
                $cntPrefix = $eb['link_count'] > 1 && ! $sameLocalPort ? ($eb['link_count'].'x ') : '';
                $speedLabel = trim($cntPrefix.$perLinkSpd);
            }
            $isInferredEdge = ! empty($eb['inferred']);
            $inferredProto = (string) ($eb['inferred_protocol'] ?? 'FDB');
            $inferredBadge = $inferredProto === 'ARP' ? 'ARP' : 'FDB';
            if ($isInferredEdge) {
                $speedLabel = $speedLabel !== '' ? ($speedLabel.' · '.$inferredBadge) : $inferredBadge;
            }
            $isDown = $eb['status'] === 'down';
            $utilTxt = $isDown
                ? ($speedLabel !== '' ? ' · DOWN' : 'DOWN')
                : (round($eb['max_util'], 0) >= 1 ? (' · '.round($eb['max_util'], 0).'%') : '');
            $edgeWidth = $isInferredEdge
                ? 2.0
                : (($eb['total_speed_bps'] >= 10_000_000_000 || $eb['link_count'] > 1)
                    ? 3.5
                    : ($eb['total_speed_bps'] >= 1_000_000_000 ? 2.5 : 1.5));
            $srcPorts = array_values(array_unique(array_filter(array_column($eb['port_pairs'], 'src'), static fn (string $p): bool => $p !== '')));
            $dstPorts = array_values(array_unique(array_filter(array_column($eb['port_pairs'], 'dst'), static fn (string $p): bool => $p !== '')));
            $inferredMetaParts = [];
            if ($isInferredEdge) {
                $inferredMetaParts[] = 'Inferred via '.$inferredProto;
                if (! empty($eb['inferred_mac'])) {
                    $inferredMetaParts[] = 'MAC '.$eb['inferred_mac'];
                }
                if (! empty($eb['inferred_confidence'])) {
                    $inferredMetaParts[] = 'confidence: '.$eb['inferred_confidence'];
                }
                if (! empty($eb['inferred_freshness']) && $eb['inferred_freshness'] !== 'unknown') {
                    $inferredMetaParts[] = 'freshness: '.$eb['inferred_freshness'];
                }
                if (! empty($eb['inferred_port_state']) && $eb['inferred_port_state'] === 'unknown') {
                    $inferredMetaParts[] = 'port state: unknown';
                }
            }
            $inferredNote = $inferredMetaParts !== [] ? (' ('.implode(' · ', $inferredMetaParts).')') : '';
            $edges[] = [
                'source' => $u,
                'target' => $v,
                'source_ports' => $srcPorts,
                'target_ports' => $dstPorts,
                'port_id' => $eb['port_id'],
                'link_count' => $eb['link_count'],
                'lag_member_index' => 0,
                'lag_member_count' => 1,
                'lag_group_key' => $bKey,
                'inferred' => $isInferredEdge,
                'inferred_protocol' => $isInferredEdge ? $inferredProto : '',
                'inferred_confidence' => $isInferredEdge ? (string) ($eb['inferred_confidence'] ?? '') : '',
                'inferred_freshness' => $isInferredEdge ? (string) ($eb['inferred_freshness'] ?? '') : '',
                'inferred_port_state' => $isInferredEdge ? (string) ($eb['inferred_port_state'] ?? '') : '',
                'inferred_reason' => $isInferredEdge ? (string) ($eb['inferred_reason'] ?? '') : '',
                'speed_bps' => $eb['total_speed_bps'],
                'speed_label' => $speedLabel,
                'util_pct' => round($eb['max_util'], 1),
                'edge_width' => $edgeWidth,
                'label' => trim($speedLabel.$utilTxt),
                'tooltip' => implode("\n", $eb['pairs']).$inferredNote,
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
        $rawTiers = self::assignTopologicalTiers($activeNodes, $adj, $template);

        // 2. Sugiyama barycenter crossing minimization (4 alternating top-down / bottom-up sweeps)
        $orderedTiers = self::orderTiersByBarycenter($rawTiers, $activeNodes, $adj);

        // 3. Balanced sub-row wrapping (max 7 per row) while tracking parent tier index for architectural swimlanes
        $maxPerRow = 7;
        $rows = [];
        $rowTierIdx = [];
        foreach ($orderedTiers as $tIdx => $tKeys) {
            $cnt = count($tKeys);
            if ($cnt <= $maxPerRow) {
                $rows[] = $tKeys;
                $rowTierIdx[] = $tIdx;
            } else {
                $numSubRows = (int) ceil($cnt / $maxPerRow);
                $chunkSize = (int) ceil($cnt / $numSubRows);
                foreach (array_chunk($tKeys, $chunkSize) as $chunk) {
                    $rows[] = $chunk;
                    $rowTierIdx[] = $tIdx;
                }
            }
        }

        // 4. Generous architectural canvas with header (74px), dynamic peer-arch headroom, dynamic busy-gap height,
        //    wide multi-tier outer corridors, compact standalone rows, and legend footer (52px)
        $nodeW = 190;
        $nodeH = 54;
        $gapX = 96;
        $rowGapY = 235;
        $isolatedRowGapY = 92;
        $botMargin = 114;

        $rowIsIsolated = [];
        $nodeRowPre = [];
        $nodeColPre = [];
        foreach ($rows as $rIdx => $rowKeys) {
            $allIso = true;
            foreach ($rowKeys as $cIdx => $rk) {
                $nodeRowPre[$rk] = $rIdx;
                $nodeColPre[$rk] = $cIdx;
                if ((int) ($activeNodes[$rk]['degree'] ?? 0) > 0) {
                    $allIso = false;
                }
            }
            $rowIsIsolated[$rIdx] = $allIso;
        }

        // Pre-scan edge density per gap, top-row peer arch headroom, and outer skip corridor counts
        $maxArchByRow = [];
        $diagInGap = [];
        $skipCountLeft = 0;
        $skipCountRight = 0;
        foreach ($edges as $ePre) {
            $sk = (string) $ePre['source'];
            $tk = (string) $ePre['target'];
            if (! isset($nodeRowPre[$sk], $nodeRowPre[$tk])) {
                continue;
            }
            $r1 = $nodeRowPre[$sk];
            $r2 = $nodeRowPre[$tk];
            $c1 = $nodeColPre[$sk];
            $c2 = $nodeColPre[$tk];
            if ($r1 > $r2 || ($r1 === $r2 && $c1 > $c2)) {
                [$r1, $r2] = [$r2, $r1];
                [$c1, $c2] = [$c2, $c1];
            }
            $rDelta = $r2 - $r1;
            if ($rDelta === 0) {
                $cSpan = abs($c2 - $c1);
                $lIdx = (int) ($ePre['lag_member_index'] ?? 0);
                $lift = ($cSpan <= 1 ? 58 : (66 + ($cSpan * 28))) + ($lIdx * 24);
                $maxArchByRow[$r1] = max($maxArchByRow[$r1] ?? 0, $lift);
            } elseif ($rDelta === 1) {
                $r1Len = max(1, count($rows[$r1]));
                $r2Len = max(1, count($rows[$r2]));
                $norm1 = $c1 - (($r1Len - 1) / 2.0);
                $norm2 = $c2 - (($r2Len - 1) / 2.0);
                if (abs($norm1 - $norm2) > 0.05) {
                    $diagInGap[$r1] = ($diagInGap[$r1] ?? 0) + 1;
                }
            } else {
                $diagInGap[$r1] = ($diagInGap[$r1] ?? 0) + 1;
                if ($r2 - 1 > $r1) {
                    $diagInGap[$r2 - 1] = ($diagInGap[$r2 - 1] ?? 0) + 1;
                }
                $r1Len = max(1, count($rows[$r1]));
                $r2Len = max(1, count($rows[$r2]));
                $midNorm = (($c1 - (($r1Len - 1) / 2.0)) + ($c2 - (($r2Len - 1) / 2.0))) / 2.0;
                if ($midNorm >= 0) {
                    $skipCountRight++;
                } else {
                    $skipCountLeft++;
                }
            }
        }

        $maxTopArchLift = $maxArchByRow[0] ?? 0;
        $topMargin = $maxTopArchLift > 0 ? max(166, 128 + $maxTopArchLift) : 166;
        $leftGutterReserve = $skipCountLeft > 0 ? (28 + ($skipCountLeft * 24) + 18) : 28;
        $rightGutterReserve = $skipCountRight > 0 ? (28 + ($skipCountRight * 24) + 18) : 28;
        $padX = max(120, max($leftGutterReserve, $rightGutterReserve) + 32);

        // Compute per-row Y offsets (compact for wrapped standalone rows; expanded cleanly for dense horizontal bus bands)
        $rowRelY = [];
        $curY = 0;
        foreach ($rows as $rIdx => $_) {
            $rowRelY[$rIdx] = $curY;
            if ($rIdx + 1 < count($rows)) {
                if (! empty($rowIsIsolated[$rIdx]) && ! empty($rowIsIsolated[$rIdx + 1])) {
                    $gap = $isolatedRowGapY;
                } else {
                    $diagCnt = $diagInGap[$rIdx] ?? 0;
                    $nextArch = $maxArchByRow[$rIdx + 1] ?? 0;
                    $archExtra = $nextArch > 58 ? ($nextArch - 42) : 0;
                    $gap = max($rowGapY, min(480, 156 + ($diagCnt * 30) + $archExtra));
                }
                $curY += $nodeH + $gap;
            }
        }
        $contentH = count($rows) > 0 ? ($rowRelY[count($rows) - 1] + $nodeH) : $nodeH;

        // 4b. Side-by-side IT / OT zone partitioning on mixed access/distribution tiers (auto template)
        $rowZoneSplit = [];
        $zoneGapExtra = 64;
        if ($template !== 'ot-purdue') {
            foreach ($rows as $rIdx => $rowKeys) {
                $tIdx = $rowTierIdx[$rIdx] ?? $rIdx;
                if ($tIdx === 0 || ! empty($rowIsIsolated[$rIdx]) || count($rowKeys) < 2 || count($rowKeys) > 7) {
                    continue;
                }
                // Only split single-row tiers (avoid splitting wrapped multi-row tiers)
                $tierRowCount = 0;
                foreach ($rowTierIdx as $rt) {
                    if ($rt === $tIdx) {
                        $tierRowCount++;
                    }
                }
                if ($tierRowCount > 1) {
                    continue;
                }
                $itKeys = [];
                $otKeys = [];
                $allSwitchLike = true;
                foreach ($rowKeys as $rk) {
                    $r = (string) ($activeNodes[$rk]['role'] ?? 'access');
                    if (! in_array($r, ['access', 'distribution', 'industrial', 'stack'], true)) {
                        $allSwitchLike = false;
                        break;
                    }
                    if (self::isOtNode($activeNodes[$rk])) {
                        $otKeys[] = $rk;
                    } else {
                        $itKeys[] = $rk;
                    }
                }
                if ($allSwitchLike && $itKeys !== [] && $otKeys !== []) {
                    $rows[$rIdx] = array_merge($itKeys, $otKeys);
                    $rowZoneSplit[$rIdx] = ['it_count' => count($itKeys), 'ot_count' => count($otKeys)];
                    foreach ($rows[$rIdx] as $newCIdx => $rk) {
                        $nodeColPre[$rk] = $newCIdx;
                    }
                }
            }
        }

        $maxCols = max(1, ...array_map('count', $rows ?: [[]]));
        $extraZoneW = $rowZoneSplit !== [] ? $zoneGapExtra : 0;
        $contentW = ($maxCols * $nodeW) + (($maxCols - 1) * $gapX) + $extraZoneW;
        $svgW = max(1280, $contentW + ($padX * 2));
        $svgH = max(720, $contentH + $topMargin + $botMargin);
        $usableTop = 88;
        $usableBot = $svgH - 64;
        $startY = max($topMargin, (int) round((($usableTop + $usableBot) - $contentH) / 2));

        $positionedNodes = [];
        $tierBounds = [];
        foreach ($rows as $rIdx => $rowKeys) {
            $rowCount = count($rowKeys);
            $split = $rowZoneSplit[$rIdx] ?? null;
            $rowW = ($rowCount * $nodeW) + (($rowCount - 1) * $gapX) + ($split !== null ? $zoneGapExtra : 0);
            $startX = (int) round(($svgW - $rowW) / 2);
            $y = $startY + ($rowRelY[$rIdx] ?? 0);
            $tIdx = $rowTierIdx[$rIdx] ?? $rIdx;

            if (! isset($tierBounds[$tIdx])) {
                $tierBounds[$tIdx] = ['min_y' => $y, 'max_y' => $y + $nodeH, 'roles' => [], 'isolated' => true, 'zone_split' => null];
            } else {
                $tierBounds[$tIdx]['min_y'] = min($tierBounds[$tIdx]['min_y'], $y);
                $tierBounds[$tIdx]['max_y'] = max($tierBounds[$tIdx]['max_y'], $y + $nodeH);
            }

            $itMinX = PHP_INT_MAX;
            $itMaxX = 0;
            $otMinX = PHP_INT_MAX;
            $otMaxX = 0;
            foreach ($rowKeys as $cIdx => $nKey) {
                $zShift = ($split !== null && $cIdx >= $split['it_count']) ? $zoneGapExtra : 0;
                $x = $startX + ($cIdx * ($nodeW + $gapX)) + $zShift;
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

                if ($split !== null) {
                    if ($cIdx < $split['it_count']) {
                        $itMinX = min($itMinX, $x);
                        $itMaxX = max($itMaxX, $x + $nodeW);
                    } else {
                        $otMinX = min($otMinX, $x);
                        $otMaxX = max($otMaxX, $x + $nodeW);
                    }
                }

                $tierBounds[$tIdx]['roles'][] = (string) ($node['role'] ?? 'access');
                if ((int) ($node['degree'] ?? 0) > 0) {
                    $tierBounds[$tIdx]['isolated'] = false;
                }
            }
            if ($split !== null && $itMaxX > 0 && $otMaxX > 0) {
                $tierBounds[$tIdx]['zone_split'] = [
                    'it_min_x' => $itMinX,
                    'it_max_x' => $itMaxX,
                    'ot_min_x' => $otMinX,
                    'ot_max_x' => $otMaxX,
                ];
            }
        }

        // Build numbered architectural swimlane metadata aligned 1:1 with each tier (including side-by-side IT/OT zone columns & OT Purdue mode!)
        $swimlanes = [];
        $laneNum = 1;
        $prevLaneTitle = '';
        foreach ($tierBounds as $tIdx => $tb) {
            $roles = $tb['roles'];
            $roleCounts = array_count_values($roles);
            $topPad = $tIdx === 0 ? max(52, $maxTopArchLift + 32) : 56;
            $sy = max(86, $tb['min_y'] - $topPad);
            $sh = max(110, min($svgH - 64 - $sy, ($tb['max_y'] + 34) - $sy));

            // Side-by-side IT / OT Zone Columns within the same tier (ChatGPT Sec 1 & 6B)
            if (is_array($tb['zone_split'] ?? null)) {
                $zs = $tb['zone_split'];
                $midDiv = (int) round(($zs['it_max_x'] + $zs['ot_min_x']) / 2);
                $itX = $leftGutterReserve;
                $itW = max(200, ($midDiv - 10) - $itX);
                $otX = $midDiv + 10;
                $otW = max(200, ($svgW - $rightGutterReserve) - $otX);
                $swimlanes[] = [
                    'index' => $laneNum,
                    'label' => sprintf('%02d OFFICE / IT LAN', $laneNum),
                    'x' => $itX,
                    'y' => $sy,
                    'w' => $itW,
                    'h' => $sh,
                    'fill' => '#eff6ff',
                    'stroke' => '#bfdbfe',
                    'label_color' => '#1e40af',
                ];
                $laneNum++;
                $swimlanes[] = [
                    'index' => $laneNum,
                    'label' => sprintf('%02d OT / INDUSTRIAL NETWORK', $laneNum),
                    'x' => $otX,
                    'y' => $sy,
                    'w' => $otW,
                    'h' => $sh,
                    'fill' => '#fff7ed',
                    'stroke' => '#fed7aa',
                    'label_color' => '#9a3412',
                ];
                $laneNum++;
                continue;
            }

            if ($template === 'ot-purdue') {
                if ($tb['isolated']) {
                    [$title, $fill, $stroke, $lblCol] = ['STANDALONE / UNLINKED', '#f8fafc', '#e2e8f0', '#64748b'];
                } elseif (isset($roleCounts['firewall']) || isset($roleCounts['firewall_ha'])) {
                    [$title, $fill, $stroke, $lblCol] = ['INDUSTRIAL DMZ', '#fff7ed', '#fed7aa', '#9a3412'];
                } elseif ($tIdx === 0) {
                    [$title, $fill, $stroke, $lblCol] = ['IT NETWORK', '#eff6ff', '#bfdbfe', '#1e40af'];
                } elseif (isset($roleCounts['core']) || isset($roleCounts['distribution']) || isset($roleCounts['stack'])) {
                    [$title, $fill, $stroke, $lblCol] = ['OT CORE / DISTRIBUTION', '#ecfeff', '#a5f3fc', '#155e75'];
                } elseif (count($roleCounts) === 1 && isset($roleCounts['wireless'])) {
                    [$title, $fill, $stroke, $lblCol] = ['OT WIRELESS / SENSORS', '#fefce8', '#fde68a', '#854d0e'];
                } elseif (array_diff(array_keys($roleCounts), ['server', 'storage', 'printer', 'power']) === []) {
                    [$title, $fill, $stroke, $lblCol] = ['PLANT SERVERS / SCADA', '#faf5ff', '#e9d5ff', '#6b21a8'];
                } else {
                    [$title, $fill, $stroke, $lblCol] = ['OT / PRODUCTION NETWORK', '#f0fdf4', '#bbf7d0', '#166534'];
                }
            } elseif ($tb['isolated']) {
                [$title, $fill, $stroke, $lblCol] = ['STANDALONE / UNLINKED', '#f8fafc', '#e2e8f0', '#64748b'];
            } elseif ($tIdx === 0 && (isset($roleCounts['firewall']) || isset($roleCounts['firewall_ha']) || isset($roleCounts['router']) || isset($roleCounts['external']))) {
                [$title, $fill, $stroke, $lblCol] = ['WAN & SECURITY', '#f1f5f9', '#cbd5e1', '#334155'];
            } elseif (isset($roleCounts['core']) || isset($roleCounts['stack'])) {
                [$title, $fill, $stroke, $lblCol] = ['CORE NETWORK', '#eff6ff', '#bfdbfe', '#1e40af'];
            } elseif (isset($roleCounts['distribution'])) {
                [$title, $fill, $stroke, $lblCol] = ['DISTRIBUTION LAYER', '#ecfeff', '#a5f3fc', '#155e75'];
            } elseif (isset($roleCounts['industrial']) && $roleCounts['industrial'] >= (count($roles) / 2)) {
                [$title, $fill, $stroke, $lblCol] = ['OT / INDUSTRIAL NETWORK', '#fff7ed', '#fed7aa', '#9a3412'];
            } elseif (count($roleCounts) === 1 && isset($roleCounts['wireless'])) {
                [$title, $fill, $stroke, $lblCol] = ['WIRELESS ACCESS', '#fefce8', '#fde68a', '#854d0e'];
            } elseif (array_diff(array_keys($roleCounts), ['server', 'storage', 'printer', 'power']) === []) {
                [$title, $fill, $stroke, $lblCol] = ['SERVERS & ENDPOINTS', '#faf5ff', '#e9d5ff', '#6b21a8'];
            } else {
                if ($prevLaneTitle === 'ACCESS & SWITCHING') {
                    [$title, $fill, $stroke, $lblCol] = ['EDGE / CASCADE SWITCHES', '#ecfdf5', '#a7f3d0', '#065f46'];
                } else {
                    [$title, $fill, $stroke, $lblCol] = ['ACCESS & SWITCHING', '#f0fdf4', '#bbf7d0', '#166534'];
                }
            }
            $prevLaneTitle = $title;

            $swimlanes[] = [
                'index' => $laneNum,
                'label' => sprintf('%02d %s', $laneNum, $title),
                'x' => $leftGutterReserve,
                'y' => $sy,
                'w' => max(240, $svgW - $leftGutterReserve - $rightGutterReserve),
                'h' => $sh,
                'fill' => $fill,
                'stroke' => $stroke,
                'label_color' => $lblCol,
            ];
            $laneNum++;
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
                    'span' => abs($t['cx'] - $s['cx']),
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

        // Assign staggered horizontal bus lanes inside each tier gap (widest spans on upper lanes -> zero wire crossings!)
        $busLaneByEdgeIdx = [];
        $busCountByEdgeIdx = [];
        foreach ($gapDiagonalGroups as $items) {
            usort($items, static fn (array $a, array $b): int => [$b['span'], $a['s_col'], $a['t_col'], $a['idx']] <=> [$a['span'], $b['s_col'], $b['t_col'], $b['idx']]);
            $count = count($items);
            foreach ($items as $lane => $item) {
                $busLaneByEdgeIdx[$item['idx']] = $lane;
                $busCountByEdgeIdx[$item['idx']] = $count;
            }
        }

        $skipLaneByEdgeIdx = [];
        $skipSideCountByEdgeIdx = [];
        $skipExitSlotByEdgeIdx = [];
        $skipExitCountByRow = [];
        $skipEntrySlotByEdgeIdx = [];
        $skipEntryCountByRow = [];
        foreach ($skipSideGroups as $sideKey => $sideIndices) {
            // Sort skip links per side so the leftmost target node (closest to swimlane title) receives entrySlot 0 (lowest wire, farthest below title)
            usort($sideIndices, static fn (int $a, int $b): int => ((int) $oriented[$a]['t']['cx']) <=> ((int) $oriented[$b]['t']['cx']) ?: ($a <=> $b));
            $sideCnt = count($sideIndices);
            foreach ($sideIndices as $lane => $edgeIdx) {
                $skipLaneByEdgeIdx[$edgeIdx] = $lane;
                $skipSideCountByEdgeIdx[$edgeIdx] = $sideCnt;
                $sr = (int) $oriented[$edgeIdx]['s']['row_idx'];
                $tr = (int) $oriented[$edgeIdx]['t']['row_idx'];
                $skipExitSlotByEdgeIdx[$edgeIdx] = $skipExitCountByRow[$sr] ?? 0;
                $skipExitCountByRow[$sr] = ($skipExitCountByRow[$sr] ?? 0) + 1;
                $skipEntrySlotByEdgeIdx[$edgeIdx] = $skipEntryCountByRow[$tr] ?? 0;
                $skipEntryCountByRow[$tr] = ($skipEntryCountByRow[$tr] ?? 0) + 1;
            }
        }

        // Track incoming upward links per target node so dual/multi-homed endpoint port tags never collide
        $incomingGroups = [];
        foreach ($oriented as $idx => $entry) {
            if ($entry['row_delta'] === 1) {
                $tKey = (string) $entry['edge']['target'];
                $incomingGroups[$tKey][] = ['idx' => $idx, 's_cx' => (int) $entry['s']['cx']];
            }
        }
        $inSlotByEdgeIdx = [];
        $inCountByEdgeIdx = [];
        foreach ($incomingGroups as $items) {
            usort($items, static fn (array $a, array $b): int => [$a['s_cx'], $a['idx']] <=> [$b['s_cx'], $b['idx']]);
            $cnt = count($items);
            foreach ($items as $slot => $item) {
                $inSlotByEdgeIdx[$item['idx']] = $slot;
                $inCountByEdgeIdx[$item['idx']] = $cnt;
            }
        }

        $skipPlacedMidYs = ['left' => [], 'right' => []];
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

            $lagIdx = (int) ($e['lag_member_index'] ?? 0);
            $lagCnt = max(1, (int) ($e['lag_member_count'] ?? 1));
            $lagOffset = $lagIdx - (($lagCnt - 1) / 2.0);

            if ($rowDelta === 0) {
                // Same-row peer link (e.g. Core-1 <-> Core-2): parallel stacked U-bridges strictly below header banner
                $baseLift = $colSpan <= 1 ? 58 : (66 + ($colSpan * 28));
                $archLift = $baseLift + ($lagIdx * 24);
                $bridgeY = max(112, (int) ($s['cy'] - $archLift));
                $e['mx'] = (int) round(($s['cx'] + $t['cx']) / 2);
                $e['my'] = $bridgeY;
                $e['edge_style'] = 'curvedCW';
                $e['waypoints'] = [
                    'from' => [[(int) $s['cx'], $bridgeY]],
                    'to' => [[(int) $t['cx'], $bridgeY]],
                ];
                $e['source_port_pos'] = ['x' => (int) ($s['cx'] + 32), 'y' => (int) ($bridgeY - 10)];
                $e['target_port_pos'] = ['x' => (int) ($t['cx'] - 32), 'y' => (int) ($bridgeY - 10)];
                $topY1 = $s['y'];
                $topY2 = $t['y'];
                $ctrlY = max(98, (int) ($topY1 - ($archLift * 1.15)));
                $e['svg_path'] = sprintf('M %d %d Q %d %d %d %d', $s['cx'], $topY1, $e['mx'], $ctrlY, $t['cx'], $topY2);
                $e['label_x'] = $e['mx'];
                $e['label_y'] = (int) round(($topY1 + $ctrlY) / 2);
            } elseif ($rowDelta >= 2) {
                // Multi-tier skip link: step into dedicated top/bottom gap lanes, route down outer white margin outside swimlanes
                $midX = (int) round(($s['cx'] + $t['cx']) / 2);
                $midY = (int) round(($s['cy'] + $t['cy']) / 2);
                $side = $midX >= $canvasMidX ? 1 : -1;
                $skipLane = $skipLaneByEdgeIdx[$idx] ?? 0;
                $skipSideCnt = max(1, $skipSideCountByEdgeIdx[$idx] ?? 1);
                $exitSlot = $skipExitSlotByEdgeIdx[$idx] ?? $skipLane;
                $entrySlot = $skipEntrySlotByEdgeIdx[$idx] ?? $skipLane;
                $offsetX = $side * (abs($s['cx'] - $t['cx']) < 40 ? (150 + ($rowDelta * 20)) : (55 + ($rowDelta * 18)));
                $corridorX = $side > 0
                    ? min($svgW - 24, ($svgW - $rightGutterReserve + 22) + ($skipLane * 24))
                    : max(24, ($leftGutterReserve - 22) - ($skipLane * 24));
                $y1Clear = (int) ($s['y'] + $s['h'] + 86 + ($exitSlot * 24));
                $y2Clear = (int) ($t['y'] - 60 - ($entrySlot * 24));
                $staggerMidY = (int) round($midY + (($skipLane - (($skipSideCnt - 1) / 2.0)) * 36));
                $staggerMidY = max($y1Clear + 22, min($y2Clear - 22, $staggerMidY));
                $sideName = $side > 0 ? 'right' : 'left';
                foreach ($skipPlacedMidYs[$sideName] as $prevMidY) {
                    if (abs($staggerMidY - $prevMidY) < 34) {
                        $candDown = $prevMidY + 38;
                        $candUp = $prevMidY - 38;
                        if ($candDown <= $y2Clear - 22) {
                            $staggerMidY = $candDown;
                        } elseif ($candUp >= $y1Clear + 22) {
                            $staggerMidY = $candUp;
                        }
                    }
                }
                $skipPlacedMidYs[$sideName][] = $staggerMidY;
                $e['mx'] = $midX + $offsetX;
                $e['my'] = $staggerMidY;
                $e['edge_style'] = 'curvedCW';
                $e['via_mx'] = $corridorX;
                $e['via_my'] = $staggerMidY;
                $e['waypoints'] = [
                    'from' => [[(int) $s['cx'], $y1Clear], [$corridorX, $y1Clear]],
                    'to' => [[(int) $t['cx'], $y2Clear], [$corridorX, $y2Clear]],
                ];
                $e['source_port_pos'] = ['x' => (int) ($s['cx'] + ($side * min(160, 44 + ($exitSlot * 22)))), 'y' => (int) ($y1Clear - 11)];
                $e['target_port_pos'] = ['x' => (int) ($t['cx'] + ($side * 38)), 'y' => (int) ($t['y'] - 18)];
                $y1Edge = $s['y'] + $s['h'];
                $y2Edge = $t['y'];
                $e['svg_path'] = sprintf('M %d %d Q %d %d %d %d', $s['cx'], $y1Edge, $e['mx'], $staggerMidY, $t['cx'], $y2Edge);
                $lblHalfW = (int) ceil(max(54, min(138, mb_strlen(trim((string) ($e['label'] ?? ''))) * 6.6 + 18)) / 2) + 6;
                $lblHalfH = 14;
                $bestLx = (int) round(($s['cx'] + (2 * $e['mx']) + $t['cx']) / 4);
                $bestLy = (int) round(($y1Edge + (2 * $staggerMidY) + $y2Edge) / 4);
                foreach ([0.5, 0.66, 0.34, 0.74, 0.26, 0.80, 0.20] as $u) {
                    $inv = 1.0 - $u;
                    $cx = (int) round(($inv * $inv * $s['cx']) + (2 * $inv * $u * $e['mx']) + ($u * $u * $t['cx']));
                    $cy = (int) round(($inv * $inv * $y1Edge) + (2 * $inv * $u * $staggerMidY) + ($u * $u * $y2Edge));
                    $hitsNode = false;
                    foreach ($positionedNodes as $pn) {
                        if (
                            ($cx - $lblHalfW) < ($pn['x'] + $pn['w'] + 6)
                            && ($cx + $lblHalfW) > ($pn['x'] - 6)
                            && ($cy - $lblHalfH) < ($pn['y'] + $pn['h'] + 6)
                            && ($cy + $lblHalfH) > ($pn['y'] - 6)
                        ) {
                            $hitsNode = true;
                            break;
                        }
                    }
                    if (! $hitsNode) {
                        $bestLx = $cx;
                        $bestLy = $cy;
                        break;
                    }
                }
                $e['label_x'] = $bestLx;
                $e['label_y'] = $bestLy;
            } else {
                // Adjacent tier link: staggered orthogonal bus-elbow VIA waypoints + parallel LACP cables + near-device port positions
                $e['mx'] = (int) round(($s['cx'] + $t['cx']) / 2);
                $y1Edge = $s['y'] + $s['h'];
                $y2Edge = $t['y'];
                $defaultMidY = (int) round(($y1Edge + $y2Edge) / 2);
                $e['edge_style'] = 'continuous';

                $gapKey = $s['row_idx'].':'.$t['row_idx'];
                $mixedGap = ! empty($gapHasVertical[$gapKey]) && ! empty($gapDiagonalGroups[$gapKey]);
                $inCount = $inCountByEdgeIdx[$idx] ?? 1;
                $inSlot = $inSlotByEdgeIdx[$idx] ?? 0;

                if (abs($s['cx'] - $t['cx']) >= 12) {
                    $laneCount = $busCountByEdgeIdx[$idx] ?? 1;
                    $laneIdx = $busLaneByEdgeIdx[$idx] ?? 0;
                    $skipExitsHere = $skipExitCountByRow[$s['row_idx']] ?? 0;
                    $skipEntriesHere = $skipEntryCountByRow[$t['row_idx']] ?? 0;
                    // Reserve top band for circularImage hostname + LibreNMS live showpct % clearance + skip-link exits so labels never touch node text!
                    $topClear = $y1Edge + 84 + ($skipExitsHere > 0 ? (($skipExitsHere * 24) + 14) : 0);
                    $botBase = $mixedGap ? ($y2Edge - 72) : ($y2Edge - 48);
                    $botClear = $botBase - ($skipEntriesHere > 0 ? (($skipEntriesHere * 24) + 28) : 0);
                    if ($botClear < $topClear) {
                        $botClear = $topClear;
                    }
                    $bandCenter = (int) round(($topClear + $botClear) / 2);
                    if ($laneCount <= 1) {
                        $busY = ($mixedGap || $skipExitsHere > 0 || $skipEntriesHere > 0) ? $bandCenter : $defaultMidY;
                    } else {
                        $band = max(0, $botClear - $topClear);
                        $step = min(30, max(22, (int) floor($band / max(1, $laneCount - 1))));
                        $busY = (int) round($bandCenter + (($laneIdx - (($laneCount - 1) / 2)) * $step));
                        $busY = max($topClear, min($botClear, $busY));
                    }
                    $lagDx = $lagCnt > 1 ? (int) round($lagOffset * 20) : 0;
                    $e['my'] = $busY;
                    $e['waypoints'] = [
                        'from' => [[(int) ($s['cx'] + $lagDx), $busY]],
                        'to' => [[(int) ($t['cx'] + $lagDx), $busY]],
                    ];
                    $dir = $t['cx'] >= $s['cx'] ? 1 : -1;
                    $srcOffX = min(38, max(24, (int) floor(abs($e['mx'] - $s['cx']) * 0.42)));
                    $e['source_port_pos'] = ['x' => (int) ($s['cx'] + $lagDx + ($dir * $srcOffX)), 'y' => (int) ($busY - 11)];
                    if ($inCount > 1) {
                        $dstOffX = (int) round(($inSlot - (($inCount - 1) / 2)) * 46);
                        $e['target_port_pos'] = ['x' => (int) ($t['cx'] + $dstOffX), 'y' => (int) ($t['y'] - 16)];
                    } else {
                        $e['target_port_pos'] = ['x' => (int) ($t['cx'] + $lagDx - ($dir * 26)), 'y' => (int) ($t['y'] - 16)];
                    }
                    $e['svg_path'] = sprintf('M %d %d C %d %d, %d %d, %d %d', $s['cx'] + $lagDx, $y1Edge, $s['cx'] + $lagDx, $busY, $t['cx'] + $lagDx, $busY, $t['cx'] + $lagDx, $y2Edge);
                    $e['label_x'] = $e['mx'];
                    $e['label_y'] = $busY;
                } elseif ($lagCnt > 1) {
                    // Parallel physical vertical LACP cables (offset symmetrically left/right with zero midpoint pill overlap!)
                    $stepX = $lagCnt === 2 ? 104 : ($lagCnt === 3 ? 68 : 54);
                    $dx = (int) round($lagOffset * $stepX);
                    $xTrack = (int) ($s['cx'] + $dx);
                    $baseBusY = $mixedGap ? ($y2Edge - 48) : $defaultMidY;
                    $busY = $lagCnt >= 3 ? (int) ($baseBusY + (($lagIdx % 2 === 0 ? -1 : 1) * 16)) : $baseBusY;
                    $yTopStep = (int) ($y1Edge + 40);
                    $yBotStep = (int) ($y2Edge - 36);
                    $e['mx'] = $xTrack;
                    $e['my'] = $busY;
                    $e['waypoints'] = [
                        'from' => [[$xTrack, $yTopStep]],
                        'to' => [[$xTrack, $yBotStep]],
                    ];
                    $sideSign = $dx < 0 ? -1 : 1;
                    $srcPortY = $mixedGap ? ($defaultMidY + 24) : ($yTopStep + 10);
                    $e['source_port_pos'] = ['x' => (int) ($xTrack + ($sideSign * 28)), 'y' => (int) $srcPortY];
                    $e['target_port_pos'] = ['x' => (int) ($xTrack + ($sideSign * 28)), 'y' => (int) ($t['y'] - 16)];
                    $curveX = (int) round($s['cx'] + ($dx * 1.333));
                    $e['svg_path'] = sprintf('M %d %d C %d %d, %d %d, %d %d', $s['cx'], $y1Edge, $curveX, $yTopStep, $curveX, $yBotStep, $t['cx'], $y2Edge);
                    $e['label_x'] = $xTrack;
                    $e['label_y'] = $busY;
                } else {
                    $busY = $mixedGap ? ($y2Edge - 48) : $defaultMidY;
                    $e['my'] = $busY;
                    $e['waypoints'] = null;
                    $srcPortY = $mixedGap ? ($defaultMidY + 24) : ($y1Edge + 46);
                    $e['source_port_pos'] = ['x' => (int) ($s['cx'] + 34), 'y' => (int) $srcPortY];
                    $e['target_port_pos'] = ['x' => (int) ($t['cx'] + 34), 'y' => (int) ($t['y'] - 16)];
                    $e['svg_path'] = sprintf('M %d %d C %d %d, %d %d, %d %d', $s['cx'], $y1Edge, $s['cx'], $busY, $t['cx'], $busY, $t['cx'], $y2Edge);
                    $e['label_x'] = $e['mx'];
                    $e['label_y'] = $busY;
                }
            }

            $finalEdges[] = $e;
        }

        // 6. Global 2D bounding-box collision resolver so no near-device port tag overlaps another tag, swimlane title, or device box
        self::resolvePortLabelCollisions($finalEdges, $positionedNodes, $svgW, $svgH, $swimlanes);

        return [
            'width' => $svgW,
            'height' => $svgH,
            'nodes' => array_values($positionedNodes),
            'edges' => $finalEdges,
            'adjacencies' => $adjacencies,
            'swimlanes' => $swimlanes,
            'header_right' => $template === 'ot-purdue' ? 'OT SECURITY TOPOLOGY' : 'LOGICAL TOPOLOGY',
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
     * Synthesize missing operationally-DOWN LACP/LAG sibling member links using LibreNMS `ports_stack`.
     *
     * When one fiber in a 2–4 member LACP trunk drops, LibreNMS LLDP discovery removes that dead
     * neighbor row from `links`, leaving only the surviving UP sibling(s). Using `ports_stack`, we
     * locate any admin-UP / oper-DOWN sibling member in the same LAG bundle and synthesize a physical
     * down link bound to its real LibreNMS `port_id` so it renders RED (`10G · DOWN`) beside the green sibling.
     *
     * Pairs opposite-side down members 1-to-1 when both switches are monitored to prevent duplicate lines.
     *
     * @param array<int, array<string, mixed>> $rawLinks
     * @param array<int, array{
     *   device_id:int,
     *   lag_port_id:int,
     *   lag_name:string,
     *   members:array<int, array{port_id:int, ifName:string, ifDescr?:string, ifOperStatus:string, ifAdminStatus:string, ifSpeed:float}>
     * }> $lacpBundles
     * @param array<int, array<string, mixed>> $deviceMap
     * @return array<int, array<string, mixed>>
     */
    public static function augmentDownLacpMembers(array $rawLinks, array $lacpBundles, array $deviceMap = []): array
    {
        if ($rawLinks === [] || $lacpBundles === []) {
            return $rawLinks;
        }

        $linkedPortIds = [];
        $portPeerMap = [];
        foreach ($rawLinks as $l) {
            $srcDev = (int) ($l['local_device_id'] ?? 0);
            $srcPort = (int) ($l['local_port_id'] ?? 0);
            $dstDev = (int) ($l['remote_device_id'] ?? 0);
            $dstPort = (int) ($l['remote_port_id'] ?? 0);
            $dstHost = trim((string) ($l['remote_hostname'] ?? ''));

            if ($srcPort > 0) {
                $linkedPortIds[$srcPort] = true;
                if ($dstDev > 0 || $dstHost !== '') {
                    $portPeerMap[$srcPort] = [
                        'remote_device_id' => $dstDev,
                        'remote_hostname' => $dstHost,
                        'remote_status' => (int) ($l['remote_status'] ?? 1),
                        'remote_platform' => (string) ($l['remote_platform'] ?? ''),
                    ];
                }
            }
            if ($dstPort > 0) {
                $linkedPortIds[$dstPort] = true;
                if ($srcDev > 0) {
                    $srcHost = (string) ($deviceMap[$srcDev]['hostname'] ?? ($l['local_hostname'] ?? ('device-'.$srcDev)));
                    $portPeerMap[$dstPort] = [
                        'remote_device_id' => $srcDev,
                        'remote_hostname' => $srcHost,
                        'remote_status' => (int) ($deviceMap[$srcDev]['status'] ?? 1),
                        'remote_platform' => '',
                    ];
                }
            }
        }

        // Collect down members per directed (local_device_id -> remote_peer_key)
        $directedDown = [];
        foreach ($lacpBundles as $bundle) {
            $devId = (int) ($bundle['device_id'] ?? 0);
            $members = is_array($bundle['members'] ?? null) ? $bundle['members'] : [];
            if ($devId <= 0 || count($members) < 2) {
                continue;
            }

            $targets = [];
            foreach ($members as $m) {
                $pid = (int) ($m['port_id'] ?? 0);
                if ($pid > 0 && isset($portPeerMap[$pid])) {
                    $peer = $portPeerMap[$pid];
                    $tKey = $peer['remote_device_id'] > 0
                        ? ('d:'.$peer['remote_device_id'])
                        : ('h:'.strtolower($peer['remote_hostname']));
                    $targets[$tKey] = $peer;
                }
            }

            // Guard against split MC-LAG / vPC bundles across multiple chassis: only synthesize when active sibling(s) point to 1 peer
            if (count($targets) !== 1) {
                continue;
            }
            $peerKey = (string) array_key_first($targets);
            $peer = $targets[$peerKey];

            foreach ($members as $m) {
                $pid = (int) ($m['port_id'] ?? 0);
                if ($pid <= 0 || isset($linkedPortIds[$pid])) {
                    continue;
                }
                $adminUp = strtolower((string) ($m['ifAdminStatus'] ?? 'up')) === 'up';
                $operUp = strtolower((string) ($m['ifOperStatus'] ?? 'up')) === 'up';
                if (! $adminUp || $operUp) {
                    continue;
                }
                $directedDown[$devId][$peerKey][] = [
                    'device_id' => $devId,
                    'peer' => $peer,
                    'port_id' => $pid,
                    'ifName' => (string) ($m['ifName'] ?? ''),
                    'ifDescr' => (string) ($m['ifDescr'] ?? ''),
                    'ifOperStatus' => (string) ($m['ifOperStatus'] ?? 'down'),
                    'ifSpeed' => (float) ($m['ifSpeed'] ?? 0),
                ];
            }
        }

        if ($directedDown === []) {
            return $rawLinks;
        }

        $augmented = $rawLinks;
        $processedPairs = [];
        foreach ($directedDown as $devId => $byPeer) {
            foreach ($byPeer as $peerKey => $listA) {
                $remoteDevId = (int) ($listA[0]['peer']['remote_device_id'] ?? 0);
                $pairKey = $remoteDevId > 0
                    ? (min($devId, $remoteDevId).'|'.max($devId, $remoteDevId))
                    : ($devId.'|'.$peerKey);
                if (isset($processedPairs[$pairKey])) {
                    continue;
                }
                $processedPairs[$pairKey] = true;

                usort($listA, static fn (array $a, array $b): int => strnatcasecmp($a['ifName'], $b['ifName']));
                $listB = ($remoteDevId > 0 && isset($directedDown[$remoteDevId]['d:'.$devId]))
                    ? $directedDown[$remoteDevId]['d:'.$devId]
                    : [];
                if ($listB !== []) {
                    usort($listB, static fn (array $a, array $b): int => strnatcasecmp($a['ifName'], $b['ifName']));
                }

                $count = max(count($listA), count($listB));
                for ($i = 0; $i < $count; $i++) {
                    $a = $listA[$i] ?? null;
                    $b = $listB[$i] ?? null;
                    if ($a !== null) {
                        $augmented[] = [
                            'local_device_id' => $a['device_id'],
                            'local_port_id' => $a['port_id'],
                            'remote_device_id' => $a['peer']['remote_device_id'],
                            'remote_port_id' => $b !== null ? $b['port_id'] : null,
                            'remote_hostname' => $a['peer']['remote_hostname'],
                            'remote_port' => $b !== null ? $b['ifName'] : '',
                            'remote_platform' => $a['peer']['remote_platform'],
                            'protocol' => 'LACP',
                            'local_ifName' => $a['ifName'],
                            'local_ifDescr' => $a['ifDescr'],
                            'remote_ifName' => $b !== null ? $b['ifName'] : '',
                            'remote_ifDescr' => $b !== null ? $b['ifDescr'] : '',
                            'ifOperStatus' => $a['ifOperStatus'],
                            'remote_ifOperStatus' => $b !== null ? $b['ifOperStatus'] : '',
                            'ifSpeed' => max($a['ifSpeed'], $b !== null ? $b['ifSpeed'] : 0.0),
                            'remote_status' => $a['peer']['remote_status'],
                            'util_pct' => 0.0,
                            'err_discards' => 0,
                        ];
                    } elseif ($b !== null) {
                        $augmented[] = [
                            'local_device_id' => $b['device_id'],
                            'local_port_id' => $b['port_id'],
                            'remote_device_id' => $b['peer']['remote_device_id'],
                            'remote_port_id' => null,
                            'remote_hostname' => $b['peer']['remote_hostname'],
                            'remote_port' => '',
                            'remote_platform' => $b['peer']['remote_platform'],
                            'protocol' => 'LACP',
                            'local_ifName' => $b['ifName'],
                            'local_ifDescr' => $b['ifDescr'],
                            'remote_ifName' => '',
                            'remote_ifDescr' => '',
                            'ifOperStatus' => $b['ifOperStatus'],
                            'remote_ifOperStatus' => '',
                            'ifSpeed' => $b['ifSpeed'],
                            'remote_status' => $b['peer']['remote_status'],
                            'util_pct' => 0.0,
                            'err_discards' => 0,
                        ];
                    }
                }
            }
        }

        return $augmented;
    }

    /**
     * Validate that a normalized 12-hex MAC belongs to a real unicast endpoint interface
     * (rejects broadcast, multicast, zero, VRRP, HSRP, and GLBP virtual gateway MACs).
     */
    public static function isValidUnicastEndpointMac(string $hex12): bool
    {
        $m = strtolower(trim($hex12));
        if (preg_match('/^[0-9a-f]{12}$/', $m) !== 1) {
            return false;
        }
        if ($m === '000000000000' || $m === 'ffffffffffff') {
            return false;
        }
        // Multicast / broadcast bit (LSB of first octet)
        if ((hexdec(substr($m, 0, 2)) & 1) === 1) {
            return false;
        }
        // VRRP (00:00:5e:00:01:xx / 00:00:5e:00:02:xx), HSRP (00:00:0c:07:ac:xx / 00:00:0c:9f:f*:xx), GLBP (00:07:b4:xx:xx:xx)
        if (
            str_starts_with($m, '00005e0001')
            || str_starts_with($m, '00005e0002')
            || str_starts_with($m, '00000c07ac')
            || str_starts_with($m, '00000c9ff')
            || str_starts_with($m, '0007b4')
        ) {
            return false;
        }

        return true;
    }

    /**
     * Detect virtual / logical / SVI / bridge / loopback switch port names that should never
     * be chosen as a physical attachment port during FDB/ARP fallback inference.
     */
    public static function isVirtualSwitchPortName(string $ifName, string $ifDescr = ''): bool
    {
        $name = trim($ifName !== '' ? $ifName : $ifDescr);
        if ($name === '') {
            return true;
        }

        return preg_match('/^(vlan|vxlan|bridge|br[-_0-9]|lo\d*|loopback|svi|irb|bvi|null|cpu|inband|docker|veth|virbr|wg\d*|wireguard|tun\d*|tap\d*|gre\d*|ipip|eoip|utun|awdl|llw|gif|stf|vrrp|pppoe)/i', $name) === 1;
    }

    /**
     * Classify an interface's operational status into explicit 3-state semantics:
     * `'up'`, `'down'`, or `'unknown'` (never assumes missing/empty status is `'up'`).
     *
     * @return 'up'|'down'|'unknown'
     */
    public static function classifyPortOperState(?string $raw): string
    {
        $s = strtolower(trim((string) $raw));
        if ($s === 'up') {
            return 'up';
        }
        if (in_array($s, ['down', 'lowerlayerdown', 'notpresent', 'dormant'], true)) {
            return 'down';
        }

        return 'unknown';
    }

    /**
     * Classify an FDB/ARP observation's age relative to the polling interval and configured validity window.
     *
     * Tiers:
     *  - `current` (<= 1.25 × polling interval): +15 confidence bonus
     *  - `reduced` (<= 3 × polling interval): 0 adjustment
     *  - `stale` (<= validity window): -25 penalty (lowered confidence)
     *  - `expired` (> validity window): excluded from active topology (kept in historical observations)
     *  - `unknown` (missing/unparseable timestamp on older schemas): 0 adjustment, not discarded
     *
     * @return array{
     *   tier:'current'|'reduced'|'stale'|'expired'|'unknown',
     *   rank:int,
     *   score_delta:int,
     *   age_seconds:?int,
     *   timestamp:int,
     *   excluded:bool
     * }
     */
    public static function classifyObservationFreshness(
        ?string $updatedAt,
        int $nowTs,
        int $pollingIntervalSec = self::DEFAULT_FDB_POLLING_INTERVAL_SECONDS,
        int $validitySec = self::DEFAULT_FDB_VALIDITY_SECONDS,
    ): array {
        $poll = max(60, $pollingIntervalSec);
        $valid = max($poll * 3, $validitySec);
        $raw = trim((string) $updatedAt);
        if ($raw === '') {
            return [
                'tier' => 'unknown',
                'rank' => 2,
                'score_delta' => 0,
                'age_seconds' => null,
                'timestamp' => 0,
                'excluded' => false,
            ];
        }

        $ts = strtotime($raw);
        if ($ts === false || $ts <= 0) {
            return [
                'tier' => 'unknown',
                'rank' => 2,
                'score_delta' => 0,
                'age_seconds' => null,
                'timestamp' => 0,
                'excluded' => false,
            ];
        }

        $age = max(0, $nowTs - $ts);
        $currentMax = (int) round($poll * 1.25);
        $reducedMax = $poll * 3;

        if ($age <= $currentMax) {
            return [
                'tier' => 'current',
                'rank' => 3,
                'score_delta' => 15,
                'age_seconds' => $age,
                'timestamp' => $ts,
                'excluded' => false,
            ];
        }
        if ($age <= $reducedMax) {
            return [
                'tier' => 'reduced',
                'rank' => 2,
                'score_delta' => 0,
                'age_seconds' => $age,
                'timestamp' => $ts,
                'excluded' => false,
            ];
        }
        if ($age <= $valid) {
            return [
                'tier' => 'stale',
                'rank' => 1,
                'score_delta' => -25,
                'age_seconds' => $age,
                'timestamp' => $ts,
                'excluded' => false,
            ];
        }

        return [
            'tier' => 'expired',
            'rank' => 0,
            'score_delta' => -100,
            'age_seconds' => $age,
            'timestamp' => $ts,
            'excluded' => true,
        ];
    }

    /**
     * Pure, unit-testable FDB (MAC table) & ARP fallback attachment analyzer for devices without LLDP/CDP.
     *
     * Rules to guarantee physical accuracy and zero arbitrary tie-breakers:
     *  1. Targets ONLY monitored site devices with zero existing LLDP/CDP/LACP links.
     *  2. Strictly EXCLUDES known inter-switch LLDP/CDP trunk ports (and their LAG siblings).
     *  3. Excludes virtual/SVI/bridge/loopback switch ports and VRRP/HSRP/multicast MACs.
     *  4. Scores operational port state explicitly (`up` +20, `down` -30, `unknown` 0 — never defaults missing to `up`).
     *  5. Weights observation freshness explicitly (`current` +15, `reduced` 0, `stale` -25, `expired` excluded
     *     from current topology and retained in `historical` for incident troubleshooting).
     *  6. NEVER breaks ties by database `port_id`: equal or near-tied competing candidates are withheld from
     *     drawn physical links and returned in `ambiguous` with `best`, `second_best`, `score_delta`,
     *     `freshness`, `confidence`, and `selection_reason`.
     *
     * @param array<int, array<string, mixed>> $deviceMap Monitored site devices keyed by device_id
     * @param array<int, array<string, mixed>> $existingLinks Already discovered LLDP/CDP/LACP raw links
     * @param array<int, array<string, array{source:'FDB'|'ARP+FDB', remote_port:string}>> $unlinkedDeviceMacs
     * @param array<int, array<string, mixed>> $fdbRows
     * @param array<int, int> $portMacCounts Map of switch port_id => distinct learned MAC count
     * @param array<int, array<string, mixed>> $directArpRows Direct physical ARP observations on site routers/firewalls
     * @param array<int, int> $arpPortCounts Map of router/firewall port_id => ARP entry count
     * @param array<int, array<string, mixed>> $lacpBundles
     * @param array{now?:int, polling_interval_seconds?:int, validity_seconds?:int, ambiguity_margin?:int} $options
     * @return array{
     *   links: array<int, array<string, mixed>>,
     *   ambiguous: array<int, array<string, mixed>>,
     *   historical: array<int, array<string, mixed>>,
     *   evaluations: array<int, array<string, mixed>>
     * }
     */
    public static function analyzeFdbArpFallback(
        array $deviceMap,
        array $existingLinks,
        array $unlinkedDeviceMacs,
        array $fdbRows,
        array $portMacCounts,
        array $directArpRows = [],
        array $arpPortCounts = [],
        array $lacpBundles = [],
        array $options = [],
    ): array {
        if ($deviceMap === [] || ($unlinkedDeviceMacs === [] && $directArpRows === [])) {
            return ['links' => [], 'ambiguous' => [], 'historical' => [], 'evaluations' => []];
        }

        $nowTs = isset($options['now']) && is_numeric($options['now']) ? (int) $options['now'] : time();
        $pollingIntervalSec = max(60, (int) ($options['polling_interval_seconds'] ?? self::DEFAULT_FDB_POLLING_INTERVAL_SECONDS));
        $validitySec = max($pollingIntervalSec * 3, (int) ($options['validity_seconds'] ?? self::DEFAULT_FDB_VALIDITY_SECONDS));
        $ambiguityMargin = max(1, (int) ($options['ambiguity_margin'] ?? self::DEFAULT_FDB_AMBIGUITY_MARGIN));

        // 1. Identify which monitored site devices are already linked via LLDP/CDP/LACP
        $linkedIds = [];
        $lldpInfraPortIds = [];
        $lldpAnyPortIds = [];
        $infraRoles = ['firewall', 'firewall_ha', 'router', 'core', 'distribution', 'access', 'industrial', 'stack'];

        $roleByDev = [];
        foreach ($deviceMap as $did => $d) {
            $roleByDev[(int) $did] = self::classifyRole($d, 1);
        }

        foreach ($existingLinks as $l) {
            $srcId = (int) ($l['local_device_id'] ?? 0);
            $dstId = (int) ($l['remote_device_id'] ?? 0);
            $lp = (int) ($l['local_port_id'] ?? 0);
            $rp = (int) ($l['remote_port_id'] ?? 0);
            if ($srcId > 0 && isset($deviceMap[$srcId])) {
                $linkedIds[$srcId] = true;
            }
            if ($dstId > 0 && isset($deviceMap[$dstId])) {
                $linkedIds[$dstId] = true;
            }
            if ($lp > 0) {
                $lldpAnyPortIds[$lp] = true;
            }
            if ($rp > 0) {
                $lldpAnyPortIds[$rp] = true;
            }

            $srcIsInfra = $srcId > 0 && isset($roleByDev[$srcId]) && in_array($roleByDev[$srcId], $infraRoles, true);
            $dstIsInfra = false;
            if ($dstId > 0 && isset($roleByDev[$dstId])) {
                $dstIsInfra = in_array($roleByDev[$dstId], $infraRoles, true);
            } elseif ($dstId > 0) {
                $rType = strtolower(trim((string) ($l['remote_type'] ?? '')));
                $dstIsInfra = in_array($rType, ['network', 'router', 'firewall', 'upstream'], true);
            }
            if ($srcIsInfra && $dstIsInfra) {
                if ($lp > 0) {
                    $lldpInfraPortIds[$lp] = true;
                }
                if ($rp > 0) {
                    $lldpInfraPortIds[$rp] = true;
                }
            }
        }

        // Propagate infra trunk exclusion across all sibling members & parent LAGs of an infrastructure LACP bundle
        foreach ($lacpBundles as $b) {
            $lagPid = (int) ($b['lag_port_id'] ?? 0);
            $isInfraBundle = $lagPid > 0 && isset($lldpInfraPortIds[$lagPid]);
            if (! $isInfraBundle) {
                foreach ((array) ($b['members'] ?? []) as $m) {
                    if (isset($lldpInfraPortIds[(int) ($m['port_id'] ?? 0)])) {
                        $isInfraBundle = true;
                        break;
                    }
                }
            }
            if ($isInfraBundle) {
                if ($lagPid > 0) {
                    $lldpInfraPortIds[$lagPid] = true;
                }
                foreach ((array) ($b['members'] ?? []) as $m) {
                    $mpid = (int) ($m['port_id'] ?? 0);
                    if ($mpid > 0) {
                        $lldpInfraPortIds[$mpid] = true;
                    }
                }
            }
        }

        // 2. Index valid unicast MACs belonging ONLY to currently unlinked monitored site devices
        $macOwners = [];
        foreach ($unlinkedDeviceMacs as $uDevId => $macEntries) {
            $uId = (int) $uDevId;
            if (! isset($deviceMap[$uId]) || isset($linkedIds[$uId])) {
                continue;
            }
            foreach ($macEntries as $rawMac => $meta) {
                $m12 = EndpointFinderService::normalizeMac((string) $rawMac);
                if ($m12 === null || ! self::isValidUnicastEndpointMac($m12)) {
                    continue;
                }
                $macOwners[$m12][] = [
                    'device_id' => $uId,
                    'source' => (string) ($meta['source'] ?? 'FDB'),
                    'remote_port' => (string) ($meta['remote_port'] ?? ''),
                ];
            }
        }

        // Helper to collapse duplicate observations on the same (switch_device_id, switch_port_id)
        $formatCandidate = static function (array $c) use ($deviceMap): array {
            $swId = (int) $c['row']['device_id'];
            $ifName = trim((string) ($c['row']['ifName'] ?? ''));
            $ifDescr = trim((string) ($c['row']['ifDescr'] ?? ''));

            return [
                'device_id' => $swId,
                'hostname' => (string) ($deviceMap[$swId]['hostname'] ?? ('device-'.$swId)),
                'port_id' => (int) $c['port_id'],
                'port' => $ifName !== '' ? $ifName : $ifDescr,
                'score' => (int) $c['score'],
                'mac_count' => (int) $c['mac_count'],
                'mac' => $c['mac12'] !== '' ? EndpointFinderService::formatMac((string) $c['mac12']) : '',
                'source' => (string) $c['source'],
                'port_state' => (string) $c['port_state'],
                'freshness' => (string) $c['freshness']['tier'],
                'age_seconds' => $c['freshness']['age_seconds'],
                'updated_at' => $c['row']['updated_at'] ?? null,
            ];
        };

        $sortCandidates = static function (array $list): array {
            usort($list, static function (array $a, array $b): int {
                return ($b['score'] <=> $a['score'])
                    ?: ($b['freshness']['rank'] <=> $a['freshness']['rank'])
                    ?: ($a['mac_count'] <=> $b['mac_count'])
                    ?: ($b['updated_ts'] <=> $a['updated_ts']);
            });

            return $list;
        };

        // 3. Score ALL FDB candidates per unlinked device (separating expired observations into historical list)
        $fdbCandidatesByUnlinked = []; // uId => [portKey => bestCandidateOnThatPort]
        $historicalObservations = [];

        foreach ($fdbRows as $row) {
            $m12 = EndpointFinderService::normalizeMac((string) ($row['mac_address'] ?? ''));
            if ($m12 === null || empty($macOwners[$m12])) {
                continue;
            }
            $swDevId = (int) ($row['device_id'] ?? 0);
            $swPortId = (int) ($row['port_id'] ?? 0);
            if ($swDevId <= 0 || $swPortId <= 0 || ! isset($deviceMap[$swDevId])) {
                continue;
            }
            if (isset($lldpInfraPortIds[$swPortId])) {
                continue; // Strict anti-trunk guard: NEVER attach endpoints to inter-switch uplinks!
            }
            $ifName = trim((string) ($row['ifName'] ?? ''));
            $ifDescr = trim((string) ($row['ifDescr'] ?? ''));
            if (self::isVirtualSwitchPortName($ifName, $ifDescr)) {
                continue;
            }

            $portState = self::classifyPortOperState(
                array_key_exists('ifOperStatus', $row) && $row['ifOperStatus'] !== null
                    ? (string) $row['ifOperStatus']
                    : null
            );
            $portStateScore = match ($portState) {
                'up' => 20,
                'down' => -30,
                default => 0,
            };

            $freshness = self::classifyObservationFreshness(
                isset($row['updated_at']) ? (string) $row['updated_at'] : null,
                $nowTs,
                $pollingIntervalSec,
                $validitySec,
            );

            $mc = max(1, (int) ($portMacCounts[$swPortId] ?? 1));
            $swRole = $roleByDev[$swDevId] ?? 'access';
            $roleBonus = match ($swRole) {
                'access', 'industrial', 'stack' => 12,
                'distribution' => 6,
                default => 0,
            };

            $baseScore = ($mc === 1 ? 100 : ($mc <= 4 ? 75 : ($mc <= 16 ? 50 : ($mc <= 64 ? 25 : 10))))
                + $portStateScore
                + $freshness['score_delta']
                + $roleBonus
                - (isset($lldpAnyPortIds[$swPortId]) ? 20 : 0);

            foreach ($macOwners[$m12] as $owner) {
                $uId = $owner['device_id'];
                if ($uId === $swDevId) {
                    continue; // No self-loop
                }

                // Beyond configured validity -> exclude from current topology, retain for incident troubleshooting!
                if ($freshness['excluded']) {
                    $historicalObservations[] = [
                        'device_id' => $uId,
                        'hostname' => (string) ($deviceMap[$uId]['hostname'] ?? ('device-'.$uId)),
                        'switch_device_id' => $swDevId,
                        'switch_hostname' => (string) ($deviceMap[$swDevId]['hostname'] ?? ('device-'.$swDevId)),
                        'port_id' => $swPortId,
                        'port' => $ifName !== '' ? $ifName : $ifDescr,
                        'mac' => EndpointFinderService::formatMac($m12),
                        'mac_count' => $mc,
                        'source' => $owner['source'],
                        'port_state' => $portState,
                        'freshness' => 'expired',
                        'age_seconds' => $freshness['age_seconds'],
                        'updated_at' => $row['updated_at'] ?? null,
                        'reason' => 'Observation age ('.(int) ($freshness['age_seconds'] ?? 0).'s) exceeded configured validity window ('.$validitySec.'s)',
                    ];
                    continue;
                }

                $srcBonus = $owner['source'] === 'FDB' ? 15 : 10;
                $score = $baseScore + $srcBonus;
                if ($score < 20) {
                    continue;
                }

                $cand = [
                    'score' => $score,
                    'mac_count' => $mc,
                    'updated_ts' => $freshness['timestamp'],
                    'freshness' => $freshness,
                    'port_state' => $portState,
                    'port_id' => $swPortId,
                    'row' => $row,
                    'source' => $owner['source'],
                    'remote_port' => $owner['remote_port'],
                    'mac12' => $m12,
                ];

                $portKey = $swDevId.':'.$swPortId;
                $prevSamePort = $fdbCandidatesByUnlinked[$uId][$portKey] ?? null;
                if (
                    $prevSamePort === null
                    || $cand['score'] > $prevSamePort['score']
                    || ($cand['score'] === $prevSamePort['score'] && $cand['updated_ts'] > $prevSamePort['updated_ts'])
                ) {
                    $fdbCandidatesByUnlinked[$uId][$portKey] = $cand;
                }
            }
        }

        // 4. Priority-2 Direct Physical ARP Fallback candidates (strictly confirmed UP non-SVI ports with <= 4 hosts)
        $arpCandidatesByUnlinked = [];
        foreach ($directArpRows as $row) {
            $uId = (int) ($row['unlinked_device_id'] ?? 0);
            if ($uId <= 0 || ! isset($deviceMap[$uId]) || isset($linkedIds[$uId]) || ! empty($fdbCandidatesByUnlinked[$uId])) {
                continue;
            }
            $gwDevId = (int) ($row['device_id'] ?? 0);
            $gwPortId = (int) ($row['port_id'] ?? 0);
            if ($gwDevId <= 0 || $gwPortId <= 0 || $gwDevId === $uId || ! isset($deviceMap[$gwDevId])) {
                continue;
            }
            if (isset($lldpInfraPortIds[$gwPortId])) {
                continue;
            }
            $ifName = trim((string) ($row['ifName'] ?? ''));
            $ifDescr = trim((string) ($row['ifDescr'] ?? ''));
            if (self::isVirtualSwitchPortName($ifName, $ifDescr)) {
                continue;
            }
            $arpCnt = max(1, (int) ($arpPortCounts[$gwPortId] ?? 1));
            if ($arpCnt > 4) {
                continue; // Shared multi-host L3 segment — do not guess direct physical port
            }
            $portState = self::classifyPortOperState(
                array_key_exists('ifOperStatus', $row) && $row['ifOperStatus'] !== null
                    ? (string) $row['ifOperStatus']
                    : null
            );
            if ($portState !== 'up') {
                continue; // Direct physical ARP requires confirmed operational UP (never unknown/down)
            }
            $freshness = self::classifyObservationFreshness(
                isset($row['updated_at']) ? (string) $row['updated_at'] : null,
                $nowTs,
                $pollingIntervalSec,
                $validitySec,
            );
            if ($freshness['excluded']) {
                continue;
            }
            $m12 = EndpointFinderService::normalizeMac((string) ($row['mac_address'] ?? '')) ?? '';
            if ($m12 !== '' && ! self::isValidUnicastEndpointMac($m12)) {
                continue;
            }

            $portKey = $gwDevId.':'.$gwPortId;
            $arpCandidatesByUnlinked[$uId][$portKey] = [
                'score' => 60 - ($arpCnt * 5) + $freshness['score_delta'],
                'mac_count' => $arpCnt,
                'updated_ts' => $freshness['timestamp'],
                'freshness' => $freshness,
                'port_state' => $portState,
                'port_id' => $gwPortId,
                'row' => $row,
                'source' => 'ARP',
                'remote_port' => (string) ($row['remote_port'] ?? ''),
                'mac12' => $m12,
            ];
        }

        // 5. Evaluate ranked candidates per unlinked device — emit confident links OR explicit ambiguous records
        $allCandidateMaps = $fdbCandidatesByUnlinked;
        foreach ($arpCandidatesByUnlinked as $uId => $pMap) {
            if (! isset($allCandidateMaps[$uId])) {
                $allCandidateMaps[$uId] = $pMap;
            }
        }
        ksort($allCandidateMaps);

        $inferredLinks = [];
        $ambiguousAttachments = [];
        $evaluations = [];

        foreach ($allCandidateMaps as $uId => $byPort) {
            $ranked = $sortCandidates(array_values($byPort));
            if ($ranked === []) {
                continue;
            }

            $best = $ranked[0];
            $second = $ranked[1] ?? null;
            $scoreDelta = $second !== null ? ($best['score'] - $second['score']) : null;
            $bestSummary = $formatCandidate($best);
            $secondSummary = $second !== null ? $formatCandidate($second) : null;
            $uDev = $deviceMap[$uId];
            $uHost = (string) ($uDev['hostname'] ?? ('device-'.$uId));

            // Determine ambiguity: never arbitrarily break ties via database port_id!
            $isAmbiguous = false;
            if ($second !== null && $scoreDelta !== null) {
                $sameFreshnessRank = $best['freshness']['rank'] === $second['freshness']['rank'];
                $sameMacCount = $best['mac_count'] === $second['mac_count'];
                $withinSamePollCycle = $best['updated_ts'] === $second['updated_ts']
                    || ($best['updated_ts'] > 0 && $second['updated_ts'] > 0 && abs($best['updated_ts'] - $second['updated_ts']) < $pollingIntervalSec);

                if ($scoreDelta === 0 && $sameFreshnessRank && $sameMacCount && $withinSamePollCycle) {
                    $isAmbiguous = true;
                } elseif ($scoreDelta < $ambiguityMargin && $sameFreshnessRank && $sameMacCount) {
                    $isAmbiguous = true;
                }
            }

            if ($isAmbiguous && $secondSummary !== null) {
                $reason = sprintf(
                    'Ambiguous attachment: %s:%s (score %d, %d MAC, %s) tied closely with %s:%s (score %d, Δ%d, %d MAC, %s) — physical link withheld',
                    $bestSummary['hostname'],
                    $bestSummary['port'],
                    $bestSummary['score'],
                    $bestSummary['mac_count'],
                    $bestSummary['freshness'],
                    $secondSummary['hostname'],
                    $secondSummary['port'],
                    $secondSummary['score'],
                    (int) $scoreDelta,
                    $secondSummary['mac_count'],
                    $secondSummary['freshness'],
                );

                $evalRecord = [
                    'device_id' => $uId,
                    'hostname' => $uHost,
                    'ambiguous' => true,
                    'best' => $bestSummary,
                    'second_best' => $secondSummary,
                    'score_delta' => $scoreDelta,
                    'freshness' => $bestSummary['freshness'],
                    'confidence' => 'ambiguous',
                    'selection_reason' => $reason,
                    'candidates' => array_map($formatCandidate, array_slice($ranked, 0, 5)),
                ];
                $ambiguousAttachments[] = $evalRecord;
                $evaluations[$uId] = $evalRecord;
                continue;
            }

            // Classify confidence for a clear physical winner
            $freshTier = $best['freshness']['tier'];
            $pState = $best['port_state'];
            if (
                $best['score'] >= 120
                && $pState === 'up'
                && $freshTier !== 'stale'
                && ($scoreDelta === null || $scoreDelta >= 15)
            ) {
                $confidence = 'high';
            } elseif (
                $best['score'] >= 70
                && $freshTier !== 'stale'
                && ($scoreDelta === null || $scoreDelta >= $ambiguityMargin)
            ) {
                $confidence = 'medium';
            } else {
                $confidence = 'low';
            }

            $reason = $secondSummary === null
                ? sprintf(
                    'Unique candidate %s:%s (score %d, %d MAC, port %s, freshness %s)',
                    $bestSummary['hostname'],
                    $bestSummary['port'],
                    $bestSummary['score'],
                    $bestSummary['mac_count'],
                    $pState,
                    $freshTier,
                )
                : sprintf(
                    'Selected %s:%s over %s:%s (+%d pts; %d vs %d MAC, port %s, freshness %s)',
                    $bestSummary['hostname'],
                    $bestSummary['port'],
                    $secondSummary['hostname'],
                    $secondSummary['port'],
                    (int) $scoreDelta,
                    $bestSummary['mac_count'],
                    $secondSummary['mac_count'],
                    $pState,
                    $freshTier,
                );

            $evaluations[$uId] = [
                'device_id' => $uId,
                'hostname' => $uHost,
                'ambiguous' => false,
                'best' => $bestSummary,
                'second_best' => $secondSummary,
                'score_delta' => $scoreDelta,
                'freshness' => $freshTier,
                'confidence' => $confidence,
                'selection_reason' => $reason,
            ];

            $r = $best['row'];
            $inferredLinks[] = [
                'local_device_id' => (int) $r['device_id'],
                'local_port_id' => (int) $r['port_id'],
                'remote_device_id' => $uId,
                'remote_port_id' => null,
                'remote_hostname' => $uHost,
                'remote_port' => (string) $best['remote_port'],
                'remote_platform' => '',
                'protocol' => (string) $best['source'],
                'inferred' => true,
                'inferred_mac' => $best['mac12'] !== '' ? EndpointFinderService::formatMac($best['mac12']) : '',
                'inferred_confidence' => $confidence,
                'inferred_freshness' => $freshTier,
                'inferred_age_seconds' => $best['freshness']['age_seconds'],
                'inferred_port_state' => $pState,
                'inferred_score' => $best['score'],
                'inferred_score_delta' => $scoreDelta,
                'inferred_reason' => $reason,
                'inferred_second_best' => $secondSummary,
                'local_ifName' => (string) ($r['ifName'] ?? ''),
                'local_ifDescr' => (string) ($r['ifDescr'] ?? ''),
                'remote_ifName' => (string) $best['remote_port'],
                'remote_ifDescr' => '',
                'ifOperStatus' => $pState,
                'remote_ifOperStatus' => ((int) ($uDev['status'] ?? 1)) === 1 ? 'up' : 'down',
                'ifSpeed' => (float) ($r['ifSpeed'] ?? 0),
                'remote_status' => (int) ($uDev['status'] ?? 1),
                'remote_type' => (string) ($uDev['type'] ?? ''),
                'remote_os' => (string) ($uDev['os'] ?? ''),
                'remote_hardware' => (string) ($uDev['hardware'] ?? ''),
                'util_pct' => round((float) ($r['util_pct'] ?? 0), 1),
                'err_discards' => (int) ($r['err_discards'] ?? 0),
            ];
        }

        // Order historical observations newest-first for incident troubleshooting
        usort($historicalObservations, static fn (array $a, array $b): int => ((int) ($a['age_seconds'] ?? PHP_INT_MAX)) <=> ((int) ($b['age_seconds'] ?? PHP_INT_MAX)));

        return [
            'links' => $inferredLinks,
            'ambiguous' => $ambiguousAttachments,
            'historical' => $historicalObservations,
            'evaluations' => $evaluations,
        ];
    }

    /**
     * Backward-compatible wrapper returning only the confident synthesized FDB/ARP fallback links.
     *
     * @param array<int, array<string, mixed>> $deviceMap
     * @param array<int, array<string, mixed>> $existingLinks
     * @param array<int, array<string, array{source:'FDB'|'ARP+FDB', remote_port:string}>> $unlinkedDeviceMacs
     * @param array<int, array<string, mixed>> $fdbRows
     * @param array<int, int> $portMacCounts
     * @param array<int, array<string, mixed>> $directArpRows
     * @param array<int, int> $arpPortCounts
     * @param array<int, array<string, mixed>> $lacpBundles
     * @param array{now?:int, polling_interval_seconds?:int, validity_seconds?:int, ambiguity_margin?:int} $options
     * @return array<int, array<string, mixed>>
     */
    public static function inferFdbArpFallbackLinks(
        array $deviceMap,
        array $existingLinks,
        array $unlinkedDeviceMacs,
        array $fdbRows,
        array $portMacCounts,
        array $directArpRows = [],
        array $arpPortCounts = [],
        array $lacpBundles = [],
        array $options = [],
    ): array {
        return self::analyzeFdbArpFallback(
            $deviceMap,
            $existingLinks,
            $unlinkedDeviceMacs,
            $fdbRows,
            $portMacCounts,
            $directArpRows,
            $arpPortCounts,
            $lacpBundles,
            $options,
        )['links'];
    }

    /**
     * @param array<int, array{id:int, device_id:?int, label:string}> $existingNodes
     * @param array<int, array{id:int, node1_id:int, node2_id:int, port_id:?int}> $existingEdges
     * @param array<int, int> $activeDiscoveredNodeIds Existing CustomMapNode IDs matched in current LLDP run.
     * @param array<int, string> $activeEdgeSignatures Canonical `"min(n1,n2):max(n1,n2):port_id"` of current LLDP edges.
     * @param array{managed_node_ids?:array<int,int>, managed_edge_ids?:array<int,int>, missing_since?:array<string,string>} $manifest
     * @param array<int, int> $downPortIds Port IDs confirmed operationally DOWN (admin UP) in LibreNMS `ports`.
     * @return array{
     *   preserved_manual_node_ids: array<int, int>,
     *   preserved_manual_edge_ids: array<int, int>,
     *   preserved_down_edge_ids: array<int, int>,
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
        array $downPortIds = [],
        array $activeManagedEdgeIds = [],
        bool $pruneMissingNodes = false,
    ): array {
        $nowTs = $now ?? time();
        $nowIso = gmdate('c', $nowTs);
        $retentionSec = max(1, $retentionDays) * 86400;

        $managedNodeSet = array_fill_keys(array_map('intval', $manifest['managed_node_ids'] ?? []), true);
        $managedEdgeSet = array_fill_keys(array_map('intval', $manifest['managed_edge_ids'] ?? []), true);
        $missingSince = is_array($manifest['missing_since'] ?? null) ? $manifest['missing_since'] : [];
        $activeNodeSet = array_fill_keys($activeDiscoveredNodeIds, true);
        $activeEdgeSet = array_fill_keys($activeEdgeSignatures, true);
        $activeEdgeIdSet = array_fill_keys(array_map('intval', $activeManagedEdgeIds), true);
        $downPortSet = array_fill_keys(array_map('intval', $downPortIds), true);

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

            // Unmonitored auto-managed nodes (device_id === null, e.g. old flooded CDP leaves) or explicit Re-Layout prune cleanly
            if ($pruneMissingNodes || empty($en['device_id'])) {
                $deleteNodes[] = $nid;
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

        $deletedNodeSet = array_fill_keys($deleteNodes, true);
        $manualEdges = [];
        $preservedDownEdges = [];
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
            $portId = (int) ($ee['port_id'] ?? 0);
            $sig = $a.':'.$b.':'.$portId;
            // When exact matched edge IDs are supplied, remove leftover duplicate-signature zombie edges too!
            $isActiveEdge = $activeEdgeIdSet !== []
                ? isset($activeEdgeIdSet[$eid])
                : isset($activeEdgeSet[$sig]);
            if (! $isActiveEdge) {
                $endpointsAlive = ! isset($deletedNodeSet[$a]) && ! isset($deletedNodeSet[$b]);
                if ($endpointsAlive && $portId > 0 && isset($downPortSet[$portId])) {
                    // Operationally DOWN link (e.g. broken LACP fiber after LLDP purged it) -> preserve so LibreNMS shows it RED!
                    $preservedDownEdges[] = $eid;
                } else {
                    $deleteEdges[] = $eid;
                }
            }
        }

        return [
            'preserved_manual_node_ids' => $manualNodes,
            'preserved_manual_edge_ids' => $manualEdges,
            'preserved_down_edge_ids' => $preservedDownEdges,
            'mark_missing_node_ids' => $markMissing,
            'delete_node_ids' => $deleteNodes,
            'delete_edge_ids' => $deleteEdges,
            'next_missing_since' => $nextMissing,
        ];
    }

    /**
     * Resolve sorted LibreNMS Custom Maps `menu_group` from site metadata so 600+ sites
     * organize cleanly into regional folders (`01 - EMEA`, `02 - Americas`, `03 - APAC`, etc.)
     * instead of a flat 600-entry list, falling back to `Ops Hub Sites` when unassigned.
     *
     * @param array<string, mixed>|null $siteMeta
     */
    public static function resolveMenuGroupForSite(?array $siteMeta): string
    {
        $region = trim((string) ($siteMeta['region'] ?? ''));
        if ($region === '' || strcasecmp($region, 'Unassigned') === 0) {
            return 'Ops Hub Sites';
        }
        $norm = strtolower($region);

        return match (true) {
            in_array($norm, ['emea', 'europe', 'eu'], true) => '01 - EMEA',
            in_array($norm, ['americas', 'north america', 'na', 'us', 'usa', 'nam'], true) => '02 - Americas',
            in_array($norm, ['apac', 'asia', 'asia-pacific', 'apj'], true) => '03 - APAC',
            in_array($norm, ['latam', 'south america', 'la'], true) => '04 - LATAM',
            in_array($norm, ['mea', 'middle east', 'africa'], true) => '05 - MEA',
            default => mb_substr('Ops Hub · '.$region, 0, 96),
        };
    }

    /**
     * Pure layout builder for nested Global -> Region -> Site navigation Custom Maps
     * using LibreNMS `linked_custom_map_id` + `Site / Building` circular medallions (unit-testable).
     *
     * @param array<string, array<int, array{label:string, map_id:int}>> $groups Keyed by swimlane heading (e.g. Country or "REGIONS")
     * @return array{width:int, height:int, nodes:array<int, array<string, mixed>>, swimlanes:array<int, array<string, mixed>>, header_suffix:string, header_right:string}
     */
    public static function buildHierarchyMapLayout(string $headerSuffix, array $groups, int $maxCols = 6): array
    {
        $maxCols = max(2, min(8, $maxCols));
        $nodeW = 190;
        $nodeH = 54;
        $gapX = 88;
        $rowGapY = 104;
        $laneGapY = 74;
        $padX = 80;
        $topY = 148;
        $botMargin = 108;

        $maxRowNodes = 1;
        foreach ($groups as $items) {
            $maxRowNodes = max($maxRowNodes, min($maxCols, max(1, count($items))));
        }
        $contentW = ($maxRowNodes * $nodeW) + (($maxRowNodes - 1) * $gapX);
        $svgW = max(1120, $contentW + ($padX * 2));

        $nodes = [];
        $swimlanes = [];
        $curY = $topY;
        $laneNum = 1;
        $palettes = [
            ['#eff6ff', '#bfdbfe', '#1e40af'],
            ['#f0fdf4', '#bbf7d0', '#166534'],
            ['#fff7ed', '#fed7aa', '#9a3412'],
            ['#ecfeff', '#a5f3fc', '#155e75'],
            ['#faf5ff', '#e9d5ff', '#6b21a8'],
        ];

        foreach ($groups as $groupLabel => $items) {
            if ($items === []) {
                continue;
            }
            $chunks = array_chunk(array_values($items), $maxCols);
            $laneTopY = $curY - 40;
            $lastNodeBot = $curY + $nodeH;

            foreach ($chunks as $chunk) {
                $cnt = count($chunk);
                $rowW = ($cnt * $nodeW) + (($cnt - 1) * $gapX);
                $startX = (int) round(($svgW - $rowW) / 2);
                foreach ($chunk as $cIdx => $item) {
                    $x = $startX + ($cIdx * ($nodeW + $gapX));
                    $nodes[] = [
                        'label' => mb_substr(trim((string) ($item['label'] ?? 'Site')), 0, 50),
                        'linked_custom_map_id' => (int) ($item['map_id'] ?? 0),
                        'x' => $x,
                        'y' => $curY,
                        'cx' => $x + (int) ($nodeW / 2),
                        'cy' => $curY + (int) ($nodeH / 2),
                        'role' => 'site',
                    ];
                }
                $lastNodeBot = $curY + $nodeH;
                $curY += $nodeH + $rowGapY;
            }

            [$fill, $stroke, $lblCol] = $palettes[($laneNum - 1) % count($palettes)];
            $swimlanes[] = [
                'index' => $laneNum,
                'label' => sprintf('%02d %s', $laneNum, strtoupper(trim((string) $groupLabel))),
                'x' => 28,
                'y' => max(86, $laneTopY),
                'w' => $svgW - 56,
                'h' => max(118, ($lastNodeBot + 34) - max(86, $laneTopY)),
                'fill' => $fill,
                'stroke' => $stroke,
                'label_color' => $lblCol,
            ];
            $laneNum++;
            $curY = $lastNodeBot + 34 + $laneGapY;
        }

        $svgH = max(620, ($swimlanes !== [] ? ($swimlanes[count($swimlanes) - 1]['y'] + $swimlanes[count($swimlanes) - 1]['h'] + $botMargin) : 620));

        return [
            'width' => $svgW,
            'height' => $svgH,
            'nodes' => $nodes,
            'swimlanes' => $swimlanes,
            'header_suffix' => $headerSuffix,
            'header_right' => 'HIERARCHY NAVIGATION',
        ];
    }

    /**
     * Build or update nested Global -> Region -> Site Custom Maps using LibreNMS `linked_custom_map_id`
     * (each Site/Region node uses the `Site / Building` circular icon and automatically turns RED
     * via LibreNMS `CustomMapNode::linkedMapIsDown()` when any child device goes offline).
     *
     * @param array<int, array{location_id:int, location_name:string, map_id:int, region:string, country:string, menu_group:string}> $syncedSites
     * @return array{global_map_id:?int, regional_map_ids:array<string, int>}
     */
    public function syncHierarchyNavigationMaps(array $syncedSites, string $theme = 'light'): array
    {
        if (
            $syncedSites === []
            || ! class_exists(CustomMap::class)
            || ! Schema::hasTable('custom_maps')
            || ! Schema::hasColumn('custom_map_nodes', 'linked_custom_map_id')
        ) {
            return ['global_map_id' => null, 'regional_map_ids' => []];
        }

        $isDark = strtolower(trim($theme)) === 'dark';
        $hasNodeImageId = Schema::hasColumn('custom_map_nodes', 'node_image_id');
        $nodeImageIds = $hasNodeImageId ? CustomMapBlueprintKit::ensureLibreNmsNodeImages() : [];
        $siteIconId = $nodeImageIds['site'] ?? null;
        $manifests = $this->readMapManifests();

        // Group synced sites by menu_group (Region) -> Country
        $byRegion = [];
        foreach ($syncedSites as $s) {
            if ((int) ($s['map_id'] ?? 0) <= 0) {
                continue;
            }
            $mg = trim((string) ($s['menu_group'] ?? 'Ops Hub Sites')) ?: 'Ops Hub Sites';
            $country = trim((string) ($s['country'] ?? ''));
            if ($country === '' || strcasecmp($country, 'Unassigned') === 0) {
                $country = 'Sites';
            }
            $byRegion[$mg][$country][] = [
                'label' => (string) $s['location_name'],
                'map_id' => (int) $s['map_id'],
            ];
        }
        ksort($byRegion);

        $upsertNavMap = function (string $manifestKey, string $mapName, string $menuGroup, string $bannerTitle, string $headerSuffix, string $subtitle, array $groups) use (&$manifests, $isDark, $hasNodeImageId, $siteIconId, $theme): int {
            $layout = self::buildHierarchyMapLayout($headerSuffix, $groups);

            return DB::transaction(function () use ($manifestKey, $mapName, $menuGroup, $subtitle, $layout, &$manifests, $isDark, $hasNodeImageId, $siteIconId, $theme): int {
                $existingId = (int) ($manifests[$manifestKey]['custom_map_id'] ?? 0);
                $map = $existingId > 0 ? CustomMap::query()->where('custom_map_id', $existingId)->first() : null;
                if ($map === null) {
                    $map = CustomMap::query()->where('name', $mapName)->where('menu_group', $menuGroup)->first() ?? new CustomMap();
                }

                $map->name = mb_substr($mapName, 0, 96);
                $map->menu_group = mb_substr($menuGroup, 0, 96);
                $map->width = $layout['width'].'px';
                $map->height = $layout['height'].'px';
                $map->node_align = 20;
                $map->edge_separation = 20;
                $map->reverse_arrows = 0;
                $map->background_type = $map->exists ? ($map->background_type ?: 'none') : 'none';
                if (Schema::hasColumn('custom_maps', 'legend_x')) {
                    $map->legend_x = -1;
                    $map->legend_y = -1;
                }
                $map->options = [
                    'interaction' => ['dragNodes' => false, 'dragView' => true, 'zoomView' => true],
                    'manipulation' => ['enabled' => false],
                    'physics' => ['enabled' => false],
                    'nodes' => ['shapeProperties' => ['useBorderWithImage' => true, 'borderRadius' => 6]],
                ];
                $map->newnodeconfig = $map->newnodeconfig ?: ['borderWidth' => 2, 'shape' => 'box', 'size' => 24, 'label' => true];
                $map->newedgeconfig = $map->newedgeconfig ?: ['smooth' => ['type' => 'continuous'], 'label' => true];
                $map->save();

                CustomMapBlueprintKit::syncLibreNmsBackground($map, $bannerTitle, $layout, $subtitle, $theme);

                // Replace managed hierarchy nav nodes cleanly (never touching manual user nodes)
                $prevManaged = array_map('intval', (array) ($manifests[$manifestKey]['managed_node_ids'] ?? []));
                if ($prevManaged !== []) {
                    CustomMapNode::query()->where('custom_map_id', $map->custom_map_id)->whereIn('custom_map_node_id', $prevManaged)->delete();
                }

                $createdIds = [];
                foreach ($layout['nodes'] as $n) {
                    $node = new CustomMapNode();
                    $node->custom_map_id = $map->custom_map_id;
                    $node->device_id = null;
                    $node->linked_custom_map_id = (int) $n['linked_custom_map_id'];
                    $node->label = $n['label'];
                    if ($hasNodeImageId && $siteIconId !== null && $siteIconId > 0) {
                        $node->style = 'circularImage';
                        $node->node_image_id = $siteIconId;
                        $node->size = 26;
                        $node->colour_bg = $isDark ? '#1e293b' : '#ffffff';
                        $node->colour_bdr = '#93c5fd';
                    } else {
                        $node->style = 'box';
                        $node->size = 24;
                        $node->colour_bg = $isDark ? '#1e293b' : '#eff6ff';
                        $node->colour_bdr = '#2563eb';
                    }
                    $node->border_width = 2;
                    $node->text_face = 'arial';
                    $node->text_size = 13;
                    $node->text_colour = $isDark ? '#f1f5f9' : '#1e293b';
                    $node->x_pos = (int) $n['cx'];
                    $node->y_pos = (int) $n['cy'];
                    $node->save();
                    $createdIds[] = (int) $node->custom_map_node_id;
                }

                $manifests[$manifestKey] = [
                    'custom_map_id' => (int) $map->custom_map_id,
                    'managed_node_ids' => $createdIds,
                    'updated_at' => gmdate('c'),
                ];

                return (int) $map->custom_map_id;
            });
        };

        $regionalMapIds = [];
        $globalRegionNodes = [];
        foreach ($byRegion as $regionGroup => $countries) {
            ksort($countries);
            $slug = preg_replace('/[^a-z0-9]+/', '-', strtolower($regionGroup)) ?: 'default';
            $siteCnt = array_sum(array_map('count', $countries));
            $regMapId = $upsertNavMap(
                'hierarchy:region:'.$slug,
                $regionGroup.' — Site Directory',
                $regionGroup,
                $regionGroup,
                'SITE DIRECTORY',
                $siteCnt.' linked site maps · Click any site to drill down',
                $countries
            );
            $regionalMapIds[$regionGroup] = $regMapId;
            $globalRegionNodes[] = ['label' => $regionGroup.' ('.$siteCnt.')', 'map_id' => $regMapId];
        }

        $globalMapId = $upsertNavMap(
            'hierarchy:global',
            'Global LAN Overview',
            '00 - Global Overview',
            'GLOBAL LAN OVERVIEW',
            count($byRegion) > 1 ? 'REGIONAL DIRECTORY' : 'SITE DIRECTORY',
            count($syncedSites).' sites across '.count($byRegion).' region(s) · Live LibreNMS status rollup',
            count($byRegion) > 1 ? ['REGIONS' => $globalRegionNodes] : reset($byRegion)
        );

        $this->writeMapManifests($manifests);

        return ['global_map_id' => $globalMapId, 'regional_map_ids' => $regionalMapIds];
    }

    /**
     * Non-destructive, idempotent sync of a site's LLDP/CDP topology into a native LibreNMS Custom Map.
     *
     * - Identifies maps by immutable `location_id -> custom_map_id` (site renames never duplicate maps).
     * - Preserves manually positioned coordinates, manually created nodes, and manually drawn edges.
     * - Marks temporarily missing managed devices instead of deleting them immediately (7-day retention).
     *
     * @param array<int, array<string, mixed>> $siteDevices
     * @param array{theme?:string, lacp_mode?:string, template?:string, site_meta?:array<string, mixed>|null} $options
     * @return array{map_id:?int, action:'created'|'updated'|'skipped', nodes:int, edges:int, menu_group?:string}
     */
    public function syncLibreNmsCustomMap(
        int $locationId,
        string $locationName,
        array $siteDevices,
        bool $preserveLayout = true,
        int $minLinks = 0,
        int $retentionDays = 7,
        array $options = [],
    ): array {
        if (! class_exists(CustomMap::class) || ! Schema::hasTable('custom_maps')) {
            return ['map_id' => null, 'action' => 'skipped', 'nodes' => 0, 'edges' => 0];
        }

        $theme = strtolower(trim((string) ($options['theme'] ?? 'light'))) === 'dark' ? 'dark' : 'light';
        $isDark = $theme === 'dark';
        $siteMeta = is_array($options['site_meta'] ?? null) ? $options['site_meta'] : null;
        $subtitle = CustomMapBlueprintKit::formatSiteSubtitle($siteMeta);
        $menuGroup = self::resolveMenuGroupForSite($siteMeta);

        $graph = $this->buildForSite($siteDevices, null, [
            'lacp_mode' => (string) ($options['lacp_mode'] ?? 'physical'),
            'template' => (string) ($options['template'] ?? 'auto'),
            'fdb_fallback' => array_key_exists('fdb_fallback', $options) ? (bool) $options['fdb_fallback'] : true,
        ]);
        if ($graph['nodes'] === [] || count($graph['edges']) < $minLinks) {
            return ['map_id' => null, 'action' => 'skipped', 'nodes' => count($graph['nodes']), 'edges' => count($graph['edges'])];
        }

        $mapName = mb_substr($locationName.' — Auto LLDP', 0, 96);
        $manifests = $this->readMapManifests();
        $locManifest = $manifests[(string) $locationId] ?? [];

        return DB::transaction(function () use ($locationId, $locationName, $mapName, $menuGroup, $subtitle, $theme, $isDark, $graph, $preserveLayout, $retentionDays, $locManifest, &$manifests): array {
            // 1. Identify map by immutable location_id -> custom_map_id first (survives site renames & regional menu moves!)
            $existing = null;
            if (! empty($locManifest['custom_map_id'])) {
                $existing = CustomMap::query()->where('custom_map_id', (int) $locManifest['custom_map_id'])->first();
            }
            if ($existing === null) {
                $existing = CustomMap::query()
                    ->where('name', $mapName)
                    ->whereIn('menu_group', array_values(array_unique([$menuGroup, 'Ops Hub Sites'])))
                    ->first();
            }

            $action = $existing !== null ? 'updated' : 'created';
            $map = $existing ?? new CustomMap();

            $hasLegendColours = Schema::hasColumn('custom_maps', 'legend_colours');
            $hasLegendX = Schema::hasColumn('custom_maps', 'legend_x');
            $hasNodeIcon = Schema::hasColumn('custom_map_nodes', 'icon');
            $hasNodeImage = Schema::hasColumn('custom_map_nodes', 'image');
            $hasNodeImageId = Schema::hasColumn('custom_map_nodes', 'node_image_id');
            $hasEdgeLabel = Schema::hasColumn('custom_map_edges', 'label');
            $hasEdgeShowBps = Schema::hasColumn('custom_map_edges', 'showbps');
            $hasEdgeFixedWidth = Schema::hasColumn('custom_map_edges', 'fixed_width');
            $hasEdgeTextAlign = Schema::hasColumn('custom_map_edges', 'text_align');
            $hasEdgeWaypoints = Schema::hasColumn('custom_map_edges', 'waypoints');
            $hasEdgeArrowType = Schema::hasColumn('custom_map_edges', 'arrow_type');
            $hasEdgeArrowScale = Schema::hasColumn('custom_map_edges', 'arrow_scale');

            // Seed standardized modern circular vector SVG icon kit into LibreNMS `custom_map_node_images` once
            $nodeImageIds = $hasNodeImageId ? CustomMapBlueprintKit::ensureLibreNmsNodeImages() : [];

            $upEdgeTxtCol = $isDark ? '#e2e8f0' : '#334155';
            $downEdgeTxtCol = $isDark ? '#f87171' : '#dc2626';
            $portTagTxtCol = $isDark ? '#cbd5e1' : '#475569';

            if ($existing === null || ! $preserveLayout) {
                $map->name = $mapName;
                $map->menu_group = $menuGroup;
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
                    'nodes' => ['shapeProperties' => ['useBorderWithImage' => true, 'borderRadius' => 6]],
                ];
                $map->newnodeconfig = [
                    'borderWidth' => 2,
                    'color' => ['background' => $isDark ? '#1e293b' : '#ffffff', 'border' => '#93c5fd'],
                    'font' => ['color' => $isDark ? '#f1f5f9' : '#14532d', 'size' => 13, 'face' => 'arial'],
                    'shape' => 'box',
                    'size' => 24,
                    'label' => true,
                ];
                $map->newedgeconfig = [
                    'arrows' => ['to' => $hasEdgeArrowType ? ['enabled' => true, 'type' => 'vee', 'scaleFactor' => 0.4] : ['enabled' => true]],
                    'smooth' => $hasEdgeWaypoints ? ['enabled' => false, 'type' => 'angled'] : ['type' => 'continuous'],
                    'font' => ['color' => $upEdgeTxtCol, 'size' => 11, 'face' => 'arial', 'align' => 'horizontal'],
                    'label' => true,
                ];
                $map->save();
                // Generate / refresh the architectural SVG swimlane blueprint (never overwrites user-uploaded floor plans)
                CustomMapBlueprintKit::syncLibreNmsBackground($map, $locationName, $graph, $subtitle, $theme);
            } else {
                $dirtyMap = false;
                if ($map->name !== $mapName) {
                    $map->name = $mapName;
                    $dirtyMap = true;
                }
                if ($map->menu_group !== $menuGroup && ($map->menu_group === 'Ops Hub Sites' || str_starts_with((string) $map->menu_group, '0') || str_starts_with((string) $map->menu_group, 'Ops Hub'))) {
                    $map->menu_group = $menuGroup;
                    $dirtyMap = true;
                }
                if ($hasLegendColours && (($map->legend_colours['-2'] ?? null) !== self::DEFAULT_LEGEND_COLOURS['-2'])) {
                    $map->legend_colours = self::DEFAULT_LEGEND_COLOURS;
                    $map->legend_steps = count(self::DEFAULT_LEGEND_COLOURS) - 2;
                    $dirtyMap = true;
                }
                $curOpts = is_array($map->options) ? $map->options : [];
                if (empty($curOpts['nodes']['shapeProperties']['useBorderWithImage'])) {
                    $curOpts['nodes']['shapeProperties']['useBorderWithImage'] = true;
                    $curOpts['nodes']['shapeProperties']['borderRadius'] = 6;
                    $map->options = $curOpts;
                    $dirtyMap = true;
                }
                if ($dirtyMap) {
                    $map->save();
                }
                if ($map->width === $graph['width'].'px' && $map->height === $graph['height'].'px') {
                    CustomMapBlueprintKit::syncLibreNmsBackground($map, $locationName, $graph, $subtitle, $theme);
                }
            }

            $existingNodeModels = $existing !== null
                ? CustomMapNode::query()->where('custom_map_id', $map->custom_map_id)->get()
                : collect();
            $existingEdgeModels = $existing !== null
                ? CustomMapEdge::query()->where('custom_map_id', $map->custom_map_id)->get()
                : collect();

            $existingPortLabelIds = array_map('intval', array_values(is_array($locManifest['port_label_nodes'] ?? null) ? $locManifest['port_label_nodes'] : []));
            $portLabelIdSet = array_fill_keys($existingPortLabelIds, true);
            $existingPortLabelById = [];

            $existingByDevice = [];
            $existingByLabel = [];
            $existingNodeSummary = [];
            foreach ($existingNodeModels as $en) {
                $nidExisting = (int) $en->custom_map_node_id;
                if (isset($portLabelIdSet[$nidExisting])) {
                    $existingPortLabelById[$nidExisting] = $en;
                    continue; // Managed port-tag text nodes are synced separately from device/manual nodes
                }
                $existingNodeSummary[] = [
                    'id' => $nidExisting,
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
                    $roleKey = (string) ($n['role'] ?? 'access');
                    $dbIconId = $nodeImageIds[$roleKey] ?? null;
                    if ($hasNodeImageId && $dbIconId !== null && $dbIconId > 0) {
                        $cmNode->style = 'circularImage';
                        $cmNode->node_image_id = $dbIconId;
                        $cmNode->size = 24;
                        if ($hasNodeImage) {
                            $cmNode->image = '';
                        }
                        if ($hasNodeIcon) {
                            $cmNode->icon = null;
                        }
                        // Clean NetBox-style circular medallion (white disc + soft sky-blue ring when UP;
                        // LibreNMS automatically switches to red #ffdddd/#ff5555 when DOWN & amber on WARNING!)
                        $cmNode->border_width = 2;
                        $cmNode->text_face = 'arial';
                        $cmNode->text_size = (int) $roleStyle['font_size'];
                        $cmNode->text_colour = $isDark ? '#f1f5f9' : (string) $roleStyle['text'];
                        $cmNode->colour_bg = $isDark ? '#1e293b' : '#ffffff';
                        $cmNode->colour_bdr = CustomMapBlueprintKit::ringColorForRole($roleKey);
                    } else {
                        $cmStyle = (string) ($roleStyle['cm_style'] ?? 'box');
                        $cmImage = (string) ($roleStyle['cm_image'] ?? '');
                        $cmIcon = (string) ($roleStyle['cm_icon'] ?? '');
                        if ($cmStyle === 'image' && ! $hasNodeImage) {
                            $cmStyle = 'box';
                        } elseif ($cmStyle === 'icon' && ! $hasNodeIcon) {
                            $cmStyle = 'box';
                        }
                        $cmNode->style = $cmStyle;
                        $cmNode->size = (int) ($roleStyle['cm_size'] ?? 26);
                        if ($hasNodeImageId) {
                            $cmNode->node_image_id = null;
                        }
                        if ($hasNodeImage) {
                            $cmNode->image = $cmStyle === 'image' ? $cmImage : '';
                        }
                        if ($hasNodeIcon) {
                            $cmNode->icon = $cmStyle === 'icon' ? $cmIcon : null;
                        }
                        $cmNode->border_width = (int) $roleStyle['border_width'];
                        $cmNode->text_face = 'arial';
                        $cmNode->text_size = (int) $roleStyle['font_size'];
                        $cmNode->text_colour = (string) $roleStyle['text'];
                        $cmNode->colour_bg = (string) $roleStyle['bg'];
                        $cmNode->colour_bdr = (string) $roleStyle['border'];
                    }
                    $cmNode->x_pos = (int) $n['cx'];
                    $cmNode->y_pos = (int) $n['cy'];
                } else {
                    // Restore role border color if previously marked missing
                    $roleKey = (string) ($n['role'] ?? 'access');
                    $cmNode->colour_bdr = in_array($cmNode->style, ['image', 'circularImage'], true)
                        ? CustomMapBlueprintKit::ringColorForRole($roleKey)
                        : (string) $roleStyle['border'];
                }
                $cmNode->save();

                $nid = (int) $cmNode->custom_map_node_id;
                $nodeIdByKey[(string) $n['id']] = $nid;
                $activeManagedNodeIds[] = $nid;
            }

            // Index existing edges in FIFO queues per signature so duplicate-signature zombie rows from older syncs are cleanly detected & pruned
            $existingEdgePoolBySig = [];
            $existingEdgeSummary = [];
            foreach ($existingEdgeModels as $ee) {
                $a = min((int) $ee->custom_map_node1_id, (int) $ee->custom_map_node2_id);
                $b = max((int) $ee->custom_map_node1_id, (int) $ee->custom_map_node2_id);
                $sig = $a.':'.$b.':'.((int) ($ee->port_id ?? 0));
                $existingEdgePoolBySig[$sig][] = $ee;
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
                    $upEdgeTxtCol,
                    $downEdgeTxtCol,
                    $hasEdgeShowBps,
                    $hasEdgeLabel,
                    $hasEdgeFixedWidth,
                    $hasEdgeTextAlign,
                    $hasEdgeWaypoints,
                    $hasEdgeArrowType,
                    $hasEdgeArrowScale,
                ): void {
                    $isDown = (($e['status'] ?? 'up') === 'down');
                    $cmEdge->custom_map_node1_id = $n1;
                    $cmEdge->custom_map_node2_id = $n2;
                    $waypoints = is_array($e['waypoints'] ?? null) ? $e['waypoints'] : null;
                    $useVia = $hasEdgeWaypoints && $waypoints !== null;
                    $cmEdge->style = $hasEdgeWaypoints ? 'angled' : (string) ($e['edge_style'] ?? 'continuous');
                    $cmEdge->text_face = 'arial';
                    $cmEdge->text_size = 10;
                    $cmEdge->text_colour = $isDown ? $downEdgeTxtCol : $upEdgeTxtCol;
                    $cmEdge->showpct = ! $isDown;
                    $cmEdge->mid_x = (int) ($useVia && isset($e['via_mx']) ? $e['via_mx'] : $e['mx']);
                    $cmEdge->mid_y = (int) ($useVia && isset($e['via_my']) ? $e['via_my'] : $e['my']);
                    if ($hasEdgeShowBps) {
                        $cmEdge->showbps = false;
                    }
                    if ($hasEdgeLabel) {
                        // Port numbers are placed near each device as crisp text nodes; keep cable midpoint clean with speed (+ DOWN when failed)
                        $spdLbl = trim((string) ($e['speed_label'] ?? ''));
                        $edgeLbl = $isDown ? ($spdLbl !== '' ? $spdLbl.' · DOWN' : 'DOWN') : $spdLbl;
                        $cmEdge->label = mb_substr($edgeLbl, 0, 100);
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

                if (! empty($existingEdgePoolBySig[$sig])) {
                    /** @var CustomMapEdge $cmEdge */
                    $cmEdge = array_shift($existingEdgePoolBySig[$sig]);
                    if (! $preserveLayout) {
                        $applyEdgeStyle($cmEdge);
                        $cmEdge->save();
                    } else {
                        // Sync live UP/DOWN visual label state without overwriting manual waypoints or coordinates
                        $isDown = (($e['status'] ?? 'up') === 'down');
                        $spdLbl = trim((string) ($e['speed_label'] ?? ''));
                        $targetLabel = mb_substr($isDown ? ($spdLbl !== '' ? $spdLbl.' · DOWN' : 'DOWN') : $spdLbl, 0, 100);
                        $targetColour = $isDown ? $downEdgeTxtCol : $upEdgeTxtCol;
                        $targetShowPct = ! $isDown;
                        if ((bool) $cmEdge->showpct !== $targetShowPct || (string) $cmEdge->text_colour !== $targetColour || ($hasEdgeLabel && (string) ($cmEdge->label ?? '') !== $targetLabel)) {
                            $cmEdge->showpct = $targetShowPct;
                            $cmEdge->text_colour = $targetColour;
                            if ($hasEdgeLabel) {
                                $cmEdge->label = $targetLabel;
                            }
                            $cmEdge->save();
                        }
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

            // Upsert crisp near-device port-number text nodes (tracked separately so manual user nodes are never touched)
            $prevPortLabelMap = is_array($locManifest['port_label_nodes'] ?? null) ? $locManifest['port_label_nodes'] : [];
            $nextPortLabelMap = [];
            foreach ($graph['edges'] as $e) {
                $n1 = $nodeIdByKey[(string) $e['source']] ?? null;
                $n2 = $nodeIdByKey[(string) $e['target']] ?? null;
                if ($n1 === null || $n2 === null) {
                    continue;
                }
                $portId = $e['port_id'] ?? null;
                $sig = min($n1, $n2).':'.max($n1, $n2).':'.((int) ($portId ?? 0));

                $endpoints = [
                    'src' => [
                        'label' => trim((string) ($e['source_port_label'] ?? '')),
                        'pos' => is_array($e['source_port_pos'] ?? null) ? $e['source_port_pos'] : null,
                    ],
                    'dst' => [
                        'label' => trim((string) ($e['target_port_label'] ?? '')),
                        'pos' => is_array($e['target_port_pos'] ?? null) ? $e['target_port_pos'] : null,
                    ],
                ];
                foreach ($endpoints as $endKey => $ep) {
                    if ($ep['label'] === '' || $ep['pos'] === null) {
                        continue;
                    }
                    $tagKey = $sig.':'.$endKey;
                    $prevId = isset($prevPortLabelMap[$tagKey]) ? (int) $prevPortLabelMap[$tagKey] : 0;
                    $tagNode = ($prevId > 0 && isset($existingPortLabelById[$prevId]))
                        ? $existingPortLabelById[$prevId]
                        : new CustomMapNode();
                    $isNewTag = ! $tagNode->exists;
                    $tagNode->custom_map_id = $map->custom_map_id;
                    $tagNode->device_id = null;
                    $tagNode->label = mb_substr($ep['label'], 0, 50);
                    if ($isNewTag || ! $preserveLayout) {
                        $tagNode->style = 'text';
                        $tagNode->size = 1;
                        $tagNode->border_width = 0;
                        $tagNode->text_face = 'arial';
                        $tagNode->text_size = 9;
                        $tagNode->text_colour = $portTagTxtCol;
                        $tagNode->colour_bg = null;
                        $tagNode->colour_bdr = null;
                        if ($hasNodeImageId) {
                            $tagNode->node_image_id = null;
                        }
                        if ($hasNodeImage) {
                            $tagNode->image = '';
                        }
                        if ($hasNodeIcon) {
                            $tagNode->icon = null;
                        }
                        $tagNode->x_pos = (int) $ep['pos']['x'];
                        $tagNode->y_pos = (int) $ep['pos']['y'];
                    } elseif ((string) $tagNode->text_colour !== $portTagTxtCol) {
                        $tagNode->text_colour = $portTagTxtCol;
                    }
                    $tagNode->save();
                    $nextPortLabelMap[$tagKey] = (int) $tagNode->custom_map_node_id;
                }
            }

            // Query operationally DOWN ports among existing managed edges so failed cables stay RED even after LLDP drops them
            $existingManagedPortIds = array_values(array_unique(array_filter(array_map(
                static fn (array $ee): int => (int) ($ee['port_id'] ?? 0),
                $existingEdgeSummary
            ), static fn (int $pid): bool => $pid > 0)));
            $downPortIds = $this->queryDownPortIds($existingManagedPortIds);

            // Apply non-destructive diff: NEVER remove manual nodes/edges or operationally-DOWN links!
            // On explicit Re-Layout (`! $preserveLayout`), prune stale missing managed nodes & leftover duplicate edges cleanly.
            $diff = self::planCustomMapDiff(
                $existingNodeSummary,
                $existingEdgeSummary,
                $activeManagedNodeIds,
                $activeEdgeSigs,
                $locManifest,
                $retentionDays,
                null,
                $downPortIds,
                $activeManagedEdgeIds,
                ! $preserveLayout,
            );

            // Preserve operationally-DOWN managed edges (mark red `· DOWN` label and retain their port-tag nodes)
            $existingEdgeById = [];
            foreach ($existingEdgeModels as $eeModel) {
                $existingEdgeById[(int) $eeModel->custom_map_edge_id] = $eeModel;
            }
            foreach ($diff['preserved_down_edge_ids'] as $downEid) {
                $downEdge = $existingEdgeById[$downEid] ?? null;
                if ($downEdge === null) {
                    continue;
                }
                $activeManagedEdgeIds[] = $downEid;
                $downEdge->showpct = false;
                $downEdge->text_colour = '#dc2626';
                if ($hasEdgeLabel) {
                    $curLbl = trim((string) ($downEdge->label ?? ''));
                    if ($curLbl === '') {
                        $downEdge->label = 'DOWN';
                    } elseif (! str_ends_with(strtoupper($curLbl), 'DOWN')) {
                        $downEdge->label = mb_substr($curLbl.' · DOWN', 0, 100);
                    }
                }
                $downEdge->save();

                // Retain existing near-device port-tag text nodes for this preserved DOWN edge
                $da = min((int) $downEdge->custom_map_node1_id, (int) $downEdge->custom_map_node2_id);
                $db = max((int) $downEdge->custom_map_node1_id, (int) $downEdge->custom_map_node2_id);
                $dSig = $da.':'.$db.':'.((int) ($downEdge->port_id ?? 0));
                foreach (['src', 'dst'] as $endKey) {
                    $tagKey = $dSig.':'.$endKey;
                    if (! isset($nextPortLabelMap[$tagKey]) && isset($prevPortLabelMap[$tagKey])) {
                        $prevTagId = (int) $prevPortLabelMap[$tagKey];
                        if (isset($existingPortLabelById[$prevTagId])) {
                            $nextPortLabelMap[$tagKey] = $prevTagId;
                        }
                    }
                }
            }

            // Delete only stale auto-generated port-label nodes from previous syncs
            $activePortLabelIdSet = array_fill_keys(array_values($nextPortLabelMap), true);
            $stalePortLabelIds = array_values(array_filter(
                $existingPortLabelIds,
                static fn (int $id): bool => ! isset($activePortLabelIdSet[$id])
            ));
            if ($stalePortLabelIds !== []) {
                CustomMapNode::query()->whereIn('custom_map_node_id', $stalePortLabelIds)->delete();
            }

            if ($diff['delete_edge_ids'] !== []) {
                CustomMapEdge::query()->whereIn('custom_map_edge_id', $diff['delete_edge_ids'])->delete();
            }
            if ($diff['mark_missing_node_ids'] !== []) {
                CustomMapNode::query()
                    ->whereIn('custom_map_node_id', $diff['mark_missing_node_ids'])
                    ->update(['colour_bdr' => '#f59e0b']);
            }
            if ($diff['delete_node_ids'] !== []) {
                // Clean any edges still attached to deleted managed ghost nodes before deleting the nodes
                CustomMapEdge::query()
                    ->where('custom_map_id', $map->custom_map_id)
                    ->where(static function ($q) use ($diff): void {
                        $q->whereIn('custom_map_node1_id', $diff['delete_node_ids'])
                            ->orWhereIn('custom_map_node2_id', $diff['delete_node_ids']);
                    })
                    ->delete();
                CustomMapNode::query()->whereIn('custom_map_node_id', $diff['delete_node_ids'])->delete();
            }

            // Persist managed node/edge IDs + port-tag nodes + missing timestamps keyed by immutable location_id
            $allManagedNodes = array_values(array_unique(array_merge($activeManagedNodeIds, $diff['mark_missing_node_ids'])));
            $manifests[(string) $locationId] = [
                'custom_map_id' => (int) $map->custom_map_id,
                'managed_node_ids' => $allManagedNodes,
                'managed_edge_ids' => array_values(array_unique($activeManagedEdgeIds)),
                'port_label_nodes' => $nextPortLabelMap,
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
                'menu_group' => $menuGroup,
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
                    'lk.remote_port_id',
                    'lk.remote_hostname',
                    'lk.remote_port',
                    'lk.remote_platform',
                    'lk.protocol',
                    'p.ifName as local_ifName',
                    'p.ifDescr as local_ifDescr',
                    'rp.ifName as remote_ifName',
                    'rp.ifDescr as remote_ifDescr',
                    'p.ifOperStatus',
                    'rp.ifOperStatus as remote_ifOperStatus',
                    'p.ifSpeed',
                    'rd.status as remote_status',
                    'rd.type as remote_type',
                    'rd.os as remote_os',
                    'rd.hardware as remote_hardware',
                    DB::raw('CASE WHEN p.ifSpeed > 0 THEN GREATEST(COALESCE(p.ifInOctets_rate,0), COALESCE(p.ifOutOctets_rate,0)) * 8 / p.ifSpeed * 100 ELSE 0 END as util_pct'),
                    DB::raw('(COALESCE(p.ifInErrors_delta,0) + COALESCE(p.ifOutErrors_delta,0) + COALESCE(ps.ifInDiscards_delta,0) + COALESCE(ps.ifOutDiscards_delta,0)) as err_discards'),
                ])
                ->map(static fn ($r): array => (array) $r)
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Query LACP / LAG bundles and their physical member ports from LibreNMS `ports_stack`
     * (guarded for both modern `high_ifIndex`/`low_ifIndex` and legacy `port_id_high`/`port_id_low` schemas).
     *
     * @param array<int, int> $deviceIds
     * @return array<int, array{
     *   device_id:int,
     *   lag_port_id:int,
     *   lag_name:string,
     *   members:array<int, array{port_id:int, ifName:string, ifDescr:string, ifOperStatus:string, ifAdminStatus:string, ifSpeed:float}>
     * }>
     */
    private function queryLacpMemberGroups(array $deviceIds): array
    {
        if ($deviceIds === []) {
            return [];
        }

        try {
            if (! Schema::hasTable('ports_stack') || ! Schema::hasTable('ports')) {
                return [];
            }

            $highCol = Schema::hasColumn('ports_stack', 'high_ifIndex') ? 'high_ifIndex' : 'port_id_high';
            $lowCol = Schema::hasColumn('ports_stack', 'low_ifIndex') ? 'low_ifIndex' : 'port_id_low';

            $rows = DB::table('ports_stack as ps')
                ->join('ports as hp', function ($j) use ($highCol): void {
                    $j->on('hp.device_id', '=', 'ps.device_id')->on('hp.ifIndex', '=', 'ps.'.$highCol);
                })
                ->join('ports as lp', function ($j) use ($lowCol): void {
                    $j->on('lp.device_id', '=', 'ps.device_id')->on('lp.ifIndex', '=', 'ps.'.$lowCol);
                })
                ->whereIn('ps.device_id', $deviceIds)
                ->where('hp.deleted', 0)
                ->where('lp.deleted', 0)
                ->where('hp.ifAdminStatus', 'up')
                ->where('ps.'.$highCol, '>', 0)
                ->where('ps.'.$lowCol, '>', 0)
                ->whereColumn('ps.'.$highCol, '!=', 'ps.'.$lowCol)
                ->limit(1000)
                ->get([
                    'ps.device_id',
                    'hp.port_id as lag_port_id',
                    'hp.ifName as lag_name',
                    'hp.ifType as lag_type',
                    'hp.ifSpeed as lag_speed',
                    'hp.ifOperStatus as lag_oper',
                    DB::raw('CASE WHEN hp.ifSpeed > 0 THEN GREATEST(COALESCE(hp.ifInOctets_rate,0), COALESCE(hp.ifOutOctets_rate,0)) * 8 / hp.ifSpeed * 100 ELSE 0 END as lag_util'),
                    'lp.port_id as member_port_id',
                    'lp.ifName as member_ifName',
                    'lp.ifDescr as member_ifDescr',
                    'lp.ifOperStatus as member_oper',
                    'lp.ifAdminStatus as member_admin',
                    'lp.ifSpeed as member_speed',
                ]);

            $bundles = [];
            foreach ($rows as $r) {
                $lagName = trim((string) ($r->lag_name ?? ''));
                $lagType = strtolower(trim((string) ($r->lag_type ?? '')));
                $isLag = $lagType === 'ieee8023adlag'
                    || preg_match('/^(po|port-channel|ae|lag|bond|eth-trunk|trk|bge|aggr|linkagg)/i', $lagName) === 1;
                if (! $isLag) {
                    continue;
                }

                $key = ((int) $r->device_id).':'.((int) $r->lag_port_id);
                if (! isset($bundles[$key])) {
                    $bundles[$key] = [
                        'device_id' => (int) $r->device_id,
                        'lag_port_id' => (int) $r->lag_port_id,
                        'lag_name' => $lagName,
                        'lag_speed' => (float) ($r->lag_speed ?? 0),
                        'lag_oper' => (string) ($r->lag_oper ?? 'up'),
                        'lag_util' => round((float) ($r->lag_util ?? 0), 1),
                        'members' => [],
                    ];
                }
                $mPid = (int) $r->member_port_id;
                $bundles[$key]['members'][$mPid] = [
                    'port_id' => $mPid,
                    'ifName' => (string) ($r->member_ifName ?? ''),
                    'ifDescr' => (string) ($r->member_ifDescr ?? ''),
                    'ifOperStatus' => (string) ($r->member_oper ?? 'up'),
                    'ifAdminStatus' => (string) ($r->member_admin ?? 'up'),
                    'ifSpeed' => (float) ($r->member_speed ?? 0),
                ];
            }

            foreach ($bundles as &$b) {
                $b['members'] = array_values($b['members']);
            }
            unset($b);

            return array_values($bundles);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Collect MAC addresses (from `ports.ifPhysAddress` + `ipv4_mac` ARP) for monitored site devices
     * that have zero LLDP/CDP links, match them against site switch FDB (`ports_fdb`) and direct
     * physical router ARP tables, and return confident fallback links alongside explicit ambiguous
     * attachment warnings and historical (expired) sightings.
     *
     * Runs zero extra queries when every monitored site device already has LLDP/CDP links.
     *
     * @param array<int, array<string, mixed>> $deviceMap Monitored site devices keyed by device_id
     * @param array<int, array<string, mixed>> $existingLinks
     * @param array<int, array<string, mixed>> $lacpBundles
     * @param array<string, mixed> $options
     * @return array{
     *   links: array<int, array<string, mixed>>,
     *   ambiguous: array<int, array<string, mixed>>,
     *   historical: array<int, array<string, mixed>>,
     *   evaluations: array<int, array<string, mixed>>
     * }
     */
    private function queryFdbArpFallbackAnalysis(
        array $deviceMap,
        array $existingLinks,
        array $lacpBundles = [],
        array $options = [],
    ): array {
        $empty = ['links' => [], 'ambiguous' => [], 'historical' => [], 'evaluations' => []];
        $siteDeviceIds = array_keys($deviceMap);
        if (count($siteDeviceIds) < 2) {
            return $empty;
        }

        $linkedIds = [];
        foreach ($existingLinks as $l) {
            $s = (int) ($l['local_device_id'] ?? 0);
            $d = (int) ($l['remote_device_id'] ?? 0);
            if ($s > 0 && isset($deviceMap[$s])) {
                $linkedIds[$s] = true;
            }
            if ($d > 0 && isset($deviceMap[$d])) {
                $linkedIds[$d] = true;
            }
        }
        $unlinkedIds = array_values(array_diff($siteDeviceIds, array_keys($linkedIds)));
        if ($unlinkedIds === []) {
            return $empty;
        }

        try {
            if (! Schema::hasTable('ports')) {
                return $empty;
            }

            $unlinkedDeviceMacs = [];
            $unlinkedIps = []; // ip => [device_id => true]
            $unlinkedPortNameByMac = []; // "devId:mac12" => ifName

            // 1. Harvest physical NIC MACs directly from `ports.ifPhysAddress` on the unlinked devices
            $ownPorts = DB::table('ports')
                ->whereIn('device_id', $unlinkedIds)
                ->where('deleted', 0)
                ->whereNotNull('ifPhysAddress')
                ->where('ifPhysAddress', '!=', '')
                ->limit(800)
                ->get(['device_id', 'port_id', 'ifName', 'ifDescr', 'ifType', 'ifPhysAddress']);

            $skipTypes = ['softwareloopback', 'tunnel', 'l2vlan', 'l3ipvlan', 'propvirtual', 'other'];
            $unlinkedPortIds = [];
            foreach ($ownPorts as $op) {
                $uId = (int) $op->device_id;
                $unlinkedPortIds[(int) $op->port_id] = $uId;
                $ifType = strtolower(trim((string) ($op->ifType ?? '')));
                $ifName = trim((string) ($op->ifName ?? ''));
                $ifDescr = trim((string) ($op->ifDescr ?? ''));
                if (in_array($ifType, $skipTypes, true) || self::isVirtualSwitchPortName($ifName, $ifDescr)) {
                    continue;
                }
                $m12 = EndpointFinderService::normalizeMac((string) ($op->ifPhysAddress ?? ''));
                if ($m12 !== null && self::isValidUnicastEndpointMac($m12)) {
                    $unlinkedDeviceMacs[$uId][$m12] = [
                        'source' => 'FDB',
                        'remote_port' => $ifName !== '' ? $ifName : $ifDescr,
                    ];
                    $unlinkedPortNameByMac[$uId.':'.$m12] = $ifName !== '' ? $ifName : $ifDescr;
                }
            }

            // 2. Collect management & interface IPv4s for ARP lookup (covers ping-only / non-SNMP / MAC-less devices)
            $hasOverwriteIp = Schema::hasColumn('devices', 'overwrite_ip');
            $devIpCols = $hasOverwriteIp ? ['device_id', 'hostname', 'ip', 'overwrite_ip'] : ['device_id', 'hostname', 'ip'];
            foreach (DB::table('devices')->whereIn('device_id', $unlinkedIds)->get($devIpCols) as $dr) {
                $uId = (int) $dr->device_id;
                $rawIp = $dr->ip ?? null;
                $decodedIp = '';
                if (is_string($rawIp) && $rawIp !== '') {
                    if (strlen($rawIp) === 4 || strlen($rawIp) === 16) {
                        $decodedIp = (string) (@inet_ntop($rawIp) ?: '');
                    } elseif (filter_var($rawIp, FILTER_VALIDATE_IP) !== false) {
                        $decodedIp = $rawIp;
                    }
                }
                $candIps = array_filter([
                    $decodedIp,
                    $hasOverwriteIp ? trim((string) ($dr->overwrite_ip ?? '')) : '',
                    filter_var(trim((string) ($dr->hostname ?? '')), FILTER_VALIDATE_IP) !== false ? trim((string) $dr->hostname) : '',
                ], static fn (string $ip): bool => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
                    && ! str_starts_with($ip, '127.')
                    && ! str_starts_with($ip, '169.254.'));
                foreach ($candIps as $ip) {
                    $unlinkedIps[$ip][$uId] = true;
                }
            }

            if ($unlinkedPortIds !== [] && Schema::hasTable('ipv4_addresses')) {
                $addrRows = DB::table('ipv4_addresses')
                    ->whereIn('port_id', array_slice(array_keys($unlinkedPortIds), 0, 500))
                    ->limit(500)
                    ->get(['port_id', 'ipv4_address']);
                foreach ($addrRows as $ar) {
                    $ip = trim((string) ($ar->ipv4_address ?? ''));
                    $uId = $unlinkedPortIds[(int) $ar->port_id] ?? 0;
                    if (
                        $uId > 0
                        && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
                        && ! str_starts_with($ip, '127.')
                        && ! str_starts_with($ip, '169.254.')
                    ) {
                        $unlinkedIps[$ip][$uId] = true;
                    }
                }
            }

            // 3. Resolve IPs -> MACs via `ipv4_mac` (strictly site-scoped first to isolate overlapping RFC1918 subnets)
            $directArpRows = [];
            $arpPortCounts = [];
            if ($unlinkedIps !== [] && Schema::hasTable('ipv4_mac')) {
                $ipList = array_slice(array_keys($unlinkedIps), 0, 200);
                $hasArpUpdated = Schema::hasColumn('ipv4_mac', 'updated_at');
                $arpCols = [
                    'am.device_id',
                    'am.port_id',
                    'am.ipv4_address',
                    'am.mac_address',
                    'p.ifName',
                    'p.ifDescr',
                    'p.ifOperStatus',
                    'p.ifSpeed',
                    DB::raw('CASE WHEN p.ifSpeed > 0 THEN GREATEST(COALESCE(p.ifInOctets_rate,0), COALESCE(p.ifOutOctets_rate,0)) * 8 / p.ifSpeed * 100 ELSE 0 END as util_pct'),
                ];
                if ($hasArpUpdated) {
                    $arpCols[] = 'am.updated_at';
                }
                $siteArp = DB::table('ipv4_mac as am')
                    ->join('ports as p', 'p.port_id', '=', 'am.port_id')
                    ->whereIn('am.device_id', $siteDeviceIds)
                    ->whereIn('am.ipv4_address', $ipList)
                    ->where('p.deleted', 0)
                    ->limit(400)
                    ->get($arpCols);

                $resolvedIpSet = [];
                $directArpPortIds = [];
                foreach ($siteArp as $ar) {
                    $ip = trim((string) ($ar->ipv4_address ?? ''));
                    $m12 = EndpointFinderService::normalizeMac((string) ($ar->mac_address ?? ''));
                    if ($ip === '' || empty($unlinkedIps[$ip]) || $m12 === null || ! self::isValidUnicastEndpointMac($m12)) {
                        continue;
                    }
                    $resolvedIpSet[$ip] = true;
                    foreach (array_keys($unlinkedIps[$ip]) as $uId) {
                        if (! isset($unlinkedDeviceMacs[$uId][$m12])) {
                            $unlinkedDeviceMacs[$uId][$m12] = [
                                'source' => 'ARP+FDB',
                                'remote_port' => $unlinkedPortNameByMac[$uId.':'.$m12] ?? '',
                            ];
                        }
                        if ((int) $ar->device_id !== $uId) {
                            $directArpPortIds[(int) $ar->port_id] = true;
                            $rawOper = isset($ar->ifOperStatus) && trim((string) $ar->ifOperStatus) !== '' ? (string) $ar->ifOperStatus : null;
                            $directArpRows[] = [
                                'device_id' => (int) $ar->device_id,
                                'port_id' => (int) $ar->port_id,
                                'mac_address' => $m12,
                                'unlinked_device_id' => $uId,
                                'ifName' => (string) ($ar->ifName ?? ''),
                                'ifDescr' => (string) ($ar->ifDescr ?? ''),
                                'ifOperStatus' => $rawOper,
                                'ifSpeed' => (float) ($ar->ifSpeed ?? 0),
                                'util_pct' => (float) ($ar->util_pct ?? 0),
                                'updated_at' => $hasArpUpdated ? ($ar->updated_at ?? null) : null,
                                'remote_port' => $unlinkedPortNameByMac[$uId.':'.$m12] ?? '',
                            ];
                        }
                    }
                }

                // Count ARP entries per matched physical site port so direct ARP fallback never guesses on shared SVIs
                if ($directArpPortIds !== []) {
                    $counts = DB::table('ipv4_mac')
                        ->whereIn('port_id', array_keys($directArpPortIds))
                        ->groupBy('port_id')
                        ->selectRaw('port_id, COUNT(DISTINCT mac_address) as cnt')
                        ->get();
                    foreach ($counts as $c) {
                        $arpPortCounts[(int) $c->port_id] = (int) $c->cnt;
                    }
                }

                // If an L3 gateway sits in an upstream location, resolve remaining IPs -> MACs from global ARP
                // (safe because Step 4 strictly binds ONLY to switches inside THIS site's `ports_fdb`!)
                $unresolvedIps = array_values(array_diff($ipList, array_keys($resolvedIpSet)));
                if ($unresolvedIps !== []) {
                    $globalArp = DB::table('ipv4_mac')
                        ->whereIn('ipv4_address', $unresolvedIps)
                        ->limit(200)
                        ->get(['ipv4_address', 'mac_address']);
                    foreach ($globalArp as $ar) {
                        $ip = trim((string) ($ar->ipv4_address ?? ''));
                        $m12 = EndpointFinderService::normalizeMac((string) ($ar->mac_address ?? ''));
                        if ($ip === '' || empty($unlinkedIps[$ip]) || $m12 === null || ! self::isValidUnicastEndpointMac($m12)) {
                            continue;
                        }
                        foreach (array_keys($unlinkedIps[$ip]) as $uId) {
                            if (! isset($unlinkedDeviceMacs[$uId][$m12])) {
                                $unlinkedDeviceMacs[$uId][$m12] = [
                                    'source' => 'ARP+FDB',
                                    'remote_port' => $unlinkedPortNameByMac[$uId.':'.$m12] ?? '',
                                ];
                            }
                        }
                    }
                }
            }

            // 4. Match candidate MACs against site switches' `ports_fdb` using index-friendly variant lookup
            $fdbRows = [];
            $portMacCounts = [];
            $allMac12 = [];
            foreach ($unlinkedDeviceMacs as $mEntries) {
                foreach (array_keys($mEntries) as $m12) {
                    $allMac12[$m12] = true;
                }
            }

            if ($allMac12 !== [] && Schema::hasTable('ports_fdb')) {
                $variants = [];
                foreach (array_slice(array_keys($allMac12), 0, 150) as $m12) {
                    foreach (EndpointFinderService::macVariants($m12) as $v) {
                        $variants[$v] = true;
                    }
                }
                $hasFdbUpdated = Schema::hasColumn('ports_fdb', 'updated_at');
                $fdbCols = [
                    'f.device_id',
                    'f.port_id',
                    'f.mac_address',
                    'p.ifName',
                    'p.ifDescr',
                    'p.ifOperStatus',
                    'p.ifSpeed',
                    DB::raw('CASE WHEN p.ifSpeed > 0 THEN GREATEST(COALESCE(p.ifInOctets_rate,0), COALESCE(p.ifOutOctets_rate,0)) * 8 / p.ifSpeed * 100 ELSE 0 END as util_pct'),
                ];
                if ($hasFdbUpdated) {
                    $fdbCols[] = 'f.updated_at';
                }

                $rows = DB::table('ports_fdb as f')
                    ->join('ports as p', 'p.port_id', '=', 'f.port_id')
                    ->whereIn('f.device_id', $siteDeviceIds)
                    ->whereIn('f.mac_address', array_keys($variants))
                    ->where('p.deleted', 0)
                    ->limit(400)
                    ->get($fdbCols);

                $matchedPortIds = [];
                foreach ($rows as $r) {
                    $pid = (int) $r->port_id;
                    $matchedPortIds[$pid] = true;
                    $rawOper = isset($r->ifOperStatus) && trim((string) $r->ifOperStatus) !== '' ? (string) $r->ifOperStatus : null;
                    $fdbRows[] = [
                        'device_id' => (int) $r->device_id,
                        'port_id' => $pid,
                        'mac_address' => (string) ($r->mac_address ?? ''),
                        'ifName' => (string) ($r->ifName ?? ''),
                        'ifDescr' => (string) ($r->ifDescr ?? ''),
                        'ifOperStatus' => $rawOper,
                        'ifSpeed' => (float) ($r->ifSpeed ?? 0),
                        'util_pct' => (float) ($r->util_pct ?? 0),
                        'updated_at' => $hasFdbUpdated ? ($r->updated_at ?? null) : null,
                    ];
                }

                if ($matchedPortIds !== []) {
                    $cntRows = DB::table('ports_fdb')
                        ->whereIn('port_id', array_keys($matchedPortIds))
                        ->groupBy('port_id')
                        ->selectRaw('port_id, COUNT(DISTINCT mac_address) as cnt')
                        ->get();
                    foreach ($cntRows as $cr) {
                        $portMacCounts[(int) $cr->port_id] = (int) $cr->cnt;
                    }
                }
            }

            return self::analyzeFdbArpFallback(
                $deviceMap,
                $existingLinks,
                $unlinkedDeviceMacs,
                $fdbRows,
                $portMacCounts,
                $directArpRows,
                $arpPortCounts,
                $lacpBundles,
                $options,
            );
        } catch (Throwable) {
            return $empty;
        }
    }

    /**
     * Return port IDs from the given list that are confirmed operationally DOWN while admin UP in LibreNMS `ports`.
     *
     * @param array<int, int> $portIds
     * @return array<int, int>
     */
    private function queryDownPortIds(array $portIds): array
    {
        if ($portIds === []) {
            return [];
        }

        try {
            if (! Schema::hasTable('ports')) {
                return [];
            }

            return DB::table('ports')
                ->whereIn('port_id', $portIds)
                ->where('deleted', 0)
                ->whereRaw('LOWER(COALESCE(ifAdminStatus, ?)) = ?', ['up', 'up'])
                ->whereRaw('LOWER(COALESCE(ifOperStatus, ?)) != ?', ['up', 'up'])
                ->pluck('port_id')
                ->map(static fn ($id): int => (int) $id)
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
        $isExternal = ! empty($node['external']);
        $name = strtolower((string) ($node['label'] ?? '').' '.(string) ($node['hostname'] ?? ''));
        $type = strtolower((string) ($node['type'] ?? ''));
        $os = strtolower((string) ($node['os'] ?? ''));
        $hw = strtolower((string) ($node['hardware'] ?? ''));
        $platform = strtolower((string) ($node['remote_platform'] ?? ''));
        $meta = trim($hw.' '.$platform);

        // Explicit external WAN / ISP cloud peers (or RBAC-redacted neighbors)
        if (
            $isExternal
            && (
                str_starts_with((string) ($node['id'] ?? ''), 'restricted:')
                || preg_match('/(?:^|[-_.\s])(wan|isp|internet|mpls|cloud|carrier)(?:$|[-_.\s\d])/i', $name) === 1
            )
        ) {
            return 'external';
        }

        // Firewalls / security appliances (including HA clusters)
        if (
            $type === 'firewall'
            || in_array($os, ['fortigate', 'panos', 'asa', 'ftd', 'pfsense', 'opnsense', 'sophos', 'checkpoint', 'sonicwall', 'firepower', 'watchguard'], true)
            || preg_match('/\b(fortigate|palo alto|pan-os|firepower|checkpoint|sonicwall|sophos|watchguard)\b/i', $meta) === 1
            || preg_match('/(?:^|[-_.\s])(fw|fgt|fg|asa|palo|pan)(?:$|[-_.\s\d])/i', $name) === 1
        ) {
            if (preg_match('/(?:^|[-_.\s])(ha|cluster|pair)(?:$|[-_.\s\d])/i', $name.' '.$meta) === 1) {
                return 'firewall_ha';
            }

            return 'firewall';
        }
        // Wireless APs & controllers (including monitored cross-site APs & unmonitored LLDP APs!)
        if (
            $type === 'wireless'
            || in_array($os, ['unifi', 'arubaos', 'aireos', 'ruckuswireless', 'meraki', 'cambium', 'awplus-ap', 'unifi-ap', 'omniaccess', 'omada', 'grandstream'], true)
            || preg_match('/(?:^|[-_.\s])(uap|u6-|u7-|air-?ap|air-?cap|air-?lap|air-?sap|cisco\s*ap|catalyst\s*91|oaw|ap-?\d{3,4}|c91\d\d|cw91\d\d|wap|wlc|omniaccess|stellar|unifi|ubiquiti|aruba\s*ap|access\s*point|wireless|meraki\s*mr|ruckus|omada|eap\d|gwn\d|plume|cap\b|wlan|wi-?fi)(?:$|[-_.\s\w])/i', $meta) === 1
            || preg_match('/(?:^|[-_.\s])(ap|wap|wlc|wifi|wlan|oaw|uap|u6|u7|eap)(?:$|[-_.\s\d])/i', $name) === 1
        ) {
            return 'wireless';
        }
        // Printers
        if ($type === 'printer' || in_array($os, ['jetdirect', 'printer', 'ricoh', 'xerox', 'brother', 'kyocera', 'epson', 'canon'], true)) {
            return 'printer';
        }
        // Power / UPS / PDU
        if ($type === 'power' || in_array($os, ['apc', 'eatonups', 'raritan', 'cyberpower', 'liebert', 'powerware', 'mgeups'], true)) {
            return 'power';
        }
        // Storage / NAS
        if ($type === 'storage' || in_array($os, ['synology', 'qnap', 'netapp', 'truenas', 'freenas', 'dsm'], true)) {
            return 'storage';
        }
        // Servers / Workstations / Hypervisors
        if (
            in_array($type, ['server', 'workstation', 'appliance'], true)
            || in_array($os, ['linux', 'windows', 'macosx', 'vmware', 'proxmox', 'esxi', 'freebsd', 'ubuntu', 'debian', 'centos', 'rhel'], true)
        ) {
            return 'server';
        }
        // Routers / WAN gateways (including MikroTik RouterOS, VyOS, ISR/ASR/CCR/RB)
        if (
            $type === 'router'
            || in_array($os, ['routeros', 'vyos', 'iosxr', 'edgeos', 'openwrt', 'frr', 'junos-router'], true)
            || preg_match('/\b(rb\d{3,4}|ccr\d+|isr\d+|asr\d+|mx\d+|er-?\d+)\b/i', $meta) === 1
            || preg_match('/(?:^|[-_.\s])(wan|rtr|router|gw|border|rb\d{3,4})(?:$|[-_.\s\d])/i', $name) === 1
        ) {
            return 'router';
        }
        if (preg_match('/(?:^|[-_.\s])(core|cr|spine|cs)(?:$|[-_.\s\d])/i', $name) === 1) {
            return 'core';
        }
        if (preg_match('/(?:^|[-_.\s])(dist|ds|agg|aggr)(?:$|[-_.\s\d])/i', $name) === 1) {
            return 'distribution';
        }
        // Rugged industrial OT switches (Alcatel OS6465 / Cisco IE-2000/3000/4000 / Hirschmann / Moxa)
        if (
            preg_match('/\b(os6465|os6865|ie-?[2345]\d{3}|hirschmann|moxa|scalance)\b/i', $meta.' '.$os) === 1
            || preg_match('/(?:^|[-_.\s])(ind|ot-sw|plc-sw)(?:$|[-_.\s\d])/i', $name) === 1
        ) {
            return 'industrial';
        }
        // Multi-member switch stacks / virtual chassis
        if (preg_match('/(?:^|[-_.\s])(stack|stk|vc)(?:$|[-_.\s\d])/i', $name) === 1) {
            return 'stack';
        }
        // Monitored or LLDP-identified switches even when external to the site
        if (
            $isExternal
            && (
                $type === 'network'
                || preg_match('/\b(omniswitch|catalyst|nexus|procurve|fortiswitch|switch|alcatel|cisco|juniper|arista|aos[68]?|ios|nxos|junos|arubaos-cx|crs\d+|css\d+)\b/i', $meta.' '.$os) === 1
                || preg_match('/(?:^|[-_.\s])(sw|switch|os\d{4}|c\d{4})(?:$|[-_.\s\d])/i', $name) === 1
            )
        ) {
            return 'access';
        }
        if ($isExternal) {
            return 'external';
        }
        if ($maxDegree >= 3 && (int) ($node['degree'] ?? 0) >= max(3, (int) ceil($maxDegree * 0.7))) {
            return 'core';
        }

        return 'access';
    }

    /**
     * Detect whether a switch node belongs to the OT / Industrial / Production zone
     * for side-by-side IT | OT swimlane partitioning.
     *
     * @param array<string, mixed> $node
     */
    private static function isOtNode(array $node): bool
    {
        if ((string) ($node['role'] ?? '') === 'industrial') {
            return true;
        }
        $hint = strtolower(((string) ($node['label'] ?? '')).' '.((string) ($node['hostname'] ?? '')));

        return preg_match('/(?:^|[-_.\s])(ot|plc|scada|mfg|prod|line|cell|shopfloor|factory)(?:$|[-_.\s\d])/i', $hint) === 1;
    }

    /**
     * Assign true topological tiers via BFS shortest-hop traversal from Firewall/Upstream/Core roots,
     * placing isolated (unlinked) devices neatly in a dedicated bottom row.
     *
     * @param array<string, array<string, mixed>> $activeNodes
     * @param array<string, array<string, bool>> $adj
     * @return array<int, array<int, string>>
     */
    private static function assignTopologicalTiers(array $activeNodes, array $adj, string $template = 'auto'): array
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

        $hasTier0 = false;
        if ($template === 'ot-purdue') {
            // Purdue Model layering: Tier 0 = IT Network (non-OT core/router/upstream), Tier 1 = Industrial DMZ (Firewalls), Tier 2+ = OT / Production
            $fwKeys = [];
            $itUpstreamKeys = [];
            foreach ($connectedKeys as $k) {
                $role = (string) ($activeNodes[$k]['role'] ?? 'access');
                if (in_array($role, ['firewall', 'firewall_ha'], true)) {
                    $fwKeys[] = $k;
                } elseif (! self::isOtNode($activeNodes[$k]) && in_array($role, ['core', 'router', 'distribution', 'external'], true)) {
                    $itUpstreamKeys[] = $k;
                }
            }
            if ($fwKeys !== [] && $itUpstreamKeys !== []) {
                foreach ($itUpstreamKeys as $k) {
                    $tierOf[$k] = 0;
                }
                foreach ($fwKeys as $k) {
                    $tierOf[$k] = 1;
                    $queue[] = $k;
                }
                foreach ($connectedKeys as $k) {
                    if (! isset($tierOf[$k]) && (string) ($activeNodes[$k]['role'] ?? '') === 'core' && self::isOtNode($activeNodes[$k])) {
                        $tierOf[$k] = 2;
                        $queue[] = $k;
                    }
                }
                $hasTier0 = true;
            } elseif ($fwKeys !== []) {
                foreach ($fwKeys as $k) {
                    $tierOf[$k] = 0;
                    $queue[] = $k;
                }
                $hasTier0 = true;
            }
        }

        if ($queue === []) {
            // Seed Tier 0: Firewalls (single or HA), WAN Routers, and Monitored Upstream peers (Core/Dist/External)
            // NEVER hoist downstream Wireless APs, Servers, Printers, or unmonitored leaf endpoints into Tier 0!
            foreach ($connectedKeys as $k) {
                $role = (string) ($activeNodes[$k]['role'] ?? 'access');
                $isMonitoredUpstream = ! empty($activeNodes[$k]['external'])
                    && empty($activeNodes[$k]['unmonitored'])
                    && in_array($role, ['firewall', 'firewall_ha', 'router', 'core', 'distribution', 'external'], true);
                if ($isMonitoredUpstream || in_array($role, ['firewall', 'firewall_ha', 'router'], true)) {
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

        // Consolidate endpoints (ALL Wireless APs + leaf Servers/Storage/Printers/UPS) into unified bottom tiers
        // whenever network infrastructure exists so APs never split into two WIRELESS ACCESS bands or sit above switches
        // (even if a bridged AP hears LLDP from both an upstream router and a downstream switch on the same port).
        $endpointRoles = ['wireless', 'server', 'storage', 'printer', 'power'];
        $deferredServers = [];
        $deferredWireless = [];
        $totalConnected = count($tierOf);
        $hasInfraNode = false;
        foreach (array_keys($tierOf) as $tk) {
            if (! in_array((string) ($activeNodes[$tk]['role'] ?? 'access'), $endpointRoles, true)) {
                $hasInfraNode = true;
                break;
            }
        }
        $hasMultiSwitchLayers = count($buckets) >= 3 || $totalConnected > 8;
        foreach ($buckets as $t => $keys) {
            $switchesInTier = [];
            $leavesInTier = [];
            foreach ($keys as $k) {
                $r = (string) ($activeNodes[$k]['role'] ?? 'access');
                $deg = (int) ($activeNodes[$k]['degree'] ?? 0);
                $deferWireless = $r === 'wireless' && $hasInfraNode;
                $deferOtherLeaf = ($hasMultiSwitchLayers || count($keys) > 7) && in_array($r, ['server', 'storage', 'printer', 'power'], true) && $deg <= 1;
                if ($deferWireless || $deferOtherLeaf) {
                    $leavesInTier[] = $k;
                } else {
                    $switchesInTier[] = $k;
                }
            }
            if ($leavesInTier !== [] && ($switchesInTier !== [] || $hasMultiSwitchLayers || $hasInfraNode)) {
                if ($switchesInTier !== []) {
                    $buckets[$t] = $switchesInTier;
                } else {
                    unset($buckets[$t]);
                }
                foreach ($leavesInTier as $lk) {
                    if ((string) ($activeNodes[$lk]['role'] ?? '') === 'wireless') {
                        $deferredWireless[] = $lk;
                    } else {
                        $deferredServers[] = $lk;
                    }
                }
            }
        }
        if ($deferredServers !== []) {
            $maxTier++;
            $buckets[$maxTier] = $deferredServers;
        }
        if ($deferredWireless !== []) {
            $maxTier++;
            $buckets[$maxTier] = $deferredWireless;
        }

        // Place isolated (no LLDP links) devices neatly in a dedicated bottom tray
        if ($isolatedKeys !== []) {
            usort($isolatedKeys, static fn (string $a, string $b): int => strcmp((string) $activeNodes[$a]['label'], (string) $activeNodes[$b]['label']));
            $buckets[$maxTier + 1] = $isolatedKeys;
        }

        return array_values($buckets);
    }

    /**
     * Detect L2 broadcast-domain flooded multi-neighbor ports (e.g. a single CDP interface receiving
     * transitive sightings of 10–20 APs forwarded through a non-CDP switch).
     *
     * Returns a lookup map `[rawLinkIndex => true]` of links to exclude from physical diagram cables
     * (while still keeping all rows visible in the searchable `adjacencies[]` table).
     *
     * @param array<int, array<string, mixed>> $rawLinks
     * @param array<string, array<string, mixed>> $siteNodes
     * @return array<int, bool>
     */
    private static function detectFloodedMultiNeighborLinks(array $rawLinks, array $siteNodes): array
    {
        $byPort = [];
        foreach ($rawLinks as $idx => $l) {
            $srcId = (int) ($l['local_device_id'] ?? 0);
            if ($srcId <= 0 || ! isset($siteNodes['d:'.$srcId])) {
                continue;
            }
            $dstId = (int) ($l['remote_device_id'] ?? 0);
            $dstHost = trim((string) ($l['remote_hostname'] ?? ''));
            if ($dstId <= 0 && $dstHost === '') {
                continue;
            }
            $dstKey = $dstId > 0 ? ('d:'.$dstId) : ('ext:'.strtolower($dstHost));
            if ($dstKey === 'd:'.$srcId) {
                continue;
            }
            $portId = (int) ($l['local_port_id'] ?? 0);
            $rawPort = strtolower(trim((string) (($l['local_ifName'] ?? '') ?: ($l['local_ifDescr'] ?? ''))));
            $portKey = $srcId.':'.($portId > 0 ? ('p'.$portId) : $rawPort);
            $byPort[$portKey]['src_id'] = $srcId;
            $byPort[$portKey]['remotes'][$dstKey] = true;
            $byPort[$portKey]['rows'][] = [
                'idx' => $idx,
                'dst_key' => $dstKey,
                'dst_id' => $dstId,
                'proto' => strtoupper((string) ($l['protocol'] ?? 'LLDP')),
            ];
        }

        $floodedPorts = [];
        $cleanDevices = [];
        foreach ($byPort as $portKey => $info) {
            $remoteCount = count($info['remotes']);
            if ($remoteCount >= 3) {
                $floodedPorts[$portKey] = true;
            } else {
                $cleanDevices['d:'.$info['src_id']] = true;
                foreach (array_keys($info['remotes']) as $rk) {
                    $cleanDevices[$rk] = true;
                }
            }
        }

        if ($floodedPorts === []) {
            return [];
        }

        $suppressed = [];
        foreach (array_keys($floodedPorts) as $portKey) {
            $info = $byPort[$portKey];
            $srcKey = 'd:'.$info['src_id'];
            $keepIdx = null;
            // If this local device has ZERO clean non-flooded cables, keep 1 best anchor link to a monitored infrastructure peer
            if (! isset($cleanDevices[$srcKey])) {
                $leafTypes = ['wireless', 'server', 'storage', 'printer', 'power'];
                foreach ($info['rows'] as $row) {
                    if (isset($siteNodes[$row['dst_key']])) {
                        $candRole = self::classifyRole($siteNodes[$row['dst_key']], 1);
                        if (! in_array($candRole, $leafTypes, true)) {
                            $keepIdx = $row['idx'];
                            break;
                        }
                    }
                }
                if ($keepIdx === null) {
                    foreach ($info['rows'] as $row) {
                        if (isset($siteNodes[$row['dst_key']])) {
                            $keepIdx = $row['idx'];
                            break;
                        }
                    }
                }
                if ($keepIdx === null) {
                    foreach ($info['rows'] as $row) {
                        if ($row['dst_id'] > 0) {
                            $keepIdx = $row['idx'];
                            break;
                        }
                    }
                }
            }
            foreach ($info['rows'] as $row) {
                if ($keepIdx !== null && $row['idx'] === $keepIdx) {
                    continue;
                }
                $suppressed[$row['idx']] = true;
            }
        }

        return $suppressed;
    }

    private static function isVirtualInterfaceName(string $port): bool
    {
        $p = trim($port);

        return $p !== '' && preg_match('/^(vrrp|vxlan|vlan|wg\d*|wireguard|bridge|lo\d*|loopback|tun\d*|gre\d*|ipip|eoip)/i', $p) === 1;
    }

    /**
     * Global 2D bounding-box collision resolver for near-device port labels.
     * Prevents port tags from overlapping device icons/hostnames, swimlane titles, midpoint pills, or each other.
     *
     * @param array<int, array<string, mixed>> $edges
     * @param array<string, array<string, mixed>> $nodes
     * @param array<int, array<string, mixed>> $swimlanes
     */
    private static function resolvePortLabelCollisions(array &$edges, array $nodes, int $svgW, int $svgH, array $swimlanes = []): void
    {
        $boxes = [];

        // 1. Register fixed obstacle boxes for every device node (circularImage icon + hostname label below) and swimlane title
        foreach ($nodes as $n) {
            $cx = (int) ($n['cx'] ?? 0);
            $y = (int) ($n['y'] ?? 0);
            $h = (int) ($n['h'] ?? 54);
            $boxes[] = [$cx - 58, $y - 4, $cx + 58, $y + $h + 24];
        }
        foreach ($swimlanes as $sl) {
            $sx = (int) ($sl['x'] ?? 28);
            $sy = (int) ($sl['y'] ?? 86);
            $slTxt = (string) ($sl['label'] ?? '');
            $slW = (int) ceil(mb_strlen($slTxt) * 8.2) + 24;
            $boxes[] = [$sx + 8, $sy + 4, $sx + 16 + $slW, $sy + 28];
        }

        // 2. Register obstacle boxes for edge midpoint speed/DOWN pills AND LibreNMS native showpct % segment labels
        foreach ($edges as $e) {
            $lbl = trim((string) ($e['label'] ?? ''));
            if ($lbl !== '') {
                $lx = (int) ($e['label_x'] ?? ($e['mx'] ?? 0));
                $ly = (int) ($e['label_y'] ?? ($e['my'] ?? 0));
                $halfW = (int) ceil(max(54, min(132, mb_strlen($lbl) * 6.6 + 18)) / 2) + 2;
                $boxes[] = [$lx - $halfW, $ly - 12, $lx + $halfW, $ly + 12];
            }

            // Reserve space for LibreNMS Custom Map live `showpct` ("xx.x%") half-edge labels so port tags never touch them
            if (($e['status'] ?? 'up') !== 'down') {
                $sx = (int) ($e['x1'] ?? 0);
                $sy = (int) ($e['y1'] ?? 0);
                $tx = (int) ($e['x2'] ?? 0);
                $ty = (int) ($e['y2'] ?? 0);
                $mx = (int) ($e['via_mx'] ?? ($e['mx'] ?? 0));
                $my = (int) ($e['via_my'] ?? ($e['my'] ?? 0));
                $wp = is_array($e['waypoints'] ?? null) ? $e['waypoints'] : null;

                $pctCenters = [];
                if ($wp !== null && ! empty($wp['from'][0])) {
                    $f0 = $wp['from'][0];
                    $pctCenters[] = [(int) round(($sx + (int) $f0[0]) / 2), (int) round(($sy + (int) $f0[1]) / 2)];
                    if (! empty($wp['from'][1])) {
                        $f1 = $wp['from'][1];
                        $pctCenters[] = [(int) round(((int) $f0[0] + (int) $f1[0]) / 2), (int) round(((int) $f0[1] + (int) $f1[1]) / 2)];
                    }
                } else {
                    $pctCenters[] = [(int) round(($sx + $mx) / 2), (int) round(($sy + $my) / 2)];
                }

                if ($wp !== null && ! empty($wp['to'][0])) {
                    $t0 = $wp['to'][0];
                    $pctCenters[] = [(int) round(($tx + (int) $t0[0]) / 2), (int) round(($ty + (int) $t0[1]) / 2)];
                    if (! empty($wp['to'][1])) {
                        $t1 = $wp['to'][1];
                        $pctCenters[] = [(int) round(((int) $t0[0] + (int) $t1[0]) / 2), (int) round(((int) $t0[1] + (int) $t1[1]) / 2)];
                    }
                } else {
                    $pctCenters[] = [(int) round(($tx + $mx) / 2), (int) round(($ty + $my) / 2)];
                }

                foreach ($pctCenters as [$px, $py]) {
                    $boxes[] = [$px - 24, $py - 11, $px + 24, $py + 11];
                }
            }
        }

        $overlapsAny = static function (int $x, int $y, int $halfW, int $halfH) use (&$boxes): bool {
            $x1 = $x - $halfW;
            $y1 = $y - $halfH;
            $x2 = $x + $halfW;
            $y2 = $y + $halfH;
            foreach ($boxes as [$bx1, $by1, $bx2, $by2]) {
                if ($x1 < $bx2 && $x2 > $bx1 && $y1 < $by2 && $y2 > $by1) {
                    return true;
                }
            }

            return false;
        };

        // Build distance-sorted 2D spiral of candidate offsets so even heavy 24-port core switch fan-outs find a clean slot
        $offsets = [];
        foreach ([0, -20, 20, -40, 40, -60, 60, -80, 80] as $dy) {
            foreach ([0, 40, -40, 80, -80, 120, -120, 160, -160, 200, -200] as $dx) {
                $offsets[] = [$dx, $dy, ($dx * $dx) + (($dy * 2) * ($dy * 2))];
            }
        }
        usort($offsets, static fn (array $a, array $b): int => $a[2] <=> $b[2]);

        $seenIdentical = [];
        foreach ($edges as &$e) {
            foreach ([['source', 'source_port_label', 'source_port_pos'], ['target', 'target_port_label', 'target_port_pos']] as [$nodeField, $lblField, $posField]) {
                $txt = trim((string) ($e[$lblField] ?? ''));
                $pos = $e[$posField] ?? null;
                if ($txt === '' || ! is_array($pos)) {
                    continue;
                }

                $baseX = (int) ($pos['x'] ?? 0);
                $baseY = (int) ($pos['y'] ?? 0);
                $halfW = (int) ceil(max(34, min(92, mb_strlen($txt) * 5.8 + 12)) / 2) + 2;
                $halfH = 9;

                // If an identical `(node, port)` label was already placed right here (e.g. shared port fan-out), skip duplicate clutter
                $nodeKey = (string) ($e[$nodeField] ?? '');
                $dupKey = $nodeKey.'|'.strtolower($txt);
                if (isset($seenIdentical[$dupKey])) {
                    $alreadyClose = false;
                    foreach ($seenIdentical[$dupKey] as [$px, $py]) {
                        if (abs($px - $baseX) < 42 && abs($py - $baseY) < 26) {
                            $alreadyClose = true;
                            break;
                        }
                    }
                    if ($alreadyClose) {
                        $e[$posField] = null;
                        continue;
                    }
                }

                $targetNodeY = ($posField === 'target_port_pos' && isset($nodes[$nodeKey]))
                    ? (int) ($nodes[$nodeKey]['y'] ?? 0)
                    : null;

                $chosenX = $baseX;
                $chosenY = $baseY;
                $placed = false;
                foreach ($offsets as [$dx, $dy]) {
                    $cx = max(36 + $halfW, min($svgW - 36 - $halfW, $baseX + $dx));
                    $cy = max(104, min($svgH - 68, $baseY + $dy));
                    // Keep target port tags anchored near the top of their target node when possible
                    if ($targetNodeY !== null && abs($cy - $targetNodeY) >= 34 && ($dx !== 0 || $dy !== 0)) {
                        continue;
                    }
                    if (! $overlapsAny($cx, $cy, $halfW, $halfH)) {
                        $chosenX = $cx;
                        $chosenY = $cy;
                        $placed = true;
                        break;
                    }
                }
                if (! $placed) {
                    foreach ($offsets as [$dx, $dy]) {
                        $cx = max(36 + $halfW, min($svgW - 36 - $halfW, $baseX + $dx));
                        $cy = max(104, min($svgH - 68, $baseY + $dy));
                        if (! $overlapsAny($cx, $cy, $halfW, $halfH)) {
                            $chosenX = $cx;
                            $chosenY = $cy;
                            $placed = true;
                            break;
                        }
                    }
                }

                $e[$posField] = ['x' => $chosenX, 'y' => $chosenY];
                $boxes[] = [$chosenX - $halfW, $chosenY - $halfH, $chosenX + $halfW, $chosenY + $halfH];
                $seenIdentical[$dupKey][] = [$chosenX, $chosenY];
            }
        }
        unset($e);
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

        // Strip MikroTik bridge wrapper prefix (e.g. "bridge-vxlan-1000/ether2" -> "ether2", "bridge/vxlan2" -> "vxlan2")
        if (preg_match('/^(?:[\w-]*bridge[\w-]*)\/(.+)$/i', $p, $m) === 1) {
            $p = trim($m[1]);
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
        // Keep long Linux predictable NIC labels compact (e.g. "enp2s0f0np0 +3" instead of 28-char "enp2s0f0np0,enp2s0f1np1 +2")
        if (mb_strlen($clean[0].','.$clean[1]) > 16) {
            return $clean[0].' +'.($count - 1);
        }

        return $clean[0].','.$clean[1].' +'.($count - 2);
    }
}

<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services;

/**
 * Topology Evidence Layers Engine.
 *
 * Allows engineers to toggle and combine 8 independent evidence & operational layers on top of
 * any site topology graph using a consistent visual language:
 *  - Solid line   -> confirmed discovery (LLDP/CDP)
 *  - Dashed line  -> inferred connection (FDB/ARP)
 *  - Dotted line  -> documented relationship without current discovery (Nautobot cable / curated map)
 *  - Red          -> confirmed operational problem (down link / critical device / incident-affected)
 *  - Orange       -> degraded (errors / high utilization / redundancy SPOF)
 *  - Grey         -> unknown (unknown state / unmonitored)
 *  - Blue         -> selected investigation path / recently changed highlight
 */
final class TopologyEvidenceLayerService
{
    /** @var array<string, array{label:string, description:string, default_on:bool}> */
    public const LAYERS = [
        'physical' => [
            'label' => 'Physical',
            'description' => 'Nautobot cables and patch panels',
            'default_on' => false,
        ],
        'discovered' => [
            'label' => 'Discovered',
            'description' => 'LLDP/CDP relationships',
            'default_on' => true,
        ],
        'inferred' => [
            'label' => 'Inferred',
            'description' => 'FDB/ARP relationships',
            'default_on' => true,
        ],
        'logical' => [
            'label' => 'Logical',
            'description' => 'VLANs, LAGs and Layer 3 relationships',
            'default_on' => false,
        ],
        'operational' => [
            'label' => 'Operational',
            'description' => 'Link status, errors and utilization',
            'default_on' => true,
        ],
        'resilience' => [
            'label' => 'Resilience',
            'description' => 'Redundant paths and failure domains',
            'default_on' => false,
        ],
        'incident' => [
            'label' => 'Incident',
            'description' => 'Affected infrastructure',
            'default_on' => false,
        ],
        'change' => [
            'label' => 'Change',
            'description' => 'Recently modified devices',
            'default_on' => false,
        ],
    ];

    /** Consistent visual language palette */
    public const COLOR_OK = '#16a34a';
    public const COLOR_RED = '#ef4444';
    public const COLOR_ORANGE = '#f97316';
    public const COLOR_GREY = '#94a3b8';
    public const COLOR_BLUE = '#3b82f6';

    public const DASH_SOLID = '';
    public const DASH_DASHED = '5,4';
    public const DASH_DOTTED = '2,4';

    /** @return array<int, string> */
    public static function defaultLayers(): array
    {
        $out = [];
        foreach (self::LAYERS as $key => $meta) {
            if ($meta['default_on']) {
                $out[] = $key;
            }
        }

        return $out;
    }

    /**
     * Normalize requested layer keys against the supported 8-layer catalog.
     *
     * @param array<int, string> $requested
     * @return array<int, string>
     */
    public static function normalizeLayers(array $requested): array
    {
        $clean = [];
        foreach ($requested as $l) {
            $k = strtolower(trim((string) $l));
            if ($k !== '' && isset(self::LAYERS[$k]) && ! in_array($k, $clean, true)) {
                $clean[] = $k;
            }
        }

        return $clean !== [] ? $clean : self::defaultLayers();
    }

    /**
     * Apply the selected combination of evidence layers to a topology graph (pure & unit-testable).
     *
     * @param array<string, mixed> $graph SiteLldpTopologyService graph (`nodes`, `edges`, ...)
     * @param array<int, string> $activeLayers Selected layers from self::LAYERS
     * @param array{
     *   physical_links?: array<int, array{source:string, target:string, label?:string, cable_id?:string}>,
     *   incident_device_ids?: array<int, int>,
     *   changed_device_ids?: array<int, int>,
     *   selected_path_nodes?: array<int, string>,
     *   selected_path_edges?: array<int, string>
     * } $overlayContext
     * @return array<string, mixed>
     */
    public static function applyLayers(array $graph, array $activeLayers, array $overlayContext = []): array
    {
        $layers = self::normalizeLayers($activeLayers);
        $layerSet = array_fill_keys($layers, true);

        $nodes = array_values((array) ($graph['nodes'] ?? []));
        $edges = array_values((array) ($graph['edges'] ?? []));

        $nodeById = [];
        foreach ($nodes as $n) {
            $nodeById[(string) ($n['id'] ?? '')] = $n;
        }

        $incidentDevSet = array_fill_keys(array_map('intval', (array) ($overlayContext['incident_device_ids'] ?? [])), true);
        $changedDevSet = array_fill_keys(array_map('intval', (array) ($overlayContext['changed_device_ids'] ?? [])), true);
        $selectedNodeSet = array_fill_keys(array_map('strval', (array) ($overlayContext['selected_path_nodes'] ?? [])), true);
        $selectedEdgeSet = array_fill_keys(array_map('strval', (array) ($overlayContext['selected_path_edges'] ?? [])), true);

        // Compute graph bridge / cut-edge set for the `resilience` layer (Tarjan bridge detection)
        $bridgeEdgeIndices = self::findBridgeEdges($nodes, $edges);

        // Index existing discovered/inferred pairs so documented-only physical cables never duplicate active links
        $existingPairKeys = [];
        $styledEdges = [];
        $layerCounts = array_fill_keys(array_keys(self::LAYERS), 0);

        foreach ($edges as $idx => $e) {
            $u = (string) ($e['source'] ?? '');
            $v = (string) ($e['target'] ?? '');
            $pairKey = strcmp($u, $v) <= 0 ? ($u.'|'.$v) : ($v.'|'.$u);
            $existingPairKeys[$pairKey] = true;

            $isInferred = ! empty($e['inferred']);
            $isLogical = ! empty($e['lag_logical']) || ((int) ($e['link_count'] ?? 1) > 1) || ((int) ($e['lag_member_count'] ?? 1) > 1);
            $isDocumentedOnly = ! empty($e['documented_only']);

            $evidenceKind = $isDocumentedOnly ? 'physical' : ($isInferred ? 'inferred' : 'discovered');
            $layerCounts[$evidenceKind]++;
            if ($isLogical) {
                $layerCounts['logical']++;
            }

            // Visibility check: an edge is visible if its primary evidence layer is active,
            // OR if logical layer is active and the edge is a LAG/logical bundle.
            $anyLinkLayerSelected = isset($layerSet['discovered']) || isset($layerSet['inferred']) || isset($layerSet['physical']) || isset($layerSet['logical']);
            $visible = ! $anyLinkLayerSelected
                || isset($layerSet[$evidenceKind])
                || ($isLogical && isset($layerSet['logical']));

            // Consistent stroke dash pattern: Solid = discovered, Dashed = inferred, Dotted = documented-only
            $strokeDash = match ($evidenceKind) {
                'inferred' => self::DASH_DASHED,
                'physical' => self::DASH_DOTTED,
                default => self::DASH_SOLID,
            };

            $status = strtolower((string) ($e['status'] ?? 'up'));
            $utilPct = (float) ($e['util_pct'] ?? 0);
            $errors = (int) ($e['errors'] ?? 0);
            $isBridge = isset($bridgeEdgeIndices[$idx]);

            $uDevId = (int) ($nodeById[$u]['device_id'] ?? 0);
            $vDevId = (int) ($nodeById[$v]['device_id'] ?? 0);
            $onIncident = ($uDevId > 0 && isset($incidentDevSet[$uDevId])) || ($vDevId > 0 && isset($incidentDevSet[$vDevId])) || $status === 'down';
            $onSelectedPath = isset($selectedEdgeSet[$pairKey]) || (isset($selectedNodeSet[$u]) && isset($selectedNodeSet[$v]));

            if ($isBridge) {
                $layerCounts['resilience']++;
            }
            if ($onIncident) {
                $layerCounts['incident']++;
            }
            if ($status !== 'up' || $errors > 0 || $utilPct >= 75.0) {
                $layerCounts['operational']++;
            }

            // Determine color by consistent visual language priority
            $strokeColor = self::COLOR_GREY;
            $tags = [$evidenceKind];
            if ($isLogical) {
                $tags[] = 'logical';
            }

            if ($onSelectedPath) {
                $strokeColor = self::COLOR_BLUE;
                $tags[] = 'selected_path';
            } elseif (isset($layerSet['incident']) && $onIncident) {
                $strokeColor = self::COLOR_RED;
                $tags[] = 'incident';
            } elseif (isset($layerSet['operational'])) {
                if ($status === 'down') {
                    $strokeColor = self::COLOR_RED;
                } elseif ($status === 'degraded' || $errors > 0 || $utilPct >= 75.0) {
                    $strokeColor = self::COLOR_ORANGE;
                } elseif ($status === 'unknown') {
                    $strokeColor = self::COLOR_GREY;
                } else {
                    $strokeColor = self::COLOR_OK;
                }
            } elseif (isset($layerSet['resilience'])) {
                $strokeColor = $isBridge ? self::COLOR_ORANGE : self::COLOR_OK;
                $tags[] = $isBridge ? 'spof_bridge' : 'redundant_path';
            } else {
                $strokeColor = $evidenceKind === 'physical' ? self::COLOR_GREY : self::COLOR_BLUE;
            }

            if (isset($layerSet['resilience']) && $isBridge && ! in_array('spof_bridge', $tags, true)) {
                $tags[] = 'spof_bridge';
                if ($strokeColor === self::COLOR_OK) {
                    $strokeColor = self::COLOR_ORANGE;
                }
            }

            $e['evidence_kind'] = $evidenceKind;
            $e['is_spof_bridge'] = $isBridge;
            $e['visual_layer'] = [
                'visible' => $visible,
                'stroke_color' => $strokeColor,
                'stroke_dash' => $strokeDash,
                'tags' => $tags,
            ];
            $styledEdges[] = $e;
        }

        // Synthesize documented-only Physical (Nautobot cable / curated map) links without current live discovery
        foreach ((array) ($overlayContext['physical_links'] ?? []) as $pl) {
            $u = (string) ($pl['source'] ?? '');
            $v = (string) ($pl['target'] ?? '');
            if ($u === '' || $v === '' || $u === $v || ! isset($nodeById[$u], $nodeById[$v])) {
                continue;
            }
            $pairKey = strcmp($u, $v) <= 0 ? ($u.'|'.$v) : ($v.'|'.$u);
            if (isset($existingPairKeys[$pairKey])) {
                continue; // Already confirmed by live discovery
            }
            $existingPairKeys[$pairKey] = true;
            $layerCounts['physical']++;

            $n1 = $nodeById[$u];
            $n2 = $nodeById[$v];
            $x1 = (int) ($n1['cx'] ?? 0);
            $y1 = (int) ($n1['cy'] ?? 0);
            $x2 = (int) ($n2['cx'] ?? 0);
            $y2 = (int) ($n2['cy'] ?? 0);

            $styledEdges[] = [
                'source' => $u,
                'target' => $v,
                'x1' => $x1,
                'y1' => $y1,
                'x2' => $x2,
                'y2' => $y2,
                'mx' => (int) round(($x1 + $x2) / 2),
                'my' => (int) round(($y1 + $y2) / 2),
                'label_x' => (int) round(($x1 + $x2) / 2),
                'label_y' => (int) round(($y1 + $y2) / 2),
                'svg_path' => sprintf('M %d %d L %d %d', $x1, $y1, $x2, $y2),
                'link_count' => 1,
                'label' => trim((string) ($pl['label'] ?? 'Cable')),
                'tooltip' => 'Documented physical cable without current LLDP/CDP discovery'.(! empty($pl['cable_id']) ? ' (#'.$pl['cable_id'].')' : ''),
                'status' => 'unknown',
                'documented_only' => true,
                'inferred' => false,
                'evidence_kind' => 'physical',
                'is_spof_bridge' => false,
                'visual_layer' => [
                    'visible' => isset($layerSet['physical']),
                    'stroke_color' => self::COLOR_GREY,
                    'stroke_dash' => self::DASH_DOTTED,
                    'tags' => ['physical', 'documented_without_discovery'],
                ],
            ];
        }

        // Annotate nodes for incident / change / resilience / selected path layers
        $styledNodes = [];
        foreach ($nodes as $n) {
            $nid = (string) ($n['id'] ?? '');
            $devId = (int) ($n['device_id'] ?? 0);
            $nStatus = strtolower((string) ($n['status'] ?? 'healthy'));
            $inIncident = ($devId > 0 && isset($incidentDevSet[$devId])) || $nStatus === 'critical';
            $recentlyChanged = $devId > 0 && isset($changedDevSet[$devId]);
            $inPath = isset($selectedNodeSet[$nid]);

            if ($recentlyChanged) {
                $layerCounts['change']++;
            }

            $ringColor = null;
            $badges = [];
            if ($inPath) {
                $ringColor = self::COLOR_BLUE;
                $badges[] = 'PATH';
            } elseif (isset($layerSet['incident']) && $inIncident) {
                $ringColor = self::COLOR_RED;
                $badges[] = 'INCIDENT';
            } elseif (isset($layerSet['change']) && $recentlyChanged) {
                $ringColor = self::COLOR_BLUE;
                $badges[] = 'CHANGED';
            } elseif (isset($layerSet['operational'])) {
                if ($nStatus === 'critical') {
                    $ringColor = self::COLOR_RED;
                } elseif ($nStatus === 'degraded') {
                    $ringColor = self::COLOR_ORANGE;
                } elseif (in_array($nStatus, ['unknown', 'external'], true)) {
                    $ringColor = self::COLOR_GREY;
                }
            }

            $n['visual_layer'] = [
                'ring_color' => $ringColor,
                'badges' => $badges,
                'in_incident' => $inIncident,
                'recently_changed' => $recentlyChanged,
                'in_selected_path' => $inPath,
            ];
            $styledNodes[] = $n;
        }

        $graph['nodes'] = $styledNodes;
        $graph['edges'] = $styledEdges;
        $graph['active_layers'] = $layers;
        $graph['layer_counts'] = $layerCounts;
        $graph['visual_legend'] = [
            ['style' => 'solid', 'color' => self::COLOR_OK, 'label' => 'Confirmed discovery (LLDP/CDP)'],
            ['style' => 'dashed', 'color' => self::COLOR_OK, 'label' => 'Inferred connection (FDB/ARP)'],
            ['style' => 'dotted', 'color' => self::COLOR_GREY, 'label' => 'Documented without live discovery'],
            ['style' => 'solid', 'color' => self::COLOR_RED, 'label' => 'Confirmed operational problem'],
            ['style' => 'solid', 'color' => self::COLOR_ORANGE, 'label' => 'Degraded / SPOF bridge'],
            ['style' => 'solid', 'color' => self::COLOR_GREY, 'label' => 'Unknown state'],
            ['style' => 'solid', 'color' => self::COLOR_BLUE, 'label' => 'Selected path / recent change'],
        ];

        return $graph;
    }

    /**
     * Find bridge (cut) edge indices in the undirected graph using Tarjan's DFS algorithm.
     * Any parallel multi-cable pair (`link_count > 1` or >= 2 edges between same endpoints)
     * is automatically non-bridge (redundant!).
     *
     * @param array<int, array<string, mixed>> $nodes
     * @param array<int, array<string, mixed>> $edges
     * @return array<int, bool> Map of edge index => true when single-point-of-failure bridge
     */
    public static function findBridgeEdges(array $nodes, array $edges): array
    {
        $adj = [];
        $pairMultiplicity = [];
        foreach ($edges as $idx => $e) {
            if (($e['status'] ?? 'up') === 'down') {
                continue;
            }
            $u = (string) ($e['source'] ?? '');
            $v = (string) ($e['target'] ?? '');
            if ($u === '' || $v === '' || $u === $v) {
                continue;
            }
            $pk = strcmp($u, $v) <= 0 ? ($u.'|'.$v) : ($v.'|'.$u);
            $mult = max(1, (int) ($e['link_count'] ?? 1));
            $pairMultiplicity[$pk] = ($pairMultiplicity[$pk] ?? 0) + $mult;
            $adj[$u][] = ['to' => $v, 'idx' => $idx, 'pk' => $pk];
            $adj[$v][] = ['to' => $u, 'idx' => $idx, 'pk' => $pk];
        }

        $disc = [];
        $low = [];
        $timer = 0;
        $bridges = [];

        $dfs = static function (string $u, ?int $parentEdgeIdx) use (&$dfs, &$adj, &$disc, &$low, &$timer, &$bridges, $pairMultiplicity): void {
            $disc[$u] = $low[$u] = ++$timer;
            foreach ($adj[$u] ?? [] as $edge) {
                $v = $edge['to'];
                $eIdx = $edge['idx'];
                if ($eIdx === $parentEdgeIdx) {
                    continue;
                }
                if (! isset($disc[$v])) {
                    $dfs($v, $eIdx);
                    $low[$u] = min($low[$u], $low[$v]);
                    if ($low[$v] > $disc[$u] && ($pairMultiplicity[$edge['pk']] ?? 1) === 1) {
                        $bridges[$eIdx] = true;
                    }
                } else {
                    $low[$u] = min($low[$u], $disc[$v]);
                }
            }
        };

        foreach ($nodes as $n) {
            $id = (string) ($n['id'] ?? '');
            if ($id !== '' && ! isset($disc[$id]) && isset($adj[$id])) {
                $dfs($id, null);
            }
        }

        return $bridges;
    }
}

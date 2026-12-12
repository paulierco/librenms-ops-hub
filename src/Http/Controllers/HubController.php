<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use LibreNMS\Plugins\OpsHub\Services\AccessGuard;
use LibreNMS\Plugins\OpsHub\Services\Adapters\PluginDiscovery;
use LibreNMS\Plugins\OpsHub\Services\AiInvestigationBridgeService;
use LibreNMS\Plugins\OpsHub\Services\DeviceContextBuilder;
use LibreNMS\Plugins\OpsHub\Services\IncidentHandoverService;
use LibreNMS\Plugins\OpsHub\Services\IntegrationHealthService;
use LibreNMS\Plugins\OpsHub\Services\LanOperationsService;
use LibreNMS\Plugins\OpsHub\Services\NautobotSiteMetadataService;
use LibreNMS\Plugins\OpsHub\Services\PerformanceMonitorService;
use LibreNMS\Plugins\OpsHub\Services\SiteAggregatorService;
use LibreNMS\Plugins\OpsHub\Services\ToolCatalogStore;
use Throwable;

final class HubController extends Controller
{
    public function index(
        Request $request,
        SiteAggregatorService $sitesService,
        IntegrationHealthService $healthService,
        IncidentHandoverService $incidentService,
        LanOperationsService $lanService,
        ToolCatalogStore $toolStore,
        PluginDiscovery $discovery,
        NautobotSiteMetadataService $metadataService,
        AiInvestigationBridgeService $aiBridge,
    ): View {
        $reqStart = microtime(true);
        $user = $request->user();
        $userId = (int) ($user?->user_id ?? $user?->id ?? 0);
        $scope = AccessGuard::scopeFor($user);
        $allowedLocs = $scope->locationIds;
        $allowedDevs = $scope->deviceIds;

        $sites = $metadataService->enrichSites($sitesService->listSites($user));
        $health = $healthService->getHealth(false);
        $incidents = $incidentService->getCorrelatedIncidents($allowedLocs, $allowedDevs, 1, 15);
        $lanHealth = $lanService->getLanHealth($allowedLocs, false, $allowedDevs);
        $globalTools = $toolStore->listGlobalTools($user);
        $userPrefs = $toolStore->getUserPreferences($userId);
        $plugins = $discovery->discover();
        $handoverNotes = $incidentService->listHandoverNotes(true, $allowedLocs);
        $recentInvestigations = $aiBridge->listRecent(8, $scope);
        $recentChanges = $this->loadRecentGlobalChanges($allowedLocs, $allowedDevs, 10);
        $activeMaintenance = $incidentService->getActiveMaintenanceWindows();

        $toolProbeStatus = [];
        $pluginHealthStatus = [];
        foreach ($health['items'] as $h) {
            $k = (string) ($h['key'] ?? '');
            if (str_starts_with($k, 'tool:')) {
                $toolProbeStatus[substr($k, 5)] = $h;
            } else {
                $pluginHealthStatus[$k] = $h;
            }
        }

        // Exact reconciled fleet counters (splitting operational health, monitoring coverage & unmonitored sites)
        $fleet = [
            'sites_total' => count($sites),
            'sites_healthy' => 0,
            'sites_degraded' => 0,
            'sites_critical' => 0,
            'sites_unknown' => 0,
            'sites_unmonitored' => 0,
            'sites_affected' => 0,
            'devices_total' => 0,
            'devices_monitored' => 0,
            'devices_online' => 0,
            'devices_down' => 0,
            'devices_disabled' => 0,
            'devices_ignored' => 0,
            'online_pct' => 100.0,
            'coverage_pct' => 100.0,
            'alerts_active' => 0,
            'alerts_critical' => 0,
        ];

        $affectedSites = [];
        $oldestRefreshTs = null;
        foreach ($sites as $s) {
            $st = (string) ($s['status'] ?? 'healthy');
            if ($st === 'critical') {
                $fleet['sites_critical']++;
                $fleet['sites_affected']++;
            } elseif ($st === 'degraded') {
                $fleet['sites_degraded']++;
                $fleet['sites_affected']++;
            } elseif ($st === 'unknown') {
                $fleet['sites_unknown']++;
                $fleet['sites_affected']++;
            } elseif ($st === 'unmonitored') {
                $fleet['sites_unmonitored']++;
            } else {
                $fleet['sites_healthy']++;
            }

            if (! empty($s['refreshed_at'])) {
                $rts = strtotime((string) $s['refreshed_at']);
                if ($rts !== false && ($oldestRefreshTs === null || $rts < $oldestRefreshTs)) {
                    $oldestRefreshTs = $rts;
                }
            }

            $total = (int) ($s['devices_total'] ?? 0);
            $online = (int) ($s['devices_online'] ?? 0);
            $down = (int) ($s['devices_down'] ?? 0);
            $monitored = (int) ($s['devices_monitored'] ?? ($online + $down));
            $disabled = (int) ($s['devices_disabled'] ?? max(0, $total - $monitored));
            $ignored = (int) ($s['devices_ignored'] ?? 0);

            $fleet['devices_total'] += $total;
            $fleet['devices_monitored'] += $monitored;
            $fleet['devices_online'] += $online;
            $fleet['devices_down'] += $down;
            $fleet['devices_disabled'] += $disabled;
            $fleet['devices_ignored'] += $ignored;
            $fleet['alerts_active'] += (int) ($s['alerts_active'] ?? 0);
            $fleet['alerts_critical'] += (int) ($s['alerts_critical'] ?? 0);

            if (in_array($st, ['critical', 'degraded', 'unknown'], true) || (int) ($s['alerts_active'] ?? 0) > 0 || $down > 0) {
                $affectedSites[] = $s;
            }
        }

        if ($fleet['devices_monitored'] > 0) {
            $fleet['online_pct'] = round(($fleet['devices_online'] / $fleet['devices_monitored']) * 100, 1);
        }
        if ($fleet['devices_total'] > 0) {
            $fleet['coverage_pct'] = round(($fleet['devices_monitored'] / $fleet['devices_total']) * 100, 1);
        }

        $dataAgeHuman = $oldestRefreshTs !== null
            ? IncidentHandoverService::formatDuration(max(0, (int) floor((time() - $oldestRefreshTs) / 60)))
            : 'just now';

        $categories = array_values(array_unique(array_merge(
            array_map(static fn (array $t): string => (string) ($t['category'] ?? 'General'), $globalTools),
            $userPrefs['bookmarks'] !== [] ? ['Personal'] : []
        )));

        $nocModel = SiteAggregatorService::buildNocDashboardModel(
            (string) $request->query('view', 'noc'),
            $fleet,
            $sites,
            $incidents,
            $lanHealth,
            $recentInvestigations,
        );

        PerformanceMonitorService::record(
            'overview_load',
            (int) round((microtime(true) - $reqStart) * 1000),
            $fleet['sites_total'].' sites'
        );

        return view('ops-hub::hub.index', [
            'activeTab' => 'hub',
            'activeView' => $nocModel['active_view'],
            'nocModel' => $nocModel,
            'isAdmin' => AccessGuard::isAdmin($user),
            'fleet' => $fleet,
            'allSites' => $sites,
            'affectedSites' => array_slice($affectedSites, 0, 12),
            'healthySitesPreview' => array_slice(array_values(array_filter($sites, static fn (array $s): bool => ($s['status'] ?? 'healthy') === 'healthy')), 0, 12),
            'incidents' => $incidents,
            'lanHealth' => $lanHealth,
            'health' => $health,
            'plugins' => $plugins,
            'pluginHealthStatus' => $pluginHealthStatus,
            'globalTools' => $globalTools,
            'toolProbeStatus' => $toolProbeStatus,
            'userPrefs' => $userPrefs,
            'categories' => $categories,
            'handoverNotes' => array_slice($handoverNotes, 0, 8),
            'recentChanges' => $recentChanges,
            'recentInvestigations' => $recentInvestigations,
            'activeMaintenance' => array_slice($activeMaintenance, 0, 5),
            'updatedAt' => gmdate('H:i:s').' UTC',
            'dataAgeHuman' => $dataAgeHuman,
        ]);
    }

    /**
     * Load recent configuration / system change events across authorized locations & devices for the
     * NOC Operations secondary panel and Engineering Workspace.
     *
     * @param array<int, int>|null $allowedLocs
     * @param array<int, int>|null $allowedDevs
     * @return array<int, array<string, mixed>>
     */
    private function loadRecentGlobalChanges(?array $allowedLocs, ?array $allowedDevs, int $limit = 10): array
    {
        if ($allowedLocs === [] || $allowedDevs === []) {
            return [];
        }

        try {
            $since = gmdate('Y-m-d H:i:s', time() - 86400 * 7);
            $q = DB::table('eventlog as e')
                ->leftJoin('devices as d', 'd.device_id', '=', 'e.device_id')
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->where('e.datetime', '>=', $since)
                ->whereIn('e.type', ['system', 'semaphore', 'nautobot', 'webssh', 'oxidized', 'os'])
                ->orderByDesc('e.datetime')
                ->limit($limit);

            if ($allowedLocs !== null) {
                $q->whereIn('d.location_id', $allowedLocs);
            }
            if ($allowedDevs !== null) {
                $q->whereIn('e.device_id', $allowedDevs);
            }

            return $q->get(['e.datetime', 'e.type', 'e.device_id', 'e.username', 'e.message', 'd.hostname', 'd.location_id', 'l.location as site_name'])
                ->map(static fn ($r): array => [
                    'datetime' => (string) ($r->datetime ?? ''),
                    'type' => (string) ($r->type ?? 'system'),
                    'device_id' => $r->device_id !== null ? (int) $r->device_id : null,
                    'hostname' => (string) ($r->hostname ?? 'System'),
                    'location_id' => $r->location_id !== null ? (int) $r->location_id : null,
                    'site_name' => (string) ($r->site_name ?? ''),
                    'username' => (string) ($r->username ?? ''),
                    'message' => mb_substr((string) ($r->message ?? ''), 0, 140),
                ])
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * #18 Dedicated 4-Monitor NOC Wallboard Mode (`/plugin/ops-hub/wallboard`).
     * Supports `?monitor=1|2|3|4`, `?rotate=0|15|30|60`, and `?region=...`.
     */
    public function wallboard(
        Request $request,
        SiteAggregatorService $sitesService,
        IntegrationHealthService $healthService,
        IncidentHandoverService $incidentService,
        LanOperationsService $lanService,
    ): View {
        $monitor = (int) $request->query('monitor', 1);
        if ($monitor < 1 || $monitor > 4) {
            $monitor = 1;
        }
        $rotate = max(0, min(600, (int) $request->query('rotate', 0)));
        $region = trim((string) $request->query('region', ''));

        $payload = $this->buildWallboardPayload($request, $sitesService, $healthService, $incidentService, $lanService, $region);

        return view('ops-hub::hub.wallboard', [
            'initialMonitor' => $monitor,
            'initialRotate' => $rotate,
            'initialRegion' => $region,
            'payload' => $payload,
            'dataUrl' => route('ops_hub.wallboard.data'),
            'hubUrl' => route('ops_hub.index'),
        ]);
    }

    /**
     * Lightweight JSON feed for NOC Wallboard refresh without full page reload.
     */
    public function wallboardData(
        Request $request,
        SiteAggregatorService $sitesService,
        IntegrationHealthService $healthService,
        IncidentHandoverService $incidentService,
        LanOperationsService $lanService,
    ): JsonResponse {
        $region = trim((string) $request->query('region', ''));
        $payload = $this->buildWallboardPayload($request, $sitesService, $healthService, $incidentService, $lanService, $region);

        return response()->json($payload);
    }

    /**
     * Build the structured 4-monitor wallboard payload (pure-friendly + backward-compatible keys).
     *
     * @return array<string, mixed>
     */
    private function buildWallboardPayload(
        Request $request,
        SiteAggregatorService $sitesService,
        IntegrationHealthService $healthService,
        IncidentHandoverService $incidentService,
        LanOperationsService $lanService,
        string $regionFilter = '',
    ): array {
        $user = $request->user();
        $allowedLocs = AccessGuard::authorizedLocationIds($user);
        $allowedDevs = AccessGuard::authorizedDeviceIds($user);

        $allSites = $sitesService->listSites($user);
        $regionsMap = [];
        foreach ($allSites as $s) {
            $reg = self::resolveSiteRegion($s);
            if ($reg !== '') {
                $regionsMap[$reg] = true;
            }
        }
        $regions = array_keys($regionsMap);
        sort($regions, SORT_NATURAL | SORT_FLAG_CASE);

        $sites = $regionFilter !== ''
            ? array_values(array_filter(
                $allSites,
                static fn (array $s): bool => strcasecmp(self::resolveSiteRegion($s), $regionFilter) === 0
            ))
            : $allSites;

        $regionSiteNames = [];
        foreach ($sites as $s) {
            $regionSiteNames[strtolower((string) ($s['location_name'] ?? ''))] = true;
        }

        $health = $healthService->getHealth(false);
        $dependencyImpact = IntegrationHealthService::buildDependencyImpactGraph($health['items'] ?? []);
        $incidents = $incidentService->getCorrelatedIncidents($allowedLocs, $allowedDevs, 1, 20);
        $lanHealth = $lanService->getLanHealth($allowedLocs, false, $allowedDevs);

        $affected = 0;
        $critical = 0;
        $degraded = 0;
        $unknown = 0;
        $healthy = 0;
        $online = 0;
        $down = 0;
        $monitored = 0;
        $total = 0;
        $oldestRefreshTs = null;
        $affectedSites = [];

        foreach ($sites as $s) {
            $st = (string) ($s['status'] ?? 'healthy');
            if ($st === 'critical') {
                $critical++;
                $affected++;
            } elseif ($st === 'degraded') {
                $degraded++;
                $affected++;
            } elseif ($st === 'unknown') {
                $unknown++;
                $affected++;
            } elseif ($st === 'healthy') {
                $healthy++;
            }

            if (! empty($s['refreshed_at'])) {
                $rts = strtotime((string) $s['refreshed_at']);
                if ($rts !== false && ($oldestRefreshTs === null || $rts < $oldestRefreshTs)) {
                    $oldestRefreshTs = $rts;
                }
            }

            $on = (int) ($s['devices_online'] ?? 0);
            $dn = (int) ($s['devices_down'] ?? 0);
            $online += $on;
            $down += $dn;
            $monitored += (int) ($s['devices_monitored'] ?? ($on + $dn));
            $total += (int) ($s['devices_total'] ?? ($on + $dn));

            if (in_array($st, ['critical', 'degraded', 'unknown'], true) || $dn > 0 || (int) ($s['alerts_active'] ?? 0) > 0) {
                $affectedSites[] = [
                    'location_id' => (int) ($s['location_id'] ?? 0),
                    'location_name' => (string) ($s['location_name'] ?? 'Unknown'),
                    'region' => self::resolveSiteRegion($s),
                    'status' => $st,
                    'health_score' => isset($s['health_score']) ? (int) $s['health_score'] : null,
                    'devices_online' => $on,
                    'devices_down' => $dn,
                    'alerts_active' => (int) ($s['alerts_active'] ?? 0),
                ];
            }
        }

        usort($affectedSites, static function (array $a, array $b): int {
            $rank = static fn (string $s): int => match ($s) {
                'critical' => 0,
                'degraded' => 1,
                'unknown' => 2,
                default => 3,
            };
            $cmp = $rank($a['status']) <=> $rank($b['status']);

            return $cmp !== 0 ? $cmp : ($b['devices_down'] <=> $a['devices_down']);
        });

        $incidentRows = [];
        foreach ((array) ($incidents['incidents'] ?? []) as $inc) {
            if (! is_array($inc)) {
                continue;
            }
            $siteName = (string) ($inc['site_name'] ?? $inc['location_name'] ?? '');
            if ($regionFilter !== '' && $siteName !== '' && ! isset($regionSiteNames[strtolower($siteName)])) {
                continue;
            }
            $incidentRows[] = [
                'id' => (string) ($inc['fingerprint'] ?? $inc['id'] ?? ''),
                'title' => (string) ($inc['title'] ?? $inc['summary'] ?? 'Incident'),
                'site_name' => $siteName !== '' ? $siteName : 'Fleet',
                'severity' => (string) ($inc['severity'] ?? 'warning'),
                'state' => (string) ($inc['state'] ?? 'new'),
                'owner' => (string) ($inc['owner'] ?? 'Unassigned'),
                'category' => (string) ($inc['category'] ?? 'General'),
                'duration_human' => (string) ($inc['duration_human'] ?? '—'),
                'affected_devices' => (int) ($inc['device_count'] ?? $inc['affected_devices'] ?? 1),
                'alert_count' => (int) ($inc['alert_count'] ?? 1),
            ];
        }

        $maintenanceWindows = [];
        $handoverNotes = [];
        try {
            $maintenanceWindows = array_slice($incidentService->getActiveMaintenanceWindows(), 0, 8);
        } catch (Throwable) {
            // Non-fatal
        }
        try {
            $handoverNotes = array_slice($incidentService->listHandoverNotes(true, $allowedLocs), 0, 8);
        } catch (Throwable) {
            // Non-fatal
        }

        $perfSlos = [];
        try {
            $perfSlos = (new PerformanceMonitorService())->getPerformanceSummary(24);
        } catch (Throwable) {
            // Non-fatal
        }

        $ageSeconds = $oldestRefreshTs !== null ? max(0, time() - $oldestRefreshTs) : 0;
        $ageHuman = $oldestRefreshTs !== null
            ? IncidentHandoverService::formatDuration((int) floor($ageSeconds / 60))
            : 'just now';

        $hs = $health['summary'] ?? [];
        $lanSummary = is_array($lanHealth['summary'] ?? null) ? $lanHealth['summary'] : [];
        $integrationRows = [];
        foreach ((array) ($health['items'] ?? []) as $item) {
            if (! is_array($item)) {
                continue;
            }
            $st = IntegrationHealthService::normalizeStatus((string) ($item['status'] ?? 'unknown'));
            if ($st === 'disabled') {
                continue;
            }
            $integrationRows[] = [
                'key' => (string) ($item['key'] ?? ''),
                'name' => (string) ($item['name'] ?? ''),
                'status' => $st,
                'latency_ms' => isset($item['latency_ms']) ? (int) $item['latency_ms'] : null,
                'summary' => (string) ($item['summary'] ?? ''),
            ];
        }

        return [
            'updated_at' => gmdate('H:i:s').' UTC',
            'updated_at_iso' => gmdate('c'),
            'region' => $regionFilter,
            'regions' => $regions,
            'data_freshness' => [
                'age_seconds' => $ageSeconds,
                'age_human' => $ageHuman,
                'stale' => $ageSeconds > 900,
                'checked_at' => $health['checked_at'] ?? gmdate('c'),
            ],
            // Backward-compatible top-level KPIs
            'sites_total' => count($sites),
            'sites_affected' => $affected,
            'sites_critical' => $critical,
            'sites_degraded' => $degraded,
            'sites_unknown' => $unknown,
            'sites_healthy' => $healthy,
            'devices_online' => $online,
            'devices_down' => $down,
            'devices_monitored' => $monitored,
            'devices_total' => $total,
            'online_pct' => $monitored > 0 ? round(($online / $monitored) * 100, 1) : 100.0,
            'coverage_pct' => $total > 0 ? round(($monitored / $total) * 100, 1) : 100.0,
            'incidents_total' => count($incidentRows),
            'incidents_critical' => (int) ($incidents['critical_count'] ?? 0),
            'lan_findings' => (int) ($lanHealth['operational_total'] ?? 0),
            'integrations_operational' => (int) ($hs['operational'] ?? 0),
            'integrations_active' => (int) ($hs['active_total'] ?? 0),
            'integrations_degraded' => (int) ($hs['degraded'] ?? 0),
            'integrations_down' => (int) ($hs['unavailable'] ?? 0),
            // Dedicated 4-monitor datasets
            'monitor_1' => [
                'title' => 'Global Site Health & Critical Incidents',
                'affected_sites' => array_slice($affectedSites, 0, 12),
                'critical_incidents' => array_slice($incidentRows, 0, 10),
            ],
            'monitor_2' => [
                'title' => 'Active Investigations & Affected Topology',
                'investigations' => array_slice($incidentRows, 0, 12),
                'affected_topology' => [
                    'affected_sites_count' => $affected,
                    'uplinks' => (int) ($lanSummary['uplinks'] ?? $lanHealth['uplinks_count'] ?? 0),
                    'lacp' => (int) ($lanSummary['lacp'] ?? $lanHealth['lacp_count'] ?? 0),
                    'stp' => (int) ($lanSummary['stp'] ?? $lanHealth['stp_count'] ?? 0),
                    'flapping' => (int) ($lanSummary['flapping'] ?? $lanHealth['flapping_count'] ?? 0),
                    'stacks' => (int) ($lanSummary['stacks'] ?? $lanHealth['stacks_count'] ?? 0),
                ],
                'affected_sites' => array_slice($affectedSites, 0, 8),
            ],
            'monitor_3' => [
                'title' => 'Traffic, Capacity & Infrastructure Performance',
                'lan_findings_total' => (int) ($lanHealth['operational_total'] ?? 0),
                'lan_breakdown' => [
                    'uplinks' => (int) ($lanSummary['uplinks'] ?? $lanHealth['uplinks_count'] ?? 0),
                    'lacp' => (int) ($lanSummary['lacp'] ?? $lanHealth['lacp_count'] ?? 0),
                    'stp' => (int) ($lanSummary['stp'] ?? $lanHealth['stp_count'] ?? 0),
                    'flapping' => (int) ($lanSummary['flapping'] ?? $lanHealth['flapping_count'] ?? 0),
                    'stacks' => (int) ($lanSummary['stacks'] ?? $lanHealth['stacks_count'] ?? 0),
                    'backup_coverage_pct' => $lanHealth['backup_coverage_pct'] ?? null,
                ],
                'performance_slos' => array_slice($perfSlos, 0, 6),
            ],
            'monitor_4' => [
                'title' => 'Upcoming Changes & Integration Health',
                'integrations' => $integrationRows,
                'dependency_impact' => [
                    'ops_hub_status' => $dependencyImpact['ops_hub_status'],
                    'ops_hub_label' => $dependencyImpact['ops_hub_label'],
                    'ai_evidence_coverage' => $dependencyImpact['ai_evidence_coverage'],
                    'ai_coverage_label' => $dependencyImpact['ai_coverage_label'],
                    'coverage_pct' => $dependencyImpact['coverage_pct'],
                    'affected_integrations' => $dependencyImpact['affected_integrations'],
                    'trustworthy_dimensions' => $dependencyImpact['trustworthy_dimensions'],
                ],
                'maintenance_windows' => $maintenanceWindows,
                'handover_notes' => $handoverNotes,
            ],
        ];
    }

    /**
     * Derive a region label for regional wallboard filtering.
     *
     * @param array<string, mixed> $site
     */
    public static function resolveSiteRegion(array $site): string
    {
        return IntegrationHealthService::resolveSiteRegion($site);
    }

    /**
     * Contextual Ctrl+K Command Palette:
     * Searches Sites, Devices (hostname/sysName/IP/serial), Interfaces, Tools, Plugins
     * and generates direct contextual Actions (`SSH`, `Graylog`, `Akvorado`, `MTR`, `AI`).
     */
    public function search(
        Request $request,
        SiteAggregatorService $sitesService,
        ToolCatalogStore $toolStore,
        PluginDiscovery $discovery,
    ): JsonResponse {
        $q = strtolower(trim((string) $request->query('q', '')));
        if (mb_strlen($q) < 1) {
            return response()->json(['sites' => [], 'devices' => [], 'actions' => [], 'tools' => [], 'plugins' => []]);
        }

        $user = $request->user();
        $plugins = $discovery->discover();
        $matchedSites = [];
        $actions = [];

        foreach ($sitesService->listSites($user) as $s) {
            if (str_contains(strtolower((string) ($s['location_name'] ?? '')), $q)) {
                $locId = (int) $s['location_id'];
                $sName = (string) $s['location_name'];
                $matchedSites[] = [
                    'id' => $locId,
                    'name' => $sName,
                    'status' => (string) ($s['status'] ?? 'healthy'),
                    'score' => (int) ($s['health_score'] ?? 100),
                    'url' => route('ops_hub.sites.show', ['locationId' => $locId]),
                ];
                if (count($matchedSites) === 1) {
                    if (! empty($plugins['ai']['enabled']) && ! empty($plugins['ai']['url'])) {
                        $actions[] = ['label' => "Investigate {$sName} with AI", 'subtitle' => 'Start site investigation', 'icon' => 'fa-magic', 'url' => $plugins['ai']['url']];
                    }
                    if (! empty($plugins['akvorado-flow']['enabled']) && ! empty($plugins['akvorado-flow']['url'])) {
                        $actions[] = ['label' => "Akvorado — {$sName} traffic", 'subtitle' => 'Open site flow overview', 'icon' => 'fa-area-chart', 'url' => $plugins['akvorado-flow']['url']];
                    }
                    if (! empty($plugins['mtr']['enabled']) && ! empty($plugins['mtr']['url'])) {
                        $actions[] = ['label' => "Run MTR diagnostics — {$sName}", 'subtitle' => 'Open path diagnostics', 'icon' => 'fa-exchange', 'url' => $plugins['mtr']['url']];
                    }
                }
                if (count($matchedSites) >= 6) {
                    break;
                }
            }
        }

        $matchedDevices = [];
        if (mb_strlen($q) >= 2) {
            try {
                $devQuery = DB::table('devices')
                    ->where(function ($w) use ($q): void {
                        $w->where('hostname', 'like', '%'.$q.'%')
                            ->orWhere('sysName', 'like', '%'.$q.'%')
                            ->orWhere('serial', 'like', '%'.$q.'%')
                            ->orWhere('hardware', 'like', '%'.$q.'%');
                    })
                    ->limit(6);
                $allowedLocs = AccessGuard::authorizedLocationIds($user);
                if ($allowedLocs !== null) {
                    if ($allowedLocs === []) {
                        $devQuery->whereRaw('1 = 0');
                    } else {
                        $devQuery->whereIn('location_id', $allowedLocs);
                    }
                }
                foreach ($devQuery->get(['device_id', 'hostname', 'sysName', 'status', 'disabled', 'os']) as $d) {
                    $did = (int) $d->device_id;
                    $h = (string) $d->hostname;
                    $matchedDevices[] = [
                        'device_id' => $did,
                        'hostname' => $h,
                        'sysName' => (string) ($d->sysName ?? ''),
                        'status' => (int) $d->status,
                        'disabled' => (int) ($d->disabled ?? 0),
                        'url' => "/device/{$did}",
                    ];
                    if (count($matchedDevices) === 1) {
                        if (! empty($plugins['webssh']['enabled'])) {
                            $actions[] = ['label' => "SSH {$h}", 'subtitle' => 'Connect through WebSSH', 'icon' => 'fa-terminal', 'url' => "/device/{$did}/tab=webssh"];
                        }
                        if (! empty($plugins['graylog']['enabled'])) {
                            $actions[] = ['label' => "Graylog — Search {$h} logs", 'subtitle' => 'Open filtered log search', 'icon' => 'fa-file-text-o', 'url' => "/device/{$did}/tab=logs/section=graylog"];
                        }
                        if (! empty($plugins['nautobot']['enabled'])) {
                            $actions[] = ['label' => "Nautobot — {$h} inventory", 'subtitle' => 'Rack, cables & Golden Config', 'icon' => 'fa-sitemap', 'url' => "/device/{$did}/nautobot"];
                        }
                    }
                }
            } catch (Throwable) {
                // Non-fatal
            }
        }

        $matchedTools = [];
        foreach ($toolStore->listGlobalTools($user) as $t) {
            $hay = strtolower((string) ($t['name'] ?? '').' '.($t['subtitle'] ?? '').' '.($t['category'] ?? ''));
            if (str_contains($hay, $q)) {
                $matchedTools[] = [
                    'name' => (string) $t['name'],
                    'category' => (string) ($t['category'] ?? ''),
                    'url' => (string) $t['url'],
                ];
                if (count($matchedTools) >= 6) {
                    break;
                }
            }
        }

        $matchedPlugins = [];
        foreach ($plugins as $p) {
            if (empty($p['enabled']) || empty($p['url'])) {
                continue;
            }
            if (str_contains(strtolower((string) $p['label'].' '.($p['description'] ?? '')), $q)) {
                $matchedPlugins[] = [
                    'name' => (string) $p['label'],
                    'description' => (string) ($p['description'] ?? ''),
                    'url' => (string) $p['url'],
                ];
            }
        }

        return response()->json([
            'sites' => $matchedSites,
            'devices' => $matchedDevices,
            'actions' => array_slice($actions, 0, 6),
            'tools' => $matchedTools,
            'plugins' => $matchedPlugins,
        ]);
    }

    /**
     * Reusable 10-Action Cross-Integration Device Drawer payload.
     */
    public function deviceActions(
        Request $request,
        int $deviceId,
        PluginDiscovery $discovery,
        ToolCatalogStore $toolStore,
    ): JsonResponse {
        $user = $request->user();
        $dev = DB::table('devices as d')
            ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
            ->where('d.device_id', $deviceId)
            ->first(['d.device_id', 'd.hostname', 'd.ip', 'd.status', 'd.disabled', 'd.os', 'd.hardware', 'd.location_id', 'l.location as site_name']);

        if ($dev === null) {
            return response()->json(['error' => 'Device not found'], 404);
        }

        $allowedLocs = AccessGuard::authorizedLocationIds($user);
        if ($allowedLocs !== null && ! in_array((int) ($dev->location_id ?? 0), $allowedLocs, true)) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $ipStr = '';
        if (! empty($dev->ip)) {
            $unpacked = @inet_ntop((string) $dev->ip);
            $ipStr = is_string($unpacked) ? $unpacked : (string) $dev->ip;
        }

        $deviceArr = [
            'device_id' => (int) $dev->device_id,
            'hostname' => (string) $dev->hostname,
            'ip' => $ipStr ?: (string) $dev->hostname,
            'status' => (int) $dev->status,
            'disabled' => (int) ($dev->disabled ?? 0),
            'os' => (string) ($dev->os ?? ''),
            'hardware' => (string) ($dev->hardware ?? ''),
            'site_id' => (int) ($dev->location_id ?? 0),
            'site_name' => (string) ($dev->site_name ?? ''),
        ];

        return response()->json([
            'device' => $deviceArr,
            'actions' => DeviceContextBuilder::buildDeviceActions($deviceArr, $discovery->discover(), $toolStore->listGlobalTools($user)),
        ]);
    }

    public function savePersonalBookmark(Request $request, ToolCatalogStore $toolStore): RedirectResponse
    {
        $user = $request->user();
        $userId = (int) ($user?->user_id ?? $user?->id ?? 0);
        if ($userId <= 0) {
            abort(403);
        }

        $name = trim((string) $request->input('name', ''));
        $url = ToolCatalogStore::sanitizeUrl((string) $request->input('url', ''));
        $subtitle = trim((string) $request->input('subtitle', ''));
        $accent = ToolCatalogStore::sanitizeColor((string) $request->input('accent_color', '#10b981'));

        if ($name === '' || $url === '') {
            return redirect()->route('ops_hub.index')->with('ops_hub_error', 'Bookmark name and valid http(s) URL are required.');
        }

        $prefs = $toolStore->getUserPreferences($userId);
        $prefs['bookmarks'][] = [
            'id' => 'bm_'.bin2hex(random_bytes(5)),
            'name' => mb_substr($name, 0, 120),
            'subtitle' => mb_substr($subtitle, 0, 180),
            'url' => $url,
            'accent_color' => $accent,
        ];
        $toolStore->saveUserPreferences($userId, $prefs);

        return redirect()->route('ops_hub.index')->with('ops_hub_ok', 'Personal bookmark added.');
    }

    public function deletePersonalBookmark(Request $request, string $bookmarkId, ToolCatalogStore $toolStore): RedirectResponse
    {
        $user = $request->user();
        $userId = (int) ($user?->user_id ?? $user?->id ?? 0);
        if ($userId <= 0) {
            abort(403);
        }

        $prefs = $toolStore->getUserPreferences($userId);
        $prefs['bookmarks'] = array_values(array_filter(
            $prefs['bookmarks'],
            static fn (array $b): bool => ($b['id'] ?? '') !== $bookmarkId
        ));
        $toolStore->saveUserPreferences($userId, $prefs);

        return redirect()->route('ops_hub.index')->with('ops_hub_ok', 'Personal bookmark removed.');
    }

    public function togglePin(Request $request, string $slug, ToolCatalogStore $toolStore): JsonResponse
    {
        $user = $request->user();
        $userId = (int) ($user?->user_id ?? $user?->id ?? 0);
        if ($userId <= 0) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $prefs = $toolStore->getUserPreferences($userId);
        if (in_array($slug, $prefs['pinned'], true)) {
            $prefs['pinned'] = array_values(array_filter($prefs['pinned'], static fn (string $s): bool => $s !== $slug));
            $pinned = false;
        } else {
            $prefs['pinned'][] = $slug;
            $pinned = true;
        }
        $toolStore->saveUserPreferences($userId, $prefs);

        return response()->json(['slug' => $slug, 'pinned' => $pinned]);
    }
}

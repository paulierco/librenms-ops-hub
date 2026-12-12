<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\View\View;
use LibreNMS\Plugins\OpsHub\Services\AccessGuard;
use LibreNMS\Plugins\OpsHub\Services\Adapters\PluginDiscovery;
use LibreNMS\Plugins\OpsHub\Services\AiInvestigationBridgeService;
use LibreNMS\Plugins\OpsHub\Services\CustomMapBlueprintKit;
use LibreNMS\Plugins\OpsHub\Services\IncidentHandoverService;
use LibreNMS\Plugins\OpsHub\Services\LanOperationsService;
use LibreNMS\Plugins\OpsHub\Services\NautobotSiteMetadataService;
use LibreNMS\Plugins\OpsHub\Services\PerformanceMonitorService;
use LibreNMS\Plugins\OpsHub\Services\ProactiveLanHealthService;
use LibreNMS\Plugins\OpsHub\Services\RedundancyResilienceService;
use LibreNMS\Plugins\OpsHub\Services\SettingsStore;
use LibreNMS\Plugins\OpsHub\Services\SiteAggregatorService;
use LibreNMS\Plugins\OpsHub\Services\SiteLldpTopologyService;

final class SiteController extends Controller
{
    public function index(
        Request $request,
        SiteAggregatorService $sitesService,
        NautobotSiteMetadataService $metadataService,
    ): View {
        $t0 = microtime(true);
        $user = $request->user();
        $sites = $metadataService->enrichSites($sitesService->listSites($user));

        $validGroups = ['region', 'country', 'business_unit', 'site_type', 'criticality', 'network_zone', 'status', 'all'];
        $groupBy = in_array($request->query('group'), $validGroups, true)
            ? (string) $request->query('group') : 'region';
        $statusFilter = in_array($request->query('status'), ['all', 'critical', 'degraded', 'healthy', 'unknown', 'affected'], true)
            ? (string) $request->query('status') : 'all';

        $hasNautobotMeta = count(array_filter($sites, static fn (array $s): bool => ($s['metadata_source'] ?? '') === 'nautobot')) > 0;
        $totalAffected = count(array_filter($sites, static fn (array $s): bool => in_array((string) ($s['status'] ?? 'healthy'), ['critical', 'degraded', 'unknown'], true)));

        PerformanceMonitorService::record(
            'site_directory',
            (int) round((microtime(true) - $t0) * 1000),
            count($sites).' sites'
        );

        return view('ops-hub::sites.index', [
            'activeTab' => 'sites',
            'isAdmin' => AccessGuard::isAdmin($user),
            'sites' => $sites,
            'heatmapGroups' => SiteAggregatorService::groupSitesForHeatmap($sites, $groupBy),
            'groupBy' => $groupBy,
            'statusFilter' => $statusFilter,
            'hasNautobotMeta' => $hasNautobotMeta,
            'totalAffected' => $totalAffected,
        ]);
    }

    public function show(
        Request $request,
        int $locationId,
        SiteAggregatorService $sitesService,
        SiteLldpTopologyService $lldpService,
        NautobotSiteMetadataService $metadataService,
        LanOperationsService $lanService,
        RedundancyResilienceService $redundancyService,
        ProactiveLanHealthService $proactiveService,
        AiInvestigationBridgeService $aiBridge,
        IncidentHandoverService $incidentService,
        PluginDiscovery $discovery,
    ): View {
        $t0 = microtime(true);
        $user = $request->user();
        $force = $request->boolean('refresh');
        $site = $sitesService->getSiteOverview($locationId, $user, $force);

        if ($site === null) {
            abort(404, 'Site not found or access denied.');
        }

        $scope = AccessGuard::scopeFor($user);
        $allowedLocs = $scope->locationIds;
        $allowedDeviceIds = $scope->deviceIds;
        $settings = SettingsStore::all();
        $mapTheme = in_array($request->query('theme'), ['light', 'dark'], true)
            ? (string) $request->query('theme')
            : ((($settings['custom_map_theme'] ?? 'light') === 'dark') ? 'dark' : 'light');
        $mapLacpMode = in_array($request->query('lacp_mode'), ['physical', 'logical'], true)
            ? (string) $request->query('lacp_mode')
            : ((($settings['custom_map_lacp_mode'] ?? 'physical') === 'logical') ? 'logical' : 'physical');
        $mapTemplate = in_array($request->query('template'), ['auto', 'ot-purdue'], true)
            ? (string) $request->query('template')
            : ((($settings['custom_map_template'] ?? 'auto') === 'ot-purdue') ? 'ot-purdue' : 'auto');
        $mapFdbFallback = (bool) ($settings['custom_map_fdb_fallback'] ?? true);

        $topoStart = microtime(true);
        $lldpGraph = $lldpService->buildForSite($site['devices'] ?? [], $allowedDeviceIds, [
            'lacp_mode' => $mapLacpMode,
            'template' => $mapTemplate,
            'fdb_fallback' => $mapFdbFallback,
        ]);
        PerformanceMonitorService::record(
            'topology_load',
            (int) round((microtime(true) - $topoStart) * 1000),
            'site #'.$locationId
        );
        $siteMeta = $metadataService->metadataForSite((string) $site['location_name']);
        $siteSubtitle = CustomMapBlueprintKit::formatSiteSubtitle($siteMeta);

        // Compare curated Logical Custom Map vs Live Discovered LLDP/CDP Topology (4.3 compliance drift check)
        $primaryMapId = ! empty($site['custom_maps'][0]['id']) ? (int) $site['custom_maps'][0]['id'] : 0;
        $curatedDevices = $primaryMapId > 0 ? $lldpService->getCustomMapDevices($primaryMapId) : [];
        $topologyDrift = SiteLldpTopologyService::computeTopologyDrift($curatedDevices, $lldpGraph['nodes'] ?? []);

        // Site-scoped LAN health, Redundancy, Proactive trends, Incidents, Maintenance & persisted AI investigations (strictly device-scoped!)
        $siteLanHealth = $lanService->getLanHealth([$locationId], false, $allowedDeviceIds);
        $siteRedundancy = $redundancyService->getDashboard($allowedLocs, $allowedDeviceIds, $locationId);
        $siteProactive = $proactiveService->getProactiveHealth($allowedLocs, $allowedDeviceIds, $locationId, 7);
        $siteInvestigations = $aiBridge->getLatestForSite($locationId, 3, $scope);
        $siteIncidents = $incidentService->getCorrelatedIncidents([$locationId], $allowedDeviceIds, 1, 10);
        $siteDeviceIds = array_values(array_filter(array_map(static fn (array $d): int => (int) ($d['device_id'] ?? 0), (array) ($site['devices'] ?? []))));
        $siteMaintenance = $incidentService->getMaintenanceWindowsForSite($locationId, $siteDeviceIds);
        $cockpit = SiteAggregatorService::buildSiteCockpit(
            $site,
            $siteIncidents,
            $siteLanHealth,
            $siteRedundancy,
            $siteMaintenance,
            $siteInvestigations,
            $siteMeta,
        );

        PerformanceMonitorService::record(
            'site_360_initial',
            (int) round((microtime(true) - $t0) * 1000),
            (string) ($site['location_name'] ?? 'site #'.$locationId)
        );

        return view('ops-hub::sites.show', [
            'activeTab' => 'sites',
            'isAdmin' => AccessGuard::can($user, AccessGuard::PERM_TOPOLOGY_MANAGE),
            'canDiagnose' => AccessGuard::can($user, AccessGuard::PERM_DIAGNOSTICS_EXECUTE),
            'canManageIncidents' => AccessGuard::can($user, AccessGuard::PERM_INCIDENTS_MANAGE),
            'site' => $site,
            'siteMeta' => $siteMeta,
            'siteSubtitle' => $siteSubtitle,
            'mapTheme' => $mapTheme,
            'mapLacpMode' => $mapLacpMode,
            'mapTemplate' => $mapTemplate,
            'lldpGraph' => $lldpGraph,
            'topologyDrift' => $topologyDrift,
            'siteLanHealth' => $siteLanHealth,
            'siteRedundancy' => $siteRedundancy,
            'siteProactive' => $siteProactive,
            'siteInvestigations' => $siteInvestigations,
            'siteIncidents' => $siteIncidents,
            'siteMaintenance' => $siteMaintenance,
            'cockpit' => $cockpit,
            'plugins' => $discovery->discover(),
        ]);
    }

    public function fullscreenTopology(
        Request $request,
        int $locationId,
        SiteAggregatorService $sitesService,
        SiteLldpTopologyService $lldpService,
        NautobotSiteMetadataService $metadataService,
    ): View {
        $user = $request->user();
        $site = $sitesService->getSiteOverview($locationId, $user, false);
        if ($site === null) {
            abort(404, 'Site not found or access denied.');
        }

        $settings = SettingsStore::all();
        $mapTheme = (($settings['custom_map_theme'] ?? 'light') === 'dark') ? 'dark' : 'light';
        $mapLacpMode = (($settings['custom_map_lacp_mode'] ?? 'physical') === 'logical') ? 'logical' : 'physical';
        $mapTemplate = (($settings['custom_map_template'] ?? 'auto') === 'ot-purdue') ? 'ot-purdue' : 'auto';
        $mapFdbFallback = (bool) ($settings['custom_map_fdb_fallback'] ?? true);

        $scope = AccessGuard::scopeFor($user);
        $lldpGraph = $lldpService->buildForSite($site['devices'] ?? [], $scope->deviceIds, [
            'lacp_mode' => $mapLacpMode,
            'template' => $mapTemplate,
            'fdb_fallback' => $mapFdbFallback,
        ]);
        $siteMeta = $metadataService->metadataForSite((string) $site['location_name']);
        $siteSubtitle = CustomMapBlueprintKit::formatSiteSubtitle($siteMeta);
        $customMaps = is_array($site['custom_maps'] ?? null) ? $site['custom_maps'] : [];
        $requestedMapId = (int) $request->query('map', 0);
        $selectedMap = $customMaps[0] ?? null;
        if ($requestedMapId > 0) {
            foreach ($customMaps as $cm) {
                if ((int) ($cm['id'] ?? 0) === $requestedMapId) {
                    $selectedMap = $cm;
                    break;
                }
            }
        }

        return view('ops-hub::sites.topology_fullscreen', [
            'site' => $site,
            'siteMeta' => $siteMeta,
            'siteSubtitle' => $siteSubtitle,
            'mapTheme' => $mapTheme,
            'customMaps' => $customMaps,
            'selectedMap' => $selectedMap,
            'lldpGraph' => $lldpGraph,
            'isAdmin' => AccessGuard::can($user, AccessGuard::PERM_TOPOLOGY_MANAGE),
        ]);
    }

    public function generateCustomMap(
        Request $request,
        int $locationId,
        SiteAggregatorService $sitesService,
        SiteLldpTopologyService $lldpService,
        NautobotSiteMetadataService $metadataService,
    ): RedirectResponse {
        if (! AccessGuard::can($request->user(), AccessGuard::PERM_TOPOLOGY_MANAGE)) {
            abort(403, 'Permission ops_hub.topology.manage required.');
        }

        $site = $sitesService->getSiteOverview($locationId, $request->user(), false);
        if ($site === null) {
            abort(404);
        }

        $settings = SettingsStore::all();
        $theme = in_array($request->input('theme'), ['light', 'dark'], true)
            ? (string) $request->input('theme')
            : ((($settings['custom_map_theme'] ?? 'light') === 'dark') ? 'dark' : 'light');
        $lacpMode = in_array($request->input('lacp_mode'), ['physical', 'logical'], true)
            ? (string) $request->input('lacp_mode')
            : ((($settings['custom_map_lacp_mode'] ?? 'physical') === 'logical') ? 'logical' : 'physical');
        $template = in_array($request->input('template'), ['auto', 'ot-purdue'], true)
            ? (string) $request->input('template')
            : ((($settings['custom_map_template'] ?? 'auto') === 'ot-purdue') ? 'ot-purdue' : 'auto');
        $fdbFallback = (bool) ($settings['custom_map_fdb_fallback'] ?? true);
        $siteMeta = $metadataService->metadataForSite((string) $site['location_name']);

        $resetLayout = $request->boolean('reset_layout', false);
        $res = $lldpService->syncLibreNmsCustomMap(
            $locationId,
            (string) $site['location_name'],
            $site['devices'] ?? [],
            ! $resetLayout,
            0,
            7,
            [
                'theme' => $theme,
                'lacp_mode' => $lacpMode,
                'template' => $template,
                'fdb_fallback' => $fdbFallback,
                'site_meta' => $siteMeta,
            ]
        );
        if ($res['map_id'] === null) {
            return redirect()->route('ops_hub.sites.show', ['locationId' => $locationId])
                ->with('ops_hub_error', 'Could not auto-generate Custom Map (no monitored devices or custom_maps table unavailable).');
        }

        $msg = $resetLayout
            ? "Custom Map rebuilt with clean hierarchical layout ({$res['nodes']} nodes, {$res['edges']} links)."
            : "Custom Map {$res['action']} from site LLDP/CDP ({$res['nodes']} nodes, {$res['edges']} links; manual positions preserved).";

        return redirect()->route('ops_hub.sites.show', ['locationId' => $locationId])
            ->with('ops_hub_ok', $msg);
    }

    public function linkCustomMap(Request $request, int $locationId, SiteAggregatorService $sitesService): RedirectResponse
    {
        if (! AccessGuard::can($request->user(), AccessGuard::PERM_TOPOLOGY_MANAGE)) {
            abort(403, 'Permission ops_hub.topology.manage required.');
        }

        $mapId = (int) $request->input('custom_map_id', 0);
        $label = trim((string) $request->input('label', ''));
        if ($mapId > 0) {
            $sitesService->linkCustomMapToSite($locationId, $mapId, $label);
        }

        return redirect()->route('ops_hub.sites.show', ['locationId' => $locationId])->with('ops_hub_ok', 'Custom Map linked to site.');
    }

    public function section(Request $request, int $locationId, string $section, SiteAggregatorService $sitesService): JsonResponse
    {
        $allowed = ['wan', 'traffic', 'compliance', 'changes', 'incidents', 'security', 'contacts'];
        if (! in_array($section, $allowed, true)) {
            return response()->json(['error' => 'Invalid section'], 400);
        }

        $payload = $sitesService->loadSiteSection($locationId, $section, $request->user(), $request->boolean('refresh'));
        $meta = is_array($payload['_meta'] ?? null) ? $payload['_meta'] : [];
        $cacheHdr = ! empty($meta['stale']) ? 'STALE' : (! empty($meta['cached']) ? 'HIT' : 'MISS');

        return response()->json($payload, 200, [
            'X-OpsHub-Cache' => $cacheHdr,
            'X-OpsHub-Freshness' => (string) ($meta['freshness'] ?? 'fresh'),
        ]);
    }
}

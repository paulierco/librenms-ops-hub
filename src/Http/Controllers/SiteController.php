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
use LibreNMS\Plugins\OpsHub\Services\SiteAggregatorService;
use LibreNMS\Plugins\OpsHub\Services\SiteLldpTopologyService;

final class SiteController extends Controller
{
    public function index(Request $request, SiteAggregatorService $sitesService): View
    {
        $user = $request->user();
        $sites = $sitesService->listSites($user);
        $groupBy = in_array($request->query('group'), ['prefix', 'status', 'all'], true)
            ? (string) $request->query('group') : 'prefix';
        $statusFilter = in_array($request->query('status'), ['all', 'critical', 'degraded', 'healthy', 'unknown', 'affected'], true)
            ? (string) $request->query('status') : 'all';

        return view('ops-hub::sites.index', [
            'activeTab' => 'sites',
            'isAdmin' => AccessGuard::isAdmin($user),
            'sites' => $sites,
            'heatmapGroups' => SiteAggregatorService::groupSitesForHeatmap($sites, $groupBy),
            'groupBy' => $groupBy,
            'statusFilter' => $statusFilter,
        ]);
    }

    public function show(
        Request $request,
        int $locationId,
        SiteAggregatorService $sitesService,
        SiteLldpTopologyService $lldpService,
        PluginDiscovery $discovery,
    ): View {
        $user = $request->user();
        $force = $request->boolean('refresh');
        $site = $sitesService->getSiteOverview($locationId, $user, $force);

        if ($site === null) {
            abort(404, 'Site not found or access denied.');
        }

        $allowedDeviceIds = AccessGuard::authorizedDeviceIds($user);

        return view('ops-hub::sites.show', [
            'activeTab' => 'sites',
            'isAdmin' => AccessGuard::can($user, AccessGuard::PERM_TOPOLOGY_MANAGE),
            'site' => $site,
            'lldpGraph' => $lldpService->buildForSite($site['devices'] ?? [], $allowedDeviceIds),
            'plugins' => $discovery->discover(),
        ]);
    }

    public function generateCustomMap(
        Request $request,
        int $locationId,
        SiteAggregatorService $sitesService,
        SiteLldpTopologyService $lldpService,
    ): RedirectResponse {
        if (! AccessGuard::can($request->user(), AccessGuard::PERM_TOPOLOGY_MANAGE)) {
            abort(403, 'Permission ops_hub.topology.manage required.');
        }

        $site = $sitesService->getSiteOverview($locationId, $request->user(), false);
        if ($site === null) {
            abort(404);
        }

        $mapId = $lldpService->generateLibreNmsCustomMap($locationId, (string) $site['location_name'], $site['devices'] ?? []);
        if ($mapId === null) {
            return redirect()->route('ops_hub.sites.show', ['locationId' => $locationId])
                ->with('ops_hub_error', 'Could not auto-generate Custom Map (no monitored devices or custom_maps table unavailable).');
        }

        return redirect()->route('ops_hub.sites.show', ['locationId' => $locationId])
            ->with('ops_hub_ok', 'LibreNMS Custom Map auto-generated from site LLDP/CDP topology and linked to this site!');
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

        return response()->json($sitesService->loadSiteSection($locationId, $section, $request->user()));
    }
}

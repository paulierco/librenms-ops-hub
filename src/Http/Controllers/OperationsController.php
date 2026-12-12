<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\View\View;
use LibreNMS\Plugins\OpsHub\Services\AccessGuard;
use LibreNMS\Plugins\OpsHub\Services\Adapters\PluginDiscovery;
use LibreNMS\Plugins\OpsHub\Services\ConfigComplianceService;
use LibreNMS\Plugins\OpsHub\Services\EndpointFinderService;
use LibreNMS\Plugins\OpsHub\Services\LanOperationsService;
use LibreNMS\Plugins\OpsHub\Services\LanPathExplorerService;
use LibreNMS\Plugins\OpsHub\Services\PerformanceMonitorService;
use LibreNMS\Plugins\OpsHub\Services\ProactiveLanHealthService;
use LibreNMS\Plugins\OpsHub\Services\RedundancyResilienceService;
use LibreNMS\Plugins\OpsHub\Services\SiteAggregatorService;
use LibreNMS\Plugins\OpsHub\Services\SnapshotStore;
use LibreNMS\Plugins\OpsHub\Services\UniversalEndpointInvestigationService;

final class OperationsController extends Controller
{
    public function index(
        Request $request,
        LanOperationsService $lanService,
        SiteAggregatorService $siteService,
        EndpointFinderService $endpointFinder,
        LanPathExplorerService $pathExplorer,
        RedundancyResilienceService $redundancyService,
        ConfigComplianceService $complianceService,
        ProactiveLanHealthService $proactiveService,
        PluginDiscovery $discovery,
        SnapshotStore $snapshots,
    ): View {
        $user = $request->user();
        $scope = AccessGuard::scopeFor($user);
        $allowedLocs = $scope->locationIds;
        $allowedDevs = $scope->deviceIds;

        $subTab = in_array($request->query('tab'), ['lan', 'proactive', 'redundancy', 'compliance', 'timeline', 'infra', 'endpoint', 'path'], true)
            ? (string) $request->query('tab') : 'lan';
        $hours = max(1, min(168, (int) $request->query('hours', 24)));
        $category = (string) $request->query('category', 'all');
        $locFilter = (int) $request->query('location_id', 0);
        $beforeId = $request->filled('before_id') ? max(0, (int) $request->query('before_id')) : null;
        $rawMode = $request->boolean('raw');
        $proactiveDays = in_array((int) $request->query('days', 7), [7, 14, 30], true) ? (int) $request->query('days', 7) : 7;
        $endpointQuery = trim((string) $request->query('q', ''));
        $epSite = (int) $request->query('ep_site', 0);
        $epVlan = trim((string) $request->query('ep_vlan', ''));
        $epVrf = trim((string) $request->query('ep_vrf', ''));

        $pathSrc = trim((string) $request->query('src', ''));
        $pathDst = trim((string) $request->query('dst', ''));
        $pathSite = (int) $request->query('path_site', 0);
        $pathVrf = trim((string) $request->query('path_vrf', ''));

        $endpointResult = null;
        if ($subTab === 'endpoint' && $endpointQuery !== '') {
            $epStart = microtime(true);
            $endpointResult = $endpointFinder->find($endpointQuery, $allowedLocs, $allowedDevs, [
                'location_id' => $epSite > 0 ? $epSite : null,
                'vlan' => is_numeric($epVlan) ? (int) $epVlan : null,
                'vrf' => $epVrf !== '' ? $epVrf : null,
            ]);
            PerformanceMonitorService::record('endpoint_search', (int) round((microtime(true) - $epStart) * 1000), $endpointQuery);
        }

        $pathResult = ($subTab === 'path' && $pathSrc !== '' && $pathDst !== '')
            ? $pathExplorer->trace($pathSrc, $pathDst, $allowedLocs, $allowedDevs, [
                'location_id' => $pathSite > 0 ? $pathSite : null,
                'vrf' => $pathVrf !== '' ? $pathVrf : null,
                'src_device_id' => $request->filled('src_device_id') ? (int) $request->query('src_device_id') : null,
                'src_port_id' => $request->filled('src_port_id') ? (int) $request->query('src_port_id') : null,
                'src_mac' => $request->filled('src_mac') ? trim((string) $request->query('src_mac')) : null,
                'dst_device_id' => $request->filled('dst_device_id') ? (int) $request->query('dst_device_id') : null,
                'dst_port_id' => $request->filled('dst_port_id') ? (int) $request->query('dst_port_id') : null,
                'dst_mac' => $request->filled('dst_mac') ? trim((string) $request->query('dst_mac')) : null,
            ])
            : null;

        $redundancyData = $subTab === 'redundancy'
            ? $redundancyService->getDashboard($allowedLocs, $allowedDevs, $locFilter > 0 ? $locFilter : null)
            : null;

        $complianceData = $subTab === 'compliance'
            ? $complianceService->getComplianceOverview($allowedLocs, $allowedDevs, $locFilter > 0 ? $locFilter : null)
            : null;

        $proactiveData = $subTab === 'proactive'
            ? $proactiveService->getProactiveHealth($allowedLocs, $allowedDevs, $locFilter > 0 ? $locFilter : null, $proactiveDays)
            : null;

        return view('ops-hub::operations.index', [
            'activeTab' => 'operations',
            'subTab' => $subTab,
            'isAdmin' => AccessGuard::isAdmin($user),
            'lanHealth' => $lanService->getLanHealth($allowedLocs, false, $allowedDevs),
            'timeline' => $lanService->getTimeline($allowedLocs, $locFilter > 0 ? $locFilter : null, $category, $hours, 150, $beforeId, $allowedDevs),
            'infra' => $lanService->getInfrastructureHealth($snapshots),
            'sites' => $siteService->listSites($user),
            'plugins' => $discovery->discover(),
            'hours' => $hours,
            'category' => $category,
            'locationFilter' => $locFilter,
            'rawMode' => $rawMode,
            'proactiveDays' => $proactiveDays,
            'endpointQuery' => $endpointQuery,
            'epSite' => $epSite,
            'epVlan' => $epVlan,
            'epVrf' => $epVrf,
            'endpointResult' => $endpointResult,
            'pathSrc' => $pathSrc,
            'pathDst' => $pathDst,
            'pathSite' => $pathSite,
            'pathVrf' => $pathVrf,
            'pathResult' => $pathResult,
            'redundancyData' => $redundancyData,
            'complianceData' => $complianceData,
            'proactiveData' => $proactiveData,
        ]);
    }

    public function findEndpointApi(Request $request, EndpointFinderService $finder): JsonResponse
    {
        $t0 = microtime(true);
        $user = $request->user();
        $q = trim((string) $request->query('q', ''));
        $scope = AccessGuard::scopeFor($user);
        $allowedLocs = $scope->locationIds;
        $allowedDevs = $scope->deviceIds;

        $res = $finder->find($q, $allowedLocs, $allowedDevs, [
            'location_id' => $request->filled('location_id') ? (int) $request->query('location_id') : null,
            'vlan' => $request->filled('vlan') && is_numeric($request->query('vlan')) ? (int) $request->query('vlan') : null,
            'vrf' => $request->filled('vrf') ? trim((string) $request->query('vrf')) : null,
        ]);
        PerformanceMonitorService::record('endpoint_search', (int) round((microtime(true) - $t0) * 1000), $q);

        return response()->json($res);
    }

    public function investigateEndpointApi(Request $request, UniversalEndpointInvestigationService $service): JsonResponse
    {
        $t0 = microtime(true);
        $q = trim((string) $request->query('q', ''));
        $res = $service->investigate($q, $request->user(), [
            'location_id' => $request->filled('location_id') ? (int) $request->query('location_id') : null,
            'vlan' => $request->filled('vlan') && is_numeric($request->query('vlan')) ? (int) $request->query('vlan') : null,
            'vrf' => $request->filled('vrf') ? trim((string) $request->query('vrf')) : null,
        ]);
        PerformanceMonitorService::record('endpoint_investigate', (int) round((microtime(true) - $t0) * 1000), $q);

        return response()->json($res);
    }

    public function traceLanPathApi(Request $request, LanPathExplorerService $explorer): JsonResponse
    {
        $user = $request->user();
        if (! AccessGuard::can($user, AccessGuard::PERM_DIAGNOSTICS_EXECUTE)) {
            return response()->json(['ok' => false, 'error' => 'Permission ops_hub.diagnostics.execute required.'], 403);
        }

        $src = trim((string) $request->query('src', ''));
        $dst = trim((string) $request->query('dst', ''));
        $scope = AccessGuard::scopeFor($user);
        $allowedLocs = $scope->locationIds;
        $allowedDevs = $scope->deviceIds;

        return response()->json($explorer->trace($src, $dst, $allowedLocs, $allowedDevs, [
            'location_id' => $request->filled('location_id') ? (int) $request->query('location_id') : null,
            'vrf' => $request->filled('vrf') ? trim((string) $request->query('vrf')) : null,
            'src_device_id' => $request->filled('src_device_id') ? (int) $request->query('src_device_id') : null,
            'src_port_id' => $request->filled('src_port_id') ? (int) $request->query('src_port_id') : null,
            'src_mac' => $request->filled('src_mac') ? trim((string) $request->query('src_mac')) : null,
            'dst_device_id' => $request->filled('dst_device_id') ? (int) $request->query('dst_device_id') : null,
            'dst_port_id' => $request->filled('dst_port_id') ? (int) $request->query('dst_port_id') : null,
            'dst_mac' => $request->filled('dst_mac') ? trim((string) $request->query('dst_mac')) : null,
        ]));
    }

    public function lanModuleApi(Request $request, string $module, LanOperationsService $lanService): JsonResponse
    {
        $scope = AccessGuard::scopeFor($request->user());
        $page = max(1, (int) $request->query('page', 1));
        $perPage = max(10, min(200, (int) $request->query('per_page', 40)));

        return response()->json($lanService->getLanModulePage($module, $scope->locationIds, $page, $perPage, $scope->deviceIds));
    }

    public function redundancyApi(Request $request, RedundancyResilienceService $service): JsonResponse
    {
        $user = $request->user();
        $locFilter = $request->filled('location_id') ? (int) $request->query('location_id') : null;

        return response()->json($service->getDashboard(
            AccessGuard::authorizedLocationIds($user),
            AccessGuard::authorizedDeviceIds($user),
            $locFilter
        ));
    }

    public function complianceApi(Request $request, ConfigComplianceService $service): JsonResponse
    {
        $user = $request->user();
        $locFilter = $request->filled('location_id') ? (int) $request->query('location_id') : null;

        return response()->json($service->getComplianceOverview(
            AccessGuard::authorizedLocationIds($user),
            AccessGuard::authorizedDeviceIds($user),
            $locFilter
        ));
    }

    public function proactiveApi(Request $request, ProactiveLanHealthService $service): JsonResponse
    {
        $user = $request->user();
        $locFilter = $request->filled('location_id') ? (int) $request->query('location_id') : null;
        $days = in_array((int) $request->query('days', 7), [7, 14, 30], true) ? (int) $request->query('days', 7) : 7;

        return response()->json($service->getProactiveHealth(
            AccessGuard::authorizedLocationIds($user),
            AccessGuard::authorizedDeviceIds($user),
            $locFilter,
            $days
        ));
    }
}

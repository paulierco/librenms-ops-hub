<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\View\View;
use LibreNMS\Plugins\OpsHub\Services\AccessGuard;
use LibreNMS\Plugins\OpsHub\Services\EndpointFinderService;
use LibreNMS\Plugins\OpsHub\Services\LanOperationsService;
use LibreNMS\Plugins\OpsHub\Services\SiteAggregatorService;
use LibreNMS\Plugins\OpsHub\Services\SnapshotStore;

final class OperationsController extends Controller
{
    public function index(
        Request $request,
        LanOperationsService $lanService,
        SiteAggregatorService $siteService,
        EndpointFinderService $endpointFinder,
        SnapshotStore $snapshots,
    ): View {
        $user = $request->user();
        $allowedLocs = AccessGuard::authorizedLocationIds($user);

        $subTab = in_array($request->query('tab'), ['lan', 'timeline', 'infra', 'endpoint'], true)
            ? (string) $request->query('tab') : 'lan';
        $hours = max(1, min(168, (int) $request->query('hours', 24)));
        $category = (string) $request->query('category', 'all');
        $locFilter = (int) $request->query('location_id', 0);
        $rawMode = $request->boolean('raw');
        $endpointQuery = trim((string) $request->query('q', ''));

        $endpointResult = ($subTab === 'endpoint' && $endpointQuery !== '')
            ? $endpointFinder->find($endpointQuery, $allowedLocs)
            : null;

        return view('ops-hub::operations.index', [
            'activeTab' => 'operations',
            'subTab' => $subTab,
            'isAdmin' => AccessGuard::isAdmin($user),
            'lanHealth' => $lanService->getLanHealth($allowedLocs),
            'timeline' => $lanService->getTimeline($allowedLocs, $locFilter > 0 ? $locFilter : null, $category, $hours),
            'infra' => $lanService->getInfrastructureHealth($snapshots),
            'sites' => $siteService->listSites($user),
            'hours' => $hours,
            'category' => $category,
            'locationFilter' => $locFilter,
            'rawMode' => $rawMode,
            'endpointQuery' => $endpointQuery,
            'endpointResult' => $endpointResult,
        ]);
    }

    public function findEndpointApi(Request $request, EndpointFinderService $finder): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        $allowedLocs = AccessGuard::authorizedLocationIds($request->user());

        return response()->json($finder->find($q, $allowedLocs));
    }
}

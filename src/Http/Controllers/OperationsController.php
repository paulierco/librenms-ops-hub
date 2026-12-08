<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\View\View;
use LibreNMS\Plugins\OpsHub\Services\AccessGuard;
use LibreNMS\Plugins\OpsHub\Services\LanOperationsService;
use LibreNMS\Plugins\OpsHub\Services\SiteAggregatorService;
use LibreNMS\Plugins\OpsHub\Services\SnapshotStore;

final class OperationsController extends Controller
{
    public function index(
        Request $request,
        LanOperationsService $lanService,
        SiteAggregatorService $siteService,
        SnapshotStore $snapshots,
    ): View {
        $user = $request->user();
        $allowedLocs = AccessGuard::authorizedLocationIds($user);

        $hours = max(1, min(168, (int) $request->query('hours', 24)));
        $source = (string) $request->query('source', 'all');
        $locFilter = (int) $request->query('location_id', 0);

        return view('ops-hub::operations.index', [
            'activeTab' => 'operations',
            'isAdmin' => AccessGuard::isAdmin($user),
            'lanHealth' => $lanService->getLanHealth($allowedLocs),
            'timeline' => $lanService->getChangeTimeline($allowedLocs, $locFilter > 0 ? $locFilter : null, $source, $hours),
            'infra' => $lanService->getInfrastructureHealth($snapshots),
            'sites' => $siteService->listSites($user),
            'hours' => $hours,
            'source' => $source,
            'locationFilter' => $locFilter,
        ]);
    }
}

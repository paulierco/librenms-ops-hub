<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\View\View;
use LibreNMS\Plugins\OpsHub\Services\AccessGuard;
use LibreNMS\Plugins\OpsHub\Services\Adapters\PluginDiscovery;
use LibreNMS\Plugins\OpsHub\Services\SiteAggregatorService;

final class SiteController extends Controller
{
    public function index(Request $request, SiteAggregatorService $sitesService): View
    {
        $user = $request->user();
        $sites = $sitesService->listSites($user);

        return view('ops-hub::sites.index', [
            'activeTab' => 'sites',
            'isAdmin' => AccessGuard::isAdmin($user),
            'sites' => $sites,
        ]);
    }

    public function show(
        Request $request,
        int $locationId,
        SiteAggregatorService $sitesService,
        PluginDiscovery $discovery,
    ): View {
        $user = $request->user();
        $force = $request->boolean('refresh');
        $site = $sitesService->getSiteOverview($locationId, $user, $force);

        if ($site === null) {
            abort(404, 'Site not found or access denied.');
        }

        return view('ops-hub::sites.show', [
            'activeTab' => 'sites',
            'isAdmin' => AccessGuard::isAdmin($user),
            'site' => $site,
            'plugins' => $discovery->discover(),
        ]);
    }

    /**
     * Progressive async AJAX loader for each domain tab on the Site Operations Dashboard.
     */
    public function section(Request $request, int $locationId, string $section, SiteAggregatorService $sitesService): JsonResponse
    {
        $allowed = ['wan', 'traffic', 'compliance', 'changes', 'incidents', 'security', 'contacts'];
        if (! in_array($section, $allowed, true)) {
            return response()->json(['error' => 'Invalid section'], 400);
        }

        $data = $sitesService->loadSiteSection($locationId, $section, $request->user());

        return response()->json($data);
    }
}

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
use LibreNMS\Plugins\OpsHub\Services\IntegrationHealthService;
use LibreNMS\Plugins\OpsHub\Services\SiteAggregatorService;
use LibreNMS\Plugins\OpsHub\Services\ToolCatalogStore;
use Throwable;

final class HubController extends Controller
{
    public function index(
        Request $request,
        SiteAggregatorService $sitesService,
        IntegrationHealthService $healthService,
        ToolCatalogStore $toolStore,
        PluginDiscovery $discovery,
    ): View {
        $user = $request->user();
        $userId = (int) ($user?->user_id ?? $user?->id ?? 0);

        $sites = $sitesService->listSites($user);
        $health = $healthService->getHealth(false);
        $globalTools = $toolStore->listGlobalTools($user);
        $userPrefs = $toolStore->getUserPreferences($userId);
        $plugins = $discovery->discover();

        // Map live probe status by tool slug
        $toolProbeStatus = [];
        foreach ($health['items'] as $h) {
            $k = (string) ($h['key'] ?? '');
            if (str_starts_with($k, 'tool:')) {
                $toolProbeStatus[substr($k, 5)] = $h;
            }
        }

        // Fleet KPIs across 600+ sites
        $fleet = [
            'sites_total' => count($sites),
            'sites_healthy' => 0,
            'sites_degraded' => 0,
            'sites_critical' => 0,
            'devices_total' => 0,
            'devices_online' => 0,
            'devices_down' => 0,
            'alerts_active' => 0,
            'alerts_critical' => 0,
        ];
        foreach ($sites as $s) {
            $st = (string) ($s['status'] ?? 'healthy');
            if ($st === 'critical') {
                $fleet['sites_critical']++;
            } elseif ($st === 'degraded') {
                $fleet['sites_degraded']++;
            } else {
                $fleet['sites_healthy']++;
            }
            $fleet['devices_total'] += (int) ($s['devices_total'] ?? 0);
            $fleet['devices_online'] += (int) ($s['devices_online'] ?? 0);
            $fleet['devices_down'] += (int) ($s['devices_down'] ?? 0);
            $fleet['alerts_active'] += (int) ($s['alerts_active'] ?? 0);
            $fleet['alerts_critical'] += (int) ($s['alerts_critical'] ?? 0);
        }

        $worstSites = array_slice($sites, 0, 8);
        $categories = array_values(array_unique(array_merge(
            array_map(static fn (array $t): string => (string) ($t['category'] ?? 'General'), $globalTools),
            $userPrefs['bookmarks'] !== [] ? ['Personal'] : []
        )));

        return view('ops-hub::hub.index', [
            'activeTab' => 'hub',
            'isAdmin' => AccessGuard::isAdmin($user),
            'fleet' => $fleet,
            'worstSites' => $worstSites,
            'health' => $health,
            'plugins' => $plugins,
            'globalTools' => $globalTools,
            'toolProbeStatus' => $toolProbeStatus,
            'userPrefs' => $userPrefs,
            'categories' => $categories,
        ]);
    }

    /**
     * Fast Ctrl+K universal quick-jump across sites, devices, plugins, and Launchpad tools.
     */
    public function search(
        Request $request,
        SiteAggregatorService $sitesService,
        ToolCatalogStore $toolStore,
        PluginDiscovery $discovery,
    ): JsonResponse {
        $q = strtolower(trim((string) $request->query('q', '')));
        if (mb_strlen($q) < 1) {
            return response()->json(['sites' => [], 'devices' => [], 'tools' => [], 'plugins' => []]);
        }

        $user = $request->user();
        $matchedSites = [];
        foreach ($sitesService->listSites($user) as $s) {
            if (str_contains(strtolower((string) ($s['location_name'] ?? '')), $q)) {
                $matchedSites[] = [
                    'id' => (int) $s['location_id'],
                    'name' => (string) $s['location_name'],
                    'status' => (string) ($s['status'] ?? 'healthy'),
                    'score' => (int) ($s['health_score'] ?? 100),
                    'url' => route('ops_hub.sites.show', ['locationId' => (int) $s['location_id']]),
                ];
                if (count($matchedSites) >= 8) {
                    break;
                }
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
                if (count($matchedTools) >= 8) {
                    break;
                }
            }
        }

        $matchedPlugins = [];
        foreach ($discovery->discover() as $p) {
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

        $matchedDevices = [];
        if (mb_strlen($q) >= 2) {
            try {
                $devQuery = DB::table('devices')
                    ->where(function ($w) use ($q): void {
                        $w->where('hostname', 'like', '%'.$q.'%')
                            ->orWhere('sysName', 'like', '%'.$q.'%');
                    })
                    ->limit(8);
                $allowedLocs = AccessGuard::authorizedLocationIds($user);
                if ($allowedLocs !== null) {
                    if ($allowedLocs === []) {
                        $devQuery->whereRaw('1 = 0');
                    } else {
                        $devQuery->whereIn('location_id', $allowedLocs);
                    }
                }
                foreach ($devQuery->get(['device_id', 'hostname', 'sysName', 'status']) as $d) {
                    $matchedDevices[] = [
                        'device_id' => (int) $d->device_id,
                        'hostname' => (string) $d->hostname,
                        'sysName' => (string) ($d->sysName ?? ''),
                        'status' => (int) $d->status,
                        'url' => '/device/'.(int) $d->device_id,
                    ];
                }
            } catch (Throwable) {
                // Non-fatal
            }
        }

        return response()->json([
            'sites' => $matchedSites,
            'devices' => $matchedDevices,
            'tools' => $matchedTools,
            'plugins' => $matchedPlugins,
        ]);
    }

    /**
     * Save or remove a personal bookmark (stored in LibreNMS users_prefs).
     */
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

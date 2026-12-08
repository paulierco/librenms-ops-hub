<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\View\View;
use LibreNMS\Plugins\OpsHub\Services\AccessGuard;
use LibreNMS\Plugins\OpsHub\Services\IntegrationHealthService;
use LibreNMS\Plugins\OpsHub\Services\SettingsStore;
use LibreNMS\Plugins\OpsHub\Services\SnapshotStore;

final class HealthController extends Controller
{
    public function index(Request $request, IntegrationHealthService $healthService, SnapshotStore $store): View
    {
        $user = $request->user();
        $force = $request->boolean('refresh') && AccessGuard::isAdmin($user);
        $health = $healthService->getHealth($force);

        return view('ops-hub::health.index', [
            'activeTab' => 'health',
            'isAdmin' => AccessGuard::isAdmin($user),
            'health' => $health,
            'storageDriver' => $store->storageDriver(),
            'settings' => SettingsStore::all(),
        ]);
    }

    public function probeNow(Request $request, IntegrationHealthService $healthService): JsonResponse
    {
        if (! AccessGuard::can($request->user(), AccessGuard::PERM_SETTINGS_MANAGE)) {
            return response()->json(['error' => 'Permission ops_hub.settings.manage required'], 403);
        }

        return response()->json($healthService->refreshAll());
    }

    public function markCredentialRotated(Request $request, string $integrationKey): JsonResponse
    {
        if (! AccessGuard::can($request->user(), AccessGuard::PERM_SETTINGS_MANAGE)) {
            return response()->json(['error' => 'Permission ops_hub.settings.manage required'], 403);
        }

        SettingsStore::recordCredentialRotated($integrationKey);

        return response()->json(['ok' => true, 'integration' => $integrationKey, 'rotated_at' => gmdate('Y-m-d')]);
    }

    /**
     * Authenticated JSON API (`/api/v1/ops-hub/health`) for automation & external monitors.
     */
    public function apiHealth(Request $request, IntegrationHealthService $healthService): JsonResponse
    {
        if (! AccessGuard::can($request->user(), AccessGuard::PERM_VIEW)) {
            return response()->json(['error' => 'Forbidden'], 403);
        }
        $forceFresh = $request->boolean('fresh') && AccessGuard::can($request->user(), AccessGuard::PERM_SETTINGS_MANAGE);
        $health = $healthService->getHealth($forceFresh);
        $httpCode = ($health['summary']['down'] ?? 0) > 0 ? 503 : 200;

        return response()->json($health, $httpCode);
    }

    /**
     * Prometheus exposition endpoint (`/api/v1/ops-hub/metrics`).
     */
    public function apiPrometheus(Request $request, IntegrationHealthService $healthService): Response
    {
        if (! AccessGuard::can($request->user(), AccessGuard::PERM_VIEW)) {
            return response('Forbidden', 403);
        }
        $health = $healthService->getHealth(false);

        return response(IntegrationHealthService::toPrometheus($health['items']), 200, [
            'Content-Type' => 'text/plain; version=0.0.4; charset=utf-8',
        ]);
    }
}

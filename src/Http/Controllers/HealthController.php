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
use LibreNMS\Plugins\OpsHub\Services\PerformanceMonitorService;
use LibreNMS\Plugins\OpsHub\Services\SettingsStore;
use LibreNMS\Plugins\OpsHub\Services\SnapshotStore;

final class HealthController extends Controller
{
    public function index(Request $request, IntegrationHealthService $healthService, SnapshotStore $store): View
    {
        $user = $request->user();
        $force = $request->boolean('refresh') && AccessGuard::isAdmin($user);
        $health = $healthService->getHealth($force);
        $dependencyImpact = IntegrationHealthService::buildDependencyImpactGraph($health['items'] ?? []);

        return view('ops-hub::health.index', [
            'activeTab' => 'health',
            'isAdmin' => AccessGuard::isAdmin($user),
            'health' => $health,
            'dependencyImpact' => $dependencyImpact,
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
    public function apiPrometheus(Request $request, IntegrationHealthService $healthService, SnapshotStore $snapshots, PerformanceMonitorService $perf): Response
    {
        if (! AccessGuard::can($request->user(), AccessGuard::PERM_VIEW)) {
            return response('Forbidden', 403);
        }
        $health = $healthService->getHealth(false);
        $lines = [rtrim(IntegrationHealthService::toPrometheus($health['items']))];

        // Export Ops Hub scheduler self-monitoring & SLO p95 metrics
        $sched = PerformanceMonitorService::evaluateSchedulerHealth($snapshots->getJobHeartbeats(), SettingsStore::all());
        $lines[] = '# HELP ops_hub_scheduler_job_healthy Ops Hub scheduled job health (1=ok, 0.5=delayed, 0=missed/error)';
        $lines[] = '# TYPE ops_hub_scheduler_job_healthy gauge';
        foreach ($sched['jobs'] as $j) {
            $v = match ($j['health']) { 'ok' => 1, 'delayed' => 0.5, 'disabled' => 1, default => 0 };
            $jobLabel = str_replace('"', '\"', (string) $j['job']);
            $lines[] = sprintf('ops_hub_scheduler_job_healthy{job="%s"} %s', $jobLabel, $v);
        }

        $lines[] = '# HELP ops_hub_operation_p95_ms Measured 24h p95 duration in milliseconds per Ops Hub operation';
        $lines[] = '# TYPE ops_hub_operation_p95_ms gauge';
        foreach ($perf->getPerformanceSummary(24) as $slo) {
            if ($slo['p95_ms'] !== null) {
                $op = str_replace('"', '\"', (string) $slo['key']);
                $lines[] = sprintf('ops_hub_operation_p95_ms{operation="%s",target_ms="%d"} %d', $op, (int) $slo['target_ms'], (int) $slo['p95_ms']);
            }
        }

        return response(implode("\n", $lines)."\n", 200, [
            'Content-Type' => 'text/plain; version=0.0.4; charset=utf-8',
        ]);
    }
}

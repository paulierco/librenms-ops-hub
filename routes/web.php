<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use LibreNMS\Plugins\OpsHub\Http\Controllers\GovernanceController;
use LibreNMS\Plugins\OpsHub\Http\Controllers\HealthController;
use LibreNMS\Plugins\OpsHub\Http\Controllers\HubController;
use LibreNMS\Plugins\OpsHub\Http\Controllers\IncidentsController;
use LibreNMS\Plugins\OpsHub\Http\Controllers\OperationsController;
use LibreNMS\Plugins\OpsHub\Http\Controllers\SettingsController;
use LibreNMS\Plugins\OpsHub\Http\Controllers\SiteController;
use LibreNMS\Plugins\OpsHub\Http\Controllers\ToolController;

Route::middleware(['web', 'auth'])->prefix('/plugin/ops-hub')->name('ops_hub.')->group(function (): void {
    // 1. Overview — Problems-First NOC Command Center & Tool Launchpad
    Route::get('/', [HubController::class, 'index'])->name('index');
    Route::get('/wallboard', [HubController::class, 'wallboard'])->name('wallboard');
    Route::get('/wallboard/data', [HubController::class, 'wallboardData'])->name('wallboard.data');
    Route::get('/search', [HubController::class, 'search'])->name('search');
    Route::get('/device/{deviceId}/actions', [HubController::class, 'deviceActions'])
        ->whereNumber('deviceId')
        ->name('device.actions');
    Route::post('/bookmarks', [HubController::class, 'savePersonalBookmark'])->name('bookmarks.store');
    Route::delete('/bookmarks/{bookmarkId}', [HubController::class, 'deletePersonalBookmark'])
        ->where('bookmarkId', 'bm_[a-f0-9]{10}')
        ->name('bookmarks.destroy');
    Route::post('/pin/{slug}', [HubController::class, 'togglePin'])
        ->where('slug', '[a-z0-9_-]{1,120}')
        ->name('pin.toggle');

    // 2. Sites — Global Heatmap, 600-Site Directory & Site 360° (with LibreNMS Custom Maps)
    Route::get('/sites', [SiteController::class, 'index'])->name('sites.index');
    Route::get('/sites/{locationId}', [SiteController::class, 'show'])
        ->whereNumber('locationId')
        ->name('sites.show');
    Route::get('/sites/{locationId}/topology/fullscreen', [SiteController::class, 'fullscreenTopology'])
        ->whereNumber('locationId')
        ->name('sites.topology.fullscreen');
    Route::get('/sites/{locationId}/topology/time-travel', [SiteController::class, 'topologyTimeTravel'])
        ->whereNumber('locationId')
        ->name('sites.topology.time_travel');
    Route::post('/sites/{locationId}/topology/snapshot', [SiteController::class, 'captureTopologySnapshot'])
        ->whereNumber('locationId')
        ->name('sites.topology.snapshot');
    Route::get('/sites/{locationId}/topology/simulate', [SiteController::class, 'simulateFailure'])
        ->whereNumber('locationId')
        ->name('sites.topology.simulate');
    Route::post('/sites/{locationId}/custom-map', [SiteController::class, 'linkCustomMap'])
        ->whereNumber('locationId')
        ->name('sites.custom_map.link');
    Route::post('/sites/{locationId}/custom-map/generate', [SiteController::class, 'generateCustomMap'])
        ->whereNumber('locationId')
        ->name('sites.custom_map.generate');
    Route::get('/sites/{locationId}/section/{section}', [SiteController::class, 'section'])
        ->whereNumber('locationId')
        ->where('section', '[a-z]+')
        ->name('sites.section');

    // 3. Incidents — Topology-Aware Alert Correlation, Read-Only AI Investigations & Shift Handover
    Route::get('/incidents', [IncidentsController::class, 'index'])->name('incidents.index');
    Route::post('/incidents/state', [IncidentsController::class, 'updateState'])->name('incidents.state');
    Route::post('/incidents/ai-investigate', [IncidentsController::class, 'runAiInvestigation'])->name('incidents.ai_investigate');
    Route::get('/incidents/ai-investigations/{investigationId}/status', [IncidentsController::class, 'aiInvestigationStatus'])
        ->whereNumber('investigationId')
        ->name('incidents.ai_status');
    Route::post('/incidents/ai-investigations/{investigationId}/review', [IncidentsController::class, 'reviewAiInvestigation'])
        ->whereNumber('investigationId')
        ->name('incidents.ai_review');
    Route::post('/incidents/handover', [IncidentsController::class, 'addNote'])->name('incidents.handover.store');
    Route::post('/incidents/handover/{noteId}/resolve', [IncidentsController::class, 'resolveNote'])
        ->whereNumber('noteId')
        ->name('incidents.handover.resolve');
    Route::get('/incidents/handover/export', [IncidentsController::class, 'exportMarkdown'])->name('incidents.handover.export');

    // 4. Operations — LAN Health, Proactive Trends, Redundancy, Compliance, Timeline, Infra, Endpoint Finder & LAN Path Explorer
    Route::get('/operations', [OperationsController::class, 'index'])->name('operations.index');
    Route::get('/operations/lan-module/{module}', [OperationsController::class, 'lanModuleApi'])
        ->where('module', '[a-z]+')
        ->name('operations.lan_module');
    Route::get('/operations/lan-path', [OperationsController::class, 'traceLanPathApi'])->name('operations.lan_path');
    Route::get('/operations/redundancy', [OperationsController::class, 'redundancyApi'])->name('operations.redundancy');
    Route::get('/operations/compliance', [OperationsController::class, 'complianceApi'])->name('operations.compliance');
    Route::get('/operations/proactive', [OperationsController::class, 'proactiveApi'])->name('operations.proactive');
    Route::get('/endpoint-finder', [OperationsController::class, 'findEndpointApi'])->name('endpoint.find');
    Route::get('/endpoint-investigate', [OperationsController::class, 'investigateEndpointApi'])->name('endpoint.investigate');

    // 4b. Governance & Planning — Monthly Site Readiness Reports, Global Change Calendar & Engineering Workload
    Route::get('/readiness', [GovernanceController::class, 'readiness'])->name('readiness.index');
    Route::get('/change-calendar', [GovernanceController::class, 'calendar'])->name('calendar.index');
    Route::post('/change-calendar', [GovernanceController::class, 'storeCalendarEntry'])->name('calendar.store');
    Route::delete('/change-calendar/{entryId}', [GovernanceController::class, 'deleteCalendarEntry'])
        ->whereNumber('entryId')
        ->name('calendar.destroy');
    Route::get('/workload', [GovernanceController::class, 'workload'])->name('workload.index');

    // 5. Integrations — Integration Health 2.0 & Tool Catalog / Settings
    Route::get('/health', [HealthController::class, 'index'])->name('health.index');
    Route::post('/health/probe', [HealthController::class, 'probeNow'])->name('health.probe');
    Route::post('/health/credential-rotated/{integrationKey}', [HealthController::class, 'markCredentialRotated'])
        ->where('integrationKey', '[a-zA-Z0-9_:-]{1,96}')
        ->name('health.credential_rotated');

    // Launchpad Tool Catalog & Uploaded Logos
    Route::get('/logos/{filename}', [ToolController::class, 'logo'])
        ->where('filename', 'tool_[a-f0-9]{16}\.(png|jpg|webp|gif|svg)')
        ->name('tools.logo');
    Route::post('/tools', [ToolController::class, 'store'])->name('tools.store');
    Route::delete('/tools/{slug}', [ToolController::class, 'destroy'])
        ->where('slug', '[a-z0-9_-]{1,120}')
        ->name('tools.destroy');
    Route::get('/tools/export', [ToolController::class, 'exportJson'])->name('tools.export');
    Route::post('/tools/import', [ToolController::class, 'importJson'])->name('tools.import');

    // Admin Settings
    Route::get('/settings', [SettingsController::class, 'show'])->name('settings');
    Route::post('/settings', [SettingsController::class, 'save'])->name('settings.save');
    Route::post('/settings/reset', [SettingsController::class, 'reset'])->name('settings.reset');
});

// Authenticated REST API & Prometheus Metrics (explicitly requires LibreNMS Sanctum `auth:sanctum`)
Route::middleware(['api', 'auth:sanctum'])->prefix('/api/v1/ops-hub')->name('ops_hub.api.')->group(function (): void {
    Route::get('/health', [HealthController::class, 'apiHealth'])->name('health');
    Route::get('/metrics', [HealthController::class, 'apiPrometheus'])->name('metrics');
});

<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use LibreNMS\Plugins\OpsHub\Http\Controllers\HealthController;
use LibreNMS\Plugins\OpsHub\Http\Controllers\HubController;
use LibreNMS\Plugins\OpsHub\Http\Controllers\SettingsController;
use LibreNMS\Plugins\OpsHub\Http\Controllers\SiteController;
use LibreNMS\Plugins\OpsHub\Http\Controllers\ToolController;

Route::middleware(['web', 'auth'])->prefix('/plugin/ops-hub')->name('ops_hub.')->group(function (): void {
    // 1. NOC Command Center & Visual Tool Launchpad
    Route::get('/', [HubController::class, 'index'])->name('index');
    Route::get('/search', [HubController::class, 'search'])->name('search');
    Route::post('/bookmarks', [HubController::class, 'savePersonalBookmark'])->name('bookmarks.store');
    Route::delete('/bookmarks/{bookmarkId}', [HubController::class, 'deletePersonalBookmark'])
        ->where('bookmarkId', 'bm_[a-f0-9]{10}')
        ->name('bookmarks.destroy');
    Route::post('/pin/{slug}', [HubController::class, 'togglePin'])
        ->where('slug', '[a-z0-9_-]{1,120}')
        ->name('pin.toggle');

    // 2. Unified Site Operations Dashboard (600+ sites / 10,000+ devices)
    Route::get('/sites', [SiteController::class, 'index'])->name('sites.index');
    Route::get('/sites/{locationId}', [SiteController::class, 'show'])
        ->whereNumber('locationId')
        ->name('sites.show');
    Route::get('/sites/{locationId}/section/{section}', [SiteController::class, 'section'])
        ->whereNumber('locationId')
        ->where('section', '[a-z]+')
        ->name('sites.section');

    // 3. Integration Health Center
    Route::get('/health', [HealthController::class, 'index'])->name('health.index');
    Route::post('/health/probe', [HealthController::class, 'probeNow'])->name('health.probe');
    Route::post('/health/credential-rotated/{integrationKey}', [HealthController::class, 'markCredentialRotated'])
        ->where('integrationKey', '[a-zA-Z0-9_:-]{1,96}')
        ->name('health.credential_rotated');

    // 4. Launchpad Tool Catalog & Uploaded Logos
    Route::get('/logos/{filename}', [ToolController::class, 'logo'])
        ->where('filename', 'tool_[a-f0-9]{16}\.(png|jpg|webp|gif|svg)')
        ->name('tools.logo');
    Route::post('/tools', [ToolController::class, 'store'])->name('tools.store');
    Route::delete('/tools/{slug}', [ToolController::class, 'destroy'])
        ->where('slug', '[a-z0-9_-]{1,120}')
        ->name('tools.destroy');
    Route::get('/tools/export', [ToolController::class, 'exportJson'])->name('tools.export');
    Route::post('/tools/import', [ToolController::class, 'importJson'])->name('tools.import');

    // 5. Admin Settings
    Route::get('/settings', [SettingsController::class, 'show'])->name('settings');
    Route::post('/settings', [SettingsController::class, 'save'])->name('settings.save');
    Route::post('/settings/reset', [SettingsController::class, 'reset'])->name('settings.reset');
});

// Authenticated REST API & Prometheus Metrics (LibreNMS Sanctum `api` middleware)
Route::middleware(['api'])->prefix('/api/v1/ops-hub')->name('ops_hub.api.')->group(function (): void {
    Route::get('/health', [HealthController::class, 'apiHealth'])->name('health');
    Route::get('/metrics', [HealthController::class, 'apiPrometheus'])->name('metrics');
});

<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\View\View;
use LibreNMS\Plugins\OpsHub\Services\AccessGuard;
use LibreNMS\Plugins\OpsHub\Services\SettingsStore;
use LibreNMS\Plugins\OpsHub\Services\SnapshotStore;
use LibreNMS\Plugins\OpsHub\Services\ToolCatalogStore;

final class SettingsController extends Controller
{
    public function show(Request $request, ToolCatalogStore $toolStore, SnapshotStore $snapshots): View
    {
        if (! AccessGuard::isAdmin($request->user())) {
            abort(403, 'Admin permission required.');
        }

        return view('ops-hub::settings.index', [
            'activeTab' => 'settings',
            'isAdmin' => true,
            'settings' => SettingsStore::all(true),
            'tools' => $toolStore->listGlobalTools(null, true),
            'categories' => ToolCatalogStore::DEFAULT_CATEGORIES,
            'storageDriver' => $snapshots->storageDriver(),
            'hasDbTables' => $snapshots->hasDatabaseTables(),
        ]);
    }

    public function save(Request $request): RedirectResponse
    {
        if (! AccessGuard::isAdmin($request->user())) {
            abort(403);
        }

        $intervalMin = max(1, min(60, (int) $request->input('schedule_interval_minutes', 5)));
        $minTtl = $intervalMin * 60 + 60; // Always keep cache TTL >= refresh interval + 60s buffer

        SettingsStore::save([
            'storage_driver' => in_array($request->input('storage_driver'), ['auto', 'database', 'file'], true)
                ? (string) $request->input('storage_driver') : 'auto',
            'site_snapshot_ttl' => max($minTtl, min(3600, (int) $request->input('site_snapshot_ttl', 600))),
            'health_snapshot_ttl' => max(60, min(3600, (int) $request->input('health_snapshot_ttl', 360))),
            'adapter_timeout_seconds' => max(1, min(30, (int) $request->input('adapter_timeout_seconds', 4))),
            'sot_compliance' => in_array($request->input('sot_compliance'), ['nautobot', 'semaphore', 'oxidized'], true)
                ? (string) $request->input('sot_compliance') : 'nautobot',
            'sot_firmware' => in_array($request->input('sot_firmware'), ['nautobot', 'semaphore'], true)
                ? (string) $request->input('sot_firmware') : 'nautobot',
            'sot_topology' => in_array($request->input('sot_topology'), ['nautobot_hybrid', 'librenms_only'], true)
                ? (string) $request->input('sot_topology') : 'nautobot_hybrid',
            'credential_rotation_days' => max(7, min(730, (int) $request->input('credential_rotation_days', 90))),
            'credential_warn_days' => max(1, min(180, (int) $request->input('credential_warn_days', 14))),
            'probe_timeout_seconds' => max(1, min(15, (int) $request->input('probe_timeout_seconds', 3))),
            'probe_verify_ssl' => $request->boolean('probe_verify_ssl', true),
            'probe_allow_private_ips' => $request->boolean('probe_allow_private_ips', true),
            'schedule_enabled' => $request->boolean('schedule_enabled', true),
            'schedule_interval_minutes' => $intervalMin,
            'auto_sync_custom_maps' => $request->boolean('auto_sync_custom_maps', false),
            'custom_map_theme' => in_array($request->input('custom_map_theme'), ['light', 'dark'], true)
                ? (string) $request->input('custom_map_theme') : 'light',
            'custom_map_lacp_mode' => in_array($request->input('custom_map_lacp_mode'), ['physical', 'logical'], true)
                ? (string) $request->input('custom_map_lacp_mode') : 'physical',
            'custom_map_template' => in_array($request->input('custom_map_template'), ['auto', 'ot-purdue'], true)
                ? (string) $request->input('custom_map_template') : 'auto',
            'custom_map_fdb_fallback' => $request->boolean('custom_map_fdb_fallback', false),
            'mcp_gateway_url' => trim((string) $request->input('mcp_gateway_url', '')),
            'local_llm_url' => trim((string) $request->input('local_llm_url', '')),
            'oxidized_url' => trim((string) $request->input('oxidized_url', '')),
            'ai_summary_enabled' => $request->boolean('ai_summary_enabled', true),
        ]);

        return redirect()->route('ops_hub.settings')->with('ops_hub_ok', 'Ops Hub settings saved.');
    }

    public function reset(Request $request): RedirectResponse
    {
        if (! AccessGuard::isAdmin($request->user())) {
            abort(403);
        }

        SettingsStore::reset();

        return redirect()->route('ops_hub.settings')->with('ops_hub_ok', 'Settings reset to .env defaults.');
    }
}

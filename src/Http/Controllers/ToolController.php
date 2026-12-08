<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use LibreNMS\Plugins\OpsHub\Services\AccessGuard;
use LibreNMS\Plugins\OpsHub\Services\ToolCatalogStore;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

final class ToolController extends Controller
{
    public function store(Request $request, ToolCatalogStore $store): RedirectResponse
    {
        if (! AccessGuard::isAdmin($request->user())) {
            abort(403, 'Admin permission required.');
        }

        try {
            $imagePath = trim((string) $request->input('existing_image_path', '')) ?: null;

            if ($request->hasFile('logo') && $request->file('logo')?->isValid()) {
                $file = $request->file('logo');
                $imagePath = $store->storeUploadedLogo(
                    (string) $file->getRealPath(),
                    (string) ($file->getMimeType() ?? ''),
                    (int) $file->getSize()
                );
            }

            $store->saveGlobalTool([
                'slug' => (string) $request->input('slug', ''),
                'name' => (string) $request->input('name', ''),
                'subtitle' => (string) $request->input('subtitle', ''),
                'category' => (string) $request->input('category', 'Core Monitoring'),
                'url' => (string) $request->input('url', ''),
                'site_url_template' => (string) $request->input('site_url_template', ''),
                'icon' => (string) $request->input('icon', 'fa-external-link'),
                'image_path' => $imagePath,
                'accent_color' => (string) $request->input('accent_color', '#3b82f6'),
                'open_new_tab' => $request->boolean('open_new_tab', true),
                'probe_enabled' => $request->boolean('probe_enabled', false),
                'probe_url' => (string) $request->input('probe_url', ''),
                'required_role' => (string) $request->input('required_role', ''),
                'show_on_site' => $request->boolean('show_on_site', false),
                'sort_order' => (int) $request->input('sort_order', 100),
                'enabled' => $request->boolean('enabled', true),
            ]);

            return redirect()->route('ops_hub.settings')->with('ops_hub_ok', 'Tool saved to Launchpad.');
        } catch (Throwable $e) {
            return redirect()->route('ops_hub.settings')->with('ops_hub_error', $e->getMessage());
        }
    }

    public function destroy(Request $request, string $slug, ToolCatalogStore $store): RedirectResponse
    {
        if (! AccessGuard::isAdmin($request->user())) {
            abort(403);
        }

        $store->deleteGlobalTool($slug);

        return redirect()->route('ops_hub.settings')->with('ops_hub_ok', 'Tool removed.');
    }

    /**
     * Serve uploaded Launchpad tool logo/picture securely with immutable cache headers.
     */
    public function logo(string $filename, ToolCatalogStore $store): BinaryFileResponse|Response
    {
        $path = $store->resolveLogoFile($filename);
        if ($path === null) {
            abort(404);
        }

        return response()->file($path, [
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function exportJson(Request $request, ToolCatalogStore $store): JsonResponse
    {
        if (! AccessGuard::isAdmin($request->user())) {
            return response()->json(['error' => 'Admin permission required'], 403);
        }

        return response()->json([
            'exported_at' => gmdate('c'),
            'tools' => $store->listGlobalTools(null, true),
        ], 200, [
            'Content-Disposition' => 'attachment; filename="librenms-ops-hub-tools.json"',
        ]);
    }

    public function importJson(Request $request, ToolCatalogStore $store): RedirectResponse
    {
        if (! AccessGuard::isAdmin($request->user())) {
            abort(403);
        }

        $raw = (string) $request->input('tools_json', '');
        $decoded = json_decode($raw, true);
        $list = is_array($decoded['tools'] ?? null) ? $decoded['tools'] : (is_array($decoded) ? $decoded : []);
        $imported = 0;

        foreach ($list as $item) {
            if (! is_array($item)) {
                continue;
            }
            try {
                $store->saveGlobalTool($item);
                $imported++;
            } catch (Throwable) {
                // Skip invalid entry
            }
        }

        return redirect()->route('ops_hub.settings')->with('ops_hub_ok', "Imported {$imported} Launchpad tool(s).");
    }
}

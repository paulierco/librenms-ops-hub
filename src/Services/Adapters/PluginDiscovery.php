<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services\Adapters;

use App\Models\Plugin;
use Illuminate\Support\Facades\Route;
use Throwable;

/**
 * 100% Dynamic Runtime Plugin Discovery (Zero Hardcoded Plugin Catalog).
 *
 * Discovers every LibreNMS plugin dynamically from:
 *  1. LibreNMS `plugins` database table (v1 and v2 plugins, active state, settings)
 *  2. Composer `vendor/composer/installed.json` (package name, version, description)
 *  3. Laravel's live registered GET routes (entry URL and settings URL)
 */
final class PluginDiscovery
{
    /** @var array<int, string> Deterministic accent palette for dynamically discovered plugins. */
    private const ACCENT_PALETTE = [
        '#3b82f6',
        '#06b6d4',
        '#8b5cf6',
        '#10b981',
        '#f59e0b',
        '#ec4899',
        '#ef4444',
        '#6366f1',
    ];

    /**
     * Discover all installed LibreNMS plugins dynamically (excluding Ops Hub itself).
     *
     * @return array<string, array<string, mixed>>
     */
    public function discover(): array
    {
        $dbPlugins = $this->loadPluginRows();
        $composerPackages = $this->loadComposerPackages();
        $routeIndex = $this->loadRouteIndex();

        return self::buildDiscoveredPlugins($dbPlugins, $composerPackages, $routeIndex);
    }

    /**
     * Pure deterministic discovery assembly (directly unit-testable without Laravel/DB).
     *
     * @param array<string, array{plugin_active:int, version?:?string, settings:array<string, mixed>}> $dbPlugins
     * @param array<int, array{name:string, version:string, description:string, type:string}> $composerPackages
     * @param array<int, array{name:string, uri:string}> $routeIndex
     * @return array<string, array<string, mixed>>
     */
    public static function buildDiscoveredPlugins(array $dbPlugins, array $composerPackages, array $routeIndex): array
    {
        $result = [];

        foreach ($dbPlugins as $pluginName => $row) {
            $key = trim((string) $pluginName);
            if ($key === '' || strtolower($key) === 'ops-hub') {
                continue;
            }

            $pkg = self::matchComposerPackage($key, $composerPackages);
            $routes = self::matchPluginRoutes($key, $routeIndex);
            $enabled = ((int) ($row['plugin_active'] ?? 0)) === 1;
            $version = $pkg['version'] ?? ($row['version'] ?? null);
            $description = ($pkg['description'] ?? '') !== ''
                ? $pkg['description']
                : ($enabled ? 'Installed LibreNMS plugin' : 'Installed (disabled)');

            $url = $routes['entry_url'];
            if ($url === null && $enabled) {
                // Standard LibreNMS fallback entry URL for v1/legacy plugins
                $url = '/plugin/p='.rawurlencode($key);
            }

            $settingsUrl = $routes['settings_url'] ?? ('/plugin/settings/'.rawurlencode($key));

            $result[$key] = [
                'key' => $key,
                'package' => $pkg['name'] ?? null,
                'label' => self::formatPluginLabel($key),
                'description' => $description,
                'installed' => true,
                'enabled' => $enabled,
                'version' => is_string($version) && $version !== '' ? $version : null,
                'url' => $url,
                'settings_url' => $settingsUrl,
                'icon' => 'fa-plug',
                'accent' => self::accentForKey($key),
                'settings' => is_array($row['settings'] ?? null) ? $row['settings'] : [],
            ];
        }

        // Sort enabled plugins first, then alphabetically by label
        uasort($result, static function (array $a, array $b): int {
            $eCmp = ((int) $b['enabled']) <=> ((int) $a['enabled']);
            if ($eCmp !== 0) {
                return $eCmp;
            }

            return strcasecmp((string) $a['label'], (string) $b['label']);
        });

        return $result;
    }

    public static function formatPluginLabel(string $pluginName): string
    {
        $words = preg_split('/[-_\s]+/', trim($pluginName)) ?: [$pluginName];
        $acronyms = ['ai', 'mtr', 'ssh', 'webssh', 'bgp', 'snmp', 'noc', 'api', 'ip', 'dns', 'lldp', 'cdp', 'nac', 'ot', 'it'];
        $formatted = [];

        foreach ($words as $w) {
            $low = strtolower($w);
            if ($low === '') {
                continue;
            }
            if ($low === 'webssh') {
                $formatted[] = 'WebSSH';
            } elseif (in_array($low, $acronyms, true)) {
                $formatted[] = strtoupper($low);
            } else {
                $formatted[] = ucfirst($low);
            }
        }

        return implode(' ', $formatted) ?: $pluginName;
    }

    public static function accentForKey(string $key): string
    {
        $idx = abs(crc32(strtolower($key))) % count(self::ACCENT_PALETTE);

        return self::ACCENT_PALETTE[$idx];
    }

    /**
     * Match a LibreNMS plugin name to its installed Composer package dynamically.
     *
     * @param array<int, array{name:string, version:string, description:string, type:string}> $packages
     * @return array{name:string, version:string, description:string, type:string}|null
     */
    private static function matchComposerPackage(string $pluginName, array $packages): ?array
    {
        $slug = strtolower(trim($pluginName));
        $baseSlug = explode('-', $slug)[0];
        $best = null;
        $bestScore = 0;

        foreach ($packages as $pkg) {
            $pkgName = strtolower($pkg['name']);
            $short = str_contains($pkgName, '/') ? explode('/', $pkgName, 2)[1] : $pkgName;
            $score = 0;

            if ($short === 'librenms-'.$slug || $short === $slug) {
                $score = 100;
            } elseif ($baseSlug !== '' && ($short === 'librenms-'.$baseSlug || str_ends_with($short, '-'.$slug))) {
                $score = 80;
            } elseif ($pkg['type'] === 'librenms-plugin' && (str_contains($short, $slug) || ($baseSlug !== '' && str_contains($short, $baseSlug)))) {
                $score = 60;
            }

            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $pkg;
            }
        }

        return $best;
    }

    /**
     * Dynamically locate a plugin's primary UI entry URL and settings URL from Laravel's live GET routes.
     *
     * @param array<int, array{name:string, uri:string}> $routeIndex
     * @return array{entry_url:?string, settings_url:?string}
     */
    private static function matchPluginRoutes(string $pluginName, array $routeIndex): array
    {
        $slug = strtolower(trim($pluginName));
        $under = str_replace('-', '_', $slug);
        $baseSlug = explode('-', $slug)[0];

        $entryUrl = null;
        $entryScore = 0;
        $settingsUrl = null;
        $settingsScore = 0;

        foreach ($routeIndex as $r) {
            $rName = strtolower($r['name']);
            $uri = '/'.ltrim($r['uri'], '/');

            // Skip parameterized routes (e.g. /plugin/x/{id}) and API/JSON endpoints
            if (str_contains($uri, '{') || str_starts_with($uri, '/api/')) {
                continue;
            }

            $matchesPlugin = str_starts_with($uri, '/plugin/'.$slug)
                || str_starts_with($uri, '/plugins/'.$slug)
                || ($baseSlug !== '' && (str_starts_with($uri, '/plugin/'.$baseSlug) || str_starts_with($uri, '/plugins/'.$baseSlug)))
                || str_starts_with($rName, $slug.'.')
                || str_starts_with($rName, $under.'.')
                || ($baseSlug !== '' && (str_starts_with($rName, $baseSlug.'.') || str_starts_with($rName, $baseSlug.'_plugin.')));

            if (! $matchesPlugin) {
                continue;
            }

            $isSettings = str_ends_with($uri, '/settings') || str_ends_with($rName, '.settings');
            if ($isSettings) {
                $sScore = str_contains($uri, '/'.$slug) ? 100 : 80;
                if ($sScore > $settingsScore) {
                    $settingsScore = $sScore;
                    $settingsUrl = $uri;
                }
                continue;
            }

            // Prefer root plugin path (/plugin/<slug>) or overview/index/chat/workspace/global routes
            $eScore = 10;
            if ($uri === '/plugin/'.$slug || $uri === '/plugins/'.$slug || ($baseSlug !== '' && ($uri === '/plugin/'.$baseSlug || $uri === '/plugins/'.$baseSlug))) {
                $eScore = 100;
            } elseif (preg_match('/\.(overview|index|global|chat|workspace)$/', $rName) === 1) {
                $eScore = 90;
            } elseif (substr_count(trim($uri, '/'), '/') <= 2) {
                $eScore = 50;
            }

            if ($eScore > $entryScore) {
                $entryScore = $eScore;
                $entryUrl = $uri;
            }
        }

        return [
            'entry_url' => $entryUrl,
            'settings_url' => $settingsUrl,
        ];
    }

    /** @return array<string, array{plugin_active:int, version:?string, settings:array<string, mixed>}> */
    private function loadPluginRows(): array
    {
        if (! class_exists(Plugin::class)) {
            return [];
        }

        try {
            $rows = Plugin::query()->get(['plugin_name', 'plugin_active', 'version', 'settings']);
            $out = [];
            foreach ($rows as $row) {
                $settings = is_array($row->settings)
                    ? $row->settings
                    : (is_string($row->settings) ? (json_decode($row->settings, true) ?: []) : []);
                $out[(string) $row->plugin_name] = [
                    'plugin_active' => (int) $row->plugin_active,
                    'version' => isset($row->version) ? (string) $row->version : null,
                    'settings' => is_array($settings) ? $settings : [],
                ];
            }

            return $out;
        } catch (Throwable) {
            return [];
        }
    }

    /** @return array<int, array{name:string, version:string, description:string, type:string}> */
    private function loadComposerPackages(): array
    {
        $candidates = [];
        if (function_exists('base_path')) {
            $candidates[] = base_path('vendor/composer/installed.json');
        }
        $candidates[] = '/opt/librenms/vendor/composer/installed.json';

        foreach ($candidates as $path) {
            if (! is_file($path)) {
                continue;
            }
            $decoded = json_decode((string) @file_get_contents($path), true);
            if (! is_array($decoded)) {
                continue;
            }
            $packages = isset($decoded['packages']) && is_array($decoded['packages']) ? $decoded['packages'] : $decoded;
            $out = [];
            foreach ($packages as $pkg) {
                if (is_array($pkg) && ! empty($pkg['name'])) {
                    $out[] = [
                        'name' => (string) $pkg['name'],
                        'version' => (string) ($pkg['version'] ?? ''),
                        'description' => trim((string) ($pkg['description'] ?? '')),
                        'type' => (string) ($pkg['type'] ?? ''),
                    ];
                }
            }

            return $out;
        }

        return [];
    }

    /** @return array<int, array{name:string, uri:string}> */
    private function loadRouteIndex(): array
    {
        if (! class_exists(Route::class)) {
            return [];
        }

        try {
            $out = [];
            foreach (Route::getRoutes() as $r) {
                if (! in_array('GET', $r->methods(), true)) {
                    continue;
                }
                $out[] = [
                    'name' => (string) ($r->getName() ?? ''),
                    'uri' => (string) $r->uri(),
                ];
            }

            return $out;
        } catch (Throwable) {
            return [];
        }
    }
}

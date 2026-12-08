<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services\Adapters;

use App\Models\Plugin;
use Illuminate\Support\Facades\Route;
use Throwable;

/**
 * Zero-hard-dependency runtime discovery of installed LibreNMS plugins,
 * their Composer package versions, and their UI entry routes.
 */
final class PluginDiscovery
{
    /** @var array<string, array{package:string, label:string, description:string, service_class:string, route:?string, settings_route:?string, icon:string, accent:string}> */
    public const KNOWN_PLUGINS = [
        'akvorado-flow' => [
            'package' => 'community/librenms-akvorado',
            'label' => 'Akvorado',
            'description' => 'Flow collector and console',
            'service_class' => 'LibreNMS\\Plugins\\AkvoradoFlow\\Services\\ExporterHealthService',
            'route' => 'akvorado.overview',
            'settings_route' => 'akvorado.health',
            'icon' => 'fa-area-chart',
            'accent' => '#06b6d4',
        ],
        'semaphore' => [
            'package' => 'community/librenms-semaphore',
            'label' => 'Semaphore',
            'description' => 'Ansible automation & runners',
            'service_class' => 'LibreNMS\\Plugins\\Semaphore\\Services\\SemaphoreClient',
            'route' => 'semaphore.global',
            'settings_route' => 'semaphore.settings',
            'icon' => 'fa-cogs',
            'accent' => '#8b5cf6',
        ],
        'nautobot' => [
            'package' => 'community/librenms-nautobot',
            'label' => 'Nautobot',
            'description' => 'REST and GraphQL Source of Truth',
            'service_class' => 'LibreNMS\\Plugins\\Nautobot\\Services\\NautobotClient',
            'route' => 'nautobot.overview',
            'settings_route' => 'nautobot.settings',
            'icon' => 'fa-sitemap',
            'accent' => '#3b82f6',
        ],
        'webssh' => [
            'package' => 'community/librenms-webssh',
            'label' => 'WebSSH proxy',
            'description' => 'Native browser SSH & SFTP terminal',
            'service_class' => 'LibreNMS\\Plugins\\WebSsh\\Services\\AuditLogReader',
            'route' => 'webssh.workspace',
            'settings_route' => 'webssh.settings',
            'icon' => 'fa-terminal',
            'accent' => '#10b981',
        ],
        'mtr' => [
            'package' => 'community/librenms-mtr',
            'label' => 'MTR probes',
            'description' => 'Distributed path & synthetic diagnostics',
            'service_class' => 'LibreNMS\\Plugins\\Mtr\\Services\\MtrDataService',
            'route' => 'mtr_plugin.overview',
            'settings_route' => 'mtr_plugin.settings',
            'icon' => 'fa-exchange',
            'accent' => '#f59e0b',
        ],
        'ai' => [
            'package' => 'community/librenms-ai',
            'label' => 'LibreNMS AI',
            'description' => 'Autonomous AIOps & incident triage',
            'service_class' => 'LibreNMS\\Plugins\\Ai\\Services\\AiAgentService',
            'route' => 'ai_plugin.chat',
            'settings_route' => 'ai_plugin.settings',
            'icon' => 'fa-magic',
            'accent' => '#ec4899',
        ],
        'graylog' => [
            'package' => 'community/librenms-graylog',
            'label' => 'Graylog',
            'description' => 'Log search and structured syslog',
            'service_class' => 'LibreNMS\\Plugins\\Graylog\\Services\\GraylogDataService',
            'route' => 'graylog.index',
            'settings_route' => 'graylog.settings',
            'icon' => 'fa-file-text-o',
            'accent' => '#ef4444',
        ],
    ];

    /**
     * Discover all known plugins and their installed/enabled/version/route state.
     *
     * @return array<string, array<string, mixed>>
     */
    public function discover(): array
    {
        $dbPlugins = $this->loadPluginRows();
        $versions = $this->loadComposerVersions();
        $result = [];

        foreach (self::KNOWN_PLUGINS as $key => $meta) {
            $classInstalled = class_exists($meta['service_class']);
            $inDb = isset($dbPlugins[$key]);
            $enabled = $inDb ? ((int) $dbPlugins[$key]['plugin_active'] === 1) : $classInstalled;
            $installed = $classInstalled || $inDb;

            $url = null;
            if ($meta['route'] !== null && class_exists(Route::class) && Route::has($meta['route'])) {
                try {
                    $url = route($meta['route']);
                } catch (Throwable) {
                    $url = null;
                }
            }

            $settingsUrl = null;
            if ($meta['settings_route'] !== null && class_exists(Route::class) && Route::has($meta['settings_route'])) {
                try {
                    $settingsUrl = route($meta['settings_route']);
                } catch (Throwable) {
                    $settingsUrl = null;
                }
            }

            $result[$key] = [
                'key' => $key,
                'package' => $meta['package'],
                'label' => $meta['label'],
                'description' => $meta['description'],
                'installed' => $installed,
                'enabled' => $installed && $enabled,
                'version' => $versions[$meta['package']] ?? null,
                'url' => $url,
                'settings_url' => $settingsUrl,
                'icon' => $meta['icon'],
                'accent' => $meta['accent'],
                'settings' => $dbPlugins[$key]['settings'] ?? [],
            ];
        }

        return $result;
    }

    /** @return array<string, array{plugin_active:int, settings:array<string, mixed>}> */
    private function loadPluginRows(): array
    {
        if (! class_exists(Plugin::class)) {
            return [];
        }

        try {
            $rows = Plugin::query()->get(['plugin_name', 'plugin_active', 'settings']);
            $out = [];
            foreach ($rows as $row) {
                $settings = is_array($row->settings)
                    ? $row->settings
                    : (is_string($row->settings) ? (json_decode($row->settings, true) ?: []) : []);
                $out[(string) $row->plugin_name] = [
                    'plugin_active' => (int) $row->plugin_active,
                    'settings' => is_array($settings) ? $settings : [],
                ];
            }

            return $out;
        } catch (Throwable) {
            return [];
        }
    }

    /** @return array<string, string> */
    private function loadComposerVersions(): array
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
                if (is_array($pkg) && ! empty($pkg['name']) && ! empty($pkg['version'])) {
                    $out[(string) $pkg['name']] = (string) $pkg['version'];
                }
            }

            return $out;
        }

        return [];
    }
}

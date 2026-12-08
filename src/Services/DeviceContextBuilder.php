<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services;

/**
 * Shared Cross-Integration Context & Reusable 10-Action Device Menu Builder.
 *
 * Standardizes context propagation (device_id, site_id, hostname, ip, port_id,
 * time_range, nautobot_uuid, incident_id) across every LibreNMS plugin and external tool.
 */
final class DeviceContextBuilder
{
    /**
     * Build the standardized cross-integration contextual action list for any device.
     *
     * @param array{
     *   device_id:int,
     *   hostname:string,
     *   ip?:?string,
     *   site_id?:?int,
     *   site_name?:?string,
     *   os?:?string,
     *   hardware?:?string,
     *   status?:int
     * } $device
     * @param array<string, array<string, mixed>> $plugins Discovered plugins map from PluginDiscovery
     * @param array<int, array<string, mixed>> $externalTools Optional external tools with templates
     * @return array<int, array{key:string, label:string, subtitle:string, icon:string, url:string, available:bool, external:bool}>
     */
    public static function buildDeviceActions(array $device, array $plugins, array $externalTools = []): array
    {
        $id = (int) ($device['device_id'] ?? 0);
        $hostname = trim((string) ($device['hostname'] ?? ''));
        $ip = trim((string) ($device['ip'] ?? $hostname));

        $enabled = static fn (string $k): bool => ! empty($plugins[$k]['enabled']);

        $actions = [
            [
                'key' => 'librenms',
                'label' => 'View device in LibreNMS',
                'subtitle' => 'Device overview, graphs & sensors',
                'icon' => 'fa-desktop',
                'url' => "/device/{$id}",
                'available' => $id > 0,
                'external' => false,
            ],
            [
                'key' => 'ai',
                'label' => 'Investigate with AI',
                'subtitle' => 'Root cause analysis & evidence bundle',
                'icon' => 'fa-magic',
                'url' => "/device/{$id}/ai",
                'available' => $id > 0 && $enabled('ai'),
                'external' => false,
            ],
            [
                'key' => 'webssh',
                'label' => 'Open SSH session',
                'subtitle' => 'Native WebSSH terminal',
                'icon' => 'fa-terminal',
                'url' => "/device/{$id}/tab=webssh",
                'available' => $id > 0 && $enabled('webssh'),
                'external' => false,
            ],
            [
                'key' => 'graylog',
                'label' => 'Search last 30 minutes of logs',
                'subtitle' => 'Graylog structured syslog & events',
                'icon' => 'fa-file-text-o',
                'url' => "/device/{$id}/tab=logs/section=graylog",
                'available' => $id > 0 && $enabled('graylog'),
                'external' => false,
            ],
            [
                'key' => 'akvorado',
                'label' => 'Analyze recent network flows',
                'subtitle' => 'Akvorado top talkers & conversations',
                'icon' => 'fa-area-chart',
                'url' => "/device/{$id}/tab=akvorado",
                'available' => $id > 0 && $enabled('akvorado-flow'),
                'external' => false,
            ],
            [
                'key' => 'mtr',
                'label' => 'Run connectivity diagnostics',
                'subtitle' => 'Multi-vantage MTR path & loss trace',
                'icon' => 'fa-exchange',
                'url' => "/device/{$id}/tab=mtr",
                'available' => $id > 0 && $enabled('mtr'),
                'external' => false,
            ],
            [
                'key' => 'semaphore',
                'label' => 'Run diagnostic playbook',
                'subtitle' => 'Semaphore Ansible automation tab',
                'icon' => 'fa-cogs',
                'url' => "/device/{$id}/tab=semaphore",
                'available' => $id > 0 && $enabled('semaphore'),
                'external' => false,
            ],
            [
                'key' => 'nautobot',
                'label' => 'View Nautobot inventory',
                'subtitle' => 'Rack, cables, Golden Config & EoL',
                'icon' => 'fa-sitemap',
                'url' => "/device/{$id}/nautobot",
                'available' => $id > 0 && $enabled('nautobot'),
                'external' => false,
            ],
            [
                'key' => 'oxidized',
                'label' => 'Compare configurations',
                'subtitle' => 'LibreNMS / Oxidized config versions & diff',
                'icon' => 'fa-code-fork',
                'url' => "/device/{$id}/tab=showconfig",
                'available' => $id > 0,
                'external' => false,
            ],
        ];

        // Append any external Launchpad tools that define a site/device URL template (e.g. ServiceNow, FortiManager)
        foreach ($externalTools as $tool) {
            $tpl = trim((string) ($tool['site_url_template'] ?? ''));
            if ($tpl === '') {
                continue;
            }
            $expanded = ToolCatalogStore::expandUrlTemplate($tpl, [
                'site' => (string) ($device['site_name'] ?? ''),
                'location_id' => (int) ($device['site_id'] ?? 0),
                'hostname' => $hostname,
                'ip' => $ip,
            ]);
            if ($expanded === '') {
                continue;
            }
            $actions[] = [
                'key' => 'ext:'.(string) ($tool['slug'] ?? 'tool'),
                'label' => 'Open in '.(string) ($tool['name'] ?? 'External Tool'),
                'subtitle' => (string) ($tool['subtitle'] ?? 'Contextual external link'),
                'icon' => (string) ($tool['icon'] ?? 'fa-external-link'),
                'url' => $expanded,
                'available' => true,
                'external' => true,
            ];
        }

        return $actions;
    }
}

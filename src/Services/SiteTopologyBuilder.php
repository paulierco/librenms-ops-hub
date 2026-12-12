<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services;

/**
 * Builds the clean, role-and-area-grouped logical site topology model
 * (WAN / Internet -> Core Switches -> Functional Areas such as Office / Production / Warehouse)
 * instead of an unreadable 120-node raw LLDP hairball.
 *
 * Uses Nautobot Device Roles & Sub-Location hierarchy when available, falling back
 * deterministically to LibreNMS device `type`, `sysName`/hostname conventions, and Device Groups.
 */
final class SiteTopologyBuilder
{
    /**
     * @param array<int, array{
     *   device_id:int,
     *   hostname:string,
     *   sysName?:?string,
     *   status:int,
     *   type?:?string,
     *   role?:?string,
     *   area?:?string,
     *   alerts?:int,
     *   critical_alerts?:int,
     *   group_names?:array<int, string>
     * }> $devices
     * @param array{total:int, degraded:int, down:int} $wanSummary
     * @return array{
     *   wan: array{label:string, status:string, total:int, degraded:int, down:int},
     *   cores: array<int, array{device_id:int, label:string, status:string, alerts:int}>,
     *   zones: array<int, array{name:string, count:int, online:int, down:int, alerts:int, status:string, device_ids:array<int, int>}>
     * }
     */
    public static function build(array $devices, array $wanSummary = ['total' => 0, 'degraded' => 0, 'down' => 0]): array
    {
        $wanStatus = 'healthy';
        if (($wanSummary['down'] ?? 0) > 0 && ($wanSummary['down'] >= max(1, (int) ($wanSummary['total'] ?? 0)))) {
            $wanStatus = 'critical';
        } elseif (($wanSummary['degraded'] ?? 0) > 0 || ($wanSummary['down'] ?? 0) > 0) {
            $wanStatus = 'degraded';
        }

        $cores = [];
        $zonesMap = [];

        foreach ($devices as $dev) {
            $tier = self::classifyTier($dev);
            $isOnline = ((int) ($dev['status'] ?? 0)) === 1;
            $alerts = (int) ($dev['alerts'] ?? 0);
            $crit = (int) ($dev['critical_alerts'] ?? 0);

            if ($tier === 'core') {
                $coreStatus = ! $isOnline ? 'critical' : ($crit > 0 || $alerts > 0 ? 'degraded' : 'healthy');
                $cores[] = [
                    'device_id' => (int) $dev['device_id'],
                    'label' => self::shortLabel((string) (($dev['sysName'] ?? '') ?: ($dev['hostname'] ?? ''))),
                    'status' => $coreStatus,
                    'alerts' => $alerts,
                ];
                continue;
            }

            if ($tier === 'wan') {
                // WAN routers contribute to WAN tier status
                if (! $isOnline) {
                    $wanStatus = 'critical';
                } elseif ($alerts > 0 && $wanStatus === 'healthy') {
                    $wanStatus = 'degraded';
                }
                continue;
            }

            $zoneName = self::classifyZone($dev);
            if (! isset($zonesMap[$zoneName])) {
                $zonesMap[$zoneName] = [
                    'name' => $zoneName,
                    'count' => 0,
                    'online' => 0,
                    'down' => 0,
                    'alerts' => 0,
                    'critical_alerts' => 0,
                    'device_ids' => [],
                ];
            }

            $zonesMap[$zoneName]['count']++;
            if ($isOnline) {
                $zonesMap[$zoneName]['online']++;
            } else {
                $zonesMap[$zoneName]['down']++;
            }
            $zonesMap[$zoneName]['alerts'] += $alerts;
            $zonesMap[$zoneName]['critical_alerts'] += $crit;
            $zonesMap[$zoneName]['device_ids'][] = (int) $dev['device_id'];
        }

        // Keep Core tier crisp (up to 4 explicit core nodes; if more, sort critical/degraded first)
        usort($cores, static fn (array $a, array $b): int => self::severityRank($b['status']) <=> self::severityRank($a['status'])
            ?: strcmp($a['label'], $b['label']));
        if (count($cores) > 4) {
            $cores = array_slice($cores, 0, 4);
        }

        $zones = [];
        foreach ($zonesMap as $z) {
            $zStatus = 'healthy';
            if ($z['down'] > 0 && ($z['down'] >= max(2, (int) ceil($z['count'] * 0.2)))) {
                $zStatus = 'critical';
            } elseif ($z['down'] > 0 || $z['critical_alerts'] > 0 || $z['alerts'] > 0) {
                $zStatus = 'degraded';
            }
            $zones[] = [
                'name' => $z['name'],
                'count' => $z['count'],
                'online' => $z['online'],
                'down' => $z['down'],
                'alerts' => $z['alerts'],
                'status' => $zStatus,
                'device_ids' => $z['device_ids'],
            ];
        }

        usort($zones, static fn (array $a, array $b): int => $b['count'] <=> $a['count'] ?: strcmp($a['name'], $b['name']));

        // Cap rendered zone boxes to 6 by grouping tail into "Other"
        if (count($zones) > 6) {
            $kept = array_slice($zones, 0, 5);
            $tail = array_slice($zones, 5);
            $other = ['name' => 'Other', 'count' => 0, 'online' => 0, 'down' => 0, 'alerts' => 0, 'status' => 'healthy', 'device_ids' => []];
            foreach ($tail as $t) {
                $other['count'] += $t['count'];
                $other['online'] += $t['online'];
                $other['down'] += $t['down'];
                $other['alerts'] += $t['alerts'];
                $other['device_ids'] = array_merge($other['device_ids'], $t['device_ids']);
                if (self::severityRank($t['status']) > self::severityRank($other['status'])) {
                    $other['status'] = $t['status'];
                }
            }
            $kept[] = $other;
            $zones = $kept;
        }

        return [
            'wan' => [
                'label' => 'WAN / Internet',
                'status' => $wanStatus,
                'total' => (int) ($wanSummary['total'] ?? 0),
                'degraded' => (int) ($wanSummary['degraded'] ?? 0),
                'down' => (int) ($wanSummary['down'] ?? 0),
            ],
            'cores' => $cores,
            'zones' => $zones,
        ];
    }

    /**
     * Classify a device's logical role (core, distribution, access, firewall, router, etc.)
     * using the canonical SiteLldpTopologyService classifier.
     *
     * @param array<string, mixed> $dev
     */
    public static function classifyRole(array $dev): string
    {
        return SiteLldpTopologyService::classifyRole($dev);
    }

    /** @param array<string, mixed> $dev */
    private static function classifyTier(array $dev): string
    {
        $role = strtolower(trim((string) ($dev['role'] ?? '')));
        $name = strtolower(trim((string) (($dev['sysName'] ?? '').' '.($dev['hostname'] ?? ''))));
        $type = strtolower(trim((string) ($dev['type'] ?? '')));

        if (str_contains($role, 'wan') || str_contains($role, 'edge') || str_contains($role, 'firewall')
            || str_contains($role, 'border') || $type === 'firewall'
            || preg_match('/\b(fw|fgt|wan|edge|rtr|sdwan|isr|asr)\b/i', $name)) {
            return 'wan';
        }

        if (str_contains($role, 'core') || str_contains($role, 'spine') || str_contains($role, 'distribution')
            || preg_match('/(^|[-_.])(core|cr|dist|spine)([-_.]?\d+)?($|[-_.])/i', $name)) {
            return 'core';
        }

        return 'access';
    }

    /** @param array<string, mixed> $dev */
    private static function classifyZone(array $dev): string
    {
        $area = trim((string) ($dev['area'] ?? ''));
        if ($area !== '') {
            return $area;
        }

        $groups = is_array($dev['group_names'] ?? null) ? $dev['group_names'] : [];
        foreach ($groups as $g) {
            $gl = strtolower((string) $g);
            foreach (['Office', 'Production', 'Warehouse', 'Logistics', 'OT', 'DMZ', 'Campus', 'Wireless'] as $zone) {
                if (str_contains($gl, strtolower($zone))) {
                    return $zone;
                }
            }
        }

        $name = strtolower(trim((string) (($dev['sysName'] ?? '').' '.($dev['hostname'] ?? ''))));
        if (preg_match('/(prod|mfg|plant|shop|ot|plc|factory)/i', $name)) {
            return 'Production';
        }
        if (preg_match('/(wh|wareh|log|dock|ship)/i', $name)) {
            return 'Warehouse';
        }
        if (preg_match('/(off|admin|hq|corp|bldg|floor)/i', $name)) {
            return 'Office';
        }
        if (preg_match('/(ap|wlan|wifi|wlc)/i', $name)) {
            return 'Wireless';
        }

        $type = strtolower(trim((string) ($dev['type'] ?? '')));

        return match ($type) {
            'wireless' => 'Wireless',
            'server' => 'Servers',
            'storage' => 'Storage',
            'power' => 'Power / UPS',
            default => 'Access Switches',
        };
    }

    private static function shortLabel(string $name): string
    {
        $short = explode('.', trim($name))[0];

        return mb_substr($short !== '' ? $short : $name, 0, 22);
    }

    private static function severityRank(string $status): int
    {
        return match ($status) {
            'critical' => 3,
            'degraded' => 2,
            'healthy' => 1,
            default => 0,
        };
    }
}

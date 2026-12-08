<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services;

/**
 * Pure in-memory synthetic production-scale benchmark (600 sites, 10,000 devices, 1,200+ alerts).
 * Shared by `php artisan ops-hub:benchmark` and PHPUnit regression tests without requiring DB/Laravel bootstrap.
 */
final class ScaleBenchmarkService
{
    /**
     * @return array{all_passed:bool, total_ms:int, peak_memory_mb:float, stages:array<int, array{stage:string, items:string, duration_ms:int, target_ms:int, passed:bool}>}
     */
    public static function run(int $siteCount = 600, int $deviceCount = 10000, int $alertCount = 1200): array
    {
        $totalStart = microtime(true);
        $stages = [];

        // 1. Canonical health scoring across 600 sites (10,000 devices distributed)
        $t0 = microtime(true);
        $sites = [];
        $devsPerSite = max(1, (int) floor($deviceCount / $siteCount));
        $regions = ['EMEA', 'Americas', 'APAC'];
        $countries = ['Germany', 'Romania', 'Mexico', 'USA', 'Japan', 'Poland'];
        $types = ['Production plant', 'Office', 'Warehouse', 'Datacenter'];

        for ($s = 1; $s <= $siteCount; $s++) {
            $down = ($s % 25 === 0) ? 1 : 0;
            $coreDown = ($s % 120 === 0) ? 1 : 0;
            $activeAlerts = ($s % 15 === 0) ? 3 : 0;
            $critAlerts = ($s % 60 === 0) ? 1 : 0;
            $scored = SiteHealthScorer::evaluate([
                'devices_monitored' => $devsPerSite,
                'core_total' => 2,
                'core_down' => $coreDown,
                'access_total' => max(1, $devsPerSite - 2),
                'access_down' => $down,
                'alerts_active' => $activeAlerts,
                'alerts_critical' => $critAlerts,
                'wan_total' => 2,
                'wan_degraded' => ($s % 40 === 0) ? 1 : 0,
                'wan_down' => 0,
                'resource_issues' => ($s % 50 === 0) ? 1 : 0,
                'compliance_pct' => 96.0,
                'stale_devices' => 0,
            ]);
            if ($scored['score'] === null) {
                throw new \RuntimeException("Scale benchmark invariant failed: SiteHealthScorer returned null score for site {$s}.");
            }
            $sites[] = [
                'location_id' => $s,
                'location_name' => $regions[$s % 3].' - '.$countries[$s % 6].' Plant '.$s,
                'status' => $scored['status'],
                'health_score' => $scored['score'],
                'devices_total' => $devsPerSite,
                'devices_online' => $devsPerSite - $down - $coreDown,
                'devices_down' => $down + $coreDown,
                'alerts_active' => $activeAlerts,
                'alerts_critical' => $critAlerts,
                'region' => $regions[$s % 3],
                'country' => $countries[$s % 6],
                'site_type' => $types[$s % 4],
                'business_unit' => 'Manufacturing',
                'criticality' => $s % 5 === 0 ? 'Tier 1 / Critical' : 'Tier 2 / Standard',
                'network_zone' => $s % 2 === 0 ? 'IT / OT' : 'IT',
            ];
        }
        $ms = (int) round((microtime(true) - $t0) * 1000);
        $stages[] = [
            'stage' => 'Canonical site health scoring',
            'items' => "{$siteCount} sites / {$deviceCount} devices",
            'duration_ms' => $ms,
            'target_ms' => 1000,
            'passed' => $ms <= 1000,
        ];

        // 2. Collapsible 600-site heatmap metadata enrichment & grouping
        $t0 = microtime(true);
        $enriched = NautobotSiteMetadataService::applyMetadata($sites, []);
        $grouped = SiteAggregatorService::groupSitesForHeatmap($enriched, 'region');
        $ms = (int) round((microtime(true) - $t0) * 1000);
        $stages[] = [
            'stage' => '600-site metadata & heatmap grouping',
            'items' => count($sites).' sites -> '.count($grouped).' bands',
            'duration_ms' => $ms,
            'target_ms' => 500,
            'passed' => $ms <= 500,
        ];

        // 3. Multi-signal incident correlation across 1,200 simultaneous active alerts
        $t0 = microtime(true);
        $alerts = [];
        $baseTs = time() - 600;
        $rules = ['Device Down / Unreachable', 'Optical RX low dBm', '802.1X RADIUS auth failure', 'BGP session down', 'High CPU utilization'];
        for ($a = 1; $a <= $alertCount; $a++) {
            $locId = ($a % 60) + 1;
            $devId = ($locId * 20) + ($a % 15);
            $alerts[] = [
                'alert_id' => $a,
                'device_id' => $devId,
                'hostname' => sprintf('sw-site%03d-acc%02d', $locId, $a % 15),
                'location_id' => $locId,
                'site_name' => 'Site '.$locId,
                'rule_name' => $rules[$a % 5],
                'severity' => $a % 4 === 0 ? 'critical' : 'warning',
                'timestamp' => gmdate('Y-m-d H:i:s', $baseTs + ($a % 300)),
                'status' => $a % 5 === 0 ? 0 : 1,
                'role' => $a % 15 === 0 ? 'core' : 'access',
            ];
        }
        $clusters = IncidentCorrelator::cluster($alerts, [], 900);
        $ms = (int) round((microtime(true) - $t0) * 1000);
        $stages[] = [
            'stage' => 'Multi-signal alert storm correlation',
            'items' => "{$alertCount} alerts -> ".count($clusters).' incidents',
            'duration_ms' => $ms,
            'target_ms' => 2000,
            'passed' => $ms <= 2000,
        ];

        // 4. Deterministic hourly & daily rollup computation for 600 sites x 12 intervals (7,200 raw rows)
        $t0 = microtime(true);
        $rawHistory = [];
        $hourStart = strtotime(gmdate('Y-m-d H:00:00')) - 3600;
        for ($s = 1; $s <= $siteCount; $s++) {
            for ($i = 0; $i < 12; $i++) {
                $rawHistory[] = [
                    'location_id' => $s,
                    'health_score' => 95 - ($i % 5),
                    'devices_down' => $i === 6 && $s % 30 === 0 ? 1 : 0,
                    'alerts_active' => $s % 20 === 0 ? 2 : 0,
                    'recorded_at' => gmdate('Y-m-d H:i:s', $hourStart + ($i * 300)),
                ];
            }
        }
        $hourly = SnapshotStore::computeRollups($rawHistory, 'hourly');
        $daily = SnapshotStore::computeRollups($rawHistory, 'daily');
        $ms = (int) round((microtime(true) - $t0) * 1000);
        $stages[] = [
            'stage' => 'Hourly & daily history rollup',
            'items' => count($rawHistory).' raw -> '.count($hourly).' hourly / '.count($daily).' daily',
            'duration_ms' => $ms,
            'target_ms' => 1500,
            'passed' => $ms <= 1500,
        ];

        $allPassed = count(array_filter($stages, static fn (array $st): bool => ! $st['passed'])) === 0;

        return [
            'all_passed' => $allPassed,
            'total_ms' => (int) round((microtime(true) - $totalStart) * 1000),
            'peak_memory_mb' => round(memory_get_peak_usage(true) / 1048576, 1),
            'stages' => $stages,
        ];
    }
}

<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services;

/**
 * Deterministic 0–100 Site Health Scorer (designed for 600+ sites / 10,000+ devices).
 * Classifies sites as:
 *   - healthy  (>= 85)
 *   - degraded (60–84)
 *   - critical (< 60)
 * Returns exact sorted penalty drivers so operators and AI summaries know WHY a site is degraded.
 */
final class SiteHealthScorer
{
    /** @var array<string, int> */
    public const DEFAULT_WEIGHTS = [
        'device_availability' => 25,
        'active_alerts' => 20,
        'wan_status' => 15,
        'interface_errors' => 10,
        'traffic_saturation' => 10,
        'config_compliance' => 10,
        'documentation_quality' => 5,
        'security_lifecycle' => 5,
    ];

    /**
     * Compute a deterministic site health score.
     *
     * @param array<string, float|int> $penalties Ratio in [0.0, 1.0] per dimension (0.0 = healthy, 1.0 = worst)
     * @param array<string, int|float> $customWeights Optional weight overrides
     * @return array{
     *   score: int,
     *   status: 'healthy'|'degraded'|'critical',
     *   drivers: array<int, array{factor:string, label:string, penalty:float, ratio:float}>
     * }
     */
    public static function score(array $penalties, array $customWeights = []): array
    {
        $weights = array_merge(self::DEFAULT_WEIGHTS, $customWeights);
        $totalWeight = max(1.0, (float) array_sum($weights));

        $totalPenalty = 0.0;
        $drivers = [];

        foreach ($weights as $factor => $w) {
            $normWeight = ((float) $w / $totalWeight) * 100.0;
            $ratio = max(0.0, min(1.0, (float) ($penalties[$factor] ?? 0.0)));
            $penalty = round($normWeight * $ratio, 2);
            $totalPenalty += $penalty;

            if ($penalty > 0.0) {
                $drivers[] = [
                    'factor' => (string) $factor,
                    'label' => self::labelFor((string) $factor),
                    'penalty' => $penalty,
                    'ratio' => round($ratio, 3),
                ];
            }
        }

        usort($drivers, static fn (array $a, array $b): int => $b['penalty'] <=> $a['penalty']);

        $score = max(0, min(100, (int) round(100.0 - $totalPenalty)));
        $status = $score >= 85 ? 'healthy' : ($score >= 60 ? 'degraded' : 'critical');

        return [
            'score' => $score,
            'status' => $status,
            'drivers' => $drivers,
        ];
    }

    /**
     * Derive normalized penalty ratios [0.0, 1.0] from raw site telemetry counters.
     *
     * @param array<string, mixed> $metrics
     * @return array<string, float>
     */
    public static function penaltiesFromMetrics(array $metrics): array
    {
        $totalDevices = max(1, (int) ($metrics['devices_total'] ?? 0));
        $downDevices = max(0, (int) ($metrics['devices_down'] ?? 0));
        $activeAlerts = max(0, (int) ($metrics['alerts_active'] ?? 0));
        $criticalAlerts = max(0, (int) ($metrics['alerts_critical'] ?? 0));
        $wanTotal = max(0, (int) ($metrics['wan_total'] ?? 0));
        $wanDegraded = max(0, (int) ($metrics['wan_degraded'] ?? 0));
        $errorPorts = max(0, (int) ($metrics['error_ports'] ?? 0));
        $saturatedPorts = max(0, (int) ($metrics['saturated_ports'] ?? 0));
        $compliancePct = isset($metrics['compliance_pct']) && is_numeric($metrics['compliance_pct'])
            ? (float) $metrics['compliance_pct'] : null;
        $documentationPct = isset($metrics['documentation_pct']) && is_numeric($metrics['documentation_pct'])
            ? (float) $metrics['documentation_pct'] : null;
        $securityIssues = max(0, (int) ($metrics['security_issues'] ?? 0));

        // Availability: 10% down devices = full availability penalty for large sites
        $availRatio = min(1.0, ($downDevices / $totalDevices) * 4.0);
        if ($downDevices > 0 && $availRatio < 0.25) {
            $availRatio = 0.25;
        }

        // Alerts: critical alerts weigh 3x warning alerts
        $alertRatio = min(1.0, (($criticalAlerts * 3) + max(0, $activeAlerts - $criticalAlerts)) / 12.0);

        // WAN: 1 of 2 WAN circuits degraded = 0.5, all degraded = 1.0
        $wanRatio = $wanTotal > 0 ? min(1.0, $wanDegraded / $wanTotal) : 0.0;

        // Interface errors & traffic saturation
        $errorRatio = min(1.0, $errorPorts / 10.0);
        $satRatio = min(1.0, $saturatedPorts / 6.0);

        // Compliance & documentation (only penalize when data exists)
        $compRatio = $compliancePct !== null ? max(0.0, min(1.0, (100.0 - $compliancePct) / 100.0)) : 0.0;
        $docRatio = $documentationPct !== null ? max(0.0, min(1.0, (100.0 - $documentationPct) / 100.0)) : 0.0;
        $secRatio = min(1.0, $securityIssues / 10.0);

        return [
            'device_availability' => round($availRatio, 4),
            'active_alerts' => round($alertRatio, 4),
            'wan_status' => round($wanRatio, 4),
            'interface_errors' => round($errorRatio, 4),
            'traffic_saturation' => round($satRatio, 4),
            'config_compliance' => round($compRatio, 4),
            'documentation_quality' => round($docRatio, 4),
            'security_lifecycle' => round($secRatio, 4),
        ];
    }

    public static function labelFor(string $factor): string
    {
        return match ($factor) {
            'device_availability' => 'Device Availability',
            'active_alerts' => 'Active Alerts',
            'wan_status' => 'WAN Circuit Health',
            'interface_errors' => 'Interface Errors & Discards',
            'traffic_saturation' => 'Uplink Saturation',
            'config_compliance' => 'Config Compliance',
            'documentation_quality' => 'Documentation Quality',
            'security_lifecycle' => 'Security & Firmware Lifecycle',
            default => ucwords(str_replace('_', ' ', $factor)),
        };
    }
}

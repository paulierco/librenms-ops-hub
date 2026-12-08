<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services;

/**
 * Role-Weighted, Explainable Site Health Scoring Engine v2.1.
 *
 * Core principle: Missing information must NEVER be interpreted as healthy infrastructure.
 *   - 0 monitored devices -> status = 'unmonitored', score = null (N/A)
 *   - Scheduled maintenance -> status = 'maintenance'
 *   - All monitored devices stale -> status = 'unknown', score = null (N/A)
 *   - Core/dist down or all redundant uplinks down -> status = 'critical' (score <= 55)
 *   - Active critical alert or any monitored device down -> at least 'degraded' (score <= 80 / 84)
 */
final class SiteHealthScorer
{
    /** @var array<string, int> */
    public const DEFAULT_WEIGHTS = [
        'core_dist_availability' => 35,
        'access_availability' => 20,
        'alerts' => 20,
        'uplink_health' => 10,
        'resource_health' => 5,
        'backup_compliance' => 5,
        'data_freshness' => 5,
    ];

    /**
     * Evaluate full site health from reconciled raw metrics.
     *
     * @param array<string, mixed> $metrics
     * @param array<string, int|float> $customWeights
     * @return array{
     *   score: ?int,
     *   status: 'healthy'|'degraded'|'critical'|'unknown'|'maintenance'|'unmonitored',
     *   override: ?string,
     *   primary_issue: ?string,
     *   dimensions: array<int, array{factor:string, label:string, pct:?int, weight:int, penalty:float}>,
     *   drivers: array<int, array{factor:string, label:string, penalty:float, ratio:float}>,
     *   reasons: array<int, string>
     * }
     */
    public static function evaluate(array $metrics, array $customWeights = []): array
    {
        $monitored = max(0, (int) ($metrics['devices_monitored'] ?? $metrics['devices_total'] ?? 0));
        $disabled = max(0, (int) ($metrics['devices_disabled'] ?? 0));
        $ignored = max(0, (int) ($metrics['devices_ignored'] ?? 0));

        // P0 Fix: Never score a site with 0 monitored devices as 100/100 Healthy!
        if ($monitored === 0) {
            $reason = ($disabled + $ignored) > 0
                ? sprintf('No actively monitored devices (%d disabled/ignored).', $disabled + $ignored)
                : 'No devices assigned to this site.';

            return [
                'score' => null,
                'status' => 'unmonitored',
                'override' => 'No monitored devices',
                'primary_issue' => 'Unmonitored site',
                'dimensions' => [],
                'drivers' => [],
                'reasons' => [$reason],
            ];
        }

        $down = max(0, (int) ($metrics['devices_down'] ?? 0));
        $coreTotal = max(0, (int) ($metrics['core_total'] ?? 0));
        $coreDown = max(0, (int) ($metrics['core_down'] ?? 0));
        $accessTotal = max(0, (int) ($metrics['access_total'] ?? max(0, $monitored - $coreTotal)));
        $accessDown = max(0, (int) ($metrics['access_down'] ?? max(0, $down - $coreDown)));
        $activeAlerts = max(0, (int) ($metrics['alerts_active'] ?? 0));
        $criticalAlerts = max(0, (int) ($metrics['alerts_critical'] ?? 0));
        $wanTotal = max(0, (int) ($metrics['wan_total'] ?? 0));
        $wanDown = max(0, (int) ($metrics['wan_down'] ?? 0));
        $wanDegraded = max(0, (int) ($metrics['wan_degraded'] ?? 0));
        $errorPorts = max(0, (int) ($metrics['error_ports'] ?? 0));
        $saturatedPorts = max(0, (int) ($metrics['saturated_ports'] ?? 0));
        $resourceIssues = max(0, (int) ($metrics['resource_issues'] ?? 0));
        $staleDevices = max(0, (int) ($metrics['stale_devices'] ?? 0));
        $inMaintenance = ! empty($metrics['in_maintenance']);
        $compliancePct = isset($metrics['compliance_pct']) && is_numeric($metrics['compliance_pct'])
            ? (float) $metrics['compliance_pct'] : null;

        // P0 Fix: All monitored devices stale -> Unknown (score = null, never Healthy)
        if (! $inMaintenance && $staleDevices >= $monitored) {
            return [
                'score' => null,
                'status' => 'unknown',
                'override' => 'Monitoring data stale across all devices',
                'primary_issue' => 'Monitoring unavailable',
                'dimensions' => [],
                'drivers' => [],
                'reasons' => [sprintf('All %d monitored device(s) have stale polling data (>20 min old).', $monitored)],
            ];
        }

        $corePenalty = $coreTotal > 0 ? min(1.0, $coreDown / $coreTotal) : 0.0;
        $accessPenalty = $accessTotal > 0 ? min(1.0, ($accessDown / $accessTotal) * 2.0) : min(1.0, $down / $monitored);
        if ($accessDown > 0 && $accessPenalty < 0.35) {
            $accessPenalty = 0.35;
        }
        $alertPenalty = min(1.0, (($criticalAlerts * 3.5) + max(0, $activeAlerts - $criticalAlerts)) / 10.0);

        $uplinkPenalty = 0.0;
        if ($wanTotal > 0 && ($wanDown > 0 || $wanDegraded > 0)) {
            $uplinkPenalty = min(1.0, ($wanDown + ($wanDegraded * 0.6)) / $wanTotal);
        } elseif ($errorPorts > 0 || $saturatedPorts > 0) {
            $uplinkPenalty = min(1.0, ($errorPorts * 0.12) + ($saturatedPorts * 0.18));
        }

        $resourcePenalty = min(1.0, $resourceIssues / 5.0);
        $compliancePenalty = $compliancePct !== null ? max(0.0, min(1.0, (100.0 - $compliancePct) / 100.0)) : 0.0;
        $freshnessPenalty = min(1.0, $staleDevices / $monitored);

        $penalties = [
            'core_dist_availability' => round($corePenalty, 4),
            'access_availability' => round($accessPenalty, 4),
            'alerts' => round($alertPenalty, 4),
            'uplink_health' => round($uplinkPenalty, 4),
            'resource_health' => round($resourcePenalty, 4),
            'backup_compliance' => round($compliancePenalty, 4),
            'data_freshness' => round($freshnessPenalty, 4),
        ];

        $weights = array_merge(self::DEFAULT_WEIGHTS, $customWeights);
        $totalWeight = max(1.0, (float) array_sum($weights));

        $totalPenalty = 0.0;
        $dimensions = [];
        $drivers = [];

        foreach ($weights as $factor => $w) {
            $normWeight = ((float) $w / $totalWeight) * 100.0;
            $ratio = max(0.0, min(1.0, (float) ($penalties[$factor] ?? 0.0)));
            $penalty = round($normWeight * $ratio, 2);
            $totalPenalty += $penalty;
            $healthPct = ($factor === 'backup_compliance' && $compliancePct === null)
                ? null
                : max(0, min(100, (int) round((1.0 - $ratio) * 100.0)));

            $dimensions[] = [
                'factor' => (string) $factor,
                'label' => self::labelFor((string) $factor),
                'pct' => $healthPct,
                'weight' => (int) round($normWeight),
                'penalty' => $penalty,
            ];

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
        $override = null;
        $primaryIssue = null;
        $reasons = [];

        if ($coreDown > 0) {
            $reasons[] = sprintf('%d core/distribution switch%s unreachable.', $coreDown, $coreDown === 1 ? ' is' : 'es are');
        }
        if ($down > 0) {
            $reasons[] = sprintf('%d of %d monitored device%s unreachable.', $down, $monitored, $down === 1 ? ' is' : 's are');
        }
        if ($criticalAlerts > 0) {
            $reasons[] = sprintf('%d critical alert%s active (%d total alerts).', $criticalAlerts, $criticalAlerts === 1 ? '' : 's', $activeAlerts);
        } elseif ($activeAlerts > 0) {
            $reasons[] = sprintf('%d active warning alert%s.', $activeAlerts, $activeAlerts === 1 ? '' : 's');
        }
        if ($wanDown > 0 || $wanDegraded > 0) {
            $reasons[] = sprintf('%d of %d tracked uplink/WAN circuit%s degraded or down.', $wanDown + $wanDegraded, max(1, $wanTotal), ($wanDown + $wanDegraded) === 1 ? ' is' : 's are');
        } elseif ($errorPorts > 0) {
            $reasons[] = sprintf('Interface errors/discards detected on %d port%s.', $errorPorts, $errorPorts === 1 ? '' : 's');
        }
        if ($staleDevices > 0) {
            $reasons[] = sprintf('%d of %d device%s have stale polling data.', $staleDevices, $monitored, $staleDevices === 1 ? '' : 's');
        }
        if ($compliancePct !== null && $compliancePct < 100.0) {
            $reasons[] = sprintf('Configuration/backup compliance is %.0f%%.', $compliancePct);
        }

        if ($inMaintenance) {
            $status = 'maintenance';
            $override = 'Scheduled maintenance active';
            $primaryIssue = 'Scheduled maintenance';
        } elseif ($coreDown > 0) {
            $status = 'critical';
            $score = min($score, 55);
            $override = 'Core/distribution switch down';
            $primaryIssue = $coreDown === 1 ? 'Core switch down' : "{$coreDown} core switches down";
        } elseif ($wanTotal > 0 && $wanDown >= $wanTotal) {
            $status = 'critical';
            $score = min($score, 50);
            $override = 'All redundant uplinks down';
            $primaryIssue = 'All uplinks down';
        } elseif ($down >= 3 || ($monitored >= 4 && ($down / $monitored) >= 0.35)) {
            $status = 'critical';
            $score = min($score, 58);
            $override = 'Multiple devices unreachable';
            $primaryIssue = "{$down} devices down";
        } elseif ($wanDown > 0 || $wanDegraded > 0) {
            if ($status === 'healthy') {
                $status = 'degraded';
            }
            $score = min($score, 80);
            $override = 'Redundant uplink degraded';
            $primaryIssue = $wanDown > 0 ? 'Uplink down' : 'Uplink degradation';
        } elseif ($criticalAlerts > 0) {
            if ($status === 'healthy') {
                $status = 'degraded';
            }
            $score = min($score, 80);
            $override = 'Critical alert active';
            $primaryIssue = $criticalAlerts === 1 ? '1 critical alert' : "{$criticalAlerts} critical alerts";
        } elseif ($down > 0) {
            if ($status === 'healthy') {
                $status = 'degraded';
            }
            $score = min($score, 84);
            $override = 'Monitored device unreachable';
            $primaryIssue = $down === 1 ? 'Device down' : "{$down} devices down";
        } elseif ($errorPorts > 0) {
            $primaryIssue = "Uplink errors ({$errorPorts} ports)";
        } elseif ($activeAlerts > 0) {
            $primaryIssue = "{$activeAlerts} active alert".($activeAlerts === 1 ? '' : 's');
        }

        if ($reasons === []) {
            $reasons[] = 'All monitored devices are reachable with no active alerts or uplink issues.';
        }

        return [
            'score' => $score,
            'status' => $status,
            'override' => $override,
            'primary_issue' => $primaryIssue,
            'dimensions' => $dimensions,
            'drivers' => $drivers,
            'reasons' => $reasons,
        ];
    }

    public static function labelFor(string $factor): string
    {
        return match ($factor) {
            'core_dist_availability' => 'Core & Dist Availability',
            'access_availability' => 'Access Availability',
            'alerts' => 'Alert Health',
            'uplink_health' => 'Uplink Health',
            'resource_health' => 'Resource Health',
            'backup_compliance' => 'Backup & Config Compliance',
            'data_freshness' => 'Monitoring Freshness',
            default => ucwords(str_replace('_', ' ', $factor)),
        };
    }
}

<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * 16. Network Engineering Workload Dashboard.
 *
 * Team-level operational measurements designed for process improvement and capacity planning:
 *  1. Open incidents
 *  2. Unassigned incidents
 *  3. Median acknowledgement time
 *  4. Median investigation time
 *  5. Repeated incidents
 *  6. Sites with recurring issues
 *  7. Automation success
 *  8. Documentation backlog
 *  9. Unresolved monitoring gaps
 */
final class EngineeringWorkloadService
{
    private const OPEN_STATES = ['new', 'acknowledged', 'investigating', 'mitigated', 'monitoring_recovery'];

    /**
     * Pure statistical workload & capacity-planning computation (unit-testable).
     *
     * @param array<string, mixed> $inputs
     * @return array<string, mixed>
     */
    public static function computeWorkloadMetrics(array $inputs): array
    {
        $incidents = (array) ($inputs['incidents'] ?? []);
        $automationRuns = (array) ($inputs['automation_runs'] ?? []);
        $docBacklogIn = (array) ($inputs['documentation_backlog'] ?? []);
        $monGapsIn = (array) ($inputs['monitoring_gaps'] ?? []);
        $windowDays = max(1, (int) ($inputs['window_days'] ?? 30));

        $openCount = 0;
        $openCritical = 0;
        $unassignedCount = 0;
        $ackDurationsMin = [];
        $invDurationsMin = [];
        $byFingerprint = [];
        $bySite = [];

        foreach ($incidents as $inc) {
            $state = strtolower(trim((string) ($inc['state'] ?? 'new')));
            $sev = strtolower(trim((string) ($inc['severity'] ?? 'warning')));
            $owner = trim((string) ($inc['assigned_engineer'] ?? $inc['owner'] ?? ''));
            $isOpen = in_array($state, self::OPEN_STATES, true);

            if ($isOpen) {
                $openCount++;
                if ($sev === 'critical') {
                    $openCritical++;
                }
                if ($owner === '') {
                    $unassignedCount++;
                }
            }

            $firstTs = self::toTs($inc['first_occurrence_at'] ?? $inc['created_at'] ?? null);
            $ackTs = self::toTs($inc['acknowledged_at'] ?? null);
            $resTs = self::toTs($inc['resolved_at'] ?? null);

            if ($firstTs !== null && $ackTs !== null && $ackTs >= $firstTs) {
                $ackDurationsMin[] = ($ackTs - $firstTs) / 60.0;
            }
            if ($resTs !== null) {
                $startInv = ($ackTs !== null && $ackTs <= $resTs) ? $ackTs : $firstTs;
                if ($startInv !== null && $resTs >= $startInv) {
                    $invDurationsMin[] = ($resTs - $startInv) / 60.0;
                }
            }

            // Track repeated incidents (same fingerprint appearing >= 2 times OR reopened_count >= 1)
            $fp = trim((string) ($inc['fingerprint'] ?? ''));
            if ($fp === '') {
                $fp = 'loc:'.(int) ($inc['location_id'] ?? 0).':'.strtolower(trim((string) ($inc['category'] ?? 'other'))).':'.strtolower(trim((string) ($inc['title'] ?? '')));
            }
            if (! isset($byFingerprint[$fp])) {
                $byFingerprint[$fp] = [
                    'fingerprint' => $fp,
                    'title' => (string) ($inc['title'] ?? 'Incident'),
                    'site_name' => (string) ($inc['site_name'] ?? 'Unknown Site'),
                    'location_id' => (int) ($inc['location_id'] ?? 0),
                    'category' => (string) ($inc['category'] ?? 'other'),
                    'occurrences' => 0,
                    'reopened_total' => 0,
                    'last_seen_at' => (string) ($inc['last_occurrence_at'] ?? $inc['updated_at'] ?? ''),
                ];
            }
            $byFingerprint[$fp]['occurrences']++;
            $byFingerprint[$fp]['reopened_total'] += max(0, (int) ($inc['reopened_count'] ?? 0));
            $lastSeen = (string) ($inc['last_occurrence_at'] ?? $inc['updated_at'] ?? '');
            if ($lastSeen > $byFingerprint[$fp]['last_seen_at']) {
                $byFingerprint[$fp]['last_seen_at'] = $lastSeen;
            }

            // Track per-site recurring issues
            $lid = (int) ($inc['location_id'] ?? 0);
            $sName = trim((string) ($inc['site_name'] ?? ''));
            if ($lid > 0 || $sName !== '') {
                $sKey = $lid > 0 ? ('loc:'.$lid) : ('name:'.strtolower($sName));
                if (! isset($bySite[$sKey])) {
                    $bySite[$sKey] = [
                        'location_id' => $lid,
                        'site_name' => $sName !== '' ? $sName : ('Site #'.$lid),
                        'incident_count' => 0,
                        'critical_count' => 0,
                        'reopened_count' => 0,
                        'categories' => [],
                    ];
                }
                $bySite[$sKey]['incident_count']++;
                if ($sev === 'critical') {
                    $bySite[$sKey]['critical_count']++;
                }
                $bySite[$sKey]['reopened_count'] += max(0, (int) ($inc['reopened_count'] ?? 0));
                $cat = (string) ($inc['category'] ?? 'other');
                $bySite[$sKey]['categories'][$cat] = ($bySite[$sKey]['categories'][$cat] ?? 0) + 1;
            }
        }

        // Repeated incidents: occurrences >= 2 OR reopened_total >= 1
        $repeatedList = [];
        $repeatedTotalCount = 0;
        foreach ($byFingerprint as $fpItem) {
            if ($fpItem['occurrences'] >= 2 || $fpItem['reopened_total'] >= 1) {
                $effectiveCount = max($fpItem['occurrences'], 1 + $fpItem['reopened_total']);
                $fpItem['effective_repeats'] = $effectiveCount;
                $repeatedList[] = $fpItem;
                $repeatedTotalCount += ($effectiveCount - 1);
            }
        }
        usort($repeatedList, static fn (array $a, array $b): int => $b['effective_repeats'] <=> $a['effective_repeats']
            ?: strcmp((string) $b['last_seen_at'], (string) $a['last_seen_at']));

        // Sites with recurring issues (>= 2 incidents in rolling window)
        $recurringSites = [];
        foreach ($bySite as $st) {
            if ($st['incident_count'] >= 2 || $st['reopened_count'] >= 1) {
                arsort($st['categories']);
                $st['top_category'] = (string) (array_key_first($st['categories']) ?? 'other');
                $recurringSites[] = $st;
            }
        }
        usort($recurringSites, static fn (array $a, array $b): int => $b['incident_count'] <=> $a['incident_count']
            ?: $b['critical_count'] <=> $a['critical_count']
            ?: strcmp((string) $a['site_name'], (string) $b['site_name']));

        // Statistical medians
        $medianAck = self::median($ackDurationsMin);
        $medianInv = self::median($invDurationsMin);

        // Automation success (Semaphore)
        $autoTotal = count($automationRuns);
        $autoSucceeded = 0;
        $autoFailed = 0;
        $autoOther = 0;
        $failedTemplates = [];
        foreach ($automationRuns as $run) {
            $st = strtolower(trim((string) ($run['status'] ?? '')));
            if (in_array($st, ['success', 'succeeded', 'completed', 'ok'], true)) {
                $autoSucceeded++;
            } elseif (in_array($st, ['error', 'failed', 'stopped', 'timeout'], true)) {
                $autoFailed++;
                $tpl = trim((string) ($run['template_name'] ?? $run['playbook'] ?? 'Unknown playbook'));
                $failedTemplates[$tpl] = ($failedTemplates[$tpl] ?? 0) + 1;
            } else {
                $autoOther++;
            }
        }
        arsort($failedTemplates);
        $autoCompleted = $autoSucceeded + $autoFailed;
        $autoSuccessPct = $autoCompleted > 0 ? round(($autoSucceeded / $autoCompleted) * 100.0, 1) : null;

        // Documentation backlog
        $missingSerial = max(0, (int) ($docBacklogIn['devices_missing_serial'] ?? 0));
        $missingHardware = max(0, (int) ($docBacklogIn['devices_missing_hardware'] ?? 0));
        $sitesMissingMeta = max(0, (int) ($docBacklogIn['sites_missing_metadata'] ?? 0));
        $sitesMissingMap = max(0, (int) ($docBacklogIn['sites_missing_custom_map'] ?? 0));
        $docBacklogTotal = $missingSerial + $sitesMissingMeta + $sitesMissingMap;

        // Unresolved monitoring gaps
        $disabledDevs = max(0, (int) ($monGapsIn['disabled_devices'] ?? 0));
        $staleDevs = max(0, (int) ($monGapsIn['stale_polling_devices'] ?? 0));
        $unmonitoredSites = max(0, (int) ($monGapsIn['unmonitored_sites'] ?? 0));
        $staleSites = max(0, (int) ($monGapsIn['stale_sites'] ?? 0));
        $degradedIntegrations = max(0, (int) ($monGapsIn['degraded_integrations'] ?? 0));
        $monGapsTotal = $disabledDevs + $staleDevs + $unmonitoredSites + $staleSites + $degradedIntegrations;

        $unassignedPct = $openCount > 0 ? round(($unassignedCount / $openCount) * 100.0, 1) : 0.0;

        // Actionable team-level Process Improvement & Capacity Planning recommendations
        $recommendations = [];
        if ($unassignedCount > 0 && $unassignedPct >= 25.0) {
            $recommendations[] = [
                'severity' => 'warning',
                'area' => 'Triage Capacity',
                'message' => sprintf('%d of %d open incidents (%.0f%%) are unassigned — review shift-handoff triage ownership.', $unassignedCount, $openCount, $unassignedPct),
            ];
        }
        if ($medianAck !== null && $medianAck > 20.0) {
            $recommendations[] = [
                'severity' => 'warning',
                'area' => 'Response SLA',
                'message' => sprintf('Median acknowledgement time is %s — consider alert deduplication or follow-the-sun paging tuning.', self::formatDurationMinutes($medianAck)),
            ];
        }
        if ($recurringSites !== []) {
            $top = $recurringSites[0];
            $recommendations[] = [
                'severity' => 'high',
                'area' => 'Structural Reliability',
                'message' => sprintf('%s had %d incidents in %dd (top category: %s) — prioritize permanent engineering remediation.', $top['site_name'], $top['incident_count'], $windowDays, $top['top_category']),
            ];
        }
        if ($autoSuccessPct !== null && $autoSuccessPct < 90.0) {
            $topFailTpl = (string) (array_key_first($failedTemplates) ?? 'playbooks');
            $recommendations[] = [
                'severity' => 'warning',
                'area' => 'Automation Reliability',
                'message' => sprintf('Semaphore automation success is %.1f%% (%d failed) — audit "%s" for precheck/idempotency gaps.', $autoSuccessPct, $autoFailed, $topFailTpl),
            ];
        }
        if ($monGapsTotal > 0) {
            $recommendations[] = [
                'severity' => 'info',
                'area' => 'Monitoring Hygiene',
                'message' => sprintf('%d unresolved monitoring gap(s) detected (%d stale/disabled devices, %d stale/unmonitored sites, %d integration issue(s)).', $monGapsTotal, $disabledDevs + $staleDevs, $unmonitoredSites + $staleSites, $degradedIntegrations),
            ];
        }
        if ($docBacklogTotal > 0) {
            $recommendations[] = [
                'severity' => 'info',
                'area' => 'Documentation Hygiene',
                'message' => sprintf('%d documentation backlog item(s): %d device(s) missing serials, %d site(s) missing Nautobot metadata, %d site(s) without curated maps.', $docBacklogTotal, $missingSerial, $sitesMissingMeta, $sitesMissingMap),
            ];
        }

        return [
            'window_days' => $windowDays,
            'generated_at' => gmdate('Y-m-d H:i:s').' UTC',
            'kpis' => [
                'open_incidents' => $openCount,
                'open_critical' => $openCritical,
                'unassigned_incidents' => $unassignedCount,
                'unassigned_pct' => $unassignedPct,
                'median_ack_minutes' => $medianAck !== null ? round($medianAck, 1) : null,
                'median_ack_human' => $medianAck !== null ? self::formatDurationMinutes($medianAck) : 'N/A',
                'ack_sample_count' => count($ackDurationsMin),
                'median_investigation_minutes' => $medianInv !== null ? round($medianInv, 1) : null,
                'median_investigation_human' => $medianInv !== null ? self::formatDurationMinutes($medianInv) : 'N/A',
                'investigation_sample_count' => count($invDurationsMin),
                'repeated_incidents' => $repeatedTotalCount,
                'repeated_patterns_count' => count($repeatedList),
                'sites_with_recurring_issues' => count($recurringSites),
                'automation_success_pct' => $autoSuccessPct,
                'documentation_backlog' => $docBacklogTotal,
                'unresolved_monitoring_gaps' => $monGapsTotal,
            ],
            'repeated_incidents_list' => array_slice($repeatedList, 0, 15),
            'recurring_sites' => array_slice($recurringSites, 0, 15),
            'automation' => [
                'telemetry_available' => $autoTotal > 0,
                'total_runs' => $autoTotal,
                'succeeded' => $autoSucceeded,
                'failed' => $autoFailed,
                'in_progress_or_other' => $autoOther,
                'success_rate_pct' => $autoSuccessPct,
                'top_failed_templates' => array_slice($failedTemplates, 0, 5, true),
            ],
            'documentation_backlog' => [
                'total' => $docBacklogTotal,
                'devices_missing_serial' => $missingSerial,
                'devices_missing_hardware' => $missingHardware,
                'sites_missing_metadata' => $sitesMissingMeta,
                'sites_missing_custom_map' => $sitesMissingMap,
            ],
            'monitoring_gaps' => [
                'total' => $monGapsTotal,
                'disabled_devices' => $disabledDevs,
                'stale_polling_devices' => $staleDevs,
                'unmonitored_sites' => $unmonitoredSites,
                'stale_sites' => $staleSites,
                'degraded_integrations' => $degradedIntegrations,
            ],
            'recommendations' => $recommendations,
        ];
    }

    /**
     * Build the live team-level Engineering Workload Dashboard scoped to authorized sites & devices.
     *
     * @return array<string, mixed>
     */
    public function buildDashboard(mixed $user = null, int $days = 30): array
    {
        $days = max(7, min(90, $days));
        $sinceSql = gmdate('Y-m-d H:i:s', time() - ($days * 86400));
        $scope = AccessGuard::scopeFor($user);

        // 1. Incidents in rolling window (+ all currently open incidents regardless of age)
        $incidents = [];
        try {
            if (Schema::hasTable('ops_hub_incidents')) {
                $q = DB::table('ops_hub_incidents')
                    ->where(function ($w) use ($sinceSql): void {
                        $w->whereIn('state', self::OPEN_STATES)
                            ->orWhere('updated_at', '>=', $sinceSql);
                    });
                if ($scope->locationIds !== null) {
                    if ($scope->locationIds === []) {
                        $q->whereRaw('1 = 0');
                    } else {
                        $q->whereIn('location_id', $scope->locationIds);
                    }
                }
                foreach ($q->limit(1500)->get() as $r) {
                    $incidents[] = (array) $r;
                }
            }
        } catch (Throwable) {
            // Non-fatal
        }

        // 2. Semaphore automation runs in rolling window
        $autoRuns = [];
        try {
            if (Schema::hasTable('semaphore_runs')) {
                $q = DB::table('semaphore_runs')->where('created_at', '>=', $sinceSql);
                if ($scope->deviceIds !== null && Schema::hasColumn('semaphore_runs', 'device_id')) {
                    if ($scope->deviceIds === []) {
                        $q->whereRaw('1 = 0');
                    } else {
                        $q->whereIn('device_id', $scope->deviceIds);
                    }
                }
                foreach ($q->limit(1000)->get() as $r) {
                    $autoRuns[] = (array) $r;
                }
            }
        } catch (Throwable) {
            // Non-fatal
        }

        // 3. Documentation backlog & monitoring gaps from LibreNMS devices + locations
        $missingSerial = 0;
        $missingHw = 0;
        $disabledDevs = 0;
        $staleDevs = 0;
        try {
            if (Schema::hasTable('devices')) {
                $q = DB::table('devices');
                if ($scope->deviceIds !== null) {
                    if ($scope->deviceIds === []) {
                        $q->whereRaw('1 = 0');
                    } else {
                        $q->whereIn('device_id', $scope->deviceIds);
                    }
                }
                $hasLastPolled = Schema::hasColumn('devices', 'last_polled');
                $staleCutoff = gmdate('Y-m-d H:i:s', time() - 1800);
                $row = $q->selectRaw(
                    'SUM(CASE WHEN (serial IS NULL OR TRIM(serial) = "") AND disabled = 0 THEN 1 ELSE 0 END) as miss_serial, '.
                    'SUM(CASE WHEN (hardware IS NULL OR TRIM(hardware) = "") AND disabled = 0 THEN 1 ELSE 0 END) as miss_hw, '.
                    'SUM(CASE WHEN disabled = 1 OR `ignore` = 1 THEN 1 ELSE 0 END) as dis_cnt'.
                    ($hasLastPolled ? ', SUM(CASE WHEN disabled = 0 AND `ignore` = 0 AND (last_polled IS NULL OR last_polled < ?) THEN 1 ELSE 0 END) as stale_cnt' : ', 0 as stale_cnt'),
                    $hasLastPolled ? [$staleCutoff] : []
                )->first();
                if ($row !== null) {
                    $missingSerial = (int) ($row->miss_serial ?? 0);
                    $missingHw = (int) ($row->miss_hw ?? 0);
                    $disabledDevs = (int) ($row->dis_cnt ?? 0);
                    $staleDevs = (int) ($row->stale_cnt ?? 0);
                }
            }
        } catch (Throwable) {
            // Non-fatal
        }

        $unmonitoredSites = 0;
        $staleSites = 0;
        $sitesMissingMeta = 0;
        $sitesMissingMap = 0;
        try {
            $siteSvc = new SiteAggregatorService();
            $allSites = (new NautobotSiteMetadataService())->enrichSites($siteSvc->getAllSites($user));

            $mappedLocs = [];
            if (Schema::hasTable('custom_map_nodes') && Schema::hasTable('devices')) {
                $mappedLocs = DB::table('custom_map_nodes as n')
                    ->join('devices as d', 'd.device_id', '=', 'n.device_id')
                    ->distinct()
                    ->pluck('d.location_id')
                    ->map(static fn ($id): int => (int) $id)
                    ->flip()
                    ->all();
            }

            foreach ($allSites as $s) {
                $lid = (int) ($s['location_id'] ?? 0);
                $st = (string) ($s['status'] ?? 'healthy');
                if ($st === 'unmonitored' || ((int) ($s['devices_monitored'] ?? 0)) === 0) {
                    $unmonitoredSites++;
                } elseif ($st === 'unknown' || in_array((string) ($s['freshness'] ?? 'fresh'), ['stale', 'unknown'], true)) {
                    $staleSites++;
                }
                if ((($s['metadata']['metadata_source'] ?? $s['metadata_source'] ?? '') !== 'nautobot') && empty($s['nautobot_uuid'])) {
                    $sitesMissingMeta++;
                }
                if ($lid > 0 && ! isset($mappedLocs[$lid])) {
                    $sitesMissingMap++;
                }
            }
        } catch (Throwable) {
            // Non-fatal
        }

        $degradedIntegrations = 0;
        try {
            if (Schema::hasTable('ops_hub_integration_health')) {
                $degradedIntegrations = (int) DB::table('ops_hub_integration_health')
                    ->whereIn('status', ['unavailable', 'degraded'])
                    ->count();
            }
        } catch (Throwable) {
            // Non-fatal
        }

        return self::computeWorkloadMetrics([
            'window_days' => $days,
            'incidents' => $incidents,
            'automation_runs' => $autoRuns,
            'documentation_backlog' => [
                'devices_missing_serial' => $missingSerial,
                'devices_missing_hardware' => $missingHw,
                'sites_missing_metadata' => $sitesMissingMeta,
                'sites_missing_custom_map' => $sitesMissingMap,
            ],
            'monitoring_gaps' => [
                'disabled_devices' => $disabledDevs,
                'stale_polling_devices' => $staleDevs,
                'unmonitored_sites' => $unmonitoredSites,
                'stale_sites' => $staleSites,
                'degraded_integrations' => $degradedIntegrations,
            ],
        ]);
    }

    /** @param array<int, float> $values */
    public static function median(array $values): ?float
    {
        if ($values === []) {
            return null;
        }
        sort($values, SORT_NUMERIC);
        $count = count($values);
        $mid = intdiv($count, 2);
        if ($count % 2 === 1) {
            return (float) $values[$mid];
        }

        return ((float) $values[$mid - 1] + (float) $values[$mid]) / 2.0;
    }

    public static function formatDurationMinutes(float $minutes): string
    {
        if ($minutes < 1.0) {
            return max(1, (int) round($minutes * 60)).'s';
        }
        if ($minutes < 60.0) {
            return (int) round($minutes).'m';
        }
        $hours = (int) floor($minutes / 60.0);
        $remMin = (int) round($minutes - ($hours * 60.0));
        if ($hours < 24) {
            return $remMin > 0 ? sprintf('%dh %dm', $hours, $remMin) : sprintf('%dh', $hours);
        }
        $days = (int) floor($hours / 24);
        $remH = $hours % 24;

        return $remH > 0 ? sprintf('%dd %dh', $days, $remH) : sprintf('%dd', $days);
    }

    private static function toTs(mixed $v): ?int
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (is_int($v) || is_float($v)) {
            return (int) $v;
        }
        $ts = strtotime((string) $v);

        return $ts === false ? null : $ts;
    }
}

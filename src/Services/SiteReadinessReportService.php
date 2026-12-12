<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Monthly Site Readiness & Resilience Report.
 *
 * Generates a monthly 8-category operational scorecard (0–100) for every authorized site:
 *  1. Availability
 *  2. Redundancy
 *  3. Capacity
 *  4. Configuration compliance
 *  5. Documentation
 *  6. Backup coverage
 *  7. Monitoring coverage
 *  8. Lifecycle
 *
 * Every category explicitly tracks `telemetry_available` so unconfigured external integrations
 * (e.g. Oxidized or Nautobot Golden Config) are shown transparently rather than scored as fake 100s.
 */
final class SiteReadinessReportService
{
    /**
     * Canonical 8 readiness categories with display metadata and default weights (sum = 100).
     *
     * @var array<string, array{label:string, short:string, weight:int, icon:string, description:string}>
     */
    public const CATEGORIES = [
        'availability' => [
            'label' => 'Availability',
            'short' => 'Avail',
            'weight' => 20,
            'icon' => 'fa-check-circle',
            'description' => '30-day device reachability & site uptime rollups',
        ],
        'redundancy' => [
            'label' => 'Redundancy',
            'short' => 'Redund',
            'weight' => 15,
            'icon' => 'fa-shield',
            'description' => 'Dual-core, LACP, stack, PSU, and Firewall HA resilience',
        ],
        'capacity' => [
            'label' => 'Capacity',
            'short' => 'Capac',
            'weight' => 10,
            'icon' => 'fa-tachometer',
            'description' => 'Uplink utilization headroom and interface error/discard margin',
        ],
        'configuration_compliance' => [
            'label' => 'Configuration compliance',
            'short' => 'Config',
            'weight' => 15,
            'icon' => 'fa-check-square-o',
            'description' => 'Nautobot Golden Config & standard policy adherence',
        ],
        'documentation' => [
            'label' => 'Documentation',
            'short' => 'Docs',
            'weight' => 10,
            'icon' => 'fa-book',
            'description' => 'Inventory serial/hardware completeness, Nautobot metadata & curated topology maps',
        ],
        'backup_coverage' => [
            'label' => 'Backup coverage',
            'short' => 'Backup',
            'weight' => 10,
            'icon' => 'fa-archive',
            'description' => 'Oxidized recent successful configuration backups within policy',
        ],
        'monitoring_coverage' => [
            'label' => 'Monitoring coverage',
            'short' => 'Monitor',
            'weight' => 10,
            'icon' => 'fa-eye',
            'description' => 'Active polled devices vs disabled/ignored/stale polling gaps',
        ],
        'lifecycle' => [
            'label' => 'Lifecycle',
            'short' => 'Life',
            'weight' => 10,
            'icon' => 'fa-clock-o',
            'description' => 'Firmware standardization, OS currency, and EOL/legacy hardware exposure',
        ],
    ];

    /** Legacy OS identifiers known to indicate aging/EOL lifecycle risk when unrefreshed. */
    private const LEGACY_OS_TOKENS = [
        'ios', 'catos', 'procurve', 'comware', 'screenos', 'pixos', 'netscreen', 'ironware',
    ];

    public function __construct(
        private readonly SiteAggregatorService $sites = new SiteAggregatorService(),
        private readonly OxidizedBackupService $oxidized = new OxidizedBackupService(),
        private readonly NautobotSiteMetadataService $nautobotMeta = new NautobotSiteMetadataService(),
        private readonly ConfigComplianceService $compliance = new ConfigComplianceService(),
    ) {}

    /**
     * Pure deterministic 8-category scorecard calculation for a single site (unit-testable).
     *
     * @param array<string, mixed> $site
     * @param array<string, mixed> $signals
     * @return array<string, mixed>
     */
    public static function computeSiteReadinessScorecard(array $site, array $signals): array
    {
        $locId = (int) ($site['location_id'] ?? 0);
        $siteName = (string) ($site['location_name'] ?? 'Unknown Site');
        $devicesTotal = max(0, (int) ($signals['devices_total'] ?? $site['devices_total'] ?? 0));
        $devicesMonitored = max(0, (int) ($signals['devices_monitored'] ?? $site['devices_monitored'] ?? $devicesTotal));
        $devicesOnline = max(0, (int) ($signals['devices_online'] ?? $site['devices_online'] ?? 0));
        $devicesDisabled = max(0, (int) ($signals['devices_disabled'] ?? max(0, $devicesTotal - $devicesMonitored)));
        $devicesStale = max(0, (int) ($signals['devices_stale_polling'] ?? 0));

        // 1. Availability (0-100)
        $availTelemetry = $devicesMonitored > 0 || isset($signals['availability_pct']);
        if (isset($signals['availability_pct']) && $signals['availability_pct'] !== null) {
            $availScore = self::clampScore((float) $signals['availability_pct']);
            $availDetail = sprintf('%.1f%% monthly availability across %d monitored device(s)', (float) $signals['availability_pct'], $devicesMonitored);
        } elseif ($devicesMonitored > 0) {
            $onlinePct = ($devicesOnline / $devicesMonitored) * 100.0;
            $availScore = self::clampScore($onlinePct);
            $availDetail = sprintf('%d/%d monitored devices reachable (current snapshot)', $devicesOnline, $devicesMonitored);
        } else {
            $availScore = null;
            $availDetail = 'No actively monitored devices at this location';
        }

        // 2. Redundancy (0-100)
        $redTelemetry = $devicesMonitored > 0 || isset($signals['redundancy_score']);
        if (isset($signals['redundancy_score']) && $signals['redundancy_score'] !== null) {
            $redScore = self::clampScore((float) $signals['redundancy_score']);
            $redDetail = (string) ($signals['redundancy_detail'] ?? 'Evaluated from site redundancy checks');
        } elseif ($devicesMonitored > 0) {
            $critSpofs = max(0, (int) ($signals['redundancy_critical_findings'] ?? 0));
            $warnSpofs = max(0, (int) ($signals['redundancy_warning_findings'] ?? 0));
            $singleCorePenalty = ! empty($signals['single_core_spof']) ? 18 : 0;
            $redRaw = 100 - ($critSpofs * 15) - ($warnSpofs * 7) - $singleCorePenalty;
            $redScore = self::clampScore((float) $redRaw);
            $totalFindings = $critSpofs + $warnSpofs;
            $redDetail = $totalFindings === 0 && $singleCorePenalty === 0
                ? 'No single-points-of-failure detected'
                : sprintf('%d critical, %d warning redundancy finding(s)', $critSpofs, $warnSpofs);
        } else {
            $redScore = null;
            $redDetail = 'No monitored infrastructure to evaluate redundancy';
        }

        // 3. Capacity (0-100)
        $capTelemetry = isset($signals['capacity_score']) || isset($signals['max_uplink_util_pct']) || $devicesMonitored > 0;
        if (isset($signals['capacity_score']) && $signals['capacity_score'] !== null) {
            $capScore = self::clampScore((float) $signals['capacity_score']);
            $capDetail = (string) ($signals['capacity_detail'] ?? 'Uplink capacity headroom evaluated');
        } elseif ($devicesMonitored > 0) {
            $maxUtil = (float) ($signals['max_uplink_util_pct'] ?? $site['max_uplink_util_pct'] ?? 0.0);
            $highUtilLinks = max(0, (int) ($signals['high_util_links'] ?? 0));
            $errLinks = max(0, (int) ($signals['error_links'] ?? 0));
            $capRaw = 100.0;
            if ($maxUtil >= 90.0) {
                $capRaw -= 30.0;
            } elseif ($maxUtil >= 75.0) {
                $capRaw -= 16.0;
            } elseif ($maxUtil >= 60.0) {
                $capRaw -= 6.0;
            }
            $capRaw -= min(30.0, $highUtilLinks * 6.0);
            $capRaw -= min(20.0, $errLinks * 4.0);
            $capScore = self::clampScore($capRaw);
            $capDetail = sprintf('Peak uplink %.1f%% · %d high-util link(s) · %d error link(s)', $maxUtil, $highUtilLinks, $errLinks);
        } else {
            $capScore = null;
            $capDetail = 'No interface telemetry collected';
        }

        // 4. Configuration compliance (0-100)
        if (isset($signals['config_compliance_pct']) && $signals['config_compliance_pct'] !== null) {
            $cfgTelemetry = true;
            $cfgScore = self::clampScore((float) $signals['config_compliance_pct']);
            $cfgSource = (string) ($signals['config_compliance_source'] ?? 'Policy checks');
            $cfgDetail = sprintf('%.1f%% compliant (%s)', (float) $signals['config_compliance_pct'], $cfgSource);
        } else {
            $cfgTelemetry = false;
            $cfgScore = null;
            $cfgDetail = 'Golden Config / compliance source not configured';
        }

        // 5. Documentation (0-100): 50% serial/hardware completeness + 25% Nautobot site metadata + 25% curated Custom Map
        $docTelemetry = $devicesTotal > 0 || isset($signals['documentation_score']);
        if (isset($signals['documentation_score']) && $signals['documentation_score'] !== null) {
            $docScore = self::clampScore((float) $signals['documentation_score']);
            $docDetail = (string) ($signals['documentation_detail'] ?? 'Documentation completeness scored');
        } elseif ($devicesTotal > 0) {
            $serialPct = max(0.0, min(100.0, (float) ($signals['serial_completeness_pct'] ?? 100.0)));
            $hwPct = max(0.0, min(100.0, (float) ($signals['hardware_completeness_pct'] ?? 100.0)));
            $invPct = ($serialPct * 0.65) + ($hwPct * 0.35);
            $hasMeta = ! empty($signals['has_nautobot_metadata']);
            $hasMap = ! empty($signals['has_curated_map']);
            $mapSyncPct = $hasMap ? max(0.0, min(100.0, (float) ($signals['map_sync_pct'] ?? 100.0))) : 0.0;
            $docRaw = ($invPct * 0.50) + ($hasMeta ? 25.0 : 0.0) + ($mapSyncPct * 0.25);
            $docScore = self::clampScore($docRaw);
            $docDetail = sprintf(
                'Serials %.0f%% · Nautobot %s · Map %s',
                $serialPct,
                $hasMeta ? 'linked' : 'missing',
                $hasMap ? sprintf('%.0f%% sync', $mapSyncPct) : 'not curated'
            );
        } else {
            $docScore = null;
            $docDetail = 'No devices inventoried at this site';
        }

        // 6. Backup coverage (0-100)
        if (isset($signals['backup_compliance_pct']) && $signals['backup_compliance_pct'] !== null) {
            $bkTelemetry = true;
            $bkScore = self::clampScore((float) $signals['backup_compliance_pct']);
            $bkDetail = (string) ($signals['backup_detail'] ?? sprintf('%.1f%% of eligible devices backed up within policy', (float) $signals['backup_compliance_pct']));
        } else {
            $bkTelemetry = false;
            $bkScore = null;
            $bkDetail = 'Oxidized backup telemetry unavailable';
        }

        // 7. Monitoring coverage (0-100)
        $monTelemetry = $devicesTotal > 0 || isset($signals['monitoring_coverage_pct']);
        if (isset($signals['monitoring_coverage_pct']) && $signals['monitoring_coverage_pct'] !== null) {
            $monScore = self::clampScore((float) $signals['monitoring_coverage_pct']);
            $monDetail = (string) ($signals['monitoring_detail'] ?? 'Monitoring coverage evaluated');
        } elseif ($devicesTotal > 0) {
            $freshMonitored = max(0, $devicesMonitored - $devicesStale);
            $monRaw = ($freshMonitored / $devicesTotal) * 100.0;
            if (! empty($signals['snapshot_stale'])) {
                $monRaw -= 20.0;
            }
            $monScore = self::clampScore($monRaw);
            $monDetail = sprintf('%d/%d actively polled (%d disabled, %d stale)', $freshMonitored, $devicesTotal, $devicesDisabled, $devicesStale);
        } else {
            $monScore = 0;
            $monTelemetry = true;
            $monDetail = '0 monitored devices configured in LibreNMS';
        }

        // 8. Lifecycle (0-100)
        $lcTelemetry = $devicesMonitored > 0 || isset($signals['lifecycle_score']);
        if (isset($signals['lifecycle_score']) && $signals['lifecycle_score'] !== null) {
            $lcScore = self::clampScore((float) $signals['lifecycle_score']);
            $lcDetail = (string) ($signals['lifecycle_detail'] ?? 'Lifecycle health evaluated');
        } elseif ($devicesMonitored > 0) {
            $eolCount = max(0, (int) ($signals['lifecycle_eol_count'] ?? 0));
            $missingVerCount = max(0, (int) ($signals['lifecycle_missing_version_count'] ?? 0));
            $versionSprawl = max(0, (int) ($signals['lifecycle_extra_versions'] ?? 0));
            $eolPct = ($eolCount / $devicesMonitored) * 100.0;
            $missingPct = ($missingVerCount / $devicesMonitored) * 100.0;
            $lcRaw = 100.0 - ($eolPct * 0.65) - ($missingPct * 0.25) - min(20.0, $versionSprawl * 3.0);
            $lcScore = self::clampScore($lcRaw);
            $lcDetail = sprintf('%d legacy/EOL · %d unversioned · %d firmware branch sprawl', $eolCount, $missingVerCount, $versionSprawl);
        } else {
            $lcScore = null;
            $lcDetail = 'No monitored hardware to assess lifecycle';
        }

        $categories = [
            'availability' => self::catEntry('availability', $availScore, $availTelemetry, $availDetail),
            'redundancy' => self::catEntry('redundancy', $redScore, $redTelemetry, $redDetail),
            'capacity' => self::catEntry('capacity', $capScore, $capTelemetry, $capDetail),
            'configuration_compliance' => self::catEntry('configuration_compliance', $cfgScore, $cfgTelemetry, $cfgDetail),
            'documentation' => self::catEntry('documentation', $docScore, $docTelemetry, $docDetail),
            'backup_coverage' => self::catEntry('backup_coverage', $bkScore, $bkTelemetry, $bkDetail),
            'monitoring_coverage' => self::catEntry('monitoring_coverage', $monScore, $monTelemetry, $monDetail),
            'lifecycle' => self::catEntry('lifecycle', $lcScore, $lcTelemetry, $lcDetail),
        ];

        // Weighted overall score over categories with telemetry available
        $weightedSum = 0.0;
        $weightTotal = 0.0;
        $measuredCategories = 0;
        foreach ($categories as $key => $cat) {
            if ($cat['score'] !== null) {
                $w = (float) self::CATEGORIES[$key]['weight'];
                $weightedSum += ((float) $cat['score']) * $w;
                $weightTotal += $w;
                $measuredCategories++;
            }
        }
        $overall = $weightTotal > 0.0 ? (int) round($weightedSum / $weightTotal) : 0;
        $grade = self::scoreToGrade($overall);
        $tier = $overall >= 85 ? 'ready' : ($overall >= 70 ? 'attention' : 'at_risk');

        // Identify top remediation priorities (lowest scoring categories < 85)
        $priorities = [];
        $scoredList = array_values(array_filter($categories, static fn (array $c): bool => $c['score'] !== null && $c['score'] < 85));
        usort($scoredList, static fn (array $a, array $b): int => ((int) $a['score']) <=> ((int) $b['score']));
        foreach (array_slice($scoredList, 0, 3) as $weak) {
            $priorities[] = sprintf('%s (%d/100): %s', $weak['label'], (int) $weak['score'], $weak['detail']);
        }

        return [
            'location_id' => $locId,
            'location_name' => $siteName,
            'region' => (string) ($site['region'] ?? 'Unassigned'),
            'country' => (string) ($site['country'] ?? ''),
            'site_type' => (string) ($site['site_type'] ?? ''),
            'network_zone' => (string) ($site['network_zone'] ?? 'IT'),
            'devices_total' => $devicesTotal,
            'devices_monitored' => $devicesMonitored,
            'overall_score' => $overall,
            'grade' => $grade,
            'tier' => $tier,
            'telemetry_completeness_pct' => (int) round(($measuredCategories / count(self::CATEGORIES)) * 100),
            'categories' => $categories,
            'priorities' => $priorities,
        ];
    }

    /**
     * Aggregate per-site scorecards into a monthly fleet summary (pure & unit-testable).
     *
     * @param array<int, array<string, mixed>> $siteReports
     * @return array<string, mixed>
     */
    public static function summarizeFleetReadiness(array $siteReports, string $monthLabel): array
    {
        $totalSites = count($siteReports);
        $catSums = [];
        $catCounts = [];
        foreach (array_keys(self::CATEGORIES) as $k) {
            $catSums[$k] = 0.0;
            $catCounts[$k] = 0;
        }

        $grades = ['A' => 0, 'B' => 0, 'C' => 0, 'D' => 0, 'F' => 0];
        $overallSum = 0.0;
        $readyCount = 0;
        $attentionCount = 0;
        $atRiskCount = 0;

        foreach ($siteReports as $r) {
            $overallSum += (float) ($r['overall_score'] ?? 0);
            $g = (string) ($r['grade'] ?? 'F');
            if (isset($grades[$g])) {
                $grades[$g]++;
            }
            $t = (string) ($r['tier'] ?? 'at_risk');
            if ($t === 'ready') {
                $readyCount++;
            } elseif ($t === 'attention') {
                $attentionCount++;
            } else {
                $atRiskCount++;
            }
            foreach (array_keys(self::CATEGORIES) as $k) {
                $sc = $r['categories'][$k]['score'] ?? null;
                if ($sc !== null) {
                    $catSums[$k] += (float) $sc;
                    $catCounts[$k]++;
                }
            }
        }

        $categoryAverages = [];
        $weakestKey = null;
        $weakestScore = 101;
        foreach (self::CATEGORIES as $k => $meta) {
            $avg = $catCounts[$k] > 0 ? (int) round($catSums[$k] / $catCounts[$k]) : null;
            $categoryAverages[$k] = [
                'key' => $k,
                'label' => $meta['label'],
                'short' => $meta['short'],
                'icon' => $meta['icon'],
                'score' => $avg,
                'sites_measured' => $catCounts[$k],
                'status' => self::scoreToStatus($avg),
            ];
            if ($avg !== null && $avg < $weakestScore) {
                $weakestScore = $avg;
                $weakestKey = $k;
            }
        }

        $fleetOverall = $totalSites > 0 ? (int) round($overallSum / $totalSites) : 0;

        // Sort site reports: lowest overall score first so engineers see biggest gaps at the top
        usort($siteReports, static fn (array $a, array $b): int => ((int) $a['overall_score']) <=> ((int) $b['overall_score'])
            ?: strcmp((string) $a['location_name'], (string) $b['location_name']));

        return [
            'month' => $monthLabel,
            'generated_at' => gmdate('Y-m-d H:i:s').' UTC',
            'summary' => [
                'total_sites' => $totalSites,
                'fleet_score' => $fleetOverall,
                'fleet_grade' => self::scoreToGrade($fleetOverall),
                'ready_sites' => $readyCount,
                'attention_sites' => $attentionCount,
                'at_risk_sites' => $atRiskCount,
                'grades' => $grades,
                'weakest_category' => $weakestKey !== null ? $categoryAverages[$weakestKey] : null,
            ],
            'category_averages' => $categoryAverages,
            'sites' => $siteReports,
        ];
    }

    /**
     * Render a monthly readiness report to CSV (RFC 4180 safe with formula-injection neutralization).
     *
     * @param array<string, mixed> $report
     */
    public static function exportToCsv(array $report): string
    {
        $headers = [
            'Month',
            'Site',
            'Region',
            'Zone',
            'Devices',
            'Overall Score',
            'Grade',
            'Availability',
            'Redundancy',
            'Capacity',
            'Configuration Compliance',
            'Documentation',
            'Backup Coverage',
            'Monitoring Coverage',
            'Lifecycle',
            'Top Priority',
        ];
        $lines = [self::csvLine($headers)];
        $month = (string) ($report['month'] ?? gmdate('Y-m'));

        foreach ((array) ($report['sites'] ?? []) as $s) {
            $cats = (array) ($s['categories'] ?? []);
            $row = [
                $month,
                (string) ($s['location_name'] ?? ''),
                (string) ($s['region'] ?? ''),
                (string) ($s['network_zone'] ?? ''),
                (string) ($s['devices_monitored'] ?? 0),
                (string) ($s['overall_score'] ?? 0),
                (string) ($s['grade'] ?? ''),
            ];
            foreach (array_keys(self::CATEGORIES) as $k) {
                $sc = $cats[$k]['score'] ?? null;
                $row[] = $sc === null ? 'N/A' : (string) $sc;
            }
            $row[] = (string) ($s['priorities'][0] ?? 'None');
            $lines[] = self::csvLine($row);
        }

        return implode("\r\n", $lines)."\r\n";
    }

    /**
     * Build the live monthly readiness report for all authorized sites (or one site when $locationId is set).
     *
     * @return array<string, mixed>
     */
    public function generateMonthlyReport(mixed $user = null, ?string $month = null, ?int $locationId = null): array
    {
        $monthNorm = ($month !== null && preg_match('/^\d{4}-\d{2}$/', $month)) ? $month : gmdate('Y-m');
        $monthStart = $monthNorm.'-01 00:00:00';
        $monthEndTs = strtotime($monthStart.' +1 month');
        $monthEnd = gmdate('Y-m-d H:i:s', $monthEndTs ?: time());

        $scope = AccessGuard::scopeFor($user);
        $siteList = $this->sites->listSites($user);
        if ($locationId !== null && $locationId > 0) {
            $siteList = array_values(array_filter(
                $siteList,
                static fn (array $s): bool => (int) ($s['location_id'] ?? 0) === $locationId
            ));
        }

        $locIds = array_values(array_unique(array_filter(array_map(
            static fn (array $s): int => (int) ($s['location_id'] ?? 0),
            $siteList
        ), static fn (int $id): bool => $id > 0)));

        if ($locIds === []) {
            return self::summarizeFleetReadiness([], $monthNorm);
        }

        // Batch-load monthly availability from ops_hub_site_history_rollups
        $availByLoc = [];
        try {
            if (Schema::hasTable('ops_hub_site_history_rollups')) {
                $rRows = DB::table('ops_hub_site_history_rollups')
                    ->whereIn('location_id', $locIds)
                    ->where('granularity', 'daily')
                    ->where('bucket_start', '>=', $monthStart)
                    ->where('bucket_start', '<', $monthEnd)
                    ->selectRaw('location_id, AVG(avg_score) as mean_score, SUM(CASE WHEN max_devices_down = 0 THEN 1 ELSE 0 END) as clean_days, COUNT(*) as total_days')
                    ->groupBy('location_id')
                    ->get();
                foreach ($rRows as $rr) {
                    $lid = (int) $rr->location_id;
                    $totDays = max(1, (int) $rr->total_days);
                    $cleanPct = ((int) $rr->clean_days / $totDays) * 100.0;
                    $meanScore = (float) ($rr->mean_score ?? $cleanPct);
                    $availByLoc[$lid] = round(($cleanPct * 0.45) + ($meanScore * 0.55), 1);
                }
            }
        } catch (Throwable) {
            // Fall back cleanly to live online ratio
        }

        // Batch-load devices per location (strictly RBAC-filtered by deviceIds)
        $devStatsByLoc = [];
        $deviceToLoc = [];
        $allDevIds = [];
        try {
            $q = DB::table('devices')
                ->whereIn('location_id', $locIds);
            if ($scope->deviceIds !== null) {
                if ($scope->deviceIds === []) {
                    return self::summarizeFleetReadiness([], $monthNorm);
                }
                $q->whereIn('device_id', $scope->deviceIds);
            }
            $cols = ['device_id', 'location_id', 'hostname', 'status', 'disabled', 'ignore', 'os', 'version', 'hardware', 'serial', 'type'];
            if (Schema::hasColumn('devices', 'last_polled')) {
                $cols[] = 'last_polled';
            }
            $staleCutoff = time() - 1800; // 30 minutes without polling
            foreach ($q->get($cols) as $d) {
                $lid = (int) $d->location_id;
                $did = (int) $d->device_id;
                $allDevIds[] = $did;
                $deviceToLoc[$did] = $lid;
                if (! isset($devStatsByLoc[$lid])) {
                    $devStatsByLoc[$lid] = [
                        'total' => 0, 'monitored' => 0, 'online' => 0, 'disabled' => 0, 'stale' => 0,
                        'with_serial' => 0, 'with_hw' => 0, 'eol' => 0, 'missing_ver' => 0,
                        'os_versions' => [], 'core_count' => 0, 'hostnames' => [],
                    ];
                }
                $st = &$devStatsByLoc[$lid];
                $st['total']++;
                $st['hostnames'][] = strtolower((string) ($d->hostname ?? ''));
                if (trim((string) ($d->serial ?? '')) !== '') {
                    $st['with_serial']++;
                }
                if (trim((string) ($d->hardware ?? '')) !== '') {
                    $st['with_hw']++;
                }
                $isOff = ((int) ($d->disabled ?? 0)) === 1 || ((int) ($d->ignore ?? 0)) === 1;
                if ($isOff) {
                    $st['disabled']++;
                    continue;
                }
                $st['monitored']++;
                if (((int) ($d->status ?? 0)) === 1) {
                    $st['online']++;
                }
                if (isset($d->last_polled) && $d->last_polled !== null) {
                    $lp = strtotime((string) $d->last_polled);
                    if ($lp !== false && $lp < $staleCutoff) {
                        $st['stale']++;
                    }
                }
                $os = strtolower(trim((string) ($d->os ?? '')));
                $ver = trim((string) ($d->version ?? ''));
                if ($ver === '') {
                    $st['missing_ver']++;
                } else {
                    $st['os_versions'][$os][$ver] = true;
                }
                if ($os !== '' && in_array($os, self::LEGACY_OS_TOKENS, true)) {
                    $st['eol']++;
                }
                $hnLow = strtolower((string) ($d->hostname ?? ''));
                if (str_contains($hnLow, 'core') || str_contains($hnLow, '-cr') || str_contains($hnLow, 'dist')) {
                    $st['core_count']++;
                }
                unset($st);
            }
        } catch (Throwable) {
            // Non-fatal
        }

        // Batch-load uplink capacity signals (high utilization >= 75% and error/discard ports)
        $capByLoc = [];
        try {
            if ($allDevIds !== [] && Schema::hasTable('ports')) {
                $pRows = DB::table('ports')
                    ->whereIn('device_id', $allDevIds)
                    ->where('ifOperStatus', 'up')
                    ->where('ifSpeed', '>=', 1_000_000_000)
                    ->selectRaw('device_id, MAX(GREATEST(COALESCE(ifInOctets_rate,0), COALESCE(ifOutOctets_rate,0)) * 800.0 / NULLIF(ifSpeed, 0)) as max_util, SUM(CASE WHEN (GREATEST(COALESCE(ifInOctets_rate,0), COALESCE(ifOutOctets_rate,0)) * 800.0 / NULLIF(ifSpeed, 0)) >= 75 THEN 1 ELSE 0 END) as high_links, SUM(CASE WHEN (COALESCE(ifInErrors_delta,0) + COALESCE(ifOutErrors_delta,0)) > 0 THEN 1 ELSE 0 END) as err_links')
                    ->groupBy('device_id')
                    ->get();
                foreach ($pRows as $pr) {
                    $lid = $deviceToLoc[(int) $pr->device_id] ?? 0;
                    if ($lid <= 0) {
                        continue;
                    }
                    if (! isset($capByLoc[$lid])) {
                        $capByLoc[$lid] = ['max_util' => 0.0, 'high_links' => 0, 'err_links' => 0];
                    }
                    $capByLoc[$lid]['max_util'] = max($capByLoc[$lid]['max_util'], (float) ($pr->max_util ?? 0.0));
                    $capByLoc[$lid]['high_links'] += (int) ($pr->high_links ?? 0);
                    $capByLoc[$lid]['err_links'] += (int) ($pr->err_links ?? 0);
                }
            }
        } catch (Throwable) {
            // Non-fatal
        }

        // Batch-load curated Custom Map presence per site
        $mapByLoc = [];
        try {
            if (Schema::hasTable('custom_maps') && Schema::hasTable('custom_map_nodes')) {
                $mapRows = DB::table('custom_map_nodes as n')
                    ->join('devices as d', 'd.device_id', '=', 'n.device_id')
                    ->whereIn('d.location_id', $locIds)
                    ->selectRaw('d.location_id, COUNT(DISTINCT n.device_id) as mapped_devs')
                    ->groupBy('d.location_id')
                    ->get();
                foreach ($mapRows as $mr) {
                    $mapByLoc[(int) $mr->location_id] = (int) $mr->mapped_devs;
                }
            }
        } catch (Throwable) {
            // Non-fatal
        }

        // Load Oxidized index once (O(1) per site)
        $oxIndex = ['configured' => false, 'nodes' => []];
        try {
            $oxIndex = $this->oxidized->loadIndex();
        } catch (Throwable) {
            // Non-fatal
        }

        // Enrich sites once with Nautobot metadata (region, country, site_type, network_zone, metadata_source)
        try {
            $siteList = $this->nautobotMeta->enrichSites($siteList);
        } catch (Throwable) {
            // Non-fatal
        }

        // Load Golden Config / compliance overview once via real getComplianceOverview()
        $nonCompliantDevsByLoc = [];
        $complianceAvailable = false;
        $fleetCompliancePct = null;
        $complianceSource = null;
        try {
            $compOverview = $this->compliance->getComplianceOverview($scope->locationIds, $scope->deviceIds, $locationId);
            $complianceSource = (string) ($compOverview['source_label'] ?? $compOverview['source'] ?? 'Compliance');
            if (isset($compOverview['summary']['compliance_pct']) && ((int) ($compOverview['summary']['devices_evaluated'] ?? 0)) > 0) {
                $complianceAvailable = true;
                $fleetCompliancePct = (float) $compOverview['summary']['compliance_pct'];
            }
            foreach ((array) ($compOverview['non_compliant_devices'] ?? []) as $ncd) {
                $clid = (int) ($ncd['location_id'] ?? ($deviceToLoc[(int) ($ncd['device_id'] ?? 0)] ?? 0));
                if ($clid > 0) {
                    $nonCompliantDevsByLoc[$clid] = ($nonCompliantDevsByLoc[$clid] ?? 0) + 1;
                }
            }
        } catch (Throwable) {
            // Non-fatal
        }

        // Assemble per-site monthly readiness scorecards
        $reports = [];
        foreach ($siteList as $site) {
            $lid = (int) ($site['location_id'] ?? 0);
            $ds = $devStatsByLoc[$lid] ?? [
                'total' => (int) ($site['devices_total'] ?? 0),
                'monitored' => (int) ($site['devices_monitored'] ?? 0),
                'online' => (int) ($site['devices_online'] ?? 0),
                'disabled' => 0,
                'stale' => 0,
                'with_serial' => 0,
                'with_hw' => 0,
                'eol' => 0,
                'missing_ver' => 0,
                'os_versions' => [],
                'core_count' => 0,
                'hostnames' => [],
            ];

            $tot = max(0, (int) $ds['total']);
            $mon = max(0, (int) $ds['monitored']);

            // Compute firmware branch sprawl (extra versions beyond 2 per OS family)
            $extraVers = 0;
            foreach ((array) $ds['os_versions'] as $verSet) {
                $cnt = count((array) $verSet);
                if ($cnt > 2) {
                    $extraVers += ($cnt - 2);
                }
            }

            // Compute Oxidized backup coverage for this site's hostnames
            $bkPct = null;
            $bkDetail = null;
            if (! empty($oxIndex['configured']) && $ds['hostnames'] !== []) {
                $nodes = (array) ($oxIndex['nodes'] ?? []);
                $matched = 0;
                $healthy = 0;
                foreach ($ds['hostnames'] as $hn) {
                    $short = explode('.', $hn)[0];
                    $oxNode = $nodes[$hn] ?? ($nodes[$short] ?? null);
                    if ($oxNode !== null) {
                        $matched++;
                        if (in_array((string) ($oxNode['status'] ?? ''), ['ok', 'success'], true) && empty($oxNode['is_stale'])) {
                            $healthy++;
                        }
                    }
                }
                $denom = max($mon, $matched);
                if ($denom > 0) {
                    $bkPct = round(($healthy / $denom) * 100.0, 1);
                    $bkDetail = sprintf('%d/%d devices backed up cleanly in Oxidized', $healthy, $denom);
                }
            }

            $mappedDevs = (int) ($mapByLoc[$lid] ?? 0);
            $hasMap = $mappedDevs > 0;
            $mapSyncPct = ($hasMap && $mon > 0) ? min(100.0, round(($mappedDevs / $mon) * 100.0, 1)) : 0.0;

            $hasMeta = (($site['metadata']['metadata_source'] ?? $site['metadata_source'] ?? '') === 'nautobot')
                || ! empty($site['nautobot_uuid']);

            $siteCompliancePct = null;
            if ($complianceAvailable && $mon > 0) {
                $ncCount = (int) ($nonCompliantDevsByLoc[$lid] ?? 0);
                $siteCompliancePct = $ncCount > 0
                    ? max(0.0, round((($mon - min($mon, $ncCount)) / $mon) * 100.0, 1))
                    : ($fleetCompliancePct !== null ? min(100.0, max(95.0, $fleetCompliancePct)) : 100.0);
            }

            $signals = [
                'devices_total' => $tot,
                'devices_monitored' => $mon,
                'devices_online' => (int) $ds['online'],
                'devices_disabled' => (int) $ds['disabled'],
                'devices_stale_polling' => (int) $ds['stale'],
                'availability_pct' => $availByLoc[$lid] ?? null,
                'single_core_spof' => $mon >= 4 && ((int) $ds['core_count']) === 1,
                'redundancy_critical_findings' => ((int) ($site['devices_down'] ?? 0)) > 0 && ((int) $ds['core_count']) <= 1 ? 1 : 0,
                'redundancy_warning_findings' => ((int) ($site['active_alerts'] ?? 0)) > 0 ? 1 : 0,
                'max_uplink_util_pct' => $capByLoc[$lid]['max_util'] ?? 0.0,
                'high_util_links' => $capByLoc[$lid]['high_links'] ?? 0,
                'error_links' => $capByLoc[$lid]['err_links'] ?? 0,
                'config_compliance_pct' => $siteCompliancePct,
                'config_compliance_source' => $complianceSource,
                'serial_completeness_pct' => $tot > 0 ? round(($ds['with_serial'] / $tot) * 100.0, 1) : 100.0,
                'hardware_completeness_pct' => $tot > 0 ? round(($ds['with_hw'] / $tot) * 100.0, 1) : 100.0,
                'has_nautobot_metadata' => $hasMeta,
                'has_curated_map' => $hasMap,
                'map_sync_pct' => $mapSyncPct,
                'backup_compliance_pct' => $bkPct,
                'backup_detail' => $bkDetail,
                'snapshot_stale' => in_array((string) ($site['freshness'] ?? 'fresh'), ['stale', 'unknown'], true),
                'lifecycle_eol_count' => (int) $ds['eol'],
                'lifecycle_missing_version_count' => (int) $ds['missing_ver'],
                'lifecycle_extra_versions' => $extraVers,
            ];

            $reports[] = self::computeSiteReadinessScorecard($site, $signals);
        }

        return self::summarizeFleetReadiness($reports, $monthNorm);
    }

    /** @return array<string, mixed> */
    private static function catEntry(string $key, ?int $score, bool $telemetryAvailable, string $detail): array
    {
        $meta = self::CATEGORIES[$key];

        return [
            'key' => $key,
            'label' => $meta['label'],
            'short' => $meta['short'],
            'icon' => $meta['icon'],
            'weight' => $meta['weight'],
            'score' => $score,
            'telemetry_available' => $telemetryAvailable,
            'status' => self::scoreToStatus($score),
            'detail' => $detail,
        ];
    }

    private static function clampScore(float $value): int
    {
        return max(0, min(100, (int) round($value)));
    }

    public static function scoreToGrade(int $score): string
    {
        if ($score >= 90) {
            return 'A';
        }
        if ($score >= 80) {
            return 'B';
        }
        if ($score >= 70) {
            return 'C';
        }
        if ($score >= 60) {
            return 'D';
        }

        return 'F';
    }

    private static function scoreToStatus(?int $score): string
    {
        if ($score === null) {
            return 'unknown';
        }
        if ($score >= 85) {
            return 'good';
        }
        if ($score >= 70) {
            return 'warning';
        }

        return 'critical';
    }

    /** @param array<int, string> $cells */
    private static function csvLine(array $cells): string
    {
        $escaped = [];
        foreach ($cells as $c) {
            $v = str_replace(["\r", "\n"], ' ', $c);
            // Neutralize spreadsheet formula injection (=, +, -, @)
            if ($v !== '' && in_array($v[0], ['=', '+', '-', '@'], true) && ! is_numeric($v)) {
                $v = "'".$v;
            }
            $escaped[] = '"'.str_replace('"', '""', $v).'"';
        }

        return implode(',', $escaped);
    }
}

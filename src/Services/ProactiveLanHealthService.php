<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * 5.5 Proactive LAN Health & Early-Warning Trend Engine.
 *
 * Extends reactive LAN checks to detect developing issues before failure across 10 metrics:
 *  1. Optical RX            — Declining optical power over 7 or 30 days (with inline SVG chart)
 *  2. CRC errors            — Increasing interface error rate
 *  3. Interface utilization — Persistent saturation
 *  4. PoE                   — Remaining power budget headroom
 *  5. Temperature           — Significant sustained increase
 *  6. CPU                   — Abnormal utilization compared with baseline
 *  7. MAC addresses         — Unexpected endpoint movement across ports
 *  8. STP                   — Increasing topology change count
 *  9. NAC                   — Rising 802.1X authentication failure rate
 * 10. Switch uptime         — Unexpected recurring reboots
 */
final class ProactiveLanHealthService
{
    public const TABLE = 'ops_hub_proactive_samples';

    /** @var array<string, array{label:string, icon:string, detection:string, unit:string}> */
    public const METRICS = [
        'optical_rx' => ['label' => 'Optical RX', 'icon' => 'fa-signal', 'detection' => 'Declining optical power over 7 or 30 days', 'unit' => 'dBm'],
        'crc_errors' => ['label' => 'CRC errors', 'icon' => 'fa-exclamation-triangle', 'detection' => 'Increasing error rate', 'unit' => 'err'],
        'utilization' => ['label' => 'Interface utilization', 'icon' => 'fa-tachometer', 'detection' => 'Persistent saturation', 'unit' => '%'],
        'poe_budget' => ['label' => 'PoE', 'icon' => 'fa-bolt', 'detection' => 'Remaining power budget', 'unit' => '% used'],
        'temperature' => ['label' => 'Temperature', 'icon' => 'fa-thermometer-half', 'detection' => 'Significant sustained increase', 'unit' => '°C'],
        'cpu' => ['label' => 'CPU', 'icon' => 'fa-microchip', 'detection' => 'Abnormal utilization compared with baseline', 'unit' => '%'],
        'mac_movement' => ['label' => 'MAC addresses', 'icon' => 'fa-random', 'detection' => 'Unexpected endpoint movement', 'unit' => 'ports'],
        'stp_changes' => ['label' => 'STP', 'icon' => 'fa-code-fork', 'detection' => 'Increasing topology changes', 'unit' => 'TCNs'],
        'nac_failures' => ['label' => 'NAC', 'icon' => 'fa-lock', 'detection' => 'Rising authentication failure rate', 'unit' => 'fails'],
        'uptime' => ['label' => 'Switch uptime', 'icon' => 'fa-refresh', 'detection' => 'Unexpected recurring reboots', 'unit' => 'reboots'],
    ];

    /**
     * Evaluate all 10 proactive LAN health metrics over a 7-day or 30-day window.
     *
     * @param array<int, int>|null $allowedLocationIds
     * @param array<int, int>|null $allowedDeviceIds
     * @return array<string, mixed>
     */
    public function getProactiveHealth(
        ?array $allowedLocationIds = null,
        ?array $allowedDeviceIds = null,
        ?int $filterLocationId = null,
        int $windowDays = 7,
    ): array {
        $days = in_array($windowDays, [7, 14, 30], true) ? $windowDays : 7;
        $scopedLocs = $allowedLocationIds;
        if ($filterLocationId !== null && $filterLocationId > 0) {
            if ($allowedLocationIds !== null && ! in_array($filterLocationId, $allowedLocationIds, true)) {
                return $this->emptyPayload($days);
            }
            $scopedLocs = [$filterLocationId];
        }

        $samplesAvailable = $this->countStoredSampleDays($days);

        $modules = [
            'optical_rx' => $this->analyzeOpticalRx($scopedLocs, $allowedDeviceIds, $days),
            'crc_errors' => $this->analyzeCrcErrors($scopedLocs, $allowedDeviceIds, $days),
            'utilization' => $this->analyzeUtilization($scopedLocs, $allowedDeviceIds, $days),
            'poe_budget' => $this->analyzePoeBudget($scopedLocs, $allowedDeviceIds),
            'temperature' => $this->analyzeTemperature($scopedLocs, $allowedDeviceIds, $days),
            'cpu' => $this->analyzeCpuBaseline($scopedLocs, $allowedDeviceIds, $days),
            'mac_movement' => $this->analyzeMacMovement($scopedLocs, $allowedDeviceIds),
            'stp_changes' => $this->analyzeStpChanges($scopedLocs, $allowedDeviceIds, $days),
            'nac_failures' => $this->analyzeNacFailures($scopedLocs, $allowedDeviceIds, $days),
            'uptime' => $this->analyzeRecurringReboots($scopedLocs, $allowedDeviceIds, $days),
        ];

        $totalAlerts = 0;
        $highPriority = 0;
        $allItems = [];
        foreach (self::METRICS as $key => $meta) {
            $m = $modules[$key];
            $modules[$key]['label'] = $meta['label'];
            $modules[$key]['icon'] = $meta['icon'];
            $modules[$key]['detection'] = $meta['detection'];
            $modules[$key]['unit'] = $meta['unit'];
            $totalAlerts += (int) ($m['total'] ?? 0);
            foreach ((array) ($m['items'] ?? []) as $it) {
                if (($it['severity'] ?? '') === 'critical') {
                    $highPriority++;
                }
                $it['metric_key'] = $key;
                $it['metric_label'] = $meta['label'];
                $allItems[] = $it;
            }
        }

        usort($allItems, static function (array $a, array $b): int {
            $r = static fn (string $s): int => match ($s) {
                'critical' => 0,
                'warning' => 1,
                default => 2,
            };

            return $r((string) ($a['severity'] ?? 'warning')) <=> $r((string) ($b['severity'] ?? 'warning'));
        });

        // Featured optical degradation trend chart (first declining optical link with >= 2 readings)
        $featuredOptical = null;
        foreach ((array) ($modules['optical_rx']['items'] ?? []) as $opt) {
            if (! empty($opt['series']) && count((array) $opt['series']) >= 2) {
                $featuredOptical = $opt;
                break;
            }
        }

        $coverage = $this->measureSamplingCoverage($scopedLocs, $allowedDeviceIds);

        return [
            'generated_at' => gmdate('c'),
            'window_days' => $days,
            'sample_days_collected' => $samplesAvailable,
            'total_findings' => $totalAlerts,
            'critical_findings' => $highPriority,
            'coverage' => $coverage,
            'modules' => $modules,
            'featured_optical' => $featuredOptical,
            'findings' => array_slice($allItems, 0, 80),
        ];
    }

    /**
     * Pure helper summarizing proactive sampling coverage so large fleets never misread
     * prioritized top-N sampling as 100% fleet-wide coverage (4.10).
     *
     * @param array<string, array{sampled:int, eligible:int}> $perMetric
     * @return array{
     *   strategy: 'complete'|'prioritized_sampling',
     *   sampled_count: int,
     *   eligible_total: int,
     *   coverage_pct: float,
     *   metrics: array<string, array{sampled:int, eligible:int, coverage_pct:float, strategy:'complete'|'prioritized_sampling'}>
     * }
     */
    public static function summarizeCoverage(array $perMetric): array
    {
        $totalSampled = 0;
        $totalEligible = 0;
        $anySampledBelowEligible = false;
        $metrics = [];

        foreach ($perMetric as $key => $counts) {
            $s = max(0, (int) ($counts['sampled'] ?? 0));
            $e = max(0, (int) ($counts['eligible'] ?? 0));
            $effS = $e > 0 ? min($s, $e) : $s;
            $pct = $e > 0 ? round(($effS / $e) * 100, 1) : 100.0;
            $strat = ($e > 0 && $s < $e) ? 'prioritized_sampling' : 'complete';
            if ($strat === 'prioritized_sampling') {
                $anySampledBelowEligible = true;
            }
            $totalSampled += $effS;
            $totalEligible += $e;
            $metrics[$key] = [
                'sampled' => $s,
                'eligible' => $e,
                'coverage_pct' => $pct,
                'strategy' => $strat,
            ];
        }

        $overallPct = $totalEligible > 0 ? round(($totalSampled / $totalEligible) * 100, 1) : 100.0;

        return [
            'strategy' => $anySampledBelowEligible ? 'prioritized_sampling' : 'complete',
            'sampled_count' => $totalSampled,
            'eligible_total' => $totalEligible,
            'coverage_pct' => $overallPct,
            'metrics' => $metrics,
        ];
    }

    /**
     * Compute real sampled vs eligible counts across the primary proactive metrics (4.10).
     *
     * @param array<int, int>|null $allowedLocationIds
     * @param array<int, int>|null $allowedDeviceIds
     * @return array<string, mixed>
     */
    private function measureSamplingCoverage(?array $allowedLocationIds, ?array $allowedDeviceIds): array
    {
        $counts = [
            'optical_rx' => ['sampled' => 0, 'eligible' => 0],
            'temperature' => ['sampled' => 0, 'eligible' => 0],
            'cpu' => ['sampled' => 0, 'eligible' => 0],
        ];

        try {
            if (Schema::hasTable(self::TABLE)) {
                $latestDate = DB::table(self::TABLE)->max('sample_date');
                if (is_string($latestDate) && $latestDate !== '') {
                    $sq = DB::table(self::TABLE)
                        ->where('sample_date', $latestDate)
                        ->whereIn('metric_type', ['optical_rx', 'temperature', 'cpu']);
                    if ($allowedLocationIds !== null) {
                        $sq->whereIn('location_id', $allowedLocationIds);
                    }
                    if ($allowedDeviceIds !== null) {
                        $sq->whereIn('device_id', $allowedDeviceIds);
                    }
                    foreach ($sq->groupBy('metric_type')->selectRaw('metric_type, COUNT(*) as cnt')->get() as $r) {
                        $mt = (string) $r->metric_type;
                        if (isset($counts[$mt])) {
                            $counts[$mt]['sampled'] = (int) $r->cnt;
                        }
                    }
                }
            }

            if (Schema::hasTable('sensors')) {
                $optQ = DB::table('sensors as s')
                    ->join('devices as d', 'd.device_id', '=', 's.device_id')
                    ->where('s.sensor_deleted', 0)->where('s.sensor_class', 'dbm')
                    ->where('d.disabled', 0)->where('d.ignore', 0)
                    ->whereNotNull('s.sensor_current')->where('s.sensor_current', '<', 0)->where('s.sensor_current', '>', -45);
                $tmpQ = DB::table('sensors as s')
                    ->join('devices as d', 'd.device_id', '=', 's.device_id')
                    ->where('s.sensor_deleted', 0)->where('s.sensor_class', 'temperature')
                    ->where('d.disabled', 0)->where('d.ignore', 0)
                    ->whereNotNull('s.sensor_current')->where('s.sensor_current', '>', 0);
                if ($allowedLocationIds !== null) {
                    $optQ->whereIn('d.location_id', $allowedLocationIds);
                    $tmpQ->whereIn('d.location_id', $allowedLocationIds);
                }
                if ($allowedDeviceIds !== null) {
                    $optQ->whereIn('d.device_id', $allowedDeviceIds);
                    $tmpQ->whereIn('d.device_id', $allowedDeviceIds);
                }
                $counts['optical_rx']['eligible'] = (int) $optQ->count();
                $counts['temperature']['eligible'] = (int) $tmpQ->count();
            }

            if (Schema::hasTable('processors')) {
                $cpuQ = DB::table('processors as pr')
                    ->join('devices as d', 'd.device_id', '=', 'pr.device_id')
                    ->where('d.disabled', 0)->where('d.ignore', 0);
                if ($allowedLocationIds !== null) {
                    $cpuQ->whereIn('d.location_id', $allowedLocationIds);
                }
                if ($allowedDeviceIds !== null) {
                    $cpuQ->whereIn('d.device_id', $allowedDeviceIds);
                }
                $counts['cpu']['eligible'] = (int) $cpuQ->distinct()->count('pr.device_id');
            }
        } catch (Throwable) {
            // Non-fatal
        }

        return self::summarizeCoverage($counts);
    }

    /**
     * Capture today's compact proactive baseline samples (called from `ops-hub:refresh`).
     * Uses daily upserts and prunes records older than 35 days so storage stays bounded.
     *
     * @return array{samples_written:int, pruned:int}
     */
    public function captureDailySamples(): array
    {
        if (! Schema::hasTable(self::TABLE)) {
            return ['samples_written' => 0, 'pruned' => 0];
        }

        $today = gmdate('Y-m-d');
        $now = gmdate('Y-m-d H:i:s');
        $rows = [];

        // 1. Optical RX sensors (most critical / weakest 500 links so large fleets stay fast)
        try {
            if (Schema::hasTable('sensors')) {
                $optRows = DB::table('sensors as s')
                    ->join('devices as d', 'd.device_id', '=', 's.device_id')
                    ->where('s.sensor_deleted', 0)
                    ->where('s.sensor_class', 'dbm')
                    ->where('d.disabled', 0)->where('d.ignore', 0)
                    ->whereNotNull('s.sensor_current')
                    ->where('s.sensor_current', '<', 0)
                    ->where('s.sensor_current', '>', -45)
                    ->where(function ($w): void {
                        $w->where('s.sensor_descr', 'like', '%Rx%')
                            ->orWhere('s.sensor_descr', 'like', '%RX%')
                            ->orWhere('s.sensor_descr', 'like', '%Receive%')
                            ->orWhere('s.sensor_descr', 'not like', '%Tx%');
                    })
                    ->orderBy('s.sensor_current')
                    ->limit(500)
                    ->get(['s.sensor_id', 's.device_id', 'd.location_id', 's.sensor_descr', 's.sensor_current', 's.sensor_limit_low_warn', 's.sensor_limit_low']);

                foreach ($optRows as $r) {
                    $warn = $r->sensor_limit_low_warn !== null ? (float) $r->sensor_limit_low_warn : ($r->sensor_limit_low !== null ? (float) $r->sensor_limit_low : -22.0);
                    $rows[] = [
                        'sample_date' => $today,
                        'location_id' => (int) ($r->location_id ?? 0),
                        'device_id' => (int) $r->device_id,
                        'metric_type' => 'optical_rx',
                        'entity_key' => 'sensor:'.(int) $r->sensor_id,
                        'entity_label' => mb_substr((string) ($r->sensor_descr ?? 'Optical RX'), 0, 180),
                        'metric_value' => round((float) $r->sensor_current, 2),
                        'warn_threshold' => round($warn, 2),
                        'unit' => 'dBm',
                        'updated_at' => $now,
                    ];
                }

                // 2. Temperature sensors (warmest 400 sensors)
                $tempRows = DB::table('sensors as s')
                    ->join('devices as d', 'd.device_id', '=', 's.device_id')
                    ->where('s.sensor_deleted', 0)
                    ->where('s.sensor_class', 'temperature')
                    ->where('d.disabled', 0)->where('d.ignore', 0)
                    ->whereNotNull('s.sensor_current')
                    ->where('s.sensor_current', '>', 0)
                    ->orderByDesc('s.sensor_current')
                    ->limit(400)
                    ->get(['s.sensor_id', 's.device_id', 'd.location_id', 's.sensor_descr', 's.sensor_current', 's.sensor_limit_warn', 's.sensor_limit']);

                foreach ($tempRows as $r) {
                    $warn = $r->sensor_limit_warn !== null ? (float) $r->sensor_limit_warn : ($r->sensor_limit !== null ? (float) $r->sensor_limit : 65.0);
                    $rows[] = [
                        'sample_date' => $today,
                        'location_id' => (int) ($r->location_id ?? 0),
                        'device_id' => (int) $r->device_id,
                        'metric_type' => 'temperature',
                        'entity_key' => 'sensor:'.(int) $r->sensor_id,
                        'entity_label' => mb_substr((string) ($r->sensor_descr ?? 'Temperature'), 0, 180),
                        'metric_value' => round((float) $r->sensor_current, 2),
                        'warn_threshold' => round($warn, 2),
                        'unit' => '°C',
                        'updated_at' => $now,
                    ];
                }
            }
        } catch (Throwable) {
            // Non-fatal
        }

        // 3. Per-device max CPU utilization (top 400 devices)
        try {
            if (Schema::hasTable('processors')) {
                $cpuRows = DB::table('processors as pr')
                    ->join('devices as d', 'd.device_id', '=', 'pr.device_id')
                    ->where('d.disabled', 0)->where('d.ignore', 0)
                    ->groupBy('pr.device_id', 'd.location_id')
                    ->selectRaw('pr.device_id, d.location_id, MAX(pr.processor_usage) as max_cpu, MAX(COALESCE(pr.processor_perc_warn, 75)) as warn_cpu')
                    ->orderByDesc('max_cpu')
                    ->limit(400)
                    ->get();
                foreach ($cpuRows as $r) {
                    $rows[] = [
                        'sample_date' => $today,
                        'location_id' => (int) ($r->location_id ?? 0),
                        'device_id' => (int) $r->device_id,
                        'metric_type' => 'cpu',
                        'entity_key' => 'cpu:max',
                        'entity_label' => 'Peak CPU',
                        'metric_value' => round((float) $r->max_cpu, 1),
                        'warn_threshold' => round((float) $r->warn_cpu, 1),
                        'unit' => '%',
                        'updated_at' => $now,
                    ];
                }
            }
        } catch (Throwable) {
            // Non-fatal
        }

        // 4. Busy / erroring ports (utilization >= 50% or errors > 0, top 300)
        try {
            if (Schema::hasTable('ports')) {
                $portRows = DB::table('ports as p')
                    ->join('devices as d', 'd.device_id', '=', 'p.device_id')
                    ->where('d.disabled', 0)->where('d.ignore', 0)
                    ->where('p.deleted', 0)->where('p.ifOperStatus', 'up')
                    ->where('p.ifSpeed', '>', 0)
                    ->whereRaw('(GREATEST(COALESCE(p.ifInOctets_rate,0), COALESCE(p.ifOutOctets_rate,0)) * 8 / p.ifSpeed * 100) >= 50')
                    ->selectRaw('p.port_id, p.device_id, d.location_id, p.ifName, ROUND(GREATEST(COALESCE(p.ifInOctets_rate,0), COALESCE(p.ifOutOctets_rate,0)) * 8 / p.ifSpeed * 100, 1) as util_pct')
                    ->orderByDesc('util_pct')
                    ->limit(300)
                    ->get();
                foreach ($portRows as $r) {
                    $rows[] = [
                        'sample_date' => $today,
                        'location_id' => (int) ($r->location_id ?? 0),
                        'device_id' => (int) $r->device_id,
                        'metric_type' => 'utilization',
                        'entity_key' => 'port:'.(int) $r->port_id,
                        'entity_label' => mb_substr((string) ($r->ifName ?? 'port'), 0, 180),
                        'metric_value' => (float) $r->util_pct,
                        'warn_threshold' => 80.0,
                        'unit' => '%',
                        'updated_at' => $now,
                    ];
                }

                $errRows = DB::table('ports as p')
                    ->join('devices as d', 'd.device_id', '=', 'p.device_id')
                    ->where('d.disabled', 0)->where('d.ignore', 0)
                    ->where('p.deleted', 0)
                    ->whereRaw('(COALESCE(p.ifInErrors_delta,0) + COALESCE(p.ifOutErrors_delta,0)) > 0')
                    ->selectRaw('p.port_id, p.device_id, d.location_id, p.ifName, (COALESCE(p.ifInErrors_delta,0) + COALESCE(p.ifOutErrors_delta,0)) as errs')
                    ->orderByDesc('errs')
                    ->limit(300)
                    ->get();
                foreach ($errRows as $r) {
                    $rows[] = [
                        'sample_date' => $today,
                        'location_id' => (int) ($r->location_id ?? 0),
                        'device_id' => (int) $r->device_id,
                        'metric_type' => 'crc_errors',
                        'entity_key' => 'port:'.(int) $r->port_id,
                        'entity_label' => mb_substr((string) ($r->ifName ?? 'port'), 0, 180),
                        'metric_value' => (float) $r->errs,
                        'warn_threshold' => 10.0,
                        'unit' => 'err',
                        'updated_at' => $now,
                    ];
                }
            }
        } catch (Throwable) {
            // Non-fatal
        }

        // 5. STP topology change counter per bridge
        try {
            if (Schema::hasTable('stp')) {
                $stpRows = DB::table('stp as stp')
                    ->join('devices as d', 'd.device_id', '=', 'stp.device_id')
                    ->where('d.disabled', 0)->where('d.ignore', 0)
                    ->where('stp.topChanges', '>', 0)
                    ->limit(400)
                    ->get(['stp.device_id', 'd.location_id', 'stp.topChanges']);
                foreach ($stpRows as $r) {
                    $rows[] = [
                        'sample_date' => $today,
                        'location_id' => (int) ($r->location_id ?? 0),
                        'device_id' => (int) $r->device_id,
                        'metric_type' => 'stp_changes',
                        'entity_key' => 'stp:root',
                        'entity_label' => 'STP Topology Changes',
                        'metric_value' => (float) $r->topChanges,
                        'warn_threshold' => null,
                        'unit' => 'TCNs',
                        'updated_at' => $now,
                    ];
                }
            }
        } catch (Throwable) {
            // Non-fatal
        }

        // 6. NAC unauthorized/failed counts per device
        try {
            if (Schema::hasTable('ports_nac')) {
                $nacRows = DB::table('ports_nac as n')
                    ->join('devices as d', 'd.device_id', '=', 'n.device_id')
                    ->where('d.disabled', 0)->where('d.ignore', 0)
                    ->where(function ($w): void {
                        $w->where('n.authz_status', 'like', '%unauth%')
                            ->orWhere('n.authc_status', 'like', '%fail%')
                            ->orWhere('n.authc_status', 'like', '%reject%');
                    })
                    ->groupBy('n.device_id', 'd.location_id')
                    ->selectRaw('n.device_id, d.location_id, COUNT(*) as fail_cnt')
                    ->limit(300)
                    ->get();
                foreach ($nacRows as $r) {
                    $rows[] = [
                        'sample_date' => $today,
                        'location_id' => (int) ($r->location_id ?? 0),
                        'device_id' => (int) $r->device_id,
                        'metric_type' => 'nac_failures',
                        'entity_key' => 'nac:fails',
                        'entity_label' => 'NAC Auth Failures',
                        'metric_value' => (float) $r->fail_cnt,
                        'warn_threshold' => 5.0,
                        'unit' => 'fails',
                        'updated_at' => $now,
                    ];
                }
            }
        } catch (Throwable) {
            // Non-fatal
        }

        $written = 0;
        foreach (array_chunk($rows, 200) as $chunk) {
            try {
                DB::table(self::TABLE)->upsert(
                    $chunk,
                    ['sample_date', 'device_id', 'metric_type', 'entity_key'],
                    ['location_id', 'entity_label', 'metric_value', 'warn_threshold', 'unit', 'updated_at']
                );
                $written += count($chunk);
            } catch (Throwable) {
                // Non-fatal
            }
        }

        $pruned = 0;
        try {
            $cutoff = gmdate('Y-m-d', time() - (35 * 86400));
            $pruned = (int) DB::table(self::TABLE)->where('sample_date', '<', $cutoff)->delete();
        } catch (Throwable) {
            // Non-fatal
        }

        return ['samples_written' => $written, 'pruned' => $pruned];
    }

    /**
     * Pure trend analyzer for optical RX power series (unit-testable).
     *
     * @param array<int, array{date:string, value:float}> $series Chronological readings in dBm
     * @return array{declining:bool, delta_dbm:float, slope_per_day:float, current_dbm:float, start_dbm:float, warn_threshold:float, headroom_dbm:float, days_to_threshold:?int, severity:string, recommendation:string}
     */
    public static function analyzeOpticalSeries(array $series, float $warnThreshold = -22.0): array
    {
        if ($series === []) {
            return [
                'declining' => false,
                'delta_dbm' => 0.0,
                'slope_per_day' => 0.0,
                'current_dbm' => 0.0,
                'start_dbm' => 0.0,
                'warn_threshold' => $warnThreshold,
                'headroom_dbm' => 0.0,
                'days_to_threshold' => null,
                'severity' => 'ok',
                'recommendation' => '',
            ];
        }

        $n = count($series);
        $startVal = (float) $series[0]['value'];
        $currentVal = (float) $series[$n - 1]['value'];
        $delta = round($currentVal - $startVal, 2);
        $headroom = round($currentVal - $warnThreshold, 2);

        // Simple least-squares slope per sample step (day)
        $slope = 0.0;
        if ($n >= 2) {
            $sumX = 0.0;
            $sumY = 0.0;
            $sumXY = 0.0;
            $sumXX = 0.0;
            for ($i = 0; $i < $n; $i++) {
                $x = (float) $i;
                $y = (float) $series[$i]['value'];
                $sumX += $x;
                $sumY += $y;
                $sumXY += $x * $y;
                $sumXX += $x * $x;
            }
            $denom = ($n * $sumXX) - ($sumX * $sumX);
            if (abs($denom) > 0.0001) {
                $slope = round((($n * $sumXY) - ($sumX * $sumY)) / $denom, 3);
            }
        }

        $declining = ($delta <= -1.5 && $slope <= -0.15) || ($headroom <= 2.5 && $delta < -0.5);
        $daysToThreshold = null;
        if ($slope < -0.05 && $headroom > 0) {
            $daysToThreshold = max(1, (int) ceil($headroom / abs($slope)));
        } elseif ($headroom <= 0) {
            $daysToThreshold = 0;
        }

        $severity = 'ok';
        $recommendation = 'Optical RX level stable.';
        if ($headroom <= 0.5 || ($declining && $headroom <= 2.0)) {
            $severity = 'critical';
            $recommendation = 'Inspect fiber patch cord and SFP/QSFP transceiver immediately before link fails.';
        } elseif ($declining || $headroom <= 3.0) {
            $severity = 'warning';
            $recommendation = $daysToThreshold !== null
                ? "Steadily losing signal strength (~{$daysToThreshold}d to warning threshold); inspect fiber before link fails."
                : 'Signal strength trending lower; schedule fiber cleaning and transceiver inspection.';
        }

        return [
            'declining' => $declining,
            'delta_dbm' => $delta,
            'slope_per_day' => $slope,
            'current_dbm' => round($currentVal, 2),
            'start_dbm' => round($startVal, 2),
            'warn_threshold' => round($warnThreshold, 2),
            'headroom_dbm' => $headroom,
            'days_to_threshold' => $daysToThreshold,
            'severity' => $severity,
            'recommendation' => $recommendation,
        ];
    }

    /**
     * Render a clean, responsive, offline inline SVG trendline chart (Optical RX vs warning threshold).
     *
     * @param array<int, array{date:string, value:float}> $series
     */
    public static function renderOpticalTrendSvg(array $series, float $warnThreshold = -22.0, int $width = 680, int $height = 230): string
    {
        if (count($series) < 2) {
            return '';
        }

        $padL = 56;
        $padR = 20;
        $padT = 18;
        $padB = 34;
        $plotW = max(100, $width - $padL - $padR);
        $plotH = max(80, $height - $padT - $padB);

        $vals = array_map(static fn (array $p): float => (float) $p['value'], $series);
        $vals[] = $warnThreshold;
        $maxV = ceil(max($vals) / 3) * 3;
        $minV = floor(min($vals) / 3) * 3 - 3;
        if (($maxV - $minV) < 6) {
            $minV = $maxV - 6;
        }

        $yOf = static fn (float $v): float => round($padT + (($maxV - $v) / ($maxV - $minV)) * $plotH, 1);
        $n = count($series);
        $xOf = static fn (int $i): float => round($padL + ($n > 1 ? ($i / ($n - 1)) * $plotW : $plotW / 2), 1);

        $svg = '<svg viewBox="0 0 '.$width.' '.$height.'" style="width:100%;max-width:'.$width.'px;height:auto;display:block" role="img" aria-label="Optical RX power trend chart">';

        // Horizontal gridlines & Y labels
        $steps = 4;
        for ($s = 0; $s <= $steps; $s++) {
            $v = $maxV - (($maxV - $minV) * ($s / $steps));
            $y = $yOf($v);
            $svg .= '<line x1="'.$padL.'" y1="'.$y.'" x2="'.($padL + $plotW).'" y2="'.$y.'" stroke="currentColor" stroke-opacity="0.14" stroke-dasharray="3,4" />';
            $svg .= '<text x="'.($padL - 8).'" y="'.($y + 4).'" text-anchor="end" font-size="11" fill="currentColor" opacity="0.65">'.round($v, 1).' dBm</text>';
        }

        // Warning threshold horizontal reference line (green, matching design)
        $wy = $yOf($warnThreshold);
        $svg .= '<line x1="'.$padL.'" y1="'.$wy.'" x2="'.($padL + $plotW).'" y2="'.$wy.'" stroke="#22c55e" stroke-width="2" />';
        $svg .= '<circle cx="'.$padL.'" cy="'.$wy.'" r="3.5" fill="#22c55e" />';
        $svg .= '<circle cx="'.($padL + $plotW).'" cy="'.$wy.'" r="3.5" fill="#22c55e" />';

        // Polyline for actual Optical RX readings (blue)
        $pts = [];
        foreach ($series as $i => $p) {
            $pts[] = $xOf($i).','.$yOf((float) $p['value']);
        }
        $svg .= '<polyline fill="none" stroke="#3b82f6" stroke-width="2.5" points="'.implode(' ', $pts).'" />';

        // Data points + X axis labels
        $labelStep = max(1, (int) ceil($n / 7));
        foreach ($series as $i => $p) {
            $cx = $xOf($i);
            $cy = $yOf((float) $p['value']);
            $label = htmlspecialchars((string) $p['date'], ENT_QUOTES, 'UTF-8');
            $valTxt = number_format((float) $p['value'], 1).' dBm';
            $svg .= '<circle cx="'.$cx.'" cy="'.$cy.'" r="4" fill="#3b82f6" stroke="#1e293b" stroke-width="1.5"><title>'.$label.': '.$valTxt.'</title></circle>';
            if ($i % $labelStep === 0 || $i === $n - 1) {
                $shortDate = strlen((string) $p['date']) === 10 ? substr((string) $p['date'], 5) : (string) $p['date'];
                $svg .= '<text x="'.$cx.'" y="'.($height - 10).'" text-anchor="middle" font-size="11" fill="currentColor" opacity="0.7">'.htmlspecialchars($shortDate, ENT_QUOTES, 'UTF-8').'</text>';
            }
        }

        $svg .= '</svg>';

        return $svg;
    }

    /**
     * 1. Optical RX declining power over 7 or 30 days.
     *
     * @param array<int, int>|null $allowedLocationIds
     * @param array<int, int>|null $allowedDeviceIds
     * @return array<string, mixed>
     */
    private function analyzeOpticalRx(?array $allowedLocationIds, ?array $allowedDeviceIds, int $days): array
    {
        $items = [];
        $hasTelemetry = false;
        $seenEntities = [];

        // A. Historical multi-day trend from ops_hub_proactive_samples
        try {
            if (Schema::hasTable(self::TABLE)) {
                $sinceDate = gmdate('Y-m-d', time() - ($days * 86400));
                $q = DB::table(self::TABLE.' as ps')
                    ->join('devices as d', 'd.device_id', '=', 'ps.device_id')
                    ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                    ->where('ps.metric_type', 'optical_rx')
                    ->where('ps.sample_date', '>=', $sinceDate)
                    ->where('d.disabled', 0)->where('d.ignore', 0)
                    ->orderBy('ps.sample_date')
                    ->select([
                        'ps.device_id', 'd.hostname', 'd.location_id', 'l.location',
                        'ps.entity_key', 'ps.entity_label', 'ps.sample_date', 'ps.metric_value', 'ps.warn_threshold',
                    ]);
                $this->applyScope($q, $allowedLocationIds, $allowedDeviceIds);
                $rows = $q->limit(8000)->get();

                $grouped = [];
                foreach ($rows as $r) {
                    $hasTelemetry = true;
                    $k = ((int) $r->device_id).'|'.(string) $r->entity_key;
                    $grouped[$k]['meta'] = [
                        'device_id' => (int) $r->device_id,
                        'hostname' => (string) $r->hostname,
                        'location_id' => (int) ($r->location_id ?? 0),
                        'site' => (string) ($r->location ?? 'Unassigned'),
                        'entity_label' => (string) $r->entity_label,
                        'warn_threshold' => $r->warn_threshold !== null ? (float) $r->warn_threshold : -22.0,
                    ];
                    $grouped[$k]['series'][] = ['date' => (string) $r->sample_date, 'value' => (float) $r->metric_value];
                }

                foreach ($grouped as $k => $entry) {
                    $analysis = self::analyzeOpticalSeries($entry['series'], (float) $entry['meta']['warn_threshold']);
                    if ($analysis['severity'] === 'ok') {
                        continue;
                    }
                    $seenEntities[$k] = true;
                    $items[] = [
                        'device_id' => $entry['meta']['device_id'],
                        'hostname' => $entry['meta']['hostname'],
                        'location_id' => $entry['meta']['location_id'],
                        'site' => $entry['meta']['site'],
                        'entity' => $entry['meta']['entity_label'],
                        'severity' => $analysis['severity'],
                        'current_label' => $analysis['current_dbm'].' dBm',
                        'trend_label' => ($analysis['delta_dbm'] <= 0 ? '' : '+').$analysis['delta_dbm'].' dBm / '.$days.'d',
                        'threshold_label' => $analysis['warn_threshold'].' dBm',
                        'days_to_threshold' => $analysis['days_to_threshold'],
                        'recommendation' => $analysis['recommendation'],
                        'series' => $entry['series'],
                        'svg_chart' => self::renderOpticalTrendSvg($entry['series'], $analysis['warn_threshold']),
                    ];
                }
            }
        } catch (Throwable) {
            // Non-fatal
        }

        // B. Immediate live degradation / low headroom from LibreNMS `sensors` (`sensor_current` vs `sensor_prev` & low_warn)
        try {
            if (Schema::hasTable('sensors')) {
                $q = DB::table('sensors as s')
                    ->join('devices as d', 'd.device_id', '=', 's.device_id')
                    ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                    ->where('s.sensor_deleted', 0)
                    ->where('s.sensor_class', 'dbm')
                    ->where('d.disabled', 0)->where('d.ignore', 0)
                    ->whereNotNull('s.sensor_current')
                    ->where('s.sensor_current', '<', 0)
                    ->where('s.sensor_current', '>', -45)
                    ->select([
                        's.sensor_id', 's.device_id', 'd.hostname', 'd.location_id', 'l.location',
                        's.sensor_descr', 's.sensor_current', 's.sensor_prev', 's.sensor_limit_low_warn', 's.sensor_limit_low',
                    ]);
                $this->applyScope($q, $allowedLocationIds, $allowedDeviceIds);
                $rows = $q->limit(2000)->get();

                foreach ($rows as $r) {
                    $hasTelemetry = true;
                    $k = ((int) $r->device_id).'|sensor:'.(int) $r->sensor_id;
                    if (isset($seenEntities[$k])) {
                        continue;
                    }
                    $cur = (float) $r->sensor_current;
                    $prev = $r->sensor_prev !== null ? (float) $r->sensor_prev : $cur;
                    $warn = $r->sensor_limit_low_warn !== null ? (float) $r->sensor_limit_low_warn : ($r->sensor_limit_low !== null ? (float) $r->sensor_limit_low : -22.0);
                    $headroom = round($cur - $warn, 2);
                    $stepDrop = round($cur - $prev, 2);

                    // Flag transceivers within 3.5 dB of warning limit or dropping >= 1.5 dB from last poll
                    if ($headroom > 3.5 && $stepDrop > -1.5) {
                        continue;
                    }
                    $sev = ($headroom <= 1.0 || $stepDrop <= -3.0) ? 'critical' : 'warning';
                    $series = [
                        ['date' => 'Prev', 'value' => round($prev, 2)],
                        ['date' => 'Now', 'value' => round($cur, 2)],
                    ];
                    $items[] = [
                        'device_id' => (int) $r->device_id,
                        'hostname' => (string) $r->hostname,
                        'location_id' => (int) ($r->location_id ?? 0),
                        'site' => (string) ($r->location ?? 'Unassigned'),
                        'entity' => (string) ($r->sensor_descr ?? 'Optical RX'),
                        'severity' => $sev,
                        'current_label' => round($cur, 2).' dBm',
                        'trend_label' => $stepDrop < 0 ? "{$stepDrop} dBm drop · {$headroom} dB margin" : "{$headroom} dB margin to warn",
                        'threshold_label' => round($warn, 2).' dBm',
                        'days_to_threshold' => null,
                        'recommendation' => 'Approaching optical RX warning threshold; inspect fiber and SFP before link fails.',
                        'series' => $series,
                        'svg_chart' => self::renderOpticalTrendSvg($series, $warn),
                    ];
                }
            }
        } catch (Throwable) {
            // Non-fatal
        }

        usort($items, static fn (array $a, array $b): int => ($a['severity'] === 'critical' ? 0 : 1) <=> ($b['severity'] === 'critical' ? 0 : 1));

        return [
            'total' => count($items),
            'has_telemetry' => $hasTelemetry,
            'items' => array_slice($items, 0, 30),
        ];
    }

    /**
     * 2. CRC / interface error rate increasing.
     *
     * @param array<int, int>|null $allowedLocationIds
     * @param array<int, int>|null $allowedDeviceIds
     * @return array<string, mixed>
     */
    private function analyzeCrcErrors(?array $allowedLocationIds, ?array $allowedDeviceIds, int $days): array
    {
        try {
            $q = DB::table('ports as p')
                ->join('devices as d', 'd.device_id', '=', 'p.device_id')
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->where('d.disabled', 0)->where('d.ignore', 0)->where('p.deleted', 0)
                ->whereRaw('(COALESCE(p.ifInErrors_delta,0) + COALESCE(p.ifOutErrors_delta,0)) >= 5')
                ->selectRaw('p.port_id, p.device_id, d.hostname, d.location_id, l.location, p.ifName, p.ifAlias, (COALESCE(p.ifInErrors_delta,0) + COALESCE(p.ifOutErrors_delta,0)) as errs')
                ->orderByDesc('errs');
            $this->applyScope($q, $allowedLocationIds, $allowedDeviceIds);
            $rows = $q->limit(100)->get();

            $items = [];
            foreach ($rows as $r) {
                $errs = (int) $r->errs;
                $items[] = [
                    'device_id' => (int) $r->device_id,
                    'hostname' => (string) $r->hostname,
                    'location_id' => (int) ($r->location_id ?? 0),
                    'site' => (string) ($r->location ?? 'Unassigned'),
                    'entity' => (string) $r->ifName.($r->ifAlias ? ' ('.$r->ifAlias.')' : ''),
                    'severity' => $errs >= 100 ? 'critical' : 'warning',
                    'current_label' => "+{$errs} errors / poll",
                    'trend_label' => 'Active error accumulation',
                    'recommendation' => 'Check cabling, duplex negotiation, or SFP optics before packet loss escalates.',
                ];
            }

            return ['total' => count($items), 'has_telemetry' => true, 'items' => array_slice($items, 0, 25)];
        } catch (Throwable) {
            return ['total' => 0, 'has_telemetry' => false, 'items' => []];
        }
    }

    /**
     * 3. Interface utilization — persistent saturation (>= 75%).
     *
     * @param array<int, int>|null $allowedLocationIds
     * @param array<int, int>|null $allowedDeviceIds
     * @return array<string, mixed>
     */
    private function analyzeUtilization(?array $allowedLocationIds, ?array $allowedDeviceIds, int $days): array
    {
        try {
            $q = DB::table('ports as p')
                ->join('devices as d', 'd.device_id', '=', 'p.device_id')
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->where('d.disabled', 0)->where('d.ignore', 0)->where('p.deleted', 0)
                ->where('p.ifOperStatus', 'up')->where('p.ifSpeed', '>', 0)
                ->whereRaw('(GREATEST(COALESCE(p.ifInOctets_rate,0), COALESCE(p.ifOutOctets_rate,0)) * 8 / p.ifSpeed * 100) >= 75')
                ->selectRaw('p.port_id, p.device_id, d.hostname, d.location_id, l.location, p.ifName, p.ifAlias, ROUND(GREATEST(COALESCE(p.ifInOctets_rate,0), COALESCE(p.ifOutOctets_rate,0)) * 8 / p.ifSpeed * 100, 1) as util_pct')
                ->orderByDesc('util_pct');
            $this->applyScope($q, $allowedLocationIds, $allowedDeviceIds);
            $rows = $q->limit(100)->get();

            $items = [];
            foreach ($rows as $r) {
                $u = (float) $r->util_pct;
                $items[] = [
                    'device_id' => (int) $r->device_id,
                    'hostname' => (string) $r->hostname,
                    'location_id' => (int) ($r->location_id ?? 0),
                    'site' => (string) ($r->location ?? 'Unassigned'),
                    'entity' => (string) $r->ifName.($r->ifAlias ? ' ('.$r->ifAlias.')' : ''),
                    'severity' => $u >= 90.0 ? 'critical' : 'warning',
                    'current_label' => "{$u}% utilized",
                    'trend_label' => 'Approaching saturation',
                    'recommendation' => 'Review top talkers (Akvorado) and evaluate uplink / LAG capacity upgrade.',
                ];
            }

            return ['total' => count($items), 'has_telemetry' => true, 'items' => array_slice($items, 0, 25)];
        } catch (Throwable) {
            return ['total' => 0, 'has_telemetry' => false, 'items' => []];
        }
    }

    /**
     * 4. PoE remaining power budget (< 25% remaining headroom).
     *
     * @param array<int, int>|null $allowedLocationIds
     * @param array<int, int>|null $allowedDeviceIds
     * @return array<string, mixed>
     */
    private function analyzePoeBudget(?array $allowedLocationIds, ?array $allowedDeviceIds): array
    {
        try {
            if (! Schema::hasTable('sensors')) {
                return ['total' => 0, 'has_telemetry' => false, 'items' => []];
            }

            $q = DB::table('sensors as s')
                ->join('devices as d', 'd.device_id', '=', 's.device_id')
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->where('s.sensor_deleted', 0)
                ->where('s.sensor_class', 'power')
                ->where('d.disabled', 0)->where('d.ignore', 0)
                ->where(function ($w): void {
                    $w->where('s.sensor_descr', 'like', '%PoE%')
                        ->orWhere('s.sensor_descr', 'like', '%POE%')
                        ->orWhere('s.sensor_type', 'like', '%poe%');
                })
                ->whereNotNull('s.sensor_current')
                ->whereNotNull('s.sensor_limit')
                ->where('s.sensor_limit', '>', 0)
                ->select(['s.device_id', 'd.hostname', 'd.location_id', 'l.location', 's.sensor_descr', 's.sensor_current', 's.sensor_limit']);
            $this->applyScope($q, $allowedLocationIds, $allowedDeviceIds);
            $rows = $q->limit(1000)->get();

            $items = [];
            foreach ($rows as $r) {
                $cur = (float) $r->sensor_current;
                $lim = (float) $r->sensor_limit;
                $pct = $lim > 0 ? round(($cur / $lim) * 100, 1) : 0.0;
                $rem = round(max(0.0, $lim - $cur), 1);
                if ($pct < 75.0) {
                    continue;
                }
                $items[] = [
                    'device_id' => (int) $r->device_id,
                    'hostname' => (string) $r->hostname,
                    'location_id' => (int) ($r->location_id ?? 0),
                    'site' => (string) ($r->location ?? 'Unassigned'),
                    'entity' => (string) ($r->sensor_descr ?? 'PoE Budget'),
                    'severity' => $pct >= 90.0 ? 'critical' : 'warning',
                    'current_label' => "{$pct}% used ({$rem}W remaining)",
                    'trend_label' => round($cur, 1)."W / ".round($lim, 1)."W budget",
                    'recommendation' => 'Audit PoE endpoints or add secondary PSU before new APs/cameras fail to power up.',
                ];
            }

            return ['total' => count($items), 'has_telemetry' => ! $rows->isEmpty(), 'items' => array_slice($items, 0, 25)];
        } catch (Throwable) {
            return ['total' => 0, 'has_telemetry' => false, 'items' => []];
        }
    }

    /**
     * 5. Temperature — significant sustained increase or tight warning headroom.
     *
     * @param array<int, int>|null $allowedLocationIds
     * @param array<int, int>|null $allowedDeviceIds
     * @return array<string, mixed>
     */
    private function analyzeTemperature(?array $allowedLocationIds, ?array $allowedDeviceIds, int $days): array
    {
        try {
            if (! Schema::hasTable('sensors')) {
                return ['total' => 0, 'has_telemetry' => false, 'items' => []];
            }

            $q = DB::table('sensors as s')
                ->join('devices as d', 'd.device_id', '=', 's.device_id')
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->where('s.sensor_deleted', 0)
                ->where('s.sensor_class', 'temperature')
                ->where('d.disabled', 0)->where('d.ignore', 0)
                ->whereNotNull('s.sensor_current')
                ->where('s.sensor_current', '>', 0)
                ->select(['s.sensor_id', 's.device_id', 'd.hostname', 'd.location_id', 'l.location', 's.sensor_descr', 's.sensor_current', 's.sensor_prev', 's.sensor_limit_warn', 's.sensor_limit']);
            $this->applyScope($q, $allowedLocationIds, $allowedDeviceIds);
            $rows = $q->limit(2000)->get();

            $baselines = $this->loadMetricBaselines('temperature', $days);
            $items = [];
            foreach ($rows as $r) {
                $cur = (float) $r->sensor_current;
                $warn = $r->sensor_limit_warn !== null ? (float) $r->sensor_limit_warn : ($r->sensor_limit !== null ? (float) $r->sensor_limit : 65.0);
                $k = ((int) $r->device_id).'|sensor:'.(int) $r->sensor_id;
                $base = $baselines[$k] ?? ($r->sensor_prev !== null ? (float) $r->sensor_prev : $cur);
                $rise = round($cur - $base, 1);
                $headroom = round($warn - $cur, 1);

                if ($rise < 5.0 && $headroom > 8.0) {
                    continue;
                }
                $items[] = [
                    'device_id' => (int) $r->device_id,
                    'hostname' => (string) $r->hostname,
                    'location_id' => (int) ($r->location_id ?? 0),
                    'site' => (string) ($r->location ?? 'Unassigned'),
                    'entity' => (string) ($r->sensor_descr ?? 'Temperature'),
                    'severity' => ($headroom <= 3.0 || $rise >= 10.0) ? 'critical' : 'warning',
                    'current_label' => round($cur, 1).'°C',
                    'trend_label' => ($rise >= 0 ? '+' : '').$rise.'°C vs baseline · '.$headroom.'°C to warn',
                    'recommendation' => 'Check closet HVAC, airflow, and switch fan trays.',
                ];
            }

            return ['total' => count($items), 'has_telemetry' => ! $rows->isEmpty(), 'items' => array_slice($items, 0, 25)];
        } catch (Throwable) {
            return ['total' => 0, 'has_telemetry' => false, 'items' => []];
        }
    }

    /**
     * 6. CPU — abnormal utilization compared with baseline.
     *
     * @param array<int, int>|null $allowedLocationIds
     * @param array<int, int>|null $allowedDeviceIds
     * @return array<string, mixed>
     */
    private function analyzeCpuBaseline(?array $allowedLocationIds, ?array $allowedDeviceIds, int $days): array
    {
        try {
            if (! Schema::hasTable('processors')) {
                return ['total' => 0, 'has_telemetry' => false, 'items' => []];
            }

            $q = DB::table('processors as pr')
                ->join('devices as d', 'd.device_id', '=', 'pr.device_id')
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->where('d.disabled', 0)->where('d.ignore', 0)
                ->groupBy('pr.device_id', 'd.hostname', 'd.location_id', 'l.location')
                ->selectRaw('pr.device_id, d.hostname, d.location_id, l.location, MAX(pr.processor_usage) as max_cpu, MAX(COALESCE(pr.processor_perc_warn, 75)) as warn_cpu');
            $this->applyScope($q, $allowedLocationIds, $allowedDeviceIds);
            $rows = $q->limit(2000)->get();

            $baselines = $this->loadMetricBaselines('cpu', $days);
            $items = [];
            foreach ($rows as $r) {
                $cur = (float) $r->max_cpu;
                $warn = (float) $r->warn_cpu;
                $k = ((int) $r->device_id).'|cpu:max';
                $base = $baselines[$k] ?? null;
                $delta = $base !== null ? round($cur - $base, 1) : 0.0;

                $abnormal = ($cur >= $warn) || ($base !== null && $cur >= 50.0 && $delta >= 20.0);
                if (! $abnormal) {
                    continue;
                }
                $items[] = [
                    'device_id' => (int) $r->device_id,
                    'hostname' => (string) $r->hostname,
                    'location_id' => (int) ($r->location_id ?? 0),
                    'site' => (string) ($r->location ?? 'Unassigned'),
                    'entity' => 'Control-plane CPU',
                    'severity' => $cur >= 85.0 ? 'critical' : 'warning',
                    'current_label' => round($cur, 1).'%',
                    'trend_label' => $base !== null ? "+{$delta}% vs {$days}d baseline (".round($base, 1).'%)' : "Above {$warn}% warning threshold",
                    'recommendation' => 'Check control-plane traffic, STP/ARP storms, or SNMP polling load.',
                ];
            }

            return ['total' => count($items), 'has_telemetry' => ! $rows->isEmpty(), 'items' => array_slice($items, 0, 25)];
        } catch (Throwable) {
            return ['total' => 0, 'has_telemetry' => false, 'items' => []];
        }
    }

    /**
     * 7. MAC addresses — unexpected endpoint movement across distinct ports on a switch.
     *
     * @param array<int, int>|null $allowedLocationIds
     * @param array<int, int>|null $allowedDeviceIds
     * @return array<string, mixed>
     */
    private function analyzeMacMovement(?array $allowedLocationIds, ?array $allowedDeviceIds): array
    {
        try {
            if (! Schema::hasTable('ports_fdb')) {
                return ['total' => 0, 'has_telemetry' => false, 'items' => []];
            }

            $q = DB::table('ports_fdb as f')
                ->join('devices as d', 'd.device_id', '=', 'f.device_id')
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->where('d.disabled', 0)->where('d.ignore', 0)
                ->groupBy('f.device_id', 'd.hostname', 'd.location_id', 'l.location', 'f.mac_address')
                ->havingRaw('COUNT(DISTINCT f.port_id) >= 3')
                ->selectRaw('f.device_id, d.hostname, d.location_id, l.location, f.mac_address, COUNT(DISTINCT f.port_id) as port_cnt')
                ->orderByDesc('port_cnt');
            $this->applyScope($q, $allowedLocationIds, $allowedDeviceIds);
            $rows = $q->limit(40)->get();

            $items = [];
            foreach ($rows as $r) {
                $cnt = (int) $r->port_cnt;
                $items[] = [
                    'device_id' => (int) $r->device_id,
                    'hostname' => (string) $r->hostname,
                    'location_id' => (int) ($r->location_id ?? 0),
                    'site' => (string) ($r->location ?? 'Unassigned'),
                    'entity' => 'MAC '.(string) $r->mac_address,
                    'severity' => $cnt >= 5 ? 'critical' : 'warning',
                    'current_label' => "{$cnt} ports on switch",
                    'trend_label' => 'Potential L2 loop or MAC flap',
                    'recommendation' => 'Trace MAC in Endpoint Finder and verify STP / downstream unmanaged switches.',
                ];
            }

            return ['total' => count($items), 'has_telemetry' => true, 'items' => array_slice($items, 0, 25)];
        } catch (Throwable) {
            return ['total' => 0, 'has_telemetry' => false, 'items' => []];
        }
    }

    /**
     * 8. STP — increasing topology changes.
     *
     * @param array<int, int>|null $allowedLocationIds
     * @param array<int, int>|null $allowedDeviceIds
     * @return array<string, mixed>
     */
    private function analyzeStpChanges(?array $allowedLocationIds, ?array $allowedDeviceIds, int $days): array
    {
        try {
            if (! Schema::hasTable('stp')) {
                return ['total' => 0, 'has_telemetry' => false, 'items' => []];
            }

            $q = DB::table('stp as stp')
                ->join('devices as d', 'd.device_id', '=', 'stp.device_id')
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->where('d.disabled', 0)->where('d.ignore', 0)
                ->where('stp.topChanges', '>', 0)
                ->select(['stp.device_id', 'd.hostname', 'd.location_id', 'l.location', 'stp.topChanges', 'stp.timeSinceTopologyChange'])
                ->orderByDesc('stp.topChanges');
            $this->applyScope($q, $allowedLocationIds, $allowedDeviceIds);
            $rows = $q->limit(200)->get();

            $baselines = $this->loadMetricBaselines('stp_changes', $days);
            $items = [];
            foreach ($rows as $r) {
                $tcns = (int) $r->topChanges;
                $k = ((int) $r->device_id).'|stp:root';
                $base = isset($baselines[$k]) ? (int) round($baselines[$k]) : null;
                $delta = $base !== null ? max(0, $tcns - $base) : 0;

                if ($delta < 5 && $tcns < 50) {
                    continue;
                }
                $items[] = [
                    'device_id' => (int) $r->device_id,
                    'hostname' => (string) $r->hostname,
                    'location_id' => (int) ($r->location_id ?? 0),
                    'site' => (string) ($r->location ?? 'Unassigned'),
                    'entity' => 'STP Bridge',
                    'severity' => ($delta >= 20 || $tcns >= 250) ? 'critical' : 'warning',
                    'current_label' => "{$tcns} total TCNs",
                    'trend_label' => $base !== null ? "+{$delta} TCNs over {$days}d" : 'Last change: '.(string) ($r->timeSinceTopologyChange ?? 'recent'),
                    'recommendation' => 'Enable PortFast/EdgePort & BPDU Guard on access ports to stop TCN floods.',
                ];
            }

            return ['total' => count($items), 'has_telemetry' => ! $rows->isEmpty(), 'items' => array_slice($items, 0, 25)];
        } catch (Throwable) {
            return ['total' => 0, 'has_telemetry' => false, 'items' => []];
        }
    }

    /**
     * 9. NAC — rising 802.1X authentication failure rate.
     *
     * @param array<int, int>|null $allowedLocationIds
     * @param array<int, int>|null $allowedDeviceIds
     * @return array<string, mixed>
     */
    private function analyzeNacFailures(?array $allowedLocationIds, ?array $allowedDeviceIds, int $days): array
    {
        try {
            if (! Schema::hasTable('ports_nac')) {
                return ['total' => 0, 'has_telemetry' => false, 'items' => []];
            }

            $q = DB::table('ports_nac as n')
                ->join('devices as d', 'd.device_id', '=', 'n.device_id')
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->where('d.disabled', 0)->where('d.ignore', 0)
                ->groupBy('n.device_id', 'd.hostname', 'd.location_id', 'l.location')
                ->selectRaw("n.device_id, d.hostname, d.location_id, l.location, COUNT(*) as total_cnt, SUM(CASE WHEN LOWER(COALESCE(n.authz_status,'')) LIKE '%unauth%' OR LOWER(COALESCE(n.authc_status,'')) LIKE '%fail%' OR LOWER(COALESCE(n.authc_status,'')) LIKE '%reject%' THEN 1 ELSE 0 END) as fail_cnt");
            $this->applyScope($q, $allowedLocationIds, $allowedDeviceIds);
            $rows = $q->limit(300)->get();

            $baselines = $this->loadMetricBaselines('nac_failures', $days);
            $items = [];
            foreach ($rows as $r) {
                $fails = (int) $r->fail_cnt;
                $tot = max(1, (int) $r->total_cnt);
                if ($fails === 0) {
                    continue;
                }
                $rate = round(($fails / $tot) * 100, 1);
                $k = ((int) $r->device_id).'|nac:fails';
                $base = isset($baselines[$k]) ? (int) round($baselines[$k]) : null;
                $delta = $base !== null ? ($fails - $base) : 0;

                if ($fails < 3 && $rate < 15.0 && $delta < 2) {
                    continue;
                }
                $items[] = [
                    'device_id' => (int) $r->device_id,
                    'hostname' => (string) $r->hostname,
                    'location_id' => (int) ($r->location_id ?? 0),
                    'site' => (string) ($r->location ?? 'Unassigned'),
                    'entity' => '802.1X / MAB Ports',
                    'severity' => ($rate >= 30.0 || $fails >= 10) ? 'critical' : 'warning',
                    'current_label' => "{$fails} / {$tot} failing ({$rate}%)",
                    'trend_label' => $base !== null ? ($delta >= 0 ? "+{$delta}" : (string) $delta)." vs {$days}d baseline" : 'Elevated auth failure ratio',
                    'recommendation' => 'Check RADIUS server reachability, shared secrets, or expiring device certificates.',
                ];
            }

            return ['total' => count($items), 'has_telemetry' => ! $rows->isEmpty(), 'items' => array_slice($items, 0, 25)];
        } catch (Throwable) {
            return ['total' => 0, 'has_telemetry' => false, 'items' => []];
        }
    }

    /**
     * 10. Switch uptime — unexpected recurring reboots in eventlog.
     *
     * @param array<int, int>|null $allowedLocationIds
     * @param array<int, int>|null $allowedDeviceIds
     * @return array<string, mixed>
     */
    private function analyzeRecurringReboots(?array $allowedLocationIds, ?array $allowedDeviceIds, int $days): array
    {
        try {
            if (! Schema::hasTable('eventlog')) {
                return ['total' => 0, 'has_telemetry' => false, 'items' => []];
            }

            $sinceSql = gmdate('Y-m-d H:i:s', time() - (max(7, $days) * 86400));
            $q = DB::table('eventlog as e')
                ->join('devices as d', 'd.device_id', '=', 'e.device_id')
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->where('d.disabled', 0)->where('d.ignore', 0)
                ->where('e.datetime', '>=', $sinceSql)
                ->where(function ($w): void {
                    $w->where('e.type', 'reboot')
                        ->orWhere('e.message', 'like', '%Device rebooted%')
                        ->orWhere('e.message', 'like', '%rebooted after%');
                })
                ->groupBy('e.device_id', 'd.hostname', 'd.location_id', 'l.location')
                ->havingRaw('COUNT(*) >= 2')
                ->selectRaw('e.device_id, d.hostname, d.location_id, l.location, COUNT(*) as reboots, MAX(e.datetime) as last_reboot')
                ->orderByDesc('reboots');
            $this->applyScope($q, $allowedLocationIds, $allowedDeviceIds);
            $rows = $q->limit(40)->get();

            $items = [];
            foreach ($rows as $r) {
                $cnt = (int) $r->reboots;
                $items[] = [
                    'device_id' => (int) $r->device_id,
                    'hostname' => (string) $r->hostname,
                    'location_id' => (int) ($r->location_id ?? 0),
                    'site' => (string) ($r->location ?? 'Unassigned'),
                    'entity' => 'Device Uptime',
                    'severity' => $cnt >= 3 ? 'critical' : 'warning',
                    'current_label' => "{$cnt} reboots in {$days}d",
                    'trend_label' => 'Last reboot: '.(string) $r->last_reboot,
                    'recommendation' => 'Inspect crashinfo/power feed/UPS health; recurring reboots signal failing hardware or power.',
                ];
            }

            return ['total' => count($items), 'has_telemetry' => true, 'items' => array_slice($items, 0, 25)];
        } catch (Throwable) {
            return ['total' => 0, 'has_telemetry' => false, 'items' => []];
        }
    }

    /**
     * Load earliest stored baseline values per entity within the lookback window.
     *
     * @return array<string, float>
     */
    private function loadMetricBaselines(string $metricType, int $days): array
    {
        try {
            if (! Schema::hasTable(self::TABLE)) {
                return [];
            }
            $sinceDate = gmdate('Y-m-d', time() - ($days * 86400));
            $today = gmdate('Y-m-d');
            $rows = DB::table(self::TABLE)
                ->where('metric_type', $metricType)
                ->where('sample_date', '>=', $sinceDate)
                ->where('sample_date', '<', $today)
                ->groupBy('device_id', 'entity_key')
                ->selectRaw('device_id, entity_key, AVG(metric_value) as avg_val')
                ->get();

            $map = [];
            foreach ($rows as $r) {
                $map[((int) $r->device_id).'|'.(string) $r->entity_key] = (float) $r->avg_val;
            }

            return $map;
        } catch (Throwable) {
            return [];
        }
    }

    private function countStoredSampleDays(int $days): int
    {
        try {
            if (! Schema::hasTable(self::TABLE)) {
                return 0;
            }
            $sinceDate = gmdate('Y-m-d', time() - ($days * 86400));

            return (int) DB::table(self::TABLE)->where('sample_date', '>=', $sinceDate)->distinct('sample_date')->count('sample_date');
        } catch (Throwable) {
            return 0;
        }
    }

    /** @return array<string, mixed> */
    private function emptyPayload(int $days): array
    {
        return [
            'generated_at' => gmdate('c'),
            'window_days' => $days,
            'sample_days_collected' => 0,
            'total_findings' => 0,
            'critical_findings' => 0,
            'modules' => [],
            'featured_optical' => null,
            'findings' => [],
        ];
    }

    /**
     * @param \Illuminate\Database\Query\Builder $q
     * @param array<int, int>|null $allowedLocationIds
     * @param array<int, int>|null $allowedDeviceIds
     */
    private function applyScope(object $q, ?array $allowedLocationIds, ?array $allowedDeviceIds): void
    {
        if ($allowedLocationIds !== null) {
            $q->whereIn('d.location_id', $allowedLocationIds === [] ? [-1] : $allowedLocationIds);
        }
        if ($allowedDeviceIds !== null) {
            $q->whereIn('d.device_id', $allowedDeviceIds === [] ? [-1] : $allowedDeviceIds);
        }
    }
}

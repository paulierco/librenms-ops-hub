<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * 8. Production Performance Telemetry & Scheduler Self-Monitoring.
 *
 * Records operational query/page durations against production engineering SLO targets:
 *  - overview_load          <=   500 ms  (Cached Overview load)
 *  - site_directory         <=  1000 ms  (Site directory load)
 *  - site_360_initial       <=  1000 ms  (Site 360° initial view)
 *  - endpoint_search        <=  2000 ms  (Endpoint search)
 *  - topology_load          <=  2000 ms  (Topology load)
 *  - site_snapshot_refresh  <= 60000 ms  (Full site snapshot refresh)
 *  - integration_refresh    <= 15000 ms  (Background concurrent integration probe refresh)
 *  - lan_health_compute     <=  3000 ms  (Background/cached LAN health aggregation)
 *
 * Also monitors the Ops Hub scheduler itself (`ops-hub:refresh-sites`, `ops-hub:refresh-health`,
 * `ops-hub:prune-history`, `ops-hub:sync-custom-maps`) so missed or delayed cron runs alert immediately.
 */
final class PerformanceMonitorService
{
    public const TABLE = 'ops_hub_query_metrics';

    /** @var array<string, array{label:string, target_ms:int, mode:string}> */
    public const TARGETS = [
        'overview_load' => ['label' => 'Cached Overview load', 'target_ms' => 500, 'mode' => 'frontend'],
        'site_directory' => ['label' => 'Site directory load', 'target_ms' => 1000, 'mode' => 'frontend'],
        'site_360_initial' => ['label' => 'Site 360° initial view', 'target_ms' => 1000, 'mode' => 'frontend'],
        'endpoint_search' => ['label' => 'Endpoint search', 'target_ms' => 2000, 'mode' => 'frontend'],
        'topology_load' => ['label' => 'Topology load', 'target_ms' => 2000, 'mode' => 'frontend'],
        'lan_health_compute' => ['label' => 'LAN health computation', 'target_ms' => 3000, 'mode' => 'background'],
        'integration_refresh' => ['label' => 'Integration health refresh', 'target_ms' => 15000, 'mode' => 'background'],
        'site_snapshot_refresh' => ['label' => 'Full site snapshot refresh', 'target_ms' => 60000, 'mode' => 'background'],
    ];

    /**
     * Record an operation's measured duration (non-blocking, non-fatal).
     */
    public static function record(string $operationKey, int $durationMs, string $context = ''): void
    {
        $ms = max(0, $durationMs);
        $target = (int) (self::TARGETS[$operationKey]['target_ms'] ?? 2000);
        $exceeded = $ms > $target;
        $now = gmdate('Y-m-d H:i:s');

        // Always update lightweight cache ring for fast read even before migrations run
        try {
            if (class_exists(Cache::class)) {
                $ringKey = 'ops_hub:perf_ring:'.$operationKey;
                $ring = Cache::get($ringKey);
                $ring = is_array($ring) ? $ring : [];
                $ring[] = ['ms' => $ms, 'at' => $now, 'ctx' => mb_substr($context, 0, 120)];
                if (count($ring) > 40) {
                    $ring = array_slice($ring, -40);
                }
                Cache::put($ringKey, $ring, 86400);
            }
        } catch (Throwable) {
            // Non-fatal
        }

        try {
            if (class_exists(Schema::class) && Schema::hasTable(self::TABLE)) {
                DB::table(self::TABLE)->insert([
                    'operation_key' => mb_substr($operationKey, 0, 64),
                    'duration_ms' => $ms,
                    'target_ms' => $target,
                    'exceeded_slo' => $exceeded,
                    'context' => $context !== '' ? mb_substr($context, 0, 160) : null,
                    'recorded_at' => $now,
                ]);
            }
        } catch (Throwable) {
            // Non-fatal
        }
    }

    /**
     * Summarize last 24h query durations (p50, p95, max, SLO compliance) per operation.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getPerformanceSummary(int $hours = 24): array
    {
        $samplesByOp = [];
        $since = gmdate('Y-m-d H:i:s', time() - max(1, $hours) * 3600);

        try {
            if (class_exists(Schema::class) && Schema::hasTable(self::TABLE)) {
                $rows = DB::table(self::TABLE)
                    ->where('recorded_at', '>=', $since)
                    ->orderByDesc('id')
                    ->limit(2000)
                    ->get(['operation_key', 'duration_ms', 'recorded_at']);
                foreach ($rows as $r) {
                    $samplesByOp[(string) $r->operation_key][] = [
                        'ms' => (int) $r->duration_ms,
                        'at' => (string) $r->recorded_at,
                    ];
                }
            }
        } catch (Throwable) {
            // Fallback to cache ring below
        }

        $out = [];
        foreach (self::TARGETS as $key => $meta) {
            $samples = $samplesByOp[$key] ?? [];
            if ($samples === [] && class_exists(Cache::class)) {
                try {
                    $ring = Cache::get('ops_hub:perf_ring:'.$key);
                    if (is_array($ring)) {
                        $samples = array_reverse($ring);
                    }
                } catch (Throwable) {
                    // Ignore
                }
            }

            $out[] = self::summarizeOperation($key, $meta, $samples);
        }

        return $out;
    }

    /**
     * Pure percentile & SLO summary calculator (unit-testable).
     *
     * @param array{label:string, target_ms:int, mode:string} $meta
     * @param array<int, array{ms:int, at?:string}> $samples
     * @return array<string, mixed>
     */
    public static function summarizeOperation(string $key, array $meta, array $samples): array
    {
        $target = (int) $meta['target_ms'];
        if ($samples === []) {
            return [
                'key' => $key,
                'label' => $meta['label'],
                'mode' => $meta['mode'],
                'target_ms' => $target,
                'sample_count' => 0,
                'last_ms' => null,
                'p50_ms' => null,
                'p95_ms' => null,
                'max_ms' => null,
                'slo_pass_pct' => null,
                'status' => 'no_data',
            ];
        }

        $lastMs = (int) $samples[0]['ms'];
        $vals = array_map(static fn (array $s): int => (int) $s['ms'], $samples);
        sort($vals);
        $n = count($vals);
        $p50 = $vals[max(0, min($n - 1, (int) ceil($n * 0.50) - 1))];
        $p95 = $vals[max(0, min($n - 1, (int) ceil($n * 0.95) - 1))];
        $max = $vals[$n - 1];
        $within = count(array_filter($vals, static fn (int $v): bool => $v <= $target));
        $passPct = round(($within / $n) * 100, 1);

        $status = $p95 <= $target ? 'ok' : ($p50 <= $target ? 'degraded' : 'breached');

        return [
            'key' => $key,
            'label' => $meta['label'],
            'mode' => $meta['mode'],
            'target_ms' => $target,
            'sample_count' => $n,
            'last_ms' => $lastMs,
            'p50_ms' => $p50,
            'p95_ms' => $p95,
            'max_ms' => $max,
            'slo_pass_pct' => $passPct,
            'status' => $status,
        ];
    }

    /**
     * Monitor the Ops Hub scheduler itself against expected cron cadence (unit-testable).
     *
     * @param array<string, array<string, mixed>> $heartbeats
     * @param array<string, mixed> $settings
     * @return array{status:'healthy'|'degraded'|'missed'|'disabled', jobs:array<int, array<string, mixed>>, missed_count:int, delayed_count:int}
     */
    public static function evaluateSchedulerHealth(array $heartbeats, array $settings = [], ?int $now = null): array
    {
        $nowTs = $now ?? time();
        $enabled = ! array_key_exists('schedule_enabled', $settings) || ! empty($settings['schedule_enabled']);
        $intervalMin = max(1, min(60, (int) ($settings['schedule_interval_minutes'] ?? 5)));
        $syncMaps = ! empty($settings['auto_sync_custom_maps']);

        $expectedJobs = [
            'ops-hub:refresh-sites' => ['label' => 'Site snapshot & proactive refresh', 'expected_sec' => $intervalMin * 60, 'required' => $enabled],
            'ops-hub:refresh-health' => ['label' => 'Concurrent integration health probe', 'expected_sec' => $intervalMin * 60, 'required' => $enabled],
            'ops-hub:prune-history' => ['label' => 'Hourly/daily rollup & deterministic cleanup', 'expected_sec' => 86400, 'required' => $enabled],
            'ops-hub:sync-custom-maps' => ['label' => 'Daily Custom Map LLDP sync', 'expected_sec' => 86400, 'required' => $enabled && $syncMaps],
        ];

        $jobs = [];
        $missed = 0;
        $delayed = 0;

        foreach ($expectedJobs as $jobKey => $spec) {
            $hb = $heartbeats[$jobKey] ?? null;
            $lastRun = is_array($hb) ? (string) ($hb['last_run_at'] ?? '') : '';
            $lastStatus = is_array($hb) ? (string) ($hb['status'] ?? 'unknown') : 'never';
            $message = is_array($hb) ? (string) ($hb['message'] ?? '') : '';
            $ageSec = $lastRun !== '' && strtotime($lastRun) !== false ? max(0, $nowTs - (int) strtotime($lastRun)) : null;

            $expected = (int) $spec['expected_sec'];
            $state = 'ok';
            if (! $spec['required']) {
                $state = 'disabled';
            } elseif ($ageSec === null) {
                $state = 'missed';
                $missed++;
            } elseif ($lastStatus === 'error') {
                $state = 'error';
                $missed++;
            } elseif ($ageSec > max(900, $expected * 3)) {
                $state = 'missed';
                $missed++;
            } elseif ($ageSec > max(360, (int) round($expected * 1.5))) {
                $state = 'delayed';
                $delayed++;
            }

            $jobs[] = [
                'job' => $jobKey,
                'label' => $spec['label'],
                'expected_interval_human' => $expected >= 3600 ? ((int) round($expected / 3600)).'h' : ((int) round($expected / 60)).'m',
                'last_run_at' => $lastRun !== '' ? $lastRun : null,
                'age_seconds' => $ageSec,
                'last_status' => $lastStatus,
                'health' => $state,
                'message' => $message,
            ];
        }

        $overall = ! $enabled ? 'disabled' : ($missed > 0 ? 'missed' : ($delayed > 0 ? 'degraded' : 'healthy'));

        return [
            'status' => $overall,
            'jobs' => $jobs,
            'missed_count' => $missed,
            'delayed_count' => $delayed,
        ];
    }
}

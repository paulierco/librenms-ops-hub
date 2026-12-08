<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Dual-mode enterprise snapshot store:
 *  - Uses MySQL/MariaDB tables (`ops_hub_site_snapshots`, `ops_hub_integration_health`) + Redis cache when migrated
 *  - Automatically falls back to atomic `flock()`-protected JSON files in `storage/app/librenms-ops-hub/`
 *    so the plugin works out-of-the-box before running migrations.
 */
final class SnapshotStore
{
    private const CACHE_PREFIX = 'ops_hub:';

    public function storageDriver(): string
    {
        $configured = (string) (SettingsStore::all()['storage_driver'] ?? 'auto');
        if ($configured === 'file') {
            return 'file';
        }

        if ($this->hasDatabaseTables()) {
            return 'database';
        }

        return 'file';
    }

    public function hasDatabaseTables(): bool
    {
        try {
            return class_exists(Schema::class)
                && Schema::hasTable('ops_hub_site_snapshots')
                && Schema::hasTable('ops_hub_integration_health');
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Save or update a site snapshot.
     *
     * @param array<string, mixed> $snapshot
     */
    public function putSiteSnapshot(int $locationId, array $snapshot): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $snapshot['refreshed_at'] = $snapshot['refreshed_at'] ?? gmdate('c');

        if ($this->storageDriver() === 'database') {
            try {
                DB::table('ops_hub_site_snapshots')->updateOrInsert(
                    ['location_id' => $locationId],
                    [
                        'location_name' => (string) ($snapshot['location_name'] ?? 'Site #'.$locationId),
                        'health_score' => isset($snapshot['health_score']) && is_numeric($snapshot['health_score']) ? (int) $snapshot['health_score'] : 0,
                        'status' => (string) ($snapshot['status'] ?? 'healthy'),
                        'devices_total' => (int) ($snapshot['devices_total'] ?? 0),
                        'devices_online' => (int) ($snapshot['devices_online'] ?? 0),
                        'devices_down' => (int) ($snapshot['devices_down'] ?? 0),
                        'alerts_active' => (int) ($snapshot['alerts_active'] ?? 0),
                        'alerts_critical' => (int) ($snapshot['alerts_critical'] ?? 0),
                        'wan_total' => (int) ($snapshot['wan_total'] ?? 0),
                        'wan_degraded' => (int) ($snapshot['wan_degraded'] ?? 0),
                        'documentation_pct' => $snapshot['documentation_pct'] ?? null,
                        'compliance_pct' => $snapshot['compliance_pct'] ?? null,
                        'recent_changes_24h' => (int) ($snapshot['recent_changes_24h'] ?? 0),
                        'payload_json' => json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}',
                        'ai_summary' => $snapshot['ai_summary'] ?? null,
                        'ai_summary_at' => ! empty($snapshot['ai_summary_at']) ? gmdate('Y-m-d H:i:s', strtotime((string) $snapshot['ai_summary_at'])) : null,
                        'refreshed_at' => $now,
                        'updated_at' => $now,
                        'created_at' => $now,
                    ]
                );
            } catch (Throwable) {
                $this->putSiteSnapshotFile($locationId, $snapshot);
            }
        } else {
            $this->putSiteSnapshotFile($locationId, $snapshot);
        }

        $ttl = max(60, (int) (SettingsStore::all()['site_snapshot_ttl'] ?? 600));
        $this->cachePut('site:'.$locationId, $snapshot, $ttl);
    }

    /**
     * Batch upsert site snapshots (chunked 200/query — 3 SQL statements for 600 sites).
     *
     * @param array<int, array<string, mixed>> $snapshots
     */
    public function putSiteSnapshotsBatch(array $snapshots): int
    {
        if ($snapshots === []) {
            return 0;
        }

        $now = gmdate('Y-m-d H:i:s');
        $isoNow = gmdate('c');
        $ttl = max(60, (int) (SettingsStore::all()['site_snapshot_ttl'] ?? 600));
        $dbRows = [];
        $count = 0;

        foreach ($snapshots as $snapshot) {
            $locId = (int) ($snapshot['location_id'] ?? 0);
            if ($locId <= 0) {
                continue;
            }
            $snapshot['refreshed_at'] = $snapshot['refreshed_at'] ?? $isoNow;
            $dbRows[] = [
                'location_id' => $locId,
                'location_name' => (string) ($snapshot['location_name'] ?? 'Site #'.$locId),
                'health_score' => isset($snapshot['health_score']) && is_numeric($snapshot['health_score']) ? (int) $snapshot['health_score'] : 0,
                'status' => (string) ($snapshot['status'] ?? 'healthy'),
                'devices_total' => (int) ($snapshot['devices_total'] ?? 0),
                'devices_online' => (int) ($snapshot['devices_online'] ?? 0),
                'devices_down' => (int) ($snapshot['devices_down'] ?? 0),
                'alerts_active' => (int) ($snapshot['alerts_active'] ?? 0),
                'alerts_critical' => (int) ($snapshot['alerts_critical'] ?? 0),
                'wan_total' => (int) ($snapshot['wan_total'] ?? 0),
                'wan_degraded' => (int) ($snapshot['wan_degraded'] ?? 0),
                'documentation_pct' => $snapshot['documentation_pct'] ?? null,
                'compliance_pct' => $snapshot['compliance_pct'] ?? null,
                'recent_changes_24h' => (int) ($snapshot['recent_changes_24h'] ?? 0),
                'payload_json' => json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}',
                'ai_summary' => $snapshot['ai_summary'] ?? null,
                'ai_summary_at' => ! empty($snapshot['ai_summary_at']) ? gmdate('Y-m-d H:i:s', strtotime((string) $snapshot['ai_summary_at'])) : null,
                'refreshed_at' => $now,
                'updated_at' => $now,
                'created_at' => $now,
            ];
            $this->cachePut('site:'.$locId, $snapshot, $ttl);
            $count++;
        }

        if ($this->storageDriver() === 'database') {
            try {
                foreach (array_chunk($dbRows, 200) as $chunk) {
                    DB::table('ops_hub_site_snapshots')->upsert(
                        $chunk,
                        ['location_id'],
                        [
                            'location_name', 'health_score', 'status', 'devices_total', 'devices_online',
                            'devices_down', 'alerts_active', 'alerts_critical', 'wan_total', 'wan_degraded',
                            'documentation_pct', 'compliance_pct', 'recent_changes_24h', 'payload_json',
                            'ai_summary', 'ai_summary_at', 'refreshed_at', 'updated_at',
                        ]
                    );
                }

                return $count;
            } catch (Throwable) {
                // Fallback to per-site file persistence
            }
        }

        foreach ($snapshots as $snapshot) {
            $locId = (int) ($snapshot['location_id'] ?? 0);
            if ($locId > 0) {
                $this->putSiteSnapshotFile($locId, $snapshot);
            }
        }

        return $count;
    }

    /**
     * Append a single periodic site health data point (no probabilistic deletes on write path).
     */
    public function appendSiteHealthHistory(
        int $locationId,
        ?int $healthScore,
        string $status,
        int $online,
        int $down,
        int $alerts,
    ): void {
        $this->appendSiteHealthHistoryBatch([[
            'location_id' => $locationId,
            'health_score' => $healthScore,
            'status' => $status,
            'devices_online' => $online,
            'devices_down' => $down,
            'alerts_active' => $alerts,
        ]]);
    }

    /**
     * Batch insert historical site health rows (chunked 200/query — eliminates 600 single-row writes
     * and removes probabilistic DELETEs from the hot write path).
     *
     * @param array<int, array{location_id:int, health_score:?int, status:string, devices_online:int, devices_down:int, alerts_active:int, recorded_at?:string}> $entries
     */
    public function appendSiteHealthHistoryBatch(array $entries): int
    {
        if ($entries === []) {
            return 0;
        }

        $now = gmdate('Y-m-d H:i:s');
        $rows = [];
        foreach ($entries as $e) {
            $locId = (int) ($e['location_id'] ?? 0);
            if ($locId <= 0) {
                continue;
            }
            $rows[] = [
                'location_id' => $locId,
                'health_score' => isset($e['health_score']) && is_numeric($e['health_score']) ? (int) $e['health_score'] : null,
                'status' => (string) ($e['status'] ?? 'healthy'),
                'devices_online' => (int) ($e['devices_online'] ?? 0),
                'devices_down' => (int) ($e['devices_down'] ?? 0),
                'alerts_active' => (int) ($e['alerts_active'] ?? 0),
                'recorded_at' => (string) ($e['recorded_at'] ?? $now),
            ];
        }

        if ($rows === []) {
            return 0;
        }

        try {
            if (class_exists(Schema::class) && Schema::hasTable('ops_hub_site_health_history')) {
                foreach (array_chunk($rows, 200) as $chunk) {
                    DB::table('ops_hub_site_health_history')->insert($chunk);
                }

                return count($rows);
            }
        } catch (Throwable) {
            // Non-fatal
        }

        return 0;
    }

    /**
     * Pure deterministic hourly/daily rollup aggregator (unit-testable).
     *
     * @param array<int, array{location_id:int, health_score:?int, devices_down:int, alerts_active:int, recorded_at:string}> $rawRows
     * @param 'hourly'|'daily' $granularity
     * @return array<int, array<string, mixed>>
     */
    public static function computeRollups(array $rawRows, string $granularity = 'hourly'): array
    {
        $buckets = [];
        $now = gmdate('Y-m-d H:i:s');

        foreach ($rawRows as $r) {
            $locId = (int) ($r['location_id'] ?? 0);
            $ts = strtotime((string) ($r['recorded_at'] ?? ''));
            if ($locId <= 0 || $ts === false) {
                continue;
            }
            $bucketStart = $granularity === 'daily'
                ? gmdate('Y-m-d 00:00:00', $ts)
                : gmdate('Y-m-d H:00:00', $ts);
            $k = $locId.'|'.$bucketStart;

            if (! isset($buckets[$k])) {
                $buckets[$k] = [
                    'location_id' => $locId,
                    'granularity' => $granularity,
                    'bucket_start' => $bucketStart,
                    'score_sum' => 0.0,
                    'score_cnt' => 0,
                    'min_score' => null,
                    'max_score' => null,
                    'max_devices_down' => 0,
                    'max_active_alerts' => 0,
                    'sample_count' => 0,
                ];
            }

            $buckets[$k]['sample_count']++;
            $buckets[$k]['max_devices_down'] = max($buckets[$k]['max_devices_down'], (int) ($r['devices_down'] ?? 0));
            $buckets[$k]['max_active_alerts'] = max($buckets[$k]['max_active_alerts'], (int) ($r['alerts_active'] ?? 0));

            if (isset($r['health_score']) && is_numeric($r['health_score'])) {
                $sc = (int) $r['health_score'];
                $buckets[$k]['score_sum'] += $sc;
                $buckets[$k]['score_cnt']++;
                $buckets[$k]['min_score'] = $buckets[$k]['min_score'] === null ? $sc : min($buckets[$k]['min_score'], $sc);
                $buckets[$k]['max_score'] = $buckets[$k]['max_score'] === null ? $sc : max($buckets[$k]['max_score'], $sc);
            }
        }

        $out = [];
        foreach ($buckets as $b) {
            $out[] = [
                'location_id' => $b['location_id'],
                'granularity' => $b['granularity'],
                'bucket_start' => $b['bucket_start'],
                'avg_score' => $b['score_cnt'] > 0 ? round($b['score_sum'] / $b['score_cnt'], 2) : null,
                'min_score' => $b['min_score'],
                'max_score' => $b['max_score'],
                'max_devices_down' => $b['max_devices_down'],
                'max_active_alerts' => $b['max_active_alerts'],
                'sample_count' => $b['sample_count'],
                'updated_at' => $now,
            ];
        }

        return $out;
    }

    /**
     * Pure safety guard verifying raw history may be pruned ONLY when rollups succeeded
     * and destination aggregates exist for the window being pruned (4.6 & 4.7).
     */
    public static function canSafelyPruneRawHistory(bool $rollupSucceeded, int $rawRowsToPrune, int $verifiedRollupBuckets): bool
    {
        if (! $rollupSucceeded) {
            return false;
        }
        if ($rawRowsToPrune <= 0) {
            return true;
        }

        return $verifiedRollupBuckets > 0;
    }

    /**
     * Pure helper returning the exclusive upper bound for completed buckets only (4.7).
     * Never aggregates or prunes the currently in-progress hour or UTC day.
     */
    public static function completedBucketBoundary(string $granularity, ?int $nowTs = null): string
    {
        $ts = $nowTs ?? time();

        return $granularity === 'daily'
            ? gmdate('Y-m-d 00:00:00', $ts)
            : gmdate('Y-m-d H:00:00', $ts);
    }

    /**
     * Deterministic SQL-based scheduled rollup & verify-before-prune cleanup (4.6 & 4.7):
     *  - Aggregates COMPLETED buckets only directly inside SQL (`GROUP BY`) using durable watermarks
     *  - Verifies destination rollup aggregates exist before pruning raw rows
     *  - NEVER deletes raw rows if rollup aggregation fails or throws
     *  - Keeps raw 5-minute history for 48 hours, hourly rollups for 30 days, daily rollups for 365 days
     *
     * @return array{
     *   hourly_upserted:int,
     *   daily_upserted:int,
     *   raw_pruned:int,
     *   hourly_pruned:int,
     *   daily_pruned:int,
     *   metrics_pruned:int,
     *   rollup_succeeded:bool,
     *   raw_prune_skipped_reason:string|null
     * }
     */
    public function rollupAndPruneHistory(
        int $rawRetentionHours = 48,
        int $hourlyRetentionDays = 30,
        int $dailyRetentionDays = 365,
    ): array {
        $stats = [
            'hourly_upserted' => 0,
            'daily_upserted' => 0,
            'raw_pruned' => 0,
            'hourly_pruned' => 0,
            'daily_pruned' => 0,
            'metrics_pruned' => 0,
            'rollup_succeeded' => false,
            'raw_prune_skipped_reason' => null,
        ];

        $hasRaw = class_exists(Schema::class) && Schema::hasTable('ops_hub_site_health_history');
        $hasRollups = class_exists(Schema::class) && Schema::hasTable('ops_hub_site_history_rollups');
        $nowTs = time();
        $nowSql = gmdate('Y-m-d H:i:s', $nowTs);
        $completedHourEnd = self::completedBucketBoundary('hourly', $nowTs);
        $completedDayEnd = self::completedBucketBoundary('daily', $nowTs);

        // 1. Native SQL GROUP BY rollups for COMPLETED buckets only (bounded memory at 10k devices)
        if ($hasRaw && $hasRollups) {
            try {
                $driver = (string) DB::connection()->getDriverName();
                $hourExpr = $driver === 'sqlite'
                    ? "strftime('%Y-%m-%d %H:00:00', recorded_at)"
                    : "DATE_FORMAT(recorded_at, '%Y-%m-%d %H:00:00')";
                $dayExpr = $driver === 'sqlite'
                    ? "strftime('%Y-%m-%d 00:00:00', recorded_at)"
                    : "DATE_FORMAT(recorded_at, '%Y-%m-%d 00:00:00')";

                // Durable hourly watermark: resume from last completed hourly bucket (or 72h back on first run)
                $lastHourly = DB::table('ops_hub_site_history_rollups')
                    ->where('granularity', 'hourly')
                    ->max('bucket_start');
                $hourlySince = is_string($lastHourly) && $lastHourly !== ''
                    ? $lastHourly
                    : gmdate('Y-m-d H:00:00', $nowTs - (72 * 3600));

                $hourlyAgg = DB::table('ops_hub_site_health_history')
                    ->selectRaw("location_id, {$hourExpr} as bucket_start, ROUND(AVG(health_score), 2) as avg_score, MIN(health_score) as min_score, MAX(health_score) as max_score, MAX(devices_down) as max_devices_down, MAX(alerts_active) as max_active_alerts, COUNT(*) as sample_count")
                    ->where('recorded_at', '>=', $hourlySince)
                    ->where('recorded_at', '<', $completedHourEnd)
                    ->groupBy('location_id', DB::raw($hourExpr))
                    ->get();

                $hourlyPayload = [];
                foreach ($hourlyAgg as $r) {
                    $hourlyPayload[] = [
                        'location_id' => (int) $r->location_id,
                        'granularity' => 'hourly',
                        'bucket_start' => (string) $r->bucket_start,
                        'avg_score' => $r->avg_score !== null ? (float) $r->avg_score : null,
                        'min_score' => $r->min_score !== null ? (int) $r->min_score : null,
                        'max_score' => $r->max_score !== null ? (int) $r->max_score : null,
                        'max_devices_down' => (int) ($r->max_devices_down ?? 0),
                        'max_active_alerts' => (int) ($r->max_active_alerts ?? 0),
                        'sample_count' => (int) ($r->sample_count ?? 0),
                        'updated_at' => $nowSql,
                    ];
                }
                foreach (array_chunk($hourlyPayload, 200) as $chunk) {
                    DB::table('ops_hub_site_history_rollups')->upsert(
                        $chunk,
                        ['location_id', 'granularity', 'bucket_start'],
                        ['avg_score', 'min_score', 'max_score', 'max_devices_down', 'max_active_alerts', 'sample_count', 'updated_at']
                    );
                    $stats['hourly_upserted'] += count($chunk);
                }

                // Durable daily watermark: aggregate completed UTC days only
                $lastDaily = DB::table('ops_hub_site_history_rollups')
                    ->where('granularity', 'daily')
                    ->max('bucket_start');
                $dailySince = is_string($lastDaily) && $lastDaily !== ''
                    ? $lastDaily
                    : gmdate('Y-m-d 00:00:00', $nowTs - (14 * 86400));

                $dailyAgg = DB::table('ops_hub_site_health_history')
                    ->selectRaw("location_id, {$dayExpr} as bucket_start, ROUND(AVG(health_score), 2) as avg_score, MIN(health_score) as min_score, MAX(health_score) as max_score, MAX(devices_down) as max_devices_down, MAX(alerts_active) as max_active_alerts, COUNT(*) as sample_count")
                    ->where('recorded_at', '>=', $dailySince)
                    ->where('recorded_at', '<', $completedDayEnd)
                    ->groupBy('location_id', DB::raw($dayExpr))
                    ->get();

                $dailyPayload = [];
                foreach ($dailyAgg as $r) {
                    $dailyPayload[] = [
                        'location_id' => (int) $r->location_id,
                        'granularity' => 'daily',
                        'bucket_start' => (string) $r->bucket_start,
                        'avg_score' => $r->avg_score !== null ? (float) $r->avg_score : null,
                        'min_score' => $r->min_score !== null ? (int) $r->min_score : null,
                        'max_score' => $r->max_score !== null ? (int) $r->max_score : null,
                        'max_devices_down' => (int) ($r->max_devices_down ?? 0),
                        'max_active_alerts' => (int) ($r->max_active_alerts ?? 0),
                        'sample_count' => (int) ($r->sample_count ?? 0),
                        'updated_at' => $nowSql,
                    ];
                }
                foreach (array_chunk($dailyPayload, 200) as $chunk) {
                    DB::table('ops_hub_site_history_rollups')->upsert(
                        $chunk,
                        ['location_id', 'granularity', 'bucket_start'],
                        ['avg_score', 'min_score', 'max_score', 'max_devices_down', 'max_active_alerts', 'sample_count', 'updated_at']
                    );
                    $stats['daily_upserted'] += count($chunk);
                }

                $stats['rollup_succeeded'] = true;
            } catch (Throwable) {
                $stats['rollup_succeeded'] = false;
                $stats['raw_prune_skipped_reason'] = 'rollup_failed';
            }
        } elseif (! $hasRollups) {
            $stats['raw_prune_skipped_reason'] = 'rollups_table_missing';
        }

        // 2. Verify-before-prune: NEVER delete raw rows unless SQL rollup succeeded and destination buckets exist!
        if ($hasRaw && $hasRollups) {
            $rawCutoff = gmdate('Y-m-d H:i:s', $nowTs - (max(24, $rawRetentionHours) * 3600));
            if ($rawCutoff > $completedHourEnd) {
                $rawCutoff = $completedHourEnd;
            }
            if ($stats['rollup_succeeded']) {
                try {
                    $rawToPrune = (int) DB::table('ops_hub_site_health_history')
                        ->where('recorded_at', '<', $rawCutoff)
                        ->count();
                    $verifiedBuckets = $rawToPrune > 0
                        ? (int) DB::table('ops_hub_site_history_rollups')
                            ->where('granularity', 'hourly')
                            ->where('bucket_start', '<', $rawCutoff)
                            ->count()
                        : 0;

                    if (self::canSafelyPruneRawHistory(true, $rawToPrune, $verifiedBuckets)) {
                        $stats['raw_pruned'] = $this->deleteOldRowsChunked('ops_hub_site_health_history', 'recorded_at', $rawCutoff);
                    } else {
                        $stats['raw_prune_skipped_reason'] = 'missing_verified_rollups';
                    }
                } catch (Throwable) {
                    $stats['raw_prune_skipped_reason'] = 'verification_query_failed';
                }
            }
        }

        if ($hasRollups && $stats['rollup_succeeded']) {
            try {
                $hCutoff = gmdate('Y-m-d H:i:s', $nowTs - (max(7, $hourlyRetentionDays) * 86400));
                $stats['hourly_pruned'] = (int) DB::table('ops_hub_site_history_rollups')
                    ->where('granularity', 'hourly')
                    ->where('bucket_start', '<', $hCutoff)
                    ->delete();

                $dCutoff = gmdate('Y-m-d H:i:s', $nowTs - (max(30, $dailyRetentionDays) * 86400));
                $stats['daily_pruned'] = (int) DB::table('ops_hub_site_history_rollups')
                    ->where('granularity', 'daily')
                    ->where('bucket_start', '<', $dCutoff)
                    ->delete();
            } catch (Throwable) {
                // Non-fatal
            }
        }

        if (class_exists(Schema::class) && Schema::hasTable('ops_hub_query_metrics')) {
            $mCutoff = gmdate('Y-m-d H:i:s', $nowTs - (14 * 86400));
            $stats['metrics_pruned'] = $this->deleteOldRowsChunked('ops_hub_query_metrics', 'recorded_at', $mCutoff);
        }

        return $stats;
    }

    /**
     * Fetch historical site health points for the last N hours
     * (raw 5m points for <= 48h, hourly rollups for <= 30d, daily rollups for > 30d).
     *
     * @return array<int, array{health_score:?int, status:string, recorded_at:string}>
     */
    public function getSiteHealthHistory(int $locationId, int $hours = 24): array
    {
        $h = max(1, min(8760, $hours));

        try {
            if ($h > 48 && class_exists(Schema::class) && Schema::hasTable('ops_hub_site_history_rollups')) {
                $gran = $h > 720 ? 'daily' : 'hourly';
                $since = gmdate('Y-m-d H:i:s', time() - $h * 3600);
                $rows = DB::table('ops_hub_site_history_rollups')
                    ->where('location_id', $locationId)
                    ->where('granularity', $gran)
                    ->where('bucket_start', '>=', $since)
                    ->orderBy('bucket_start')
                    ->limit(365)
                    ->get(['avg_score', 'min_score', 'bucket_start']);

                if (! $rows->isEmpty()) {
                    return $rows->map(static function ($r): array {
                        $sc = $r->avg_score !== null ? (int) round((float) $r->avg_score) : null;
                        $st = $sc === null ? 'unknown' : ($sc < 60 ? 'critical' : ($sc < 85 ? 'degraded' : 'healthy'));

                        return [
                            'health_score' => $sc,
                            'status' => $st,
                            'recorded_at' => (string) $r->bucket_start,
                        ];
                    })->all();
                }
            }

            if (class_exists(Schema::class) && Schema::hasTable('ops_hub_site_health_history')) {
                $since = gmdate('Y-m-d H:i:s', time() - min(720, $h) * 3600);

                return DB::table('ops_hub_site_health_history')
                    ->where('location_id', $locationId)
                    ->where('recorded_at', '>=', $since)
                    ->orderBy('recorded_at')
                    ->limit(288)
                    ->get(['health_score', 'status', 'recorded_at'])
                    ->map(static fn ($r): array => [
                        'health_score' => $r->health_score !== null ? (int) $r->health_score : null,
                        'status' => (string) $r->status,
                        'recorded_at' => (string) $r->recorded_at,
                    ])
                    ->all();
            }
        } catch (Throwable) {
            // Non-fatal
        }

        return [];
    }

    private function deleteOldRowsChunked(string $table, string $column, string $cutoff, int $batchSize = 5000, int $maxBatches = 20): int
    {
        $total = 0;
        try {
            for ($i = 0; $i < $maxBatches; $i++) {
                $ids = DB::table($table)->where($column, '<', $cutoff)->limit($batchSize)->pluck('id')->all();
                if ($ids === []) {
                    break;
                }
                $deleted = (int) DB::table($table)->whereIn('id', $ids)->delete();
                $total += $deleted;
                if ($deleted < $batchSize) {
                    break;
                }
            }
        } catch (Throwable) {
            // Non-fatal
        }

        return $total;
    }

    /**
     * Fetch a single cached site snapshot.
     *
     * @return array<string, mixed>|null
     */
    public function getSiteSnapshot(int $locationId): ?array
    {
        $cached = $this->cacheGet('site:'.$locationId);
        if (is_array($cached)) {
            return $cached;
        }

        if ($this->storageDriver() === 'database') {
            try {
                $row = DB::table('ops_hub_site_snapshots')->where('location_id', $locationId)->first();
                if ($row !== null && is_string($row->payload_json)) {
                    $decoded = json_decode($row->payload_json, true);
                    if (is_array($decoded)) {
                        return $decoded;
                    }
                }
            } catch (Throwable) {
                // Fallback to file
            }
        }

        $all = $this->readJsonFile('site_snapshots.json');

        return isset($all[(string) $locationId]) && is_array($all[(string) $locationId])
            ? $all[(string) $locationId]
            : null;
    }

    /**
     * Evaluate explicit snapshot freshness policy:
     *  - 0–5 min   -> fresh   (Live)
     *  - 5–10 min  -> delayed (Delayed)
     *  - 10–20 min -> stale   (Stale)
     *  - >20 min   -> unknown (Unknown — last known state preserved separately)
     *
     * @return array{state:'fresh'|'delayed'|'stale'|'unknown', age_seconds:?int, age_human:string, label:string, is_live:bool}
     */
    public static function evaluateFreshness(?string $refreshedAt, ?int $now = null): array
    {
        if ($refreshedAt === null || trim($refreshedAt) === '') {
            return ['state' => 'unknown', 'age_seconds' => null, 'age_human' => 'unknown', 'label' => 'Unknown', 'is_live' => false];
        }

        $ts = strtotime($refreshedAt);
        if ($ts === false) {
            return ['state' => 'unknown', 'age_seconds' => null, 'age_human' => 'unknown', 'label' => 'Unknown', 'is_live' => false];
        }

        $ageSec = max(0, ($now ?? time()) - $ts);
        $ageMin = (int) floor($ageSec / 60);
        $ageHuman = $ageSec < 60 ? $ageSec.'s ago' : IncidentHandoverService::formatDuration($ageMin).' ago';

        if ($ageSec <= 300) {
            return ['state' => 'fresh', 'age_seconds' => $ageSec, 'age_human' => $ageHuman, 'label' => 'Fresh', 'is_live' => true];
        }
        if ($ageSec <= 600) {
            return ['state' => 'delayed', 'age_seconds' => $ageSec, 'age_human' => $ageHuman, 'label' => 'Delayed', 'is_live' => false];
        }
        if ($ageSec <= 1200) {
            return ['state' => 'stale', 'age_seconds' => $ageSec, 'age_human' => $ageHuman, 'label' => 'Stale', 'is_live' => false];
        }

        return ['state' => 'unknown', 'age_seconds' => $ageSec, 'age_human' => $ageHuman, 'label' => 'Unknown (>20m)', 'is_live' => false];
    }

    /**
     * Apply the freshness policy to a single site snapshot, preserving `last_known_status` &
     * `last_known_score` while marking snapshots >20m old as `unknown` so failed background
     * jobs never masquerade as verified healthy sites.
     *
     * @param array<string, mixed> $snap
     * @return array<string, mixed>
     */
    public static function applyFreshnessPolicy(array $snap, ?int $now = null): array
    {
        $refreshed = isset($snap['refreshed_at']) ? (string) $snap['refreshed_at'] : null;
        $f = self::evaluateFreshness($refreshed, $now);
        $snap['freshness'] = $f;
        $snap['last_known_status'] = $snap['last_known_status'] ?? ($snap['status'] ?? 'unknown');
        $snap['last_known_score'] = $snap['last_known_score'] ?? ($snap['health_score'] ?? null);

        if ($f['state'] === 'unknown' && ($snap['status'] ?? '') !== 'unmonitored') {
            $snap['status'] = 'unknown';
            $snap['health_score'] = null;
            $snap['override'] = 'Snapshot expired ('.$f['age_human'].')';
            $snap['primary_issue'] = 'Last known: '.ucfirst((string) $snap['last_known_status']).' (snapshot '.$f['age_human'].')';
        }

        return $snap;
    }

    /**
     * List all pre-computed site snapshots (fast indexed read for 600+ sites) with freshness policy applied.
     *
     * @param array<int, int>|null $authorizedLocationIds Null means all locations allowed.
     * @return array<int, array<string, mixed>>
     */
    public function listSiteSnapshots(?array $authorizedLocationIds = null): array
    {
        if ($authorizedLocationIds === []) {
            return [];
        }

        if ($this->storageDriver() === 'database') {
            try {
                $q = DB::table('ops_hub_site_snapshots')
                    ->select([
                        'location_id',
                        'location_name',
                        'health_score',
                        'status',
                        'devices_total',
                        'devices_online',
                        'devices_down',
                        'alerts_active',
                        'alerts_critical',
                        'wan_total',
                        'wan_degraded',
                        'documentation_pct',
                        'compliance_pct',
                        'recent_changes_24h',
                        'payload_json',
                        'refreshed_at',
                    ])
                    ->orderBy('health_score', 'asc')
                    ->orderBy('location_name', 'asc');

                if ($authorizedLocationIds !== null) {
                    $q->whereIn('location_id', $authorizedLocationIds);
                }

                return $q->get()->map(static function ($r): array {
                    $base = (array) $r;
                    $decoded = is_string($r->payload_json ?? null) ? json_decode($r->payload_json, true) : null;
                    unset($base['payload_json']);
                    $merged = is_array($decoded)
                        ? array_merge($base, array_diff_key($decoded, ['devices' => true, 'topology' => true]))
                        : $base;

                    return self::applyFreshnessPolicy($merged);
                })->all();
            } catch (Throwable) {
                // Fallback below
            }
        }

        $all = $this->readJsonFile('site_snapshots.json');
        $out = [];
        foreach ($all as $snap) {
            if (! is_array($snap)) {
                continue;
            }
            $locId = (int) ($snap['location_id'] ?? 0);
            if ($authorizedLocationIds !== null && ! in_array($locId, $authorizedLocationIds, true)) {
                continue;
            }
            $out[] = self::applyFreshnessPolicy($snap);
        }

        usort($out, static fn (array $a, array $b): int => ((int) ($a['health_score'] ?? 100)) <=> ((int) ($b['health_score'] ?? 100)));

        return $out;
    }

    /**
     * Save all integration health results.
     *
     * @param array<int, array<string, mixed>> $items
     */
    public function putIntegrationHealth(array $items): void
    {
        $now = gmdate('Y-m-d H:i:s');

        if ($this->storageDriver() === 'database') {
            try {
                foreach ($items as $item) {
                    $key = (string) ($item['key'] ?? '');
                    if ($key === '') {
                        continue;
                    }
                    DB::table('ops_hub_integration_health')->updateOrInsert(
                        ['integration_key' => $key],
                        [
                            'name' => (string) ($item['name'] ?? $key),
                            'category' => (string) ($item['category'] ?? 'plugin'),
                            'status' => (string) ($item['status'] ?? 'unknown'),
                            'summary' => (string) ($item['summary'] ?? ''),
                            'latency_ms' => isset($item['latency_ms']) ? (int) $item['latency_ms'] : null,
                            'p95_latency_ms' => isset($item['p95_latency_ms']) ? (int) $item['p95_latency_ms'] : null,
                            'error_count_1h' => (int) ($item['error_count_1h'] ?? 0),
                            'version' => isset($item['version']) ? (string) $item['version'] : null,
                            'last_success_at' => ! empty($item['last_success_at']) ? date('Y-m-d H:i:s', strtotime((string) $item['last_success_at'])) : null,
                            'last_checked_at' => $now,
                            'details_json' => json_encode($item, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}',
                            'updated_at' => $now,
                            'created_at' => $now,
                        ]
                    );
                }
            } catch (Throwable) {
                $this->writeJsonFile('integration_health.json', [
                    'checked_at' => gmdate('c'),
                    'items' => $items,
                ]);
            }
        } else {
            $this->writeJsonFile('integration_health.json', [
                'checked_at' => gmdate('c'),
                'items' => $items,
            ]);
        }

        $ttl = max(30, (int) (SettingsStore::all()['health_snapshot_ttl'] ?? 90));
        $this->cachePut('integration_health', [
            'checked_at' => gmdate('c'),
            'items' => $items,
        ], $ttl);
    }

    /**
     * @return array{checked_at:?string, items:array<int, array<string, mixed>>}|null
     */
    public function getIntegrationHealth(): ?array
    {
        $cached = $this->cacheGet('integration_health');
        if (is_array($cached) && isset($cached['items'])) {
            return $cached;
        }

        if ($this->storageDriver() === 'database') {
            try {
                $rows = DB::table('ops_hub_integration_health')->orderBy('category')->orderBy('name')->get();
                if ($rows->isNotEmpty()) {
                    $items = [];
                    $latest = null;
                    foreach ($rows as $row) {
                        $decoded = is_string($row->details_json) ? json_decode($row->details_json, true) : null;
                        if (is_array($decoded)) {
                            $items[] = $decoded;
                        }
                        if ($row->last_checked_at !== null && ($latest === null || $row->last_checked_at > $latest)) {
                            $latest = (string) $row->last_checked_at;
                        }
                    }

                    return ['checked_at' => $latest, 'items' => $items];
                }
            } catch (Throwable) {
                // Fallback below
            }
        }

        $data = $this->readJsonFile('integration_health.json');
        if (isset($data['items']) && is_array($data['items'])) {
            return [
                'checked_at' => isset($data['checked_at']) ? (string) $data['checked_at'] : null,
                'items' => $data['items'],
            ];
        }

        return null;
    }

    /**
     * Record a scheduled job heartbeat so Integration Health can verify cron health.
     */
    public function recordJobHeartbeat(string $jobName, string $status = 'ok', string $message = ''): void
    {
        $heartbeats = $this->readJsonFile('job_heartbeats.json');
        $heartbeats[$jobName] = [
            'name' => $jobName,
            'status' => $status,
            'message' => $message,
            'last_run_at' => gmdate('c'),
        ];
        $this->writeJsonFile('job_heartbeats.json', $heartbeats);
    }

    /** @return array<string, array<string, mixed>> */
    public function getJobHeartbeats(): array
    {
        return $this->readJsonFile('job_heartbeats.json');
    }

    /**
     * Execute a background task under an exclusive distributed lock so two concurrent
     * refresh jobs cannot overlap or corrupt shared snapshots (always releases in `finally`).
     *
     * @return array{acquired:bool, result:mixed}
     */
    public static function runWithExclusiveLock(string $lockKey, callable $task, int $ttlSeconds = 240, ?object $lockOverride = null): array
    {
        $lock = $lockOverride;
        if ($lock === null && class_exists(Cache::class)) {
            try {
                $lock = Cache::lock($lockKey, max(10, $ttlSeconds));
            } catch (Throwable) {
                $lock = null;
            }
        }

        if ($lock !== null && method_exists($lock, 'get') && ! $lock->get()) {
            return ['acquired' => false, 'result' => null];
        }

        try {
            return ['acquired' => true, 'result' => $task()];
        } finally {
            if ($lock !== null && method_exists($lock, 'release')) {
                try {
                    $lock->release();
                } catch (Throwable) {
                    // Ignore lock release failures
                }
            }
        }
    }

    public function storageDirectory(): string
    {
        $base = function_exists('storage_path')
            ? storage_path('app/librenms-ops-hub')
            : sys_get_temp_dir().'/librenms-ops-hub';

        if (! is_dir($base)) {
            @mkdir($base, 0770, true);
        }

        return $base;
    }

    /** @param array<string, mixed> $snapshot */
    private function putSiteSnapshotFile(int $locationId, array $snapshot): void
    {
        $all = $this->readJsonFile('site_snapshots.json');
        $all[(string) $locationId] = $snapshot;
        $this->writeJsonFile('site_snapshots.json', $all);
    }

    /** @return array<string, mixed> */
    private function readJsonFile(string $filename): array
    {
        $path = $this->storageDirectory().'/'.$filename;
        if (! is_file($path)) {
            return [];
        }

        $raw = @file_get_contents($path);
        if (! is_string($raw) || $raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    /** @param array<string, mixed> $data */
    private function writeJsonFile(string $filename, array $data): void
    {
        $path = $this->storageDirectory().'/'.$filename;
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (! is_string($json)) {
            return;
        }

        $fp = @fopen($path, 'c+');
        if ($fp === false) {
            return;
        }

        try {
            if (flock($fp, LOCK_EX)) {
                ftruncate($fp, 0);
                rewind($fp);
                fwrite($fp, $json);
                fflush($fp);
                flock($fp, LOCK_UN);
            }
        } finally {
            fclose($fp);
        }
    }

    private function cacheGet(string $key): mixed
    {
        if (! class_exists(Cache::class)) {
            return null;
        }

        try {
            return Cache::get(self::CACHE_PREFIX.$key);
        } catch (Throwable) {
            return null;
        }
    }

    private function cachePut(string $key, mixed $value, int $ttl): void
    {
        if (! class_exists(Cache::class)) {
            return;
        }

        try {
            Cache::put(self::CACHE_PREFIX.$key, $value, $ttl);
        } catch (Throwable) {
            // Non-fatal
        }
    }
}

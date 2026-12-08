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
                        'ai_summary_at' => ! empty($snapshot['ai_summary_at']) ? date('Y-m-d H:i:s', strtotime((string) $snapshot['ai_summary_at'])) : null,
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
     * Append a periodic site health data point for Historical Site Health trend charts (auto-pruned to 30 days).
     */
    public function appendSiteHealthHistory(
        int $locationId,
        ?int $healthScore,
        string $status,
        int $online,
        int $down,
        int $alerts,
    ): void {
        $now = gmdate('Y-m-d H:i:s');

        try {
            if (class_exists(Schema::class) && Schema::hasTable('ops_hub_site_health_history')) {
                DB::table('ops_hub_site_health_history')->insert([
                    'location_id' => $locationId,
                    'health_score' => $healthScore,
                    'status' => $status,
                    'devices_online' => $online,
                    'devices_down' => $down,
                    'alerts_active' => $alerts,
                    'recorded_at' => $now,
                ]);
                // Lightweight probabilistic prune (2% of calls) for 30-day retention
                if (random_int(1, 50) === 1) {
                    DB::table('ops_hub_site_health_history')
                        ->where('recorded_at', '<', gmdate('Y-m-d H:i:s', time() - 30 * 86400))
                        ->delete();
                }

                return;
            }
        } catch (Throwable) {
            // Non-fatal fallback
        }
    }

    /**
     * Fetch historical site health points for the last N hours.
     *
     * @return array<int, array{health_score:?int, status:string, recorded_at:string}>
     */
    public function getSiteHealthHistory(int $locationId, int $hours = 24): array
    {
        try {
            if (class_exists(Schema::class) && Schema::hasTable('ops_hub_site_health_history')) {
                $since = gmdate('Y-m-d H:i:s', time() - max(1, min(720, $hours)) * 3600);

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

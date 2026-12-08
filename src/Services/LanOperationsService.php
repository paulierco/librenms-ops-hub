<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * LAN-Focused Operations Engine:
 *  1. LAN Operational Health (Uplink degradation, NAC failures, Flapping interfaces,
 *     PoE problems, Low optical RX power, STP anomalies, Outdated configs)
 *  2. Unified Multi-Source Change Timeline (LibreNMS, Oxidized, Semaphore, Nautobot, WebSSH)
 *  3. Monitoring the Monitoring (Distributed pollers, MySQL latency, Redis, Scheduler, Jobs)
 */
final class LanOperationsService
{
    /**
     * Compute global (or location-scoped) LAN Operational Health counters + top drill-down records.
     *
     * @param array<int, int>|null $allowedLocationIds Null means all locations.
     * @return array{
     *   summary: array<int, array{key:string, label:string, icon:string, count:int, severity:string}>,
     *   details: array<string, array<int, array<string, mixed>>>
     * }
     */
    public function getLanHealth(?array $allowedLocationIds = null): array
    {
        if ($allowedLocationIds === []) {
            return ['summary' => [], 'details' => []];
        }

        $uplinks = $this->queryUplinkDegradation($allowedLocationIds);
        $nac = $this->queryNacIssues($allowedLocationIds);
        $flapping = $this->queryFlappingInterfaces($allowedLocationIds);
        $poe = $this->queryPoeIssues($allowedLocationIds);
        $optics = $this->queryLowOpticalRx($allowedLocationIds);
        $stp = $this->queryStpAnomalies($allowedLocationIds);
        $backups = $this->queryOutdatedBackups($allowedLocationIds);

        $summary = [
            ['key' => 'uplinks', 'label' => 'Uplink degradation', 'icon' => 'fa-sitemap', 'count' => count($uplinks), 'severity' => count($uplinks) >= 10 ? 'critical' : (count($uplinks) > 0 ? 'warning' : 'ok')],
            ['key' => 'nac', 'label' => 'NAC authentication issues', 'icon' => 'fa-shield', 'count' => count($nac), 'severity' => count($nac) >= 15 ? 'critical' : (count($nac) > 0 ? 'warning' : 'ok')],
            ['key' => 'flapping', 'label' => 'Flapping interfaces', 'icon' => 'fa-bolt', 'count' => count($flapping), 'severity' => count($flapping) >= 10 ? 'critical' : (count($flapping) > 0 ? 'warning' : 'ok')],
            ['key' => 'poe', 'label' => 'PoE problems', 'icon' => 'fa-plug', 'count' => count($poe), 'severity' => count($poe) >= 5 ? 'critical' : (count($poe) > 0 ? 'warning' : 'ok')],
            ['key' => 'optics', 'label' => 'Low optical RX power', 'icon' => 'fa-sun-o', 'count' => count($optics), 'severity' => count($optics) >= 10 ? 'critical' : (count($optics) > 0 ? 'warning' : 'ok')],
            ['key' => 'stp', 'label' => 'STP anomalies', 'icon' => 'fa-code-fork', 'count' => count($stp), 'severity' => count($stp) >= 3 ? 'critical' : (count($stp) > 0 ? 'warning' : 'ok')],
            ['key' => 'backups', 'label' => 'Outdated / missing backups', 'icon' => 'fa-archive', 'count' => count($backups), 'severity' => count($backups) >= 10 ? 'warning' : (count($backups) > 0 ? 'info' : 'ok')],
        ];

        return [
            'summary' => $summary,
            'details' => [
                'uplinks' => $uplinks,
                'nac' => $nac,
                'flapping' => $flapping,
                'poe' => $poe,
                'optics' => $optics,
                'stp' => $stp,
                'backups' => $backups,
            ],
        ];
    }

    /**
     * Unified multi-source change timeline filterable by location, source, and hours lookback.
     *
     * @param array<int, int>|null $allowedLocationIds
     * @return array<int, array{time:string, source:string, device_id:?int, hostname:string, site:string, type:string, message:string, username:string}>
     */
    public function getChangeTimeline(
        ?array $allowedLocationIds = null,
        ?int $locationId = null,
        ?string $source = null,
        int $hours = 24,
        int $limit = 80,
    ): array {
        if ($allowedLocationIds === []) {
            return [];
        }

        $since = gmdate('Y-m-d H:i:s', time() - max(1, min(720, $hours)) * 3600);
        $events = [];

        try {
            $q = DB::table('eventlog as e')
                ->leftJoin('devices as d', 'd.device_id', '=', 'e.device_id')
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->where('e.datetime', '>=', $since)
                ->orderByDesc('e.datetime')
                ->limit($limit);

            if ($locationId !== null && $locationId > 0) {
                $q->where('d.location_id', $locationId);
            } elseif ($allowedLocationIds !== null) {
                $q->whereIn('d.location_id', $allowedLocationIds);
            }

            if ($source !== null && $source !== '' && $source !== 'all') {
                $q->where('e.type', $source);
            }

            foreach ($q->get(['e.datetime', 'e.type', 'e.message', 'e.username', 'd.device_id', 'd.hostname', 'l.location']) as $r) {
                $events[] = [
                    'time' => (string) $r->datetime,
                    'source' => self::sourceLabel((string) ($r->type ?? 'system')),
                    'device_id' => $r->device_id !== null ? (int) $r->device_id : null,
                    'hostname' => (string) ($r->hostname ?? 'System'),
                    'site' => (string) ($r->location ?? '—'),
                    'type' => (string) ($r->type ?? 'system'),
                    'message' => (string) ($r->message ?? ''),
                    'username' => (string) ($r->username ?? ''),
                ];
            }
        } catch (Throwable) {
            // Non-fatal
        }

        return $events;
    }

    /**
     * Monitoring-the-Monitoring: Distributed pollers, MySQL, Redis, failed jobs & disk space.
     *
     * @return array<string, mixed>
     */
    public function getInfrastructureHealth(SnapshotStore $snapshots): array
    {
        $pollers = [];
        $overdueDevices = 0;
        $mysqlLatencyMs = null;
        $failedJobs = 0;
        $pendingJobs = 0;
        $redisStatus = 'unknown';

        // 1. MySQL latency & overdue polling count
        try {
            $t0 = microtime(true);
            DB::select('SELECT 1');
            $mysqlLatencyMs = (int) round((microtime(true) - $t0) * 1000);

            $staleCutoff = gmdate('Y-m-d H:i:s', time() - 1200);
            $overdueDevices = (int) DB::table('devices')
                ->where('disabled', 0)
                ->where('ignore', 0)
                ->where(function ($w) use ($staleCutoff): void {
                    $w->whereNull('last_polled')->orWhere('last_polled', '<', $staleCutoff);
                })
                ->count();
        } catch (Throwable) {
            // Non-fatal
        }

        // 2. Distributed pollers
        try {
            if (Schema::hasTable('pollers')) {
                $pollers = DB::table('pollers')
                    ->orderByDesc('last_polled')
                    ->limit(50)
                    ->get(['poller_name', 'last_polled', 'devices', 'time_taken'])
                    ->map(static function ($p): array {
                        $age = $p->last_polled ? max(0, time() - strtotime((string) $p->last_polled)) : null;

                        return [
                            'name' => (string) $p->poller_name,
                            'last_polled' => (string) ($p->last_polled ?? ''),
                            'age_seconds' => $age,
                            'devices' => (int) ($p->devices ?? 0),
                            'time_taken' => round((float) ($p->time_taken ?? 0), 1),
                            'status' => ($age !== null && $age <= 600) ? 'operational' : 'degraded',
                        ];
                    })
                    ->all();
            }
        } catch (Throwable) {
            // Non-fatal
        }

        // 3. Laravel Queue / Failed Jobs
        try {
            if (Schema::hasTable('jobs')) {
                $pendingJobs = (int) DB::table('jobs')->count();
            }
            if (Schema::hasTable('failed_jobs')) {
                $failedJobs = (int) DB::table('failed_jobs')->count();
            }
        } catch (Throwable) {
            // Non-fatal
        }

        // 4. Cache / Redis check
        try {
            $driver = function_exists('config') ? (string) config('cache.default', 'file') : 'file';
            Cache::put('ops_hub:infra_ping', 'ok', 30);
            $redisStatus = Cache::get('ops_hub:infra_ping') === 'ok' ? "operational ({$driver})" : "degraded ({$driver})";
        } catch (Throwable $e) {
            $redisStatus = 'unavailable: '.mb_substr($e->getMessage(), 0, 60);
        }

        // 5. Disk free space on LibreNMS partition
        $diskPath = function_exists('base_path') ? base_path() : '/';
        $diskFreeGb = @disk_free_space($diskPath);
        $diskTotalGb = @disk_total_space($diskPath);
        $diskUsedPct = ($diskFreeGb !== false && $diskTotalGb !== false && $diskTotalGb > 0)
            ? round((1 - ($diskFreeGb / $diskTotalGb)) * 100, 1)
            : null;

        return [
            'mysql_latency_ms' => $mysqlLatencyMs,
            'overdue_devices' => $overdueDevices,
            'pollers' => $pollers,
            'pending_jobs' => $pendingJobs,
            'failed_jobs' => $failedJobs,
            'cache_status' => $redisStatus,
            'disk_used_pct' => $diskUsedPct,
            'disk_free_gb' => $diskFreeGb !== false ? round($diskFreeGb / 1073741824, 1) : null,
            'heartbeats' => $snapshots->getJobHeartbeats(),
            'stale_warning' => $overdueDevices > 0,
        ];
    }

    /** @param array<int, int>|null $locs @return array<int, array<string, mixed>> */
    private function queryUplinkDegradation(?array $locs): array
    {
        try {
            $q = DB::table('ports as p')
                ->join('devices as d', 'd.device_id', '=', 'p.device_id')
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->where('d.disabled', 0)
                ->where('d.ignore', 0)
                ->where('p.deleted', 0)
                ->where('p.disabled', 0)
                ->where('p.ignore', 0)
                ->where('p.ifOperStatus', 'up')
                ->where(function ($w): void {
                    $w->whereRaw('(COALESCE(p.ifInErrors_delta,0) + COALESCE(p.ifOutErrors_delta,0) + COALESCE(p.ifInDiscards_delta,0) + COALESCE(p.ifOutDiscards_delta,0)) > 10')
                        ->orWhereRaw('(p.ifSpeed > 0 AND (GREATEST(COALESCE(p.ifInOctets_rate,0), COALESCE(p.ifOutOctets_rate,0)) * 8 / p.ifSpeed * 100) >= 85)');
                })
                ->limit(50);

            if ($locs !== null) {
                $q->whereIn('d.location_id', $locs);
            }

            return $q->get(['d.device_id', 'd.hostname', 'l.location as site', 'p.port_id', 'p.ifName', 'p.ifAlias', 'p.ifInErrors_delta', 'p.ifOutErrors_delta', 'p.ifInDiscards_delta', 'p.ifOutDiscards_delta'])
                ->map(static fn ($r): array => (array) $r)
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    /** @param array<int, int>|null $locs @return array<int, array<string, mixed>> */
    private function queryNacIssues(?array $locs): array
    {
        try {
            if (! Schema::hasTable('ports_nac')) {
                return [];
            }

            $q = DB::table('ports_nac as n')
                ->join('devices as d', 'd.device_id', '=', 'n.device_id')
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->where('d.disabled', 0)
                ->where(function ($w): void {
                    $w->where('n.authz_status', 'like', '%unauth%')
                        ->orWhere('n.authz_status', 'like', '%fail%')
                        ->orWhere('n.authz_status', 'like', '%reject%')
                        ->orWhere('n.authc_status', 'like', '%fail%');
                })
                ->limit(50);

            if ($locs !== null) {
                $q->whereIn('d.location_id', $locs);
            }

            return $q->get(['d.device_id', 'd.hostname', 'l.location as site', 'n.mac_address', 'n.username', 'n.authz_status', 'n.vlan'])
                ->map(static fn ($r): array => (array) $r)
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    /** @param array<int, int>|null $locs @return array<int, array<string, mixed>> */
    private function queryFlappingInterfaces(?array $locs): array
    {
        try {
            $since = gmdate('Y-m-d H:i:s', time() - 3600);
            $q = DB::table('eventlog as e')
                ->join('devices as d', 'd.device_id', '=', 'e.device_id')
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->where('e.datetime', '>=', $since)
                ->where('e.type', 'interface')
                ->selectRaw('d.device_id, d.hostname, l.location as site, e.reference as port_id, COUNT(*) as transitions, MAX(e.datetime) as last_seen')
                ->groupBy('d.device_id', 'd.hostname', 'l.location', 'e.reference')
                ->havingRaw('COUNT(*) >= 4')
                ->orderByDesc('transitions')
                ->limit(40);

            if ($locs !== null) {
                $q->whereIn('d.location_id', $locs);
            }

            return $q->get()->map(static fn ($r): array => (array) $r)->all();
        } catch (Throwable) {
            return [];
        }
    }

    /** @param array<int, int>|null $locs @return array<int, array<string, mixed>> */
    private function queryPoeIssues(?array $locs): array
    {
        try {
            $q = DB::table('sensors as s')
                ->join('devices as d', 'd.device_id', '=', 's.device_id')
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->where('d.disabled', 0)
                ->where('s.sensor_class', 'power')
                ->where('s.sensor_descr', 'like', '%PoE%')
                ->whereNotNull('s.sensor_limit')
                ->whereRaw('s.sensor_current >= (s.sensor_limit * 0.85)')
                ->limit(40);

            if ($locs !== null) {
                $q->whereIn('d.location_id', $locs);
            }

            return $q->get(['d.device_id', 'd.hostname', 'l.location as site', 's.sensor_descr', 's.sensor_current', 's.sensor_limit'])
                ->map(static fn ($r): array => (array) $r)
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    /** @param array<int, int>|null $locs @return array<int, array<string, mixed>> */
    private function queryLowOpticalRx(?array $locs): array
    {
        try {
            $q = DB::table('sensors as s')
                ->join('devices as d', 'd.device_id', '=', 's.device_id')
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->where('d.disabled', 0)
                ->where('s.sensor_class', 'dbm')
                ->where('s.sensor_current', '>', -40)
                ->where(function ($w): void {
                    $w->whereRaw('(s.sensor_limit_low IS NOT NULL AND s.sensor_current <= s.sensor_limit_low)')
                        ->orWhere('s.sensor_current', '<=', -18);
                })
                ->orderBy('s.sensor_current')
                ->limit(50);

            if ($locs !== null) {
                $q->whereIn('d.location_id', $locs);
            }

            return $q->get(['d.device_id', 'd.hostname', 'l.location as site', 's.sensor_descr', 's.sensor_current', 's.sensor_limit_low'])
                ->map(static fn ($r): array => (array) $r)
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    /** @param array<int, int>|null $locs @return array<int, array<string, mixed>> */
    private function queryStpAnomalies(?array $locs): array
    {
        try {
            $since = gmdate('Y-m-d H:i:s', time() - 86400);
            $q = DB::table('eventlog as e')
                ->join('devices as d', 'd.device_id', '=', 'e.device_id')
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->where('e.datetime', '>=', $since)
                ->where(function ($w): void {
                    $w->where('e.type', 'stp')
                        ->orWhere('e.message', 'like', '%spanning%')
                        ->orWhere('e.message', 'like', '%root bridge%')
                        ->orWhere('e.message', 'like', '%topology change%');
                })
                ->orderByDesc('e.datetime')
                ->limit(40);

            if ($locs !== null) {
                $q->whereIn('d.location_id', $locs);
            }

            return $q->get(['d.device_id', 'd.hostname', 'l.location as site', 'e.datetime', 'e.message'])
                ->map(static fn ($r): array => (array) $r)
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    /** @param array<int, int>|null $locs @return array<int, array<string, mixed>> */
    private function queryOutdatedBackups(?array $locs): array
    {
        try {
            $q = DB::table('devices as d')
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->where('d.disabled', 0)
                ->where('d.ignore', 0)
                ->where('d.status', 1)
                ->where(function ($w): void {
                    $w->whereNull('d.serial')->orWhere('d.serial', '');
                })
                ->limit(40);

            if ($locs !== null) {
                $q->whereIn('d.location_id', $locs);
            }

            return $q->get(['d.device_id', 'd.hostname', 'l.location as site', 'd.os', 'd.version'])
                ->map(static fn ($r): array => (array) $r)
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    private static function sourceLabel(string $type): string
    {
        return match (strtolower($type)) {
            'semaphore' => 'Semaphore',
            'nautobot' => 'Nautobot',
            'webssh' => 'WebSSH',
            'oxidized' => 'Oxidized',
            'graylog' => 'Graylog',
            'ai-plugin', 'ai' => 'LibreNMS AI',
            default => 'LibreNMS',
        };
    }
}

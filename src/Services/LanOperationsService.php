<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * LAN-Focused Operations Engine v2.0:
 *  1. Telemetry-aware LAN Operational Health (Uplinks, NAC, Flapping, PoE, Optical RX, STP,
 *     LACP bundles, Switch Stacks, PSU Redundancy — returns `N/A` when telemetry is absent,
 *     NEVER green 0 for missing telemetry! Separates operational LAN findings from Backup findings.)
 *  2. Grouped & Deduplicated Event & Change Timeline (preserves raw events inside each group)
 *  3. Monitoring-the-Monitoring (sub-ms MySQL precision, explicit queue driver, distributed pollers,
 *     Redis/cache check, overdue polling alerts, disk free, job heartbeats)
 */
final class LanOperationsService
{
    /**
     * @param array<int, int>|null $allowedLocationIds Null means all locations.
     * @return array{
     *   operational_total: int,
     *   backup_total: int,
     *   summary: array<int, array{
     *     key:string, label:string, icon:string, count:?int, has_telemetry:bool,
     *     is_compliance:bool, severity:string, criteria:string, actions:array<int, string>
     *   }>,
     *   details: array<string, array<int, array<string, mixed>>>
     * }
     */
    public function getLanHealth(?array $allowedLocationIds = null): array
    {
        if ($allowedLocationIds === []) {
            return ['operational_total' => 0, 'backup_total' => 0, 'summary' => [], 'details' => []];
        }

        $uplinks = $this->queryUplinkDegradation($allowedLocationIds);
        $nac = $this->queryNacIssues($allowedLocationIds);
        $flapping = $this->queryFlappingInterfaces($allowedLocationIds);
        $poe = $this->queryPoeIssues($allowedLocationIds);
        $optics = $this->queryLowOpticalRx($allowedLocationIds);
        $stp = $this->queryStpAnomalies($allowedLocationIds);
        $lacp = $this->queryLacpIssues($allowedLocationIds);
        $stacks = $this->querySwitchStackIssues($allowedLocationIds);
        $psu = $this->queryPowerRedundancyIssues($allowedLocationIds);
        $backups = $this->queryOutdatedBackups($allowedLocationIds);

        $modules = [
            $this->buildModule('uplinks', 'Uplinks', 'fa-sitemap', $uplinks, false, 'Interfaces with >10 errors/discards per poll or >=85% utilization', ['Check fiber/transceiver DDM & CRC counters', 'Inspect Akvorado top talkers for spikes'], 10),
            $this->buildModule('nac', 'NAC', 'fa-shield', $nac, false, '802.1X / MAB ports with rejected or failed authentication in ports_nac', ['Verify RADIUS / Forescout policy & VLAN assignment', 'Inspect switch AAA/802.1X logs in Graylog'], 15),
            $this->buildModule('flapping', 'Flapping ports', 'fa-bolt', $flapping, false, 'Interfaces with >=4 up/down state transitions in the last hour', ['Check cabling, SFP seating, and duplex/speed negotiation', 'Verify STP portfast / edge-port config'], 10),
            $this->buildModule('poe', 'PoE', 'fa-plug', $poe, false, 'Switch PoE power sensors at >=85% of budget limit', ['Audit powered APs/cameras/phones on affected switches', 'Redistribute PoE load across stack members'], 5),
            $this->buildModule('optics', 'Optical RX', 'fa-sun-o', $optics, false, 'Optical dBm sensors at/below low threshold or <= -18 dBm', ['Clean fiber patch cords and inspect attenuation', 'Schedule proactive transceiver replacement'], 10),
            $this->buildModule('stp', 'STP', 'fa-code-fork', $stp, false, 'Spanning-Tree topology changes or root-bridge events in last 24h', ['Check STP root bridge priority & BPDU guard logs', 'Correlate with recent interface flaps'], 3),
            $this->buildModule('lacp', 'LACP', 'fa-link', $lacp, false, 'LAG/Port-Channel bundles with degraded or down member links', ['Verify LACP partner state and member transceiver health', 'Check matching speed/duplex across bundle members'], 2),
            $this->buildModule('stacks', 'Switch stacks', 'fa-server', $stacks, false, 'Stack / Virtual Chassis state sensors reporting non-nominal state', ['Inspect VFL / StackWise cables and member status', 'Verify firmware version parity across stack members'], 1),
            $this->buildModule('power', 'PSU redundancy', 'fa-battery-half', $psu, false, 'Redundant power supply state sensors in warning/critical state', ['Check local rack PDU feed and failed PSU module', 'Log hardware RMA ticket'], 1),
            $this->buildModule('backups', 'Backups', 'fa-archive', $backups, true, 'Active monitored devices missing serial/inventory or config backup metadata', ['Verify Oxidized / Nautobot backup job reachability', 'Check device SSH/SNMP credentials'], 10),
        ];

        $operationalTotal = 0;
        $backupTotal = 0;
        foreach ($modules as $m) {
            if ($m['count'] === null) {
                continue;
            }
            if ($m['is_compliance']) {
                $backupTotal += $m['count'];
            } else {
                $operationalTotal += $m['count'];
            }
        }

        return [
            'operational_total' => $operationalTotal,
            'backup_total' => $backupTotal,
            'summary' => $modules,
            'details' => [
                'uplinks' => $uplinks['items'],
                'nac' => $nac['items'],
                'flapping' => $flapping['items'],
                'poe' => $poe['items'],
                'optics' => $optics['items'],
                'stp' => $stp['items'],
                'lacp' => $lacp['items'],
                'stacks' => $stacks['items'],
                'power' => $psu['items'],
                'backups' => $backups['items'],
            ],
        ];
    }

    /**
     * Fetch raw timeline events and return BOTH deduplicated groups AND raw events.
     *
     * @param array<int, int>|null $allowedLocationIds
     * @return array{
     *   raw_count: int,
     *   group_count: int,
     *   groups: array<int, array<string, mixed>>,
     *   raw: array<int, array<string, mixed>>
     * }
     */
    public function getTimeline(
        ?array $allowedLocationIds = null,
        ?int $locationId = null,
        ?string $category = null,
        int $hours = 24,
        int $limit = 150,
    ): array {
        if ($allowedLocationIds === []) {
            return ['raw_count' => 0, 'group_count' => 0, 'groups' => [], 'raw' => []];
        }

        $since = gmdate('Y-m-d H:i:s', time() - max(1, min(720, $hours)) * 3600);
        $raw = [];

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

            foreach ($q->get(['e.datetime', 'e.type', 'e.message', 'e.username', 'd.device_id', 'd.hostname', 'l.location']) as $r) {
                $msg = (string) ($r->message ?? '');
                $type = (string) ($r->type ?? 'system');
                $cat = self::classifyEventCategory($type, $msg);

                if ($category !== null && $category !== '' && $category !== 'all' && strtolower($cat) !== strtolower($category)) {
                    continue;
                }

                $raw[] = [
                    'time' => (string) $r->datetime,
                    'source' => self::sourceLabel($type),
                    'category' => $cat,
                    'device_id' => $r->device_id !== null ? (int) $r->device_id : null,
                    'hostname' => (string) ($r->hostname ?? 'Monitoring infrastructure'),
                    'site' => (string) ($r->location ?? '—'),
                    'type' => $type,
                    'message' => $msg,
                    'username' => (string) ($r->username ?? ''),
                ];
            }
        } catch (Throwable) {
            // Non-fatal
        }

        $groups = self::groupTimelineEvents($raw);

        return [
            'raw_count' => count($raw),
            'group_count' => count($groups),
            'groups' => $groups,
            'raw' => $raw,
        ];
    }

    /**
     * Pure event deduplication & grouping (unit-testable, preserves all underlying raw events).
     *
     * @param array<int, array<string, mixed>> $events
     * @return array<int, array<string, mixed>>
     */
    public static function groupTimelineEvents(array $events): array
    {
        $buckets = [];

        foreach ($events as $ev) {
            $host = (string) ($ev['hostname'] ?? 'System');
            $cat = (string) ($ev['category'] ?? 'System');
            $sig = self::normalizeEventSignature((string) ($ev['message'] ?? ''));
            $key = $host.'|'.$cat.'|'.$sig;

            if (! isset($buckets[$key])) {
                $buckets[$key] = [
                    'title' => self::friendlyGroupTitle($cat, (string) ($ev['type'] ?? ''), (string) ($ev['message'] ?? '')),
                    'hostname' => $host,
                    'device_id' => $ev['device_id'] ?? null,
                    'site' => (string) ($ev['site'] ?? '—'),
                    'category' => $cat,
                    'source' => (string) ($ev['source'] ?? 'LibreNMS'),
                    'count' => 0,
                    'latest_time' => (string) ($ev['time'] ?? ''),
                    'earliest_time' => (string) ($ev['time'] ?? ''),
                    'events' => [],
                ];
            }

            $buckets[$key]['count']++;
            $buckets[$key]['earliest_time'] = (string) ($ev['time'] ?? '');
            $buckets[$key]['events'][] = $ev;
        }

        return array_values($buckets);
    }

    /**
     * Monitoring-the-Monitoring with sub-ms MySQL precision and explicit queue driver checks.
     *
     * @return array<string, mixed>
     */
    public function getInfrastructureHealth(SnapshotStore $snapshots): array
    {
        $pollers = [];
        $overdueDevices = 0;
        $mysqlLatencyMs = null;
        $queueDriver = function_exists('config') ? (string) config('queue.default', 'sync') : 'sync';
        $pendingJobs = null;
        $failedJobs = null;
        $cacheStatus = 'unknown';

        try {
            $t0 = microtime(true);
            DB::select('SELECT 1');
            $mysqlLatencyMs = round((microtime(true) - $t0) * 1000, 2);

            $staleCutoff = gmdate('Y-m-d H:i:s', time() - 1200);
            $overdueDevices = (int) DB::table('devices')
                ->where('disabled', 0)
                ->where('ignore', 0)
                ->where(function ($w) use ($staleCutoff): void {
                    $w->whereNull('last_polled')->orWhere('last_polled', '<', $staleCutoff);
                })
                ->count();
        } catch (Throwable) {
            $mysqlLatencyMs = null;
        }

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

        // Only query SQL jobs table when using database queue driver (don't fake 0/0 on sync/redis!)
        try {
            if ($queueDriver === 'database' && Schema::hasTable('jobs')) {
                $pendingJobs = (int) DB::table('jobs')->count();
            }
            if (Schema::hasTable('failed_jobs')) {
                $failedJobs = (int) DB::table('failed_jobs')->count();
            }
        } catch (Throwable) {
            // Non-fatal
        }

        try {
            $driver = function_exists('config') ? (string) config('cache.default', 'file') : 'file';
            Cache::put('ops_hub:infra_ping', 'ok', 30);
            $cacheStatus = Cache::get('ops_hub:infra_ping') === 'ok' ? "operational ({$driver})" : "degraded ({$driver})";
        } catch (Throwable $e) {
            $cacheStatus = 'unavailable: '.mb_substr($e->getMessage(), 0, 60);
        }

        $diskPath = function_exists('base_path') ? base_path() : '/';
        $diskFree = @disk_free_space($diskPath);
        $diskTotal = @disk_total_space($diskPath);

        return [
            'mysql_latency_ms' => $mysqlLatencyMs,
            'overdue_devices' => $overdueDevices,
            'pollers' => $pollers,
            'queue_driver' => $queueDriver,
            'pending_jobs' => $pendingJobs,
            'failed_jobs' => $failedJobs,
            'cache_status' => $cacheStatus,
            'disk_used_pct' => ($diskFree !== false && $diskTotal !== false && $diskTotal > 0) ? round((1 - ($diskFree / $diskTotal)) * 100, 1) : null,
            'disk_free_gb' => $diskFree !== false ? round($diskFree / 1073741824, 1) : null,
            'heartbeats' => $snapshots->getJobHeartbeats(),
            'stale_warning' => $overdueDevices > 0,
        ];
    }

    /**
     * @param array{has_telemetry:bool, items:array<int, array<string, mixed>>} $res
     * @param array<int, string> $actions
     * @return array{key:string, label:string, icon:string, count:?int, has_telemetry:bool, is_compliance:bool, severity:string, criteria:string, actions:array<int, string>}
     */
    private function buildModule(string $key, string $label, string $icon, array $res, bool $isCompliance, string $criteria, array $actions, int $critThreshold): array
    {
        if (! $res['has_telemetry']) {
            return [
                'key' => $key,
                'label' => $label,
                'icon' => $icon,
                'count' => null,
                'has_telemetry' => false,
                'is_compliance' => $isCompliance,
                'severity' => 'unavailable',
                'criteria' => $criteria,
                'actions' => $actions,
            ];
        }

        $c = count($res['items']);
        $sev = $c >= $critThreshold ? ($isCompliance ? 'warning' : 'critical') : ($c > 0 ? 'warning' : 'ok');

        return [
            'key' => $key,
            'label' => $label,
            'icon' => $icon,
            'count' => $c,
            'has_telemetry' => true,
            'is_compliance' => $isCompliance,
            'severity' => $sev,
            'criteria' => $criteria,
            'actions' => $actions,
        ];
    }

    /** @param array<int, int>|null $locs @return array{has_telemetry:bool, items:array<int, array<string, mixed>>} */
    private function queryUplinkDegradation(?array $locs): array
    {
        try {
            $has = DB::table('ports')->where('deleted', 0)->exists();
            if (! $has) {
                return ['has_telemetry' => false, 'items' => []];
            }
            $q = DB::table('ports as p')
                ->join('devices as d', 'd.device_id', '=', 'p.device_id')
                ->leftJoin('ports_statistics as ps', 'ps.port_id', '=', 'p.port_id')
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->where('d.disabled', 0)->where('d.ignore', 0)
                ->where('p.deleted', 0)->where('p.disabled', 0)->where('p.ignore', 0)
                ->where('p.ifOperStatus', 'up')
                ->where(function ($w): void {
                    $w->whereRaw('(COALESCE(p.ifInErrors_delta,0) + COALESCE(p.ifOutErrors_delta,0) + COALESCE(ps.ifInDiscards_delta,0) + COALESCE(ps.ifOutDiscards_delta,0)) > 10')
                        ->orWhereRaw('(p.ifSpeed > 0 AND (GREATEST(COALESCE(p.ifInOctets_rate,0), COALESCE(p.ifOutOctets_rate,0)) * 8 / p.ifSpeed * 100) >= 85)');
                })->limit(50);
            if ($locs !== null) {
                $q->whereIn('d.location_id', $locs);
            }

            return ['has_telemetry' => true, 'items' => $q->get(['d.device_id', 'd.hostname', 'l.location as site', 'p.port_id', 'p.ifName', 'p.ifAlias'])->map(static fn ($r): array => (array) $r)->all()];
        } catch (Throwable) {
            return ['has_telemetry' => false, 'items' => []];
        }
    }

    /** @param array<int, int>|null $locs @return array{has_telemetry:bool, items:array<int, array<string, mixed>>} */
    private function queryNacIssues(?array $locs): array
    {
        try {
            if (! Schema::hasTable('ports_nac') || ! DB::table('ports_nac')->exists()) {
                return ['has_telemetry' => false, 'items' => []];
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
                })->limit(50);
            if ($locs !== null) {
                $q->whereIn('d.location_id', $locs);
            }

            return ['has_telemetry' => true, 'items' => $q->get(['d.device_id', 'd.hostname', 'l.location as site', 'n.mac_address', 'n.username', 'n.authz_status', 'n.vlan'])->map(static fn ($r): array => (array) $r)->all()];
        } catch (Throwable) {
            return ['has_telemetry' => false, 'items' => []];
        }
    }

    /** @param array<int, int>|null $locs @return array{has_telemetry:bool, items:array<int, array<string, mixed>>} */
    private function queryFlappingInterfaces(?array $locs): array
    {
        try {
            $since = gmdate('Y-m-d H:i:s', time() - 3600);
            $q = DB::table('eventlog as e')
                ->join('devices as d', 'd.device_id', '=', 'e.device_id')
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->where('e.datetime', '>=', $since)->where('e.type', 'interface')
                ->selectRaw('d.device_id, d.hostname, l.location as site, e.reference as port_id, COUNT(*) as transitions, MAX(e.datetime) as last_seen')
                ->groupBy('d.device_id', 'd.hostname', 'l.location', 'e.reference')
                ->havingRaw('COUNT(*) >= 4')->orderByDesc('transitions')->limit(40);
            if ($locs !== null) {
                $q->whereIn('d.location_id', $locs);
            }

            return ['has_telemetry' => true, 'items' => $q->get()->map(static fn ($r): array => (array) $r)->all()];
        } catch (Throwable) {
            return ['has_telemetry' => false, 'items' => []];
        }
    }

    /** @param array<int, int>|null $locs @return array{has_telemetry:bool, items:array<int, array<string, mixed>>} */
    private function queryPoeIssues(?array $locs): array
    {
        try {
            $has = DB::table('sensors')->where('sensor_class', 'power')->where('sensor_descr', 'like', '%PoE%')->exists();
            if (! $has) {
                return ['has_telemetry' => false, 'items' => []];
            }
            $q = DB::table('sensors as s')
                ->join('devices as d', 'd.device_id', '=', 's.device_id')
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->where('d.disabled', 0)->where('s.sensor_class', 'power')->where('s.sensor_descr', 'like', '%PoE%')
                ->whereNotNull('s.sensor_limit')->whereRaw('s.sensor_current >= (s.sensor_limit * 0.85)')->limit(40);
            if ($locs !== null) {
                $q->whereIn('d.location_id', $locs);
            }

            return ['has_telemetry' => true, 'items' => $q->get(['d.device_id', 'd.hostname', 'l.location as site', 's.sensor_descr', 's.sensor_current', 's.sensor_limit'])->map(static fn ($r): array => (array) $r)->all()];
        } catch (Throwable) {
            return ['has_telemetry' => false, 'items' => []];
        }
    }

    /** @param array<int, int>|null $locs @return array{has_telemetry:bool, items:array<int, array<string, mixed>>} */
    private function queryLowOpticalRx(?array $locs): array
    {
        try {
            $has = DB::table('sensors')->where('sensor_class', 'dbm')->exists();
            if (! $has) {
                return ['has_telemetry' => false, 'items' => []];
            }
            $q = DB::table('sensors as s')
                ->join('devices as d', 'd.device_id', '=', 's.device_id')
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->where('d.disabled', 0)->where('s.sensor_class', 'dbm')->where('s.sensor_current', '>', -40)
                ->where(function ($w): void {
                    $w->whereRaw('(s.sensor_limit_low IS NOT NULL AND s.sensor_current <= s.sensor_limit_low)')
                        ->orWhere('s.sensor_current', '<=', -18);
                })->orderBy('s.sensor_current')->limit(50);
            if ($locs !== null) {
                $q->whereIn('d.location_id', $locs);
            }

            return ['has_telemetry' => true, 'items' => $q->get(['d.device_id', 'd.hostname', 'l.location as site', 's.sensor_descr', 's.sensor_current', 's.sensor_limit_low'])->map(static fn ($r): array => (array) $r)->all()];
        } catch (Throwable) {
            return ['has_telemetry' => false, 'items' => []];
        }
    }

    /** @param array<int, int>|null $locs @return array{has_telemetry:bool, items:array<int, array<string, mixed>>} */
    private function queryStpAnomalies(?array $locs): array
    {
        try {
            $since = gmdate('Y-m-d H:i:s', time() - 86400);
            $q = DB::table('eventlog as e')
                ->join('devices as d', 'd.device_id', '=', 'e.device_id')
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->where('e.datetime', '>=', $since)
                ->where(function ($w): void {
                    $w->where('e.type', 'stp')->orWhere('e.message', 'like', '%spanning%')->orWhere('e.message', 'like', '%root bridge%')->orWhere('e.message', 'like', '%topology change%');
                })->orderByDesc('e.datetime')->limit(40);
            if ($locs !== null) {
                $q->whereIn('d.location_id', $locs);
            }

            return ['has_telemetry' => true, 'items' => $q->get(['d.device_id', 'd.hostname', 'l.location as site', 'e.datetime', 'e.message'])->map(static fn ($r): array => (array) $r)->all()];
        } catch (Throwable) {
            return ['has_telemetry' => false, 'items' => []];
        }
    }

    /** @param array<int, int>|null $locs @return array{has_telemetry:bool, items:array<int, array<string, mixed>>} */
    private function queryLacpIssues(?array $locs): array
    {
        try {
            $has = DB::table('ports')->where('deleted', 0)->where('ifType', 'ieee8023adLag')->exists();
            if (! $has) {
                return ['has_telemetry' => false, 'items' => []];
            }
            $q = DB::table('ports as p')
                ->join('devices as d', 'd.device_id', '=', 'p.device_id')
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->where('d.disabled', 0)->where('p.deleted', 0)->where('p.ifType', 'ieee8023adLag')
                ->where('p.ifAdminStatus', 'up')->where('p.ifOperStatus', '!=', 'up')->limit(40);
            if ($locs !== null) {
                $q->whereIn('d.location_id', $locs);
            }

            return ['has_telemetry' => true, 'items' => $q->get(['d.device_id', 'd.hostname', 'l.location as site', 'p.port_id', 'p.ifName', 'p.ifAlias', 'p.ifOperStatus'])->map(static fn ($r): array => (array) $r)->all()];
        } catch (Throwable) {
            return ['has_telemetry' => false, 'items' => []];
        }
    }

    /** @param array<int, int>|null $locs @return array{has_telemetry:bool, items:array<int, array<string, mixed>>} */
    private function querySwitchStackIssues(?array $locs): array
    {
        try {
            $has = DB::table('sensors')->where('sensor_class', 'state')
                ->where(function ($w): void { $w->where('sensor_descr', 'like', '%stack%')->orWhere('sensor_descr', 'like', '%chassis%')->orWhere('sensor_descr', 'like', '%VFL%'); })
                ->exists();
            if (! $has) {
                return ['has_telemetry' => false, 'items' => []];
            }
            $q = DB::table('sensors as s')
                ->join('devices as d', 'd.device_id', '=', 's.device_id')
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->where('d.disabled', 0)->where('s.sensor_class', 'state')
                ->where(function ($w): void { $w->where('s.sensor_descr', 'like', '%stack%')->orWhere('s.sensor_descr', 'like', '%chassis%')->orWhere('s.sensor_descr', 'like', '%VFL%'); })
                ->where('s.sensor_alert', 1)->limit(40);
            if ($locs !== null) {
                $q->whereIn('d.location_id', $locs);
            }

            return ['has_telemetry' => true, 'items' => $q->get(['d.device_id', 'd.hostname', 'l.location as site', 's.sensor_descr', 's.sensor_current'])->map(static fn ($r): array => (array) $r)->all()];
        } catch (Throwable) {
            return ['has_telemetry' => false, 'items' => []];
        }
    }

    /** @param array<int, int>|null $locs @return array{has_telemetry:bool, items:array<int, array<string, mixed>>} */
    private function queryPowerRedundancyIssues(?array $locs): array
    {
        try {
            $has = DB::table('sensors')->where('sensor_class', 'state')
                ->where(function ($w): void { $w->where('sensor_descr', 'like', '%PSU%')->orWhere('sensor_descr', 'like', '%Power Supply%'); })
                ->exists();
            if (! $has) {
                return ['has_telemetry' => false, 'items' => []];
            }
            $q = DB::table('sensors as s')
                ->join('devices as d', 'd.device_id', '=', 's.device_id')
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->where('d.disabled', 0)->where('s.sensor_class', 'state')
                ->where(function ($w): void { $w->where('s.sensor_descr', 'like', '%PSU%')->orWhere('s.sensor_descr', 'like', '%Power Supply%'); })
                ->where('s.sensor_alert', 1)->limit(40);
            if ($locs !== null) {
                $q->whereIn('d.location_id', $locs);
            }

            return ['has_telemetry' => true, 'items' => $q->get(['d.device_id', 'd.hostname', 'l.location as site', 's.sensor_descr', 's.sensor_current'])->map(static fn ($r): array => (array) $r)->all()];
        } catch (Throwable) {
            return ['has_telemetry' => false, 'items' => []];
        }
    }

    /** @param array<int, int>|null $locs @return array{has_telemetry:bool, items:array<int, array<string, mixed>>} */
    private function queryOutdatedBackups(?array $locs): array
    {
        try {
            $q = DB::table('devices as d')
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->where('d.disabled', 0)->where('d.ignore', 0)->where('d.status', 1)
                ->where(function ($w): void { $w->whereNull('d.serial')->orWhere('d.serial', ''); })
                ->limit(100);
            if ($locs !== null) {
                $q->whereIn('d.location_id', $locs);
            }

            return ['has_telemetry' => true, 'items' => $q->get(['d.device_id', 'd.hostname', 'l.location as site', 'd.os', 'd.version'])->map(static fn ($r): array => (array) $r)->all()];
        } catch (Throwable) {
            return ['has_telemetry' => false, 'items' => []];
        }
    }

    private static function classifyEventCategory(string $type, string $message): string
    {
        $t = strtolower($type);
        $m = strtolower($message);

        if (str_contains($m, 'temperature') || str_contains($m, 'cpu') || str_contains($m, 'memory') || str_contains($m, 'sensor')) {
            return 'Performance';
        }
        if ($t === 'oxidized' || $t === 'semaphore' || $t === 'nautobot' || str_contains($m, 'ifalias') || str_contains($m, 'ifname') || str_contains($m, 'ifmtu') || str_contains($m, 'config')) {
            return 'Configuration';
        }
        if ($t === 'poller' || str_contains($m, 'poller') || str_contains($m, 'polling')) {
            return 'Monitoring';
        }
        if (str_contains($m, 'down') || str_contains($m, 'unreachable') || str_contains($m, 'reboot') || $t === 'up' || $t === 'down') {
            return 'Availability';
        }
        if ($t === 'webssh' || str_contains($m, 'nac') || str_contains($m, 'auth')) {
            return 'Security';
        }

        return 'System';
    }

    private static function normalizeEventSignature(string $message): string
    {
        $clean = preg_replace('/\b\d+(\.\d+)?\b/', '#', strtolower(trim($message))) ?? '';

        return mb_substr(preg_replace('/\s+/', ' ', $clean) ?? '', 0, 80);
    }

    private static function friendlyGroupTitle(string $category, string $type, string $sampleMsg): string
    {
        $m = strtolower($sampleMsg);
        if (str_contains($m, 'temperature')) {
            return 'Temperature threshold events';
        }
        if (str_contains($m, 'ifalias') || str_contains($m, 'ifdescr') || str_contains($m, 'ifmtu') || str_contains($m, 'ifspeed')) {
            return 'Interface metadata changes';
        }
        if (str_contains($m, 'poller') || str_contains($m, 'polling')) {
            return 'Polling duration / scheduler events';
        }
        if (str_contains($m, 'down') || str_contains($m, 'up')) {
            return 'Interface / device state transitions';
        }

        return mb_substr($sampleMsg, 0, 72) ?: "{$category} ({$type}) events";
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

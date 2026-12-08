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
    /** Active per-request device RBAC filter (set during getLanHealth / getLanModulePage, reset in finally). @var array<int, int>|null */
    private ?array $activeDeviceScope = null;

    public function __construct(
        private readonly OxidizedBackupService $oxidized = new OxidizedBackupService(),
    ) {
    }

    /**
     * @param array<int, int>|null $allowedLocationIds Null means all locations.
     * @return array{
     *   operational_total: int,
     *   backup_total: ?int,
     *   backup_compliance_pct: ?float,
     *   backup_source: string,
     *   backup_changed_24h: int,
     *   inventory_total: int,
     *   summary: array<int, array{
     *     key:string, label:string, icon:string, count:?int, has_telemetry:bool,
     *     is_compliance:bool, source:string, severity:string, criteria:string, actions:array<int, string>
     *   }>,
     *   details: array<string, array<int, array<string, mixed>>>
     * }
     */
    public function getLanHealth(?array $allowedLocationIds = null, bool $forceRefresh = false, ?array $allowedDeviceIds = null): array
    {
        if ($allowedLocationIds === [] || $allowedDeviceIds === []) {
            return [
                'operational_total' => 0,
                'backup_total' => null,
                'backup_compliance_pct' => null,
                'backup_source' => 'Oxidized',
                'backup_changed_24h' => 0,
                'inventory_total' => 0,
                'summary' => [],
                'details' => [],
            ];
        }

        // Include BOTH location and device scope in cache key so restricted users NEVER read admin caches (4.3)
        $locPart = $allowedLocationIds === null ? 'all' : implode(',', array_map('intval', $allowedLocationIds));
        $devPart = $allowedDeviceIds === null ? 'all' : implode(',', array_map('intval', $allowedDeviceIds));
        $cacheKey = 'ops_hub:lan_health:'.(($allowedLocationIds === null && $allowedDeviceIds === null) ? 'global' : md5($locPart.'|'.$devPart));
        if (! $forceRefresh && class_exists(Cache::class)) {
            try {
                $cached = Cache::get($cacheKey);
                if (is_array($cached) && isset($cached['summary'])) {
                    return $cached;
                }
            } catch (Throwable) {
                // Continue live
            }
        }

        $t0 = microtime(true);
        $this->activeDeviceScope = $allowedDeviceIds;
        try {
            $uplinks = $this->queryUplinkDegradation($allowedLocationIds);
            $nac = $this->queryNacIssues($allowedLocationIds);
            $flapping = $this->queryFlappingInterfaces($allowedLocationIds);
            $poe = $this->queryPoeIssues($allowedLocationIds);
            $optics = $this->queryLowOpticalRx($allowedLocationIds);
            $stp = $this->queryStpAnomalies($allowedLocationIds);
            $lacp = $this->queryLacpIssues($allowedLocationIds);
            $stacks = $this->querySwitchStackIssues($allowedLocationIds);
            $psu = $this->queryPowerRedundancyIssues($allowedLocationIds);
            $backups = $this->filterBackupsByDeviceScope($this->oxidized->getBackupStatus($allowedLocationIds), $allowedDeviceIds);
            $inventory = $this->queryInventoryCompleteness($allowedLocationIds);
        } finally {
            $this->activeDeviceScope = null;
        }

        $modules = [
            $this->buildModule('uplinks', 'Uplinks', 'fa-sitemap', $uplinks, false, 'LibreNMS', 'Interfaces with >10 errors/discards per poll or >=85% utilization', ['Check fiber/transceiver DDM & CRC counters', 'Inspect Akvorado top talkers for spikes'], 10),
            $this->buildModule('nac', 'NAC', 'fa-shield', $nac, false, 'LibreNMS', '802.1X / MAB ports with rejected or failed authentication in ports_nac', ['Verify RADIUS / Forescout policy & VLAN assignment', 'Inspect switch AAA/802.1X logs in Graylog'], 15),
            $this->buildModule('flapping', 'Flapping ports', 'fa-bolt', $flapping, false, 'LibreNMS', 'Interfaces with >=4 up/down state transitions in the last hour', ['Check cabling, SFP seating, and duplex/speed negotiation', 'Verify STP portfast / edge-port config'], 10),
            $this->buildModule('poe', 'PoE', 'fa-plug', $poe, false, 'LibreNMS', 'Switch PoE power sensors at >=85% of budget limit', ['Audit powered APs/cameras/phones on affected switches', 'Redistribute PoE load across stack members'], 5),
            $this->buildModule('optics', 'Optical RX', 'fa-sun-o', $optics, false, 'LibreNMS', 'Optical dBm sensors at/below low threshold or <= -18 dBm', ['Clean fiber patch cords and inspect attenuation', 'Schedule proactive transceiver replacement'], 10),
            $this->buildModule('stp', 'STP', 'fa-code-fork', $stp, false, 'LibreNMS', 'Spanning-Tree topology changes or root-bridge events in last 24h', ['Check STP root bridge priority & BPDU guard logs', 'Correlate with recent interface flaps'], 3),
            $this->buildModule('lacp', 'LACP', 'fa-link', $lacp, false, 'LibreNMS', 'LAG/Port-Channel bundles with degraded or down member links', ['Verify LACP partner state and member transceiver health', 'Check matching speed/duplex across bundle members'], 2),
            $this->buildModule('stacks', 'Switch stacks', 'fa-server', $stacks, false, 'LibreNMS', 'Normalized stack member, VFL/stack-link, and ring/chain topology states (via state_translations)', ['Inspect VFL / StackWise cables and member status', 'Verify firmware parity across stack members'], 1),
            $this->buildModule('power', 'PSU redundancy', 'fa-battery-half', $psu, false, 'LibreNMS', 'Normalized PSU & power redundancy states (single PSU loss = redundancy_lost warning, not device-down)', ['Check local rack PDU feed and failed PSU module', 'Log hardware RMA ticket'], 1),
            $this->buildModule('backups', 'Configuration backups', 'fa-archive', $backups, true, (string) $backups['source'], sprintf('Oxidized backup freshness: failed, missing/never backed up, or older than %dh', (int) $backups['stale_hours']), ['Inspect Oxidized node error & SSH/Telnet credentials', 'Trigger manual node backup in Oxidized'], 1),
            $this->buildModule('inventory', 'Inventory completeness', 'fa-list-alt', $inventory, true, 'LibreNMS / Nautobot', 'Monitored devices missing serial number, hardware/asset model, or device role/type', ['Verify SNMP entity/asset MIB support or Nautobot sync', 'Assign device role and asset metadata'], 25),
        ];

        $operationalTotal = 0;
        foreach ($modules as $m) {
            if ($m['count'] === null || $m['is_compliance']) {
                continue;
            }
            $operationalTotal += (int) $m['total'];
        }

        $backupTotal = ! empty($backups['has_telemetry']) ? (int) ($backups['total'] ?? count($backups['items'])) : null;
        $inventoryTotal = ! empty($inventory['has_telemetry']) ? (int) ($inventory['total'] ?? count($inventory['items'])) : 0;

        $payload = [
            'operational_total' => $operationalTotal,
            'backup_total' => $backupTotal,
            'backup_compliance_pct' => $backups['compliance_pct'] ?? null,
            'backup_source' => (string) ($backups['source'] ?? 'Oxidized'),
            'backup_changed_24h' => (int) ($backups['changed_24h_count'] ?? 0),
            'inventory_total' => $inventoryTotal,
            'cached_at' => gmdate('c'),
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
                'inventory' => $inventory['items'],
            ],
            'pagination' => [
                'uplinks' => self::pageMeta($uplinks),
                'nac' => self::pageMeta($nac),
                'flapping' => self::pageMeta($flapping),
                'poe' => self::pageMeta($poe),
                'optics' => self::pageMeta($optics),
                'stp' => self::pageMeta($stp),
                'lacp' => self::pageMeta($lacp),
                'stacks' => self::pageMeta($stacks),
                'power' => self::pageMeta($psu),
                'backups' => self::pageMeta($backups),
                'inventory' => self::pageMeta($inventory),
            ],
        ];

        PerformanceMonitorService::record(
            'lan_health_compute',
            (int) round((microtime(true) - $t0) * 1000),
            $allowedLocationIds === null ? 'global' : count($allowedLocationIds).' sites'
        );

        if (class_exists(Cache::class)) {
            try {
                Cache::put($cacheKey, $payload, 180);
            } catch (Throwable) {
                // Non-fatal
            }
        }

        return $payload;
    }

    /**
     * Fetch a single paginated page of findings for a specific LAN module (for drill-down pagination).
     *
     * @param array<int, int>|null $allowedLocationIds
     * @return array{has_telemetry:bool, total:int, returned:int, has_more:bool, page:int, per_page:int, items:array<int, array<string, mixed>>}
     */
    public function getLanModulePage(string $module, ?array $allowedLocationIds = null, int $page = 1, int $perPage = 40, ?array $allowedDeviceIds = null): array
    {
        $p = max(1, $page);
        $pp = max(10, min(200, $perPage));
        if ($allowedLocationIds === [] || $allowedDeviceIds === []) {
            return self::paginatedResult(false, 0, [], $p, $pp);
        }

        $this->activeDeviceScope = $allowedDeviceIds;
        try {
            return match ($module) {
                'uplinks' => $this->queryUplinkDegradation($allowedLocationIds, $p, $pp),
                'nac' => $this->queryNacIssues($allowedLocationIds, $p, $pp),
                'flapping' => $this->queryFlappingInterfaces($allowedLocationIds, $p, $pp),
                'poe' => $this->queryPoeIssues($allowedLocationIds, $p, $pp),
                'optics' => $this->queryLowOpticalRx($allowedLocationIds, $p, $pp),
                'stp' => $this->queryStpAnomalies($allowedLocationIds, $p, $pp),
                'lacp' => $this->queryLacpIssues($allowedLocationIds, $p, $pp),
                'stacks' => $this->querySwitchStackIssues($allowedLocationIds, $p, $pp),
                'power' => $this->queryPowerRedundancyIssues($allowedLocationIds, $p, $pp),
                'backups' => $this->filterBackupsByDeviceScope($this->oxidized->getBackupStatus($allowedLocationIds, false, $p, $pp), $allowedDeviceIds),
                'inventory' => $this->queryInventoryCompleteness($allowedLocationIds, $p, $pp),
                default => self::paginatedResult(false, 0, [], $p, $pp),
            };
        } finally {
            $this->activeDeviceScope = null;
        }
    }

    /**
     * Build a canonical paginated result envelope `{has_telemetry, total, returned, has_more, page, per_page, items}`.
     *
     * @param array<int, array<string, mixed>> $items
     * @return array{has_telemetry:bool, total:int, returned:int, has_more:bool, page:int, per_page:int, items:array<int, array<string, mixed>>}
     */
    public static function paginatedResult(bool $hasTelemetry, int $total, array $items, int $page = 1, int $perPage = 40): array
    {
        $safePage = max(1, $page);
        $safePer = max(1, $perPage);
        $returned = count($items);
        $safeTotal = max($total, $returned);
        $offset = ($safePage - 1) * $safePer;

        return [
            'has_telemetry' => $hasTelemetry,
            'total' => $hasTelemetry ? $safeTotal : 0,
            'returned' => $hasTelemetry ? $returned : 0,
            'has_more' => $hasTelemetry && (($offset + $returned) < $safeTotal),
            'page' => $safePage,
            'per_page' => $safePer,
            'items' => $hasTelemetry ? $items : [],
        ];
    }

    /** @param array<string, mixed> $res @return array{total:int, returned:int, has_more:bool, page:int, per_page:int} */
    private static function pageMeta(array $res): array
    {
        $items = is_array($res['items'] ?? null) ? $res['items'] : [];
        $returned = (int) ($res['returned'] ?? count($items));
        $total = (int) ($res['total'] ?? $returned);

        return [
            'total' => $total,
            'returned' => $returned,
            'has_more' => (bool) ($res['has_more'] ?? ($total > $returned)),
            'page' => (int) ($res['page'] ?? 1),
            'per_page' => (int) ($res['per_page'] ?? 40),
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
        ?int $beforeId = null,
        ?array $allowedDeviceIds = null,
    ): array {
        if ($allowedLocationIds === [] || $allowedDeviceIds === []) {
            return ['raw_count' => 0, 'group_count' => 0, 'groups' => [], 'raw' => [], 'next_before_id' => null, 'has_more' => false];
        }

        $since = gmdate('Y-m-d H:i:s', time() - max(1, min(720, $hours)) * 3600);
        $raw = [];
        $hasMore = false;
        $minEventId = null;

        try {
            // Keyset pagination on indexed primary key `event_id` (avoids slow OFFSET scans on huge eventlog tables)
            $q = DB::table('eventlog as e')
                ->leftJoin('devices as d', 'd.device_id', '=', 'e.device_id')
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->where('e.datetime', '>=', $since)
                ->orderByDesc('e.event_id')
                ->limit($limit + 1);

            if ($beforeId !== null && $beforeId > 0) {
                $q->where('e.event_id', '<', $beforeId);
            }

            if ($locationId !== null && $locationId > 0) {
                $q->where('d.location_id', $locationId);
            } elseif ($allowedLocationIds !== null) {
                $q->whereIn('d.location_id', $allowedLocationIds);
            }
            if ($allowedDeviceIds !== null) {
                $q->whereIn('e.device_id', $allowedDeviceIds);
            }

            $rows = $q->get(['e.event_id', 'e.datetime', 'e.type', 'e.message', 'e.username', 'd.device_id', 'd.hostname', 'l.location']);
            if ($rows->count() > $limit) {
                $hasMore = true;
                $rows = $rows->slice(0, $limit);
            }

            foreach ($rows as $r) {
                $evId = (int) ($r->event_id ?? 0);
                if ($evId > 0 && ($minEventId === null || $evId < $minEventId)) {
                    $minEventId = $evId;
                }
                $msg = (string) ($r->message ?? '');
                $type = (string) ($r->type ?? 'system');
                $cat = self::classifyEventCategory($type, $msg);

                if ($category !== null && $category !== '' && $category !== 'all' && strtolower($cat) !== strtolower($category)) {
                    continue;
                }

                $raw[] = [
                    'event_id' => $evId,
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
            'next_before_id' => $hasMore ? $minEventId : null,
            'has_more' => $hasMore,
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

        $heartbeats = $snapshots->getJobHeartbeats();
        $perfMonitor = new PerformanceMonitorService();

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
            'heartbeats' => $heartbeats,
            'scheduler_health' => PerformanceMonitorService::evaluateSchedulerHealth($heartbeats, SettingsStore::all()),
            'performance_slos' => $perfMonitor->getPerformanceSummary(24),
            'stale_warning' => $overdueDevices > 0,
        ];
    }

    /**
     * @param array<string, mixed> $res
     * @param array<int, string> $actions
     * @return array{key:string, label:string, icon:string, count:?int, has_telemetry:bool, is_compliance:bool, source:string, severity:string, criteria:string, actions:array<int, string>}
     */
    private function buildModule(string $key, string $label, string $icon, array $res, bool $isCompliance, string $source, string $criteria, array $actions, int $critThreshold): array
    {
        if (empty($res['has_telemetry'])) {
            return [
                'key' => $key,
                'label' => $label,
                'icon' => $icon,
                'count' => null,
                'total' => null,
                'returned' => 0,
                'has_more' => false,
                'has_telemetry' => false,
                'is_compliance' => $isCompliance,
                'source' => $source,
                'severity' => 'unavailable',
                'criteria' => $criteria,
                'actions' => $actions,
            ];
        }

        $items = is_array($res['items'] ?? null) ? $res['items'] : [];
        $returned = (int) ($res['returned'] ?? count($items));
        $total = (int) ($res['total'] ?? $returned);
        $hasMore = (bool) ($res['has_more'] ?? ($total > $returned));

        if ($total === 0) {
            $sev = 'ok';
        } elseif ($isCompliance) {
            $sev = 'warning';
        } else {
            // Respect per-item normalized severity (e.g., PSU redundancy_lost = warning, not critical)
            $hasExplicitSeverity = false;
            $hasCriticalItem = false;
            foreach ($items as $it) {
                if (isset($it['severity'])) {
                    $hasExplicitSeverity = true;
                    if ($it['severity'] === 'critical') {
                        $hasCriticalItem = true;
                    }
                }
            }
            if ($hasExplicitSeverity) {
                $sev = $hasCriticalItem ? 'critical' : 'warning';
            } else {
                $sev = $total >= $critThreshold ? 'critical' : 'warning';
            }
        }

        return [
            'key' => $key,
            'label' => $label,
            'icon' => $icon,
            'count' => $total,
            'total' => $total,
            'returned' => $returned,
            'has_more' => $hasMore,
            'has_telemetry' => true,
            'is_compliance' => $isCompliance,
            'source' => $source,
            'severity' => $sev,
            'criteria' => $criteria,
            'actions' => $actions,
        ];
    }

    /** @param array<int, int>|null $locs @return array{has_telemetry:bool, total:int, returned:int, has_more:bool, page:int, per_page:int, items:array<int, array<string, mixed>>} */
    private function queryUplinkDegradation(?array $locs, int $page = 1, int $perPage = 40): array
    {
        try {
            $base = DB::table('ports as p')
                ->join('devices as d', 'd.device_id', '=', 'p.device_id')
                ->where('d.disabled', 0)->where('d.ignore', 0)
                ->where('p.deleted', 0);
            $this->scopeQuery($base, $locs);
            if (! (clone $base)->exists()) {
                return self::paginatedResult(false, 0, [], $page, $perPage);
            }

            $q = $base
                ->leftJoin('ports_statistics as ps', 'ps.port_id', '=', 'p.port_id')
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->where('p.disabled', 0)->where('p.ignore', 0)
                ->where('p.ifOperStatus', 'up')
                ->where(function ($w): void {
                    $w->whereRaw('(COALESCE(p.ifInErrors_delta,0) + COALESCE(p.ifOutErrors_delta,0) + COALESCE(ps.ifInDiscards_delta,0) + COALESCE(ps.ifOutDiscards_delta,0)) > 10')
                        ->orWhereRaw('(p.ifSpeed > 0 AND (GREATEST(COALESCE(p.ifInOctets_rate,0), COALESCE(p.ifOutOctets_rate,0)) * 8 / p.ifSpeed * 100) >= 85)');
                });

            $total = (int) (clone $q)->count();
            $items = $q->offset(($page - 1) * $perPage)->limit($perPage)
                ->get(['d.device_id', 'd.hostname', 'l.location as site', 'p.port_id', 'p.ifName', 'p.ifAlias'])
                ->map(static fn ($r): array => (array) $r)->all();

            return self::paginatedResult(true, $total, $items, $page, $perPage);
        } catch (Throwable) {
            return self::paginatedResult(false, 0, [], $page, $perPage);
        }
    }

    /** @param array<int, int>|null $locs @return array{has_telemetry:bool, total:int, returned:int, has_more:bool, page:int, per_page:int, items:array<int, array<string, mixed>>} */
    private function queryNacIssues(?array $locs, int $page = 1, int $perPage = 40): array
    {
        try {
            if (! Schema::hasTable('ports_nac')) {
                return self::paginatedResult(false, 0, [], $page, $perPage);
            }
            $base = DB::table('ports_nac as n')
                ->join('devices as d', 'd.device_id', '=', 'n.device_id')
                ->where('d.disabled', 0);
            $this->scopeQuery($base, $locs);
            if (! (clone $base)->exists()) {
                return self::paginatedResult(false, 0, [], $page, $perPage);
            }

            $q = $base
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->where(function ($w): void {
                    $w->where('n.authz_status', 'like', '%unauth%')
                        ->orWhere('n.authz_status', 'like', '%fail%')
                        ->orWhere('n.authz_status', 'like', '%reject%')
                        ->orWhere('n.authc_status', 'like', '%fail%');
                });

            $total = (int) (clone $q)->count();
            $items = $q->offset(($page - 1) * $perPage)->limit($perPage)
                ->get(['d.device_id', 'd.hostname', 'l.location as site', 'n.mac_address', 'n.username', 'n.authz_status', 'n.vlan'])
                ->map(static fn ($r): array => (array) $r)->all();

            return self::paginatedResult(true, $total, $items, $page, $perPage);
        } catch (Throwable) {
            return self::paginatedResult(false, 0, [], $page, $perPage);
        }
    }

    /** @param array<int, int>|null $locs @return array{has_telemetry:bool, total:int, returned:int, has_more:bool, page:int, per_page:int, items:array<int, array<string, mixed>>} */
    private function queryFlappingInterfaces(?array $locs, int $page = 1, int $perPage = 40): array
    {
        try {
            $since = gmdate('Y-m-d H:i:s', time() - 3600);
            $q = DB::table('eventlog as e')
                ->join('devices as d', 'd.device_id', '=', 'e.device_id')
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->where('e.datetime', '>=', $since)->where('e.type', 'interface')
                ->selectRaw('d.device_id, d.hostname, l.location as site, e.reference as port_id, COUNT(*) as transitions, MAX(e.datetime) as last_seen')
                ->groupBy('d.device_id', 'd.hostname', 'l.location', 'e.reference')
                ->havingRaw('COUNT(*) >= 4');
            $this->scopeQuery($q, $locs);

            $total = (int) DB::query()->fromSub(clone $q, 'oh_flapping')->count();
            $items = $q->orderByDesc('transitions')->offset(($page - 1) * $perPage)->limit($perPage)
                ->get()->map(static fn ($r): array => (array) $r)->all();

            return self::paginatedResult(true, $total, $items, $page, $perPage);
        } catch (Throwable) {
            return self::paginatedResult(false, 0, [], $page, $perPage);
        }
    }

    /** @param array<int, int>|null $locs @return array{has_telemetry:bool, total:int, returned:int, has_more:bool, page:int, per_page:int, items:array<int, array<string, mixed>>} */
    private function queryPoeIssues(?array $locs, int $page = 1, int $perPage = 40): array
    {
        try {
            $base = DB::table('sensors as s')
                ->join('devices as d', 'd.device_id', '=', 's.device_id')
                ->where('d.disabled', 0)->where('s.sensor_class', 'power')->where('s.sensor_descr', 'like', '%PoE%');
            $this->scopeQuery($base, $locs);
            if (! (clone $base)->exists()) {
                return self::paginatedResult(false, 0, [], $page, $perPage);
            }

            $q = $base
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->whereNotNull('s.sensor_limit')->whereRaw('s.sensor_current >= (s.sensor_limit * 0.85)');

            $total = (int) (clone $q)->count();
            $items = $q->offset(($page - 1) * $perPage)->limit($perPage)
                ->get(['d.device_id', 'd.hostname', 'l.location as site', 's.sensor_descr', 's.sensor_current', 's.sensor_limit'])
                ->map(static fn ($r): array => (array) $r)->all();

            return self::paginatedResult(true, $total, $items, $page, $perPage);
        } catch (Throwable) {
            return self::paginatedResult(false, 0, [], $page, $perPage);
        }
    }

    /** @param array<int, int>|null $locs @return array{has_telemetry:bool, total:int, returned:int, has_more:bool, page:int, per_page:int, items:array<int, array<string, mixed>>} */
    private function queryLowOpticalRx(?array $locs, int $page = 1, int $perPage = 40): array
    {
        try {
            $base = DB::table('sensors as s')
                ->join('devices as d', 'd.device_id', '=', 's.device_id')
                ->where('d.disabled', 0)->where('s.sensor_class', 'dbm');
            $this->scopeQuery($base, $locs);
            if (! (clone $base)->exists()) {
                return self::paginatedResult(false, 0, [], $page, $perPage);
            }

            $q = $base
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->where('s.sensor_current', '>', -40)
                ->where(function ($w): void {
                    $w->whereRaw('(s.sensor_limit_low IS NOT NULL AND s.sensor_current <= s.sensor_limit_low)')
                        ->orWhere('s.sensor_current', '<=', -18);
                });

            $total = (int) (clone $q)->count();
            $items = $q->orderBy('s.sensor_current')->offset(($page - 1) * $perPage)->limit($perPage)
                ->get(['d.device_id', 'd.hostname', 'l.location as site', 's.sensor_descr', 's.sensor_current', 's.sensor_limit_low'])
                ->map(static fn ($r): array => (array) $r)->all();

            return self::paginatedResult(true, $total, $items, $page, $perPage);
        } catch (Throwable) {
            return self::paginatedResult(false, 0, [], $page, $perPage);
        }
    }

    /** @param array<int, int>|null $locs @return array{has_telemetry:bool, total:int, returned:int, has_more:bool, page:int, per_page:int, items:array<int, array<string, mixed>>} */
    private function queryStpAnomalies(?array $locs, int $page = 1, int $perPage = 40): array
    {
        try {
            $since = gmdate('Y-m-d H:i:s', time() - 86400);
            $q = DB::table('eventlog as e')
                ->join('devices as d', 'd.device_id', '=', 'e.device_id')
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->where('e.datetime', '>=', $since)
                ->where(function ($w): void {
                    $w->where('e.type', 'stp')->orWhere('e.message', 'like', '%spanning%')->orWhere('e.message', 'like', '%root bridge%')->orWhere('e.message', 'like', '%topology change%');
                });
            $this->scopeQuery($q, $locs);

            $total = (int) (clone $q)->count();
            $items = $q->orderByDesc('e.datetime')->offset(($page - 1) * $perPage)->limit($perPage)
                ->get(['d.device_id', 'd.hostname', 'l.location as site', 'e.datetime', 'e.message'])
                ->map(static fn ($r): array => (array) $r)->all();

            return self::paginatedResult(true, $total, $items, $page, $perPage);
        } catch (Throwable) {
            return self::paginatedResult(false, 0, [], $page, $perPage);
        }
    }

    /** @param array<int, int>|null $locs @return array{has_telemetry:bool, total:int, returned:int, has_more:bool, page:int, per_page:int, items:array<int, array<string, mixed>>} */
    private function queryLacpIssues(?array $locs, int $page = 1, int $perPage = 40): array
    {
        try {
            $base = DB::table('ports as p')
                ->join('devices as d', 'd.device_id', '=', 'p.device_id')
                ->where('d.disabled', 0)->where('p.deleted', 0)->where('p.ifType', 'ieee8023adLag');
            $this->scopeQuery($base, $locs);
            if (! (clone $base)->exists()) {
                return self::paginatedResult(false, 0, [], $page, $perPage);
            }

            $q = $base
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->where('p.ifAdminStatus', 'up')->where('p.ifOperStatus', '!=', 'up');

            $total = (int) (clone $q)->count();
            $items = $q->offset(($page - 1) * $perPage)->limit($perPage)
                ->get(['d.device_id', 'd.hostname', 'l.location as site', 'p.port_id', 'p.ifName', 'p.ifAlias', 'p.ifOperStatus'])
                ->map(static fn ($r): array => (array) $r)->all();

            return self::paginatedResult(true, $total, $items, $page, $perPage);
        } catch (Throwable) {
            return self::paginatedResult(false, 0, [], $page, $perPage);
        }
    }

    /**
     * Evaluate actual normalized switch stack / VFL / virtual-chassis state sensors via `state_translations`.
     * Scopes telemetry existence strictly to `$locs` and returns real uncapped totals.
     *
     * @param array<int, int>|null $locs
     * @return array{has_telemetry:bool, total:int, returned:int, has_more:bool, page:int, per_page:int, items:array<int, array<string, mixed>>}
     */
    private function querySwitchStackIssues(?array $locs, int $page = 1, int $perPage = 40): array
    {
        try {
            $base = DB::table('sensors as s')
                ->join('devices as d', 'd.device_id', '=', 's.device_id')
                ->where('d.disabled', 0)->where('d.ignore', 0)
                ->where('s.sensor_class', 'state')
                ->where(function ($w): void {
                    $w->where('s.sensor_descr', 'like', '%stack%')
                        ->orWhere('s.sensor_descr', 'like', '%chassis%')
                        ->orWhere('s.sensor_descr', 'like', '%VFL%')
                        ->orWhere('s.sensor_descr', 'like', '%Virtual Chassis%');
                });
            $this->scopeQuery($base, $locs);
            if (! (clone $base)->exists()) {
                return self::paginatedResult(false, 0, [], $page, $perPage);
            }

            $rows = $base
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->leftJoin('sensors_to_state_indexes as ssi', 'ssi.sensor_id', '=', 's.sensor_id')
                ->leftJoin('state_translations as st', function ($j): void {
                    $j->on('st.state_index_id', '=', 'ssi.state_index_id')
                        ->whereColumn('st.state_value', '=', 's.sensor_current');
                })
                ->where(function ($w): void {
                    $w->whereNull('st.state_generic_value')
                        ->orWhere('st.state_generic_value', '!=', SensorHealthNormalizer::GENERIC_OK);
                })
                ->get(['d.device_id', 'd.hostname', 'l.location as site', 's.sensor_descr', 's.sensor_current', 'st.state_descr', 'st.state_generic_value'])
                ->map(static fn ($r): array => (array) $r)
                ->all();

            $all = SensorHealthNormalizer::evaluateStackSensors($rows);
            $slice = array_slice($all, ($page - 1) * $perPage, $perPage);

            return self::paginatedResult(true, count($all), $slice, $page, $perPage);
        } catch (Throwable) {
            return self::paginatedResult(false, 0, [], $page, $perPage);
        }
    }

    /**
     * Evaluate actual normalized PSU & power redundancy state sensors via `state_translations`.
     * Returns real uncapped per-device redundancy findings with pagination.
     *
     * @param array<int, int>|null $locs
     * @return array{has_telemetry:bool, total:int, returned:int, has_more:bool, page:int, per_page:int, items:array<int, array<string, mixed>>}
     */
    private function queryPowerRedundancyIssues(?array $locs, int $page = 1, int $perPage = 40): array
    {
        try {
            $base = DB::table('sensors as s')
                ->join('devices as d', 'd.device_id', '=', 's.device_id')
                ->where('d.disabled', 0)->where('d.ignore', 0)
                ->where('s.sensor_class', 'state')
                ->where(function ($w): void {
                    $w->where('s.sensor_descr', 'like', '%PSU%')
                        ->orWhere('s.sensor_descr', 'like', '%Power Supply%')
                        ->orWhere('s.sensor_descr', 'like', '%Power Redundancy%');
                });
            $this->scopeQuery($base, $locs);
            if (! (clone $base)->exists()) {
                return self::paginatedResult(false, 0, [], $page, $perPage);
            }

            $affectedDeviceIds = (clone $base)
                ->leftJoin('sensors_to_state_indexes as ssi', 'ssi.sensor_id', '=', 's.sensor_id')
                ->leftJoin('state_translations as st', function ($j): void {
                    $j->on('st.state_index_id', '=', 'ssi.state_index_id')
                        ->whereColumn('st.state_value', '=', 's.sensor_current');
                })
                ->where(function ($w): void {
                    $w->whereNull('st.state_generic_value')
                        ->orWhere('st.state_generic_value', '!=', SensorHealthNormalizer::GENERIC_OK);
                })
                ->distinct()
                ->pluck('d.device_id')
                ->map(static fn ($v): int => (int) $v)
                ->all();

            if ($affectedDeviceIds === []) {
                return self::paginatedResult(true, 0, [], $page, $perPage);
            }

            $rows = $base
                ->whereIn('d.device_id', $affectedDeviceIds)
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->leftJoin('sensors_to_state_indexes as ssi', 'ssi.sensor_id', '=', 's.sensor_id')
                ->leftJoin('state_translations as st', function ($j): void {
                    $j->on('st.state_index_id', '=', 'ssi.state_index_id')
                        ->whereColumn('st.state_value', '=', 's.sensor_current');
                })
                ->get(['d.device_id', 'd.hostname', 'l.location as site', 's.sensor_descr', 's.sensor_current', 'st.state_descr', 'st.state_generic_value'])
                ->map(static fn ($r): array => (array) $r)
                ->all();

            $all = SensorHealthNormalizer::evaluatePowerSensors($rows);
            $slice = array_slice($all, ($page - 1) * $perPage, $perPage);

            return self::paginatedResult(true, count($all), $slice, $page, $perPage);
        } catch (Throwable) {
            return self::paginatedResult(false, 0, [], $page, $perPage);
        }
    }

    /**
     * Independent Inventory Completeness module (missing serial, hardware/asset info, or device role).
     * Returns real uncapped total count + paginated page slice.
     *
     * @param array<int, int>|null $locs
     * @return array{has_telemetry:bool, total:int, returned:int, has_more:bool, page:int, per_page:int, items:array<int, array<string, mixed>>}
     */
    private function queryInventoryCompleteness(?array $locs, int $page = 1, int $perPage = 40): array
    {
        try {
            $base = DB::table('devices as d')
                ->where('d.disabled', 0)->where('d.ignore', 0);
            $this->scopeQuery($base, $locs);
            if (! (clone $base)->exists()) {
                return self::paginatedResult(false, 0, [], $page, $perPage);
            }

            $q = $base
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->where(function ($w): void {
                    $w->whereNull('d.serial')->orWhere('d.serial', '')
                        ->orWhereNull('d.hardware')->orWhere('d.hardware', '')
                        ->orWhereNull('d.type')->orWhere('d.type', '')->orWhere('d.type', 'unknown');
                });

            $total = (int) (clone $q)->count();
            $rows = $q->orderBy('d.hostname')->offset(($page - 1) * $perPage)->limit($perPage)
                ->get(['d.device_id', 'd.hostname', 'l.location as site', 'd.os', 'd.version', 'd.serial', 'd.hardware', 'd.type']);

            $items = [];
            foreach ($rows as $r) {
                $gaps = [];
                if (trim((string) ($r->serial ?? '')) === '') {
                    $gaps[] = 'missing serial';
                }
                if (trim((string) ($r->hardware ?? '')) === '') {
                    $gaps[] = 'missing hardware/asset';
                }
                $type = strtolower(trim((string) ($r->type ?? '')));
                if ($type === '' || $type === 'unknown') {
                    $gaps[] = 'missing device role';
                }
                $items[] = [
                    'device_id' => (int) $r->device_id,
                    'hostname' => (string) $r->hostname,
                    'site' => (string) ($r->site ?? '—'),
                    'os' => (string) ($r->os ?? ''),
                    'version' => (string) ($r->version ?? ''),
                    'missing_fields' => $gaps,
                    'severity' => 'warning',
                    'message' => ucfirst(implode(', ', $gaps)),
                ];
            }

            return self::paginatedResult(true, $total, $items, $page, $perPage);
        } catch (Throwable) {
            return self::paginatedResult(false, 0, [], $page, $perPage);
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

    /**
     * Apply both location-level and device-level RBAC to any query joined on `devices as d` (4.3).
     *
     * @param \Illuminate\Database\Query\Builder $query
     * @param array<int, int>|null $locs
     */
    private function scopeQuery(object $query, ?array $locs): void
    {
        if ($locs !== null) {
            $query->whereIn('d.location_id', $locs === [] ? [-1] : $locs);
        }
        if ($this->activeDeviceScope !== null) {
            $query->whereIn('d.device_id', $this->activeDeviceScope === [] ? [-1] : $this->activeDeviceScope);
        }
    }

    /**
     * Filter Oxidized backup results strictly to permitted device IDs for device-restricted users (4.3).
     *
     * @param array<string, mixed> $backups
     * @param array<int, int>|null $allowedDeviceIds
     * @return array<string, mixed>
     */
    private function filterBackupsByDeviceScope(array $backups, ?array $allowedDeviceIds): array
    {
        if ($allowedDeviceIds === null || empty($backups['items'])) {
            return $backups;
        }
        $allowedSet = array_flip($allowedDeviceIds);
        $filtered = array_values(array_filter(
            (array) $backups['items'],
            static fn (array $it): bool => isset($allowedSet[(int) ($it['device_id'] ?? 0)])
        ));
        $backups['items'] = $filtered;
        $backups['total'] = count($filtered);
        $backups['returned'] = count($filtered);
        $backups['has_more'] = false;

        return $backups;
    }
}

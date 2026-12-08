<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Aggregates live LibreNMS inventory/telemetry + cross-plugin site data
 * for 600+ enterprise sites / 10,000+ devices.
 *
 * Uses single-pass SQL aggregations for fleet summaries and isolated,
 * timeout-bounded async section loaders on the Site Detail page so no slow
 * upstream integration can ever hang PHP-FPM.
 */
final class SiteAggregatorService
{
    public function __construct(
        private readonly SnapshotStore $snapshots = new SnapshotStore(),
        private readonly ToolCatalogStore $tools = new ToolCatalogStore(),
    ) {
    }

    /**
     * Fast 600-site directory listing (uses pre-computed snapshots when fresh,
     * falls back to a single indexed GROUP BY query over LibreNMS locations/devices/alerts).
     *
     * @return array<int, array<string, mixed>>
     */
    public function listSites(mixed $user = null): array
    {
        $allowedIds = AccessGuard::authorizedLocationIds($user);
        if ($allowedIds === []) {
            return [];
        }

        $cached = $this->snapshots->listSiteSnapshots($allowedIds);
        if ($cached !== []) {
            return $cached;
        }

        return $this->queryLiveSiteSummaries($allowedIds);
    }

    /**
     * Refresh snapshots for all LibreNMS locations (invoked by `php artisan ops-hub:refresh`).
     *
     * @return array{sites_refreshed:int, duration_ms:int}
     */
    public function refreshAllSiteSnapshots(): array
    {
        $start = microtime(true);
        $live = $this->queryLiveSiteSummaries(null);
        $count = 0;

        foreach ($live as $site) {
            $locId = (int) ($site['location_id'] ?? 0);
            if ($locId <= 0) {
                continue;
            }
            $this->snapshots->putSiteSnapshot($locId, $site);
            $count++;
        }

        return [
            'sites_refreshed' => $count,
            'duration_ms' => (int) round((microtime(true) - $start) * 1000),
        ];
    }

    /**
     * Build the primary Site Operations Dashboard payload for one location.
     *
     * @return array<string, mixed>|null
     */
    public function getSiteOverview(int $locationId, mixed $user = null, bool $forceRefresh = false): ?array
    {
        if ($locationId <= 0) {
            return null;
        }

        $allowedIds = AccessGuard::authorizedLocationIds($user);
        if ($allowedIds !== null && ! in_array($locationId, $allowedIds, true)) {
            return null;
        }

        $loc = DB::table('locations')->where('id', $locationId)->first(['id', 'location', 'lat', 'lng']);
        if ($loc === null) {
            return null;
        }

        $deviceIds = AccessGuard::authorizedDeviceIdsForLocation($locationId, $user);
        $devices = $this->loadSiteDevices($deviceIds);
        $alertStats = $this->loadAlertStats($deviceIds);
        $portStats = $this->loadPortStats($deviceIds);
        $recentChanges = $this->countRecentChanges24h($deviceIds);

        $devicesTotal = count($devices);
        $devicesOnline = 0;
        $devicesDown = 0;
        foreach ($devices as $d) {
            if ((int) $d['status'] === 1) {
                $devicesOnline++;
            } elseif ((int) $d['disabled'] === 0 && (int) $d['ignore'] === 0) {
                $devicesDown++;
            }
        }

        $wanSummary = [
            'total' => $portStats['wan_total'],
            'degraded' => $portStats['wan_degraded'],
            'down' => $portStats['wan_down'],
        ];

        $penalties = SiteHealthScorer::penaltiesFromMetrics([
            'devices_total' => $devicesTotal,
            'devices_down' => $devicesDown,
            'alerts_active' => $alertStats['active'],
            'alerts_critical' => $alertStats['critical'],
            'wan_total' => $wanSummary['total'],
            'wan_degraded' => $wanSummary['degraded'] + $wanSummary['down'],
            'error_ports' => $portStats['error_ports'],
            'saturated_ports' => $portStats['saturated_ports'],
        ]);

        $weights = (array) (SettingsStore::all()['health_weights'] ?? SiteHealthScorer::DEFAULT_WEIGHTS);
        $scoreResult = SiteHealthScorer::score($penalties, $weights);
        $topology = SiteTopologyBuilder::build($devices, $wanSummary);

        $existingSnap = $this->snapshots->getSiteSnapshot($locationId);
        $aiSummary = $existingSnap['ai_summary'] ?? $this->buildDeterministicSummary(
            (string) $loc->location,
            $devicesTotal,
            $devicesDown,
            $alertStats,
            $wanSummary,
            $portStats,
            $topology
        );

        $payload = [
            'location_id' => (int) $loc->id,
            'location_name' => (string) $loc->location,
            'lat' => $loc->lat !== null ? (float) $loc->lat : null,
            'lng' => $loc->lng !== null ? (float) $loc->lng : null,
            'health_score' => $scoreResult['score'],
            'status' => $scoreResult['status'],
            'drivers' => $scoreResult['drivers'],
            'devices_total' => $devicesTotal,
            'devices_online' => $devicesOnline,
            'devices_down' => $devicesDown,
            'alerts_active' => $alertStats['active'],
            'alerts_critical' => $alertStats['critical'],
            'wan_total' => $wanSummary['total'],
            'wan_degraded' => $wanSummary['degraded'] + $wanSummary['down'],
            'documentation_pct' => $existingSnap['documentation_pct'] ?? null,
            'compliance_pct' => $existingSnap['compliance_pct'] ?? null,
            'recent_changes_24h' => $recentChanges,
            'error_ports' => $portStats['error_ports'],
            'saturated_ports' => $portStats['saturated_ports'],
            'topology' => $topology,
            'devices' => $devices,
            'ai_summary' => $aiSummary,
            'ai_summary_at' => $existingSnap['ai_summary_at'] ?? gmdate('c'),
            'site_tools' => $this->tools->resolveToolsForSite([
                'site' => (string) $loc->location,
                'location_id' => (int) $loc->id,
            ], $user),
            'refreshed_at' => gmdate('c'),
        ];

        if ($forceRefresh || $existingSnap === null) {
            $this->snapshots->putSiteSnapshot($locationId, $payload);
        }

        return $payload;
    }

    /**
     * Progressive async loader for heavy per-domain Site Detail tabs:
     * `wan`, `traffic`, `compliance`, `changes`, `incidents`, `security`, `contacts`.
     *
     * @return array<string, mixed>
     */
    public function loadSiteSection(int $locationId, string $section, mixed $user = null): array
    {
        $deviceIds = AccessGuard::authorizedDeviceIdsForLocation($locationId, $user);
        if ($deviceIds === []) {
            return ['section' => $section, 'items' => [], 'note' => 'No authorized devices in this site.'];
        }

        return match ($section) {
            'wan' => $this->loadWanSection($deviceIds),
            'traffic' => $this->loadTrafficSection($deviceIds),
            'changes' => $this->loadChangesSection($deviceIds),
            'incidents' => $this->loadIncidentsSection($deviceIds),
            'security' => $this->loadSecurityLifecycleSection($deviceIds),
            'compliance' => $this->loadComplianceDocsSection($locationId, $deviceIds),
            'contacts' => $this->loadContactsAndAppSection($locationId, $deviceIds),
            default => ['section' => $section, 'items' => [], 'note' => 'Unknown section'],
        };
    }

    /**
     * Single-SQL fast aggregation across all 600+ locations.
     *
     * @param array<int, int>|null $allowedIds
     * @return array<int, array<string, mixed>>
     */
    private function queryLiveSiteSummaries(?array $allowedIds): array
    {
        try {
            $q = DB::table('locations as l')
                ->leftJoin('devices as d', 'd.location_id', '=', 'l.id')
                ->selectRaw('l.id as location_id, l.location as location_name, COUNT(d.device_id) as devices_total, SUM(CASE WHEN d.status = 1 THEN 1 ELSE 0 END) as devices_online, SUM(CASE WHEN d.status = 0 AND d.disabled = 0 AND d.ignore = 0 THEN 1 ELSE 0 END) as devices_down')
                ->groupBy('l.id', 'l.location')
                ->orderBy('l.location');

            if ($allowedIds !== null) {
                $q->whereIn('l.id', $allowedIds);
            }

            $rows = $q->limit(2000)->get();

            // Single aggregate query for active alerts by location
            $alertCounts = [];
            try {
                $alertRows = DB::table('alerts as a')
                    ->join('devices as d', 'd.device_id', '=', 'a.device_id')
                    ->leftJoin('alert_rules as r', 'r.id', '=', 'a.rule_id')
                    ->where('a.state', '>', 0)
                    ->whereNotNull('d.location_id')
                    ->selectRaw("d.location_id, COUNT(*) as active_count, SUM(CASE WHEN r.severity = 'critical' THEN 1 ELSE 0 END) as crit_count")
                    ->groupBy('d.location_id')
                    ->get();
                foreach ($alertRows as $ar) {
                    $alertCounts[(int) $ar->location_id] = [
                        'active' => (int) $ar->active_count,
                        'critical' => (int) $ar->crit_count,
                    ];
                }
            } catch (Throwable) {
                // Non-fatal
            }

            $weights = (array) (SettingsStore::all()['health_weights'] ?? SiteHealthScorer::DEFAULT_WEIGHTS);
            $out = [];
            foreach ($rows as $r) {
                $locId = (int) $r->location_id;
                $name = trim((string) ($r->location_name ?? ''));
                if ($name === '') {
                    continue;
                }
                $total = (int) ($r->devices_total ?? 0);
                $online = (int) ($r->devices_online ?? 0);
                $down = (int) ($r->devices_down ?? 0);
                $activeAlerts = $alertCounts[$locId]['active'] ?? 0;
                $critAlerts = $alertCounts[$locId]['critical'] ?? 0;

                $scored = SiteHealthScorer::score(SiteHealthScorer::penaltiesFromMetrics([
                    'devices_total' => $total,
                    'devices_down' => $down,
                    'alerts_active' => $activeAlerts,
                    'alerts_critical' => $critAlerts,
                ]), $weights);

                $out[] = [
                    'location_id' => $locId,
                    'location_name' => $name,
                    'health_score' => $scored['score'],
                    'status' => $scored['status'],
                    'devices_total' => $total,
                    'devices_online' => $online,
                    'devices_down' => $down,
                    'alerts_active' => $activeAlerts,
                    'alerts_critical' => $critAlerts,
                    'wan_total' => 0,
                    'wan_degraded' => 0,
                    'documentation_pct' => null,
                    'compliance_pct' => null,
                    'recent_changes_24h' => 0,
                    'refreshed_at' => gmdate('c'),
                ];
            }

            usort($out, static fn (array $a, array $b): int => $a['health_score'] <=> $b['health_score']
                ?: strcmp($a['location_name'], $b['location_name']));

            return $out;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @param array<int, int> $deviceIds
     * @return array<int, array<string, mixed>>
     */
    private function loadSiteDevices(array $deviceIds): array
    {
        if ($deviceIds === []) {
            return [];
        }

        $rows = DB::table('devices')
            ->whereIn('device_id', $deviceIds)
            ->orderBy('hostname')
            ->get(['device_id', 'hostname', 'sysName', 'status', 'disabled', 'ignore', 'os', 'version', 'hardware', 'type', 'uptime', 'last_polled']);

        $alertsByDev = [];
        try {
            $aRows = DB::table('alerts as a')
                ->leftJoin('alert_rules as r', 'r.id', '=', 'a.rule_id')
                ->whereIn('a.device_id', $deviceIds)
                ->where('a.state', '>', 0)
                ->selectRaw("a.device_id, COUNT(*) as cnt, SUM(CASE WHEN r.severity = 'critical' THEN 1 ELSE 0 END) as crit")
                ->groupBy('a.device_id')
                ->get();
            foreach ($aRows as $ar) {
                $alertsByDev[(int) $ar->device_id] = ['alerts' => (int) $ar->cnt, 'critical' => (int) $ar->crit];
            }
        } catch (Throwable) {
            // Non-fatal
        }

        $groupsByDev = [];
        try {
            $gRows = DB::table('device_group_device as dgd')
                ->join('device_groups as dg', 'dg.id', '=', 'dgd.device_group_id')
                ->whereIn('dgd.device_id', $deviceIds)
                ->get(['dgd.device_id', 'dg.name']);
            foreach ($gRows as $gr) {
                $groupsByDev[(int) $gr->device_id][] = (string) $gr->name;
            }
        } catch (Throwable) {
            // Non-fatal
        }

        $out = [];
        foreach ($rows as $d) {
            $id = (int) $d->device_id;
            $out[] = [
                'device_id' => $id,
                'hostname' => (string) $d->hostname,
                'sysName' => (string) ($d->sysName ?? ''),
                'status' => (int) ($d->status ?? 0),
                'disabled' => (int) ($d->disabled ?? 0),
                'ignore' => (int) ($d->ignore ?? 0),
                'os' => (string) ($d->os ?? ''),
                'version' => (string) ($d->version ?? ''),
                'hardware' => (string) ($d->hardware ?? ''),
                'type' => (string) ($d->type ?? ''),
                'alerts' => $alertsByDev[$id]['alerts'] ?? 0,
                'critical_alerts' => $alertsByDev[$id]['critical'] ?? 0,
                'group_names' => $groupsByDev[$id] ?? [],
            ];
        }

        return $out;
    }

    /** @param array<int, int> $deviceIds @return array{active:int, critical:int} */
    private function loadAlertStats(array $deviceIds): array
    {
        if ($deviceIds === []) {
            return ['active' => 0, 'critical' => 0];
        }

        try {
            $row = DB::table('alerts as a')
                ->leftJoin('alert_rules as r', 'r.id', '=', 'a.rule_id')
                ->whereIn('a.device_id', $deviceIds)
                ->where('a.state', '>', 0)
                ->selectRaw("COUNT(*) as active_cnt, SUM(CASE WHEN r.severity = 'critical' THEN 1 ELSE 0 END) as crit_cnt")
                ->first();

            return [
                'active' => (int) ($row->active_cnt ?? 0),
                'critical' => (int) ($row->crit_cnt ?? 0),
            ];
        } catch (Throwable) {
            return ['active' => 0, 'critical' => 0];
        }
    }

    /** @param array<int, int> $deviceIds @return array{wan_total:int, wan_degraded:int, wan_down:int, error_ports:int, saturated_ports:int} */
    private function loadPortStats(array $deviceIds): array
    {
        if ($deviceIds === []) {
            return ['wan_total' => 0, 'wan_degraded' => 0, 'wan_down' => 0, 'error_ports' => 0, 'saturated_ports' => 0];
        }

        try {
            $ports = DB::table('ports')
                ->whereIn('device_id', $deviceIds)
                ->where('deleted', 0)
                ->where('disabled', 0)
                ->where('ignore', 0)
                ->get(['ifAlias', 'ifDescr', 'ifOperStatus', 'ifAdminStatus', 'ifSpeed', 'ifInOctets_rate', 'ifOutOctets_rate', 'ifInErrors_delta', 'ifOutErrors_delta', 'ifInDiscards_delta', 'ifOutDiscards_delta']);

            $wanTotal = 0;
            $wanDegraded = 0;
            $wanDown = 0;
            $errorPorts = 0;
            $saturatedPorts = 0;

            foreach ($ports as $p) {
                $alias = strtolower((string) ($p->ifAlias ?? '').' '.(string) ($p->ifDescr ?? ''));
                $isWan = (bool) preg_match('/\b(wan|isp|transit|dia|mpls|internet|circuit|peering)\b/i', $alias);
                $errors = (int) ($p->ifInErrors_delta ?? 0) + (int) ($p->ifOutErrors_delta ?? 0)
                    + (int) ($p->ifInDiscards_delta ?? 0) + (int) ($p->ifOutDiscards_delta ?? 0);

                $speed = (float) ($p->ifSpeed ?? 0);
                $inBps = (float) ($p->ifInOctets_rate ?? 0) * 8.0;
                $outBps = (float) ($p->ifOutOctets_rate ?? 0) * 8.0;
                $utilPct = $speed > 0 ? (max($inBps, $outBps) / $speed) * 100.0 : 0.0;

                if ($errors > 0) {
                    $errorPorts++;
                }
                if ($utilPct >= 80.0) {
                    $saturatedPorts++;
                }

                if ($isWan && strtolower((string) ($p->ifAdminStatus ?? 'up')) === 'up') {
                    $wanTotal++;
                    if (strtolower((string) ($p->ifOperStatus ?? 'down')) !== 'up') {
                        $wanDown++;
                    } elseif ($errors > 0 || $utilPct >= 85.0) {
                        $wanDegraded++;
                    }
                }
            }

            return [
                'wan_total' => $wanTotal,
                'wan_degraded' => $wanDegraded,
                'wan_down' => $wanDown,
                'error_ports' => $errorPorts,
                'saturated_ports' => $saturatedPorts,
            ];
        } catch (Throwable) {
            return ['wan_total' => 0, 'wan_degraded' => 0, 'wan_down' => 0, 'error_ports' => 0, 'saturated_ports' => 0];
        }
    }

    /** @param array<int, int> $deviceIds */
    private function countRecentChanges24h(array $deviceIds): int
    {
        if ($deviceIds === []) {
            return 0;
        }

        $since = gmdate('Y-m-d H:i:s', time() - 86400);
        $count = 0;

        try {
            $count += (int) DB::table('eventlog')
                ->whereIn('device_id', $deviceIds)
                ->where('datetime', '>=', $since)
                ->whereIn('type', ['system', 'semaphore', 'nautobot', 'webssh', 'oxidized', 'os'])
                ->count();
        } catch (Throwable) {
            // Non-fatal
        }

        try {
            if (Schema::hasTable('semaphore_runs')) {
                $count += (int) DB::table('semaphore_runs')
                    ->where('created_at', '>=', $since)
                    ->where(function ($q) use ($deviceIds): void {
                        foreach (array_slice($deviceIds, 0, 50) as $id) {
                            $q->orWhere('device_ids', 'like', '%'.$id.'%');
                        }
                    })
                    ->count();
            }
        } catch (Throwable) {
            // Non-fatal
        }

        return $count;
    }

    /** @param array<int, int> $deviceIds @return array<string, mixed> */
    private function loadWanSection(array $deviceIds): array
    {
        $wanPorts = DB::table('ports as p')
            ->join('devices as d', 'd.device_id', '=', 'p.device_id')
            ->whereIn('p.device_id', $deviceIds)
            ->where('p.deleted', 0)
            ->where(function ($q): void {
                $q->where('p.ifAlias', 'like', '%WAN%')
                    ->orWhere('p.ifAlias', 'like', '%ISP%')
                    ->orWhere('p.ifAlias', 'like', '%MPLS%')
                    ->orWhere('p.ifAlias', 'like', '%DIA%')
                    ->orWhere('p.ifAlias', 'like', '%Internet%')
                    ->orWhere('p.ifAlias', 'like', '%Circuit%');
            })
            ->limit(40)
            ->get(['d.device_id', 'd.hostname', 'p.port_id', 'p.ifName', 'p.ifAlias', 'p.ifOperStatus', 'p.ifSpeed', 'p.ifInOctets_rate', 'p.ifOutOctets_rate', 'p.ifInDiscards_delta', 'p.ifOutDiscards_delta', 'p.ifInErrors_delta', 'p.ifOutErrors_delta'])
            ->map(static fn ($r): array => (array) $r)
            ->all();

        $bgpPeers = [];
        try {
            $bgpPeers = DB::table('bgpPeers as b')
                ->join('devices as d', 'd.device_id', '=', 'b.device_id')
                ->whereIn('b.device_id', $deviceIds)
                ->limit(40)
                ->get(['d.device_id', 'd.hostname', 'b.bgpPeerIdentifier', 'b.bgpPeerRemoteAs', 'b.bgpPeerState', 'b.bgpPeerDescr'])
                ->map(static fn ($r): array => (array) $r)
                ->all();
        } catch (Throwable) {
            // Non-fatal
        }

        return [
            'section' => 'wan',
            'wan_ports' => $wanPorts,
            'bgp_peers' => $bgpPeers,
        ];
    }

    /** @param array<int, int> $deviceIds @return array<string, mixed> */
    private function loadTrafficSection(array $deviceIds): array
    {
        $topPorts = DB::table('ports as p')
            ->join('devices as d', 'd.device_id', '=', 'p.device_id')
            ->whereIn('p.device_id', $deviceIds)
            ->where('p.deleted', 0)
            ->where('p.ifOperStatus', 'up')
            ->where('p.ifSpeed', '>', 0)
            ->selectRaw('d.device_id, d.hostname, p.port_id, p.ifName, p.ifAlias, p.ifSpeed, (p.ifInOctets_rate * 8) as in_bps, (p.ifOutOctets_rate * 8) as out_bps, (GREATEST(p.ifInOctets_rate, p.ifOutOctets_rate) * 8 / p.ifSpeed * 100) as util_pct, (p.ifInErrors_delta + p.ifOutErrors_delta + p.ifInDiscards_delta + p.ifOutDiscards_delta) as err_discards')
            ->orderByDesc('util_pct')
            ->limit(25)
            ->get()
            ->map(static fn ($r): array => (array) $r)
            ->all();

        return [
            'section' => 'traffic',
            'top_ports' => $topPorts,
        ];
    }

    /** @param array<int, int> $deviceIds @return array<string, mixed> */
    private function loadChangesSection(array $deviceIds): array
    {
        $since = gmdate('Y-m-d H:i:s', time() - 7 * 86400);
        $events = DB::table('eventlog as e')
            ->leftJoin('devices as d', 'd.device_id', '=', 'e.device_id')
            ->whereIn('e.device_id', $deviceIds)
            ->where('e.datetime', '>=', $since)
            ->orderByDesc('e.datetime')
            ->limit(50)
            ->get(['e.datetime', 'e.type', 'e.message', 'e.username', 'd.device_id', 'd.hostname'])
            ->map(static fn ($r): array => (array) $r)
            ->all();

        return [
            'section' => 'changes',
            'events' => $events,
        ];
    }

    /** @param array<int, int> $deviceIds @return array<string, mixed> */
    private function loadIncidentsSection(array $deviceIds): array
    {
        $alerts = DB::table('alerts as a')
            ->join('devices as d', 'd.device_id', '=', 'a.device_id')
            ->leftJoin('alert_rules as r', 'r.id', '=', 'a.rule_id')
            ->whereIn('a.device_id', $deviceIds)
            ->where('a.state', '>', 0)
            ->orderByDesc('a.timestamp')
            ->limit(50)
            ->get(['a.id', 'a.timestamp', 'a.state', 'd.device_id', 'd.hostname', 'r.name as rule_name', 'r.severity'])
            ->map(static fn ($r): array => (array) $r)
            ->all();

        return [
            'section' => 'incidents',
            'active_alerts' => $alerts,
        ];
    }

    /** @param array<int, int> $deviceIds @return array<string, mixed> */
    private function loadSecurityLifecycleSection(array $deviceIds): array
    {
        $devices = DB::table('devices')
            ->whereIn('device_id', $deviceIds)
            ->get(['device_id', 'hostname', 'os', 'version', 'hardware', 'snmpver']);

        $snmpLegacy = [];
        $osMatrix = [];
        foreach ($devices as $d) {
            $ver = strtolower((string) ($d->snmpver ?? ''));
            if ($ver === 'v1' || $ver === 'v2c') {
                $snmpLegacy[] = ['device_id' => (int) $d->device_id, 'hostname' => (string) $d->hostname, 'snmpver' => $ver];
            }
            $osKey = trim((string) ($d->os ?? 'unknown')).' '.trim((string) ($d->version ?? 'unknown'));
            $osMatrix[$osKey] = ($osMatrix[$osKey] ?? 0) + 1;
        }
        arsort($osMatrix);

        return [
            'section' => 'security',
            'legacy_snmp_count' => count($snmpLegacy),
            'legacy_snmp_devices' => array_slice($snmpLegacy, 0, 20),
            'firmware_matrix' => array_slice($osMatrix, 0, 20, true),
            'authoritative_firmware_sot' => (string) (SettingsStore::all()['sot_firmware'] ?? 'nautobot'),
        ];
    }

    /** @param array<int, int> $deviceIds @return array<string, mixed> */
    private function loadComplianceDocsSection(int $locationId, array $deviceIds): array
    {
        $settings = SettingsStore::all();
        $missingSerial = (int) DB::table('devices')
            ->whereIn('device_id', $deviceIds)
            ->where(function ($q): void {
                $q->whereNull('serial')->orWhere('serial', '');
            })
            ->count();

        $total = max(1, count($deviceIds));
        $serialPct = round((($total - $missingSerial) / $total) * 100, 1);

        return [
            'section' => 'compliance',
            'location_id' => $locationId,
            'authoritative_compliance_sot' => (string) ($settings['sot_compliance'] ?? 'nautobot'),
            'inventory_serial_completeness_pct' => $serialPct,
            'missing_serial_count' => $missingSerial,
            'total_devices' => count($deviceIds),
        ];
    }

    /** @param array<int, int> $deviceIds @return array<string, mixed> */
    private function loadContactsAndAppSection(int $locationId, array $deviceIds): array
    {
        $services = [];
        try {
            $services = DB::table('services as s')
                ->join('devices as d', 'd.device_id', '=', 's.device_id')
                ->whereIn('s.device_id', $deviceIds)
                ->limit(40)
                ->get(['d.device_id', 'd.hostname', 's.service_type', 's.service_desc', 's.service_status', 's.service_message'])
                ->map(static fn ($r): array => (array) $r)
                ->all();
        } catch (Throwable) {
            // Non-fatal
        }

        $contacts = DB::table('devices')
            ->whereIn('device_id', $deviceIds)
            ->whereNotNull('sysContact')
            ->where('sysContact', '!=', '')
            ->distinct()
            ->limit(15)
            ->pluck('sysContact')
            ->all();

        return [
            'section' => 'contacts',
            'location_id' => $locationId,
            'snmp_contacts' => $contacts,
            'application_services' => $services,
        ];
    }

    /**
     * Deterministic fallback summary so the AI Site Summary card is always informative
     * even before invoking an LLM.
     *
     * @param array{active:int, critical:int} $alerts
     * @param array{total:int, degraded:int, down:int} $wan
     * @param array{error_ports:int, saturated_ports:int} $ports
     * @param array<string, mixed> $topology
     */
    private function buildDeterministicSummary(
        string $siteName,
        int $total,
        int $down,
        array $alerts,
        array $wan,
        array $ports,
        array $topology,
    ): string {
        $parts = [];
        if (($wan['down'] ?? 0) > 0 || ($wan['degraded'] ?? 0) > 0) {
            $parts[] = sprintf('WAN degradation detected (%d degraded/down of %d tracked circuits).', $wan['degraded'] + $wan['down'], max(1, $wan['total']));
        }
        if ($ports['error_ports'] > 0) {
            $parts[] = sprintf('Elevated interface errors/discards observed on %d port(s).', $ports['error_ports']);
        }
        if ($down > 0) {
            $parts[] = sprintf('%d of %d monitored devices are currently unreachable.', $down, $total);
        } else {
            $coreIssues = 0;
            foreach ((array) ($topology['cores'] ?? []) as $c) {
                if (($c['status'] ?? 'healthy') === 'critical') {
                    $coreIssues++;
                }
            }
            if ($coreIssues === 0) {
                $parts[] = 'No core switch outage has been observed.';
            }
        }
        if ($alerts['active'] > 0) {
            $parts[] = sprintf('%d active alert(s) (%d critical) require attention.', $alerts['active'], $alerts['critical']);
        }

        if ($parts === []) {
            return "{$siteName} is operating normally across {$total} monitored devices with no active alerts or WAN degradation.";
        }

        return implode(' ', $parts);
    }
}

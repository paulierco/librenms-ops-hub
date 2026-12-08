<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Aggregates reconciled LibreNMS inventory/telemetry + LibreNMS Custom Maps +
 * cross-plugin site data for 600+ enterprise sites / 10,000+ devices.
 */
final class SiteAggregatorService
{
    public function __construct(
        private readonly SnapshotStore $snapshots = new SnapshotStore(),
        private readonly ToolCatalogStore $tools = new ToolCatalogStore(),
    ) {
    }

    /**
     * Fast 600-site directory listing with reconciled device states.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listSites(mixed $user = null, bool $forceLive = false): array
    {
        $allowedIds = AccessGuard::authorizedLocationIds($user);
        if ($allowedIds === []) {
            return [];
        }

        if (! $forceLive) {
            $cached = $this->snapshots->listSiteSnapshots($allowedIds);
            // Only use cached snapshots if they contain v0.2 reconciled fields
            if ($cached !== [] && array_key_exists('devices_monitored', $cached[0])) {
                return $cached;
            }
        }

        return $this->queryLiveSiteSummaries($allowedIds);
    }

    /**
     * Refresh snapshots for all LibreNMS locations (`php artisan ops-hub:refresh`).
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
            $this->snapshots->appendSiteHealthHistory(
                $locId,
                isset($site['health_score']) && is_numeric($site['health_score']) ? (int) $site['health_score'] : null,
                (string) ($site['status'] ?? 'healthy'),
                (int) ($site['devices_online'] ?? 0),
                (int) ($site['devices_down'] ?? 0),
                (int) ($site['alerts_active'] ?? 0),
            );
            $count++;
        }

        return [
            'sites_refreshed' => $count,
            'duration_ms' => (int) round((microtime(true) - $start) * 1000),
        ];
    }

    /**
     * Group 600+ sites into heatmap bands (Region/Prefix, Status, or All).
     *
     * @param array<int, array<string, mixed>> $sites
     * @return array<string, array<int, array<string, mixed>>>
     */
    public static function groupSitesForHeatmap(array $sites, string $groupBy = 'prefix'): array
    {
        $groups = [];
        foreach ($sites as $s) {
            $name = trim((string) ($s['location_name'] ?? 'Unknown'));
            $key = match ($groupBy) {
                'status' => ucfirst((string) ($s['status'] ?? 'healthy')),
                'all' => 'Global Network',
                default => self::extractSiteGroupPrefix($name),
            };
            $groups[$key][] = $s;
        }

        // Sort groups by affected sites descending, then count descending
        uksort($groups, static function (string $a, string $b) use ($groups): int {
            $affA = count(array_filter($groups[$a], static fn (array $s): bool => ($s['status'] ?? 'healthy') !== 'healthy'));
            $affB = count(array_filter($groups[$b], static fn (array $s): bool => ($s['status'] ?? 'healthy') !== 'healthy'));

            return $affB <=> $affA ?: count($groups[$b]) <=> count($groups[$a]) ?: strcmp($a, $b);
        });

        return $groups;
    }

    /**
     * Build the full Site 360° Operations Dashboard payload for one location.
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
        $customMaps = $this->discoverSiteCustomMaps($locationId, $deviceIds);
        $allAvailableMaps = $this->listAllCustomMaps();

        // Exact device-state reconciliation
        $devicesTotal = count($devices);
        $devicesMonitored = 0;
        $devicesOnline = 0;
        $devicesDown = 0;
        $devicesDisabled = 0;
        $devicesIgnored = 0;
        $staleDevices = 0;
        $coreTotal = 0;
        $coreDown = 0;
        $accessTotal = 0;
        $accessDown = 0;
        $staleCutoff = time() - 1200;

        foreach ($devices as $d) {
            if ((int) $d['disabled'] === 1) {
                $devicesDisabled++;
                continue;
            }
            if ((int) $d['ignore'] === 1) {
                $devicesIgnored++;
                continue;
            }

            $devicesMonitored++;
            $isCore = self::isCoreOrDistribution($d);
            if ($isCore) {
                $coreTotal++;
            } else {
                $accessTotal++;
            }

            if ((int) $d['status'] === 1) {
                $devicesOnline++;
            } else {
                $devicesDown++;
                if ($isCore) {
                    $coreDown++;
                } else {
                    $accessDown++;
                }
            }

            $polledTs = ! empty($d['last_polled']) ? strtotime((string) $d['last_polled']) : false;
            if ($polledTs === false || $polledTs < $staleCutoff) {
                $staleDevices++;
            }
        }

        $wanSummary = [
            'total' => $portStats['wan_total'],
            'degraded' => $portStats['wan_degraded'],
            'down' => $portStats['wan_down'],
        ];

        $weights = (array) (SettingsStore::all()['health_weights'] ?? SiteHealthScorer::DEFAULT_WEIGHTS);
        $eval = SiteHealthScorer::evaluate([
            'devices_monitored' => $devicesMonitored,
            'devices_disabled' => $devicesDisabled,
            'devices_ignored' => $devicesIgnored,
            'devices_down' => $devicesDown,
            'core_total' => $coreTotal,
            'core_down' => $coreDown,
            'access_total' => $accessTotal,
            'access_down' => $accessDown,
            'alerts_active' => $alertStats['active'],
            'alerts_critical' => $alertStats['critical'],
            'wan_total' => $wanSummary['total'],
            'wan_down' => $wanSummary['down'],
            'wan_degraded' => $wanSummary['degraded'],
            'error_ports' => $portStats['error_ports'],
            'saturated_ports' => $portStats['saturated_ports'],
            'stale_devices' => $staleDevices,
        ], $weights);

        // Build logical topology only from monitored (non-disabled/non-ignored) devices
        $monitoredDevices = array_values(array_filter(
            $devices,
            static fn (array $d): bool => (int) $d['disabled'] === 0 && (int) $d['ignore'] === 0
        ));
        $topology = SiteTopologyBuilder::build($monitoredDevices, $wanSummary);

        $existingSnap = $this->snapshots->getSiteSnapshot($locationId);
        $aiSummary = $existingSnap['ai_summary'] ?? $this->buildDeterministicSummary(
            (string) $loc->location,
            $devicesMonitored,
            $devicesDown,
            $alertStats,
            $wanSummary,
            $portStats,
            $topology
        );

        $sinceHuman = $alertStats['earliest_at'] !== null
            ? IncidentHandoverService::formatDuration(max(1, (int) floor((time() - strtotime($alertStats['earliest_at'])) / 60)))
            : null;

        // Find primary current issue device if any down
        $currentIssue = null;
        foreach ($monitoredDevices as $md) {
            if ((int) $md['status'] === 0) {
                $currentIssue = [
                    'device_id' => $md['device_id'],
                    'hostname' => $md['hostname'],
                    'message' => $md['hostname'].' unreachable',
                    'since' => $sinceHuman ?? 'active',
                ];
                break;
            }
        }
        if ($currentIssue === null && $eval['primary_issue'] !== null) {
            $currentIssue = [
                'device_id' => $monitoredDevices[0]['device_id'] ?? null,
                'hostname' => $monitoredDevices[0]['hostname'] ?? '',
                'message' => $eval['primary_issue'],
                'since' => $sinceHuman ?? 'active',
            ];
        }

        $payload = [
            'location_id' => (int) $loc->id,
            'location_name' => (string) $loc->location,
            'lat' => $loc->lat !== null ? (float) $loc->lat : null,
            'lng' => $loc->lng !== null ? (float) $loc->lng : null,
            'health_score' => $eval['score'],
            'status' => $eval['status'],
            'override' => $eval['override'],
            'primary_issue' => $eval['primary_issue'],
            'since_human' => $sinceHuman,
            'dimensions' => $eval['dimensions'],
            'drivers' => $eval['drivers'],
            'reasons' => $eval['reasons'],
            'devices_total' => $devicesTotal,
            'devices_monitored' => $devicesMonitored,
            'devices_online' => $devicesOnline,
            'devices_down' => $devicesDown,
            'devices_disabled' => $devicesDisabled,
            'devices_ignored' => $devicesIgnored,
            'stale_devices' => $staleDevices,
            'alerts_active' => $alertStats['active'],
            'alerts_critical' => $alertStats['critical'],
            'wan_total' => $wanSummary['total'],
            'wan_degraded' => $wanSummary['degraded'] + $wanSummary['down'],
            'documentation_pct' => $existingSnap['documentation_pct'] ?? null,
            'compliance_pct' => $existingSnap['compliance_pct'] ?? null,
            'recent_changes_24h' => $recentChanges,
            'error_ports' => $portStats['error_ports'],
            'saturated_ports' => $portStats['saturated_ports'],
            'current_issue' => $currentIssue,
            'topology' => $topology,
            'health_history' => $this->snapshots->getSiteHealthHistory($locationId, 24),
            'custom_maps' => $customMaps,
            'all_custom_maps' => $allAvailableMaps,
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
            $snapToStore = $payload;
            unset($snapToStore['devices'], $snapToStore['all_custom_maps']);
            $this->snapshots->putSiteSnapshot($locationId, $snapToStore);
        }

        return $payload;
    }

    /**
     * Associate a LibreNMS Custom Map manually with an Ops Hub site.
     */
    public function linkCustomMapToSite(int $locationId, int $customMapId, string $label = ''): void
    {
        if ($locationId <= 0 || $customMapId <= 0) {
            return;
        }
        if (class_exists(Schema::class) && Schema::hasTable('ops_hub_site_maps')) {
            $now = gmdate('Y-m-d H:i:s');
            DB::table('ops_hub_site_maps')->updateOrInsert(
                ['location_id' => $locationId, 'custom_map_id' => $customMapId],
                ['label' => $label !== '' ? mb_substr($label, 0, 120) : null, 'updated_at' => $now, 'created_at' => $now]
            );
        }
    }

    /**
     * Progressive async loader for heavy per-domain Site Detail tabs.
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
     * Auto-discover LibreNMS Custom Maps whose nodes contain devices from this site,
     * merged with any admin-pinned maps in `ops_hub_site_maps`.
     *
     * @param array<int, int> $deviceIds
     * @return array<int, array{id:int, name:string, menu_group:string, source:string, view_url:string, edit_url:string}>
     */
    private function discoverSiteCustomMaps(int $locationId, array $deviceIds): array
    {
        $maps = [];

        try {
            if (! Schema::hasTable('custom_maps')) {
                return [];
            }

            // 1. Auto-discovered via custom_map_nodes.device_id
            if ($deviceIds !== [] && Schema::hasTable('custom_map_nodes')) {
                $rows = DB::table('custom_maps as m')
                    ->join('custom_map_nodes as n', 'n.custom_map_id', '=', 'm.custom_map_id')
                    ->whereIn('n.device_id', $deviceIds)
                    ->select(['m.custom_map_id', 'm.name', 'm.menu_group'])
                    ->distinct()
                    ->limit(20)
                    ->get();

                foreach ($rows as $r) {
                    $id = (int) $r->custom_map_id;
                    $maps[$id] = [
                        'id' => $id,
                        'name' => (string) $r->name,
                        'menu_group' => (string) ($r->menu_group ?? ''),
                        'source' => 'auto',
                        'view_url' => "/maps/custom/{$id}",
                        'edit_url' => "/maps/custom/{$id}/edit",
                    ];
                }
            }

            // 2. Admin-linked maps in ops_hub_site_maps
            if (Schema::hasTable('ops_hub_site_maps')) {
                $linked = DB::table('ops_hub_site_maps as sm')
                    ->join('custom_maps as m', 'm.custom_map_id', '=', 'sm.custom_map_id')
                    ->where('sm.location_id', $locationId)
                    ->get(['m.custom_map_id', 'm.name', 'm.menu_group', 'sm.label']);

                foreach ($linked as $r) {
                    $id = (int) $r->custom_map_id;
                    $maps[$id] = [
                        'id' => $id,
                        'name' => (string) ($r->label ?: $r->name),
                        'menu_group' => (string) ($r->menu_group ?? ''),
                        'source' => 'pinned',
                        'view_url' => "/maps/custom/{$id}",
                        'edit_url' => "/maps/custom/{$id}/edit",
                    ];
                }
            }
        } catch (Throwable) {
            return [];
        }

        return array_values($maps);
    }

    /** @return array<int, array{id:int, name:string, menu_group:string}> */
    private function listAllCustomMaps(): array
    {
        try {
            if (! Schema::hasTable('custom_maps')) {
                return [];
            }

            return DB::table('custom_maps')
                ->orderBy('name')
                ->limit(200)
                ->get(['custom_map_id', 'name', 'menu_group'])
                ->map(static fn ($r): array => [
                    'id' => (int) $r->custom_map_id,
                    'name' => (string) $r->name,
                    'menu_group' => (string) ($r->menu_group ?? ''),
                ])
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Single-SQL fast reconciled aggregation across all 600+ locations.
     *
     * @param array<int, int>|null $allowedIds
     * @return array<int, array<string, mixed>>
     */
    private function queryLiveSiteSummaries(?array $allowedIds): array
    {
        try {
            $staleCutoff = gmdate('Y-m-d H:i:s', time() - 1200);
            $q = DB::table('locations as l')
                ->leftJoin('devices as d', 'd.location_id', '=', 'l.id')
                ->selectRaw(
                    "l.id as location_id, l.location as location_name, "
                    ."COUNT(d.device_id) as devices_total, "
                    ."SUM(CASE WHEN d.device_id IS NOT NULL AND d.disabled = 0 AND d.ignore = 0 THEN 1 ELSE 0 END) as devices_monitored, "
                    ."SUM(CASE WHEN d.device_id IS NOT NULL AND d.status = 1 AND d.disabled = 0 AND d.ignore = 0 THEN 1 ELSE 0 END) as devices_online, "
                    ."SUM(CASE WHEN d.device_id IS NOT NULL AND d.status = 0 AND d.disabled = 0 AND d.ignore = 0 THEN 1 ELSE 0 END) as devices_down, "
                    ."SUM(CASE WHEN d.device_id IS NOT NULL AND d.disabled = 1 THEN 1 ELSE 0 END) as devices_disabled, "
                    ."SUM(CASE WHEN d.device_id IS NOT NULL AND d.disabled = 0 AND d.ignore = 1 THEN 1 ELSE 0 END) as devices_ignored, "
                    ."SUM(CASE WHEN d.device_id IS NOT NULL AND d.disabled = 0 AND d.ignore = 0 AND (d.last_polled IS NULL OR d.last_polled < ?) THEN 1 ELSE 0 END) as stale_devices",
                    [$staleCutoff]
                )
                ->groupBy('l.id', 'l.location')
                ->orderBy('l.location');

            if ($allowedIds !== null) {
                $q->whereIn('l.id', $allowedIds);
            }

            $rows = $q->limit(2000)->get();

            // Active alerts + earliest timestamp per location (only monitored devices!)
            $alertCounts = [];
            try {
                $alertRows = DB::table('alerts as a')
                    ->join('devices as d', 'd.device_id', '=', 'a.device_id')
                    ->leftJoin('alert_rules as r', 'r.id', '=', 'a.rule_id')
                    ->where('a.state', '>', 0)
                    ->where('d.disabled', 0)
                    ->where('d.ignore', 0)
                    ->whereNotNull('d.location_id')
                    ->selectRaw("d.location_id, COUNT(*) as active_count, SUM(CASE WHEN r.severity = 'critical' THEN 1 ELSE 0 END) as crit_count, MIN(a.timestamp) as earliest_at")
                    ->groupBy('d.location_id')
                    ->get();
                foreach ($alertRows as $ar) {
                    $alertCounts[(int) $ar->location_id] = [
                        'active' => (int) $ar->active_count,
                        'critical' => (int) $ar->crit_count,
                        'earliest_at' => $ar->earliest_at ? (string) $ar->earliest_at : null,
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
                $monitored = (int) ($r->devices_monitored ?? 0);
                $online = (int) ($r->devices_online ?? 0);
                $down = (int) ($r->devices_down ?? 0);
                $disabled = (int) ($r->devices_disabled ?? 0);
                $ignored = (int) ($r->devices_ignored ?? 0);
                $stale = (int) ($r->stale_devices ?? 0);
                $activeAlerts = $alertCounts[$locId]['active'] ?? 0;
                $critAlerts = $alertCounts[$locId]['critical'] ?? 0;
                $earliestAt = $alertCounts[$locId]['earliest_at'] ?? null;

                $eval = SiteHealthScorer::evaluate([
                    'devices_monitored' => $monitored,
                    'devices_disabled' => $disabled,
                    'devices_ignored' => $ignored,
                    'devices_down' => $down,
                    'alerts_active' => $activeAlerts,
                    'alerts_critical' => $critAlerts,
                    'stale_devices' => $stale,
                ], $weights);

                $sinceHuman = $earliestAt !== null
                    ? IncidentHandoverService::formatDuration(max(1, (int) floor((time() - strtotime($earliestAt)) / 60)))
                    : null;

                $out[] = [
                    'location_id' => $locId,
                    'location_name' => $name,
                    'health_score' => $eval['score'],
                    'status' => $eval['status'],
                    'override' => $eval['override'],
                    'primary_issue' => $eval['primary_issue'],
                    'since_human' => $sinceHuman,
                    'devices_total' => $total,
                    'devices_monitored' => $monitored,
                    'devices_online' => $online,
                    'devices_down' => $down,
                    'devices_disabled' => $disabled,
                    'devices_ignored' => $ignored,
                    'stale_devices' => $stale,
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

            usort($out, static fn (array $a, array $b): int => self::statusSeverityRank($b['status']) <=> self::statusSeverityRank($a['status'])
                ?: ((int) ($a['health_score'] ?? 101)) <=> ((int) ($b['health_score'] ?? 101))
                ?: strcmp($a['location_name'], $b['location_name']));

            return $out;
        } catch (Throwable) {
            return [];
        }
    }

    /** @param array<int, int> $deviceIds @return array<int, array<string, mixed>> */
    private function loadSiteDevices(array $deviceIds): array
    {
        if ($deviceIds === []) {
            return [];
        }

        $rows = DB::table('devices')
            ->whereIn('device_id', $deviceIds)
            ->orderBy('disabled')
            ->orderBy('status')
            ->orderBy('hostname')
            ->get(['device_id', 'hostname', 'sysName', 'ip', 'status', 'disabled', 'ignore', 'os', 'version', 'hardware', 'type', 'uptime', 'last_polled']);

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
            $ipStr = '';
            if (! empty($d->ip)) {
                $unpacked = @inet_ntop((string) $d->ip);
                $ipStr = is_string($unpacked) ? $unpacked : (string) $d->ip;
            }
            $out[] = [
                'device_id' => $id,
                'hostname' => (string) $d->hostname,
                'sysName' => (string) ($d->sysName ?? ''),
                'ip' => $ipStr ?: (string) $d->hostname,
                'status' => (int) ($d->status ?? 0),
                'disabled' => (int) ($d->disabled ?? 0),
                'ignore' => (int) ($d->ignore ?? 0),
                'os' => (string) ($d->os ?? ''),
                'version' => (string) ($d->version ?? ''),
                'hardware' => (string) ($d->hardware ?? ''),
                'type' => (string) ($d->type ?? ''),
                'last_polled' => (string) ($d->last_polled ?? ''),
                'alerts' => $alertsByDev[$id]['alerts'] ?? 0,
                'critical_alerts' => $alertsByDev[$id]['critical'] ?? 0,
                'group_names' => $groupsByDev[$id] ?? [],
            ];
        }

        return $out;
    }

    /** @param array<int, int> $deviceIds @return array{active:int, critical:int, earliest_at:?string} */
    private function loadAlertStats(array $deviceIds): array
    {
        if ($deviceIds === []) {
            return ['active' => 0, 'critical' => 0, 'earliest_at' => null];
        }

        try {
            $row = DB::table('alerts as a')
                ->join('devices as d', 'd.device_id', '=', 'a.device_id')
                ->leftJoin('alert_rules as r', 'r.id', '=', 'a.rule_id')
                ->whereIn('a.device_id', $deviceIds)
                ->where('d.disabled', 0)
                ->where('d.ignore', 0)
                ->where('a.state', '>', 0)
                ->selectRaw("COUNT(*) as active_cnt, SUM(CASE WHEN r.severity = 'critical' THEN 1 ELSE 0 END) as crit_cnt, MIN(a.timestamp) as earliest_at")
                ->first();

            return [
                'active' => (int) ($row->active_cnt ?? 0),
                'critical' => (int) ($row->crit_cnt ?? 0),
                'earliest_at' => ! empty($row->earliest_at) ? (string) $row->earliest_at : null,
            ];
        } catch (Throwable) {
            return ['active' => 0, 'critical' => 0, 'earliest_at' => null];
        }
    }

    /** @param array<int, int> $deviceIds @return array{wan_total:int, wan_degraded:int, wan_down:int, error_ports:int, saturated_ports:int} */
    private function loadPortStats(array $deviceIds): array
    {
        if ($deviceIds === []) {
            return ['wan_total' => 0, 'wan_degraded' => 0, 'wan_down' => 0, 'error_ports' => 0, 'saturated_ports' => 0];
        }

        try {
            $ports = DB::table('ports as p')
                ->join('devices as d', 'd.device_id', '=', 'p.device_id')
                ->leftJoin('ports_statistics as ps', 'ps.port_id', '=', 'p.port_id')
                ->whereIn('p.device_id', $deviceIds)
                ->where('d.disabled', 0)
                ->where('d.ignore', 0)
                ->where('p.deleted', 0)
                ->where('p.disabled', 0)
                ->where('p.ignore', 0)
                ->get(['p.ifAlias', 'p.ifDescr', 'p.ifOperStatus', 'p.ifAdminStatus', 'p.ifSpeed', 'p.ifInOctets_rate', 'p.ifOutOctets_rate', 'p.ifInErrors_delta', 'p.ifOutErrors_delta', 'ps.ifInDiscards_delta', 'ps.ifOutDiscards_delta']);

            $wanTotal = 0;
            $wanDegraded = 0;
            $wanDown = 0;
            $errorPorts = 0;
            $saturatedPorts = 0;

            foreach ($ports as $p) {
                $alias = strtolower((string) ($p->ifAlias ?? '').' '.(string) ($p->ifDescr ?? ''));
                $isWan = (bool) preg_match('/\b(wan|isp|transit|dia|mpls|internet|circuit|peering|uplink)\b/i', $alias);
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
        try {
            return (int) DB::table('eventlog')
                ->whereIn('device_id', $deviceIds)
                ->where('datetime', '>=', $since)
                ->whereIn('type', ['system', 'semaphore', 'nautobot', 'webssh', 'oxidized', 'os'])
                ->count();
        } catch (Throwable) {
            return 0;
        }
    }

    /** @param array<int, int> $deviceIds @return array<string, mixed> */
    private function loadWanSection(array $deviceIds): array
    {
        $wanPorts = [];
        try {
            $wanPorts = DB::table('ports as p')
                ->join('devices as d', 'd.device_id', '=', 'p.device_id')
                ->leftJoin('ports_statistics as ps', 'ps.port_id', '=', 'p.port_id')
                ->whereIn('p.device_id', $deviceIds)
                ->where('d.disabled', 0)
                ->where('p.deleted', 0)
                ->where(function ($q): void {
                    $q->where('p.ifAlias', 'like', '%WAN%')
                        ->orWhere('p.ifAlias', 'like', '%ISP%')
                        ->orWhere('p.ifAlias', 'like', '%MPLS%')
                        ->orWhere('p.ifAlias', 'like', '%DIA%')
                        ->orWhere('p.ifAlias', 'like', '%Internet%')
                        ->orWhere('p.ifAlias', 'like', '%Uplink%')
                        ->orWhere('p.ifDescr', 'like', '%wan%');
                })
                ->limit(40)
                ->selectRaw(
                    'd.device_id, d.hostname, p.port_id, p.ifName, p.ifAlias, p.ifOperStatus, p.ifSpeed, '
                    .'(COALESCE(p.ifInOctets_rate,0) * 8) as in_bps, (COALESCE(p.ifOutOctets_rate,0) * 8) as out_bps, '
                    .'CASE WHEN p.ifSpeed > 0 THEN ROUND(GREATEST(COALESCE(p.ifInOctets_rate,0), COALESCE(p.ifOutOctets_rate,0)) * 8 / p.ifSpeed * 100, 1) ELSE 0 END as util_pct, '
                    .'(COALESCE(p.ifInErrors_delta,0) + COALESCE(p.ifOutErrors_delta,0) + COALESCE(ps.ifInDiscards_delta,0) + COALESCE(ps.ifOutDiscards_delta,0)) as err_discards'
                )
                ->get()
                ->map(static fn ($r): array => (array) $r)->all();
        } catch (Throwable) {
            $wanPorts = [];
        }

        $bgpPeers = [];
        try {
            $bgpPeers = DB::table('bgpPeers as b')
                ->join('devices as d', 'd.device_id', '=', 'b.device_id')
                ->whereIn('b.device_id', $deviceIds)
                ->limit(40)
                ->get(['d.device_id', 'd.hostname', 'b.bgpPeerIdentifier', 'b.bgpPeerRemoteAs', 'b.bgpPeerState', 'b.bgpPeerAdminStatus', 'b.bgpPeerDescr'])
                ->map(static fn ($r): array => (array) $r)->all();
        } catch (Throwable) {
            // Non-fatal
        }

        return ['section' => 'wan', 'wan_ports' => $wanPorts, 'bgp_peers' => $bgpPeers];
    }

    /** @param array<int, int> $deviceIds @return array<string, mixed> */
    private function loadTrafficSection(array $deviceIds): array
    {
        $topPorts = [];
        try {
            $topPorts = DB::table('ports as p')
                ->join('devices as d', 'd.device_id', '=', 'p.device_id')
                ->leftJoin('ports_statistics as ps', 'ps.port_id', '=', 'p.port_id')
                ->whereIn('p.device_id', $deviceIds)
                ->where('d.disabled', 0)
                ->where('p.deleted', 0)
                ->where('p.ifOperStatus', 'up')
                ->where('p.ifSpeed', '>', 0)
                ->selectRaw(
                    'd.device_id, d.hostname, p.port_id, p.ifName, p.ifAlias, p.ifSpeed, '
                    .'(COALESCE(p.ifInOctets_rate,0) * 8) as in_bps, (COALESCE(p.ifOutOctets_rate,0) * 8) as out_bps, '
                    .'ROUND(GREATEST(COALESCE(p.ifInOctets_rate,0), COALESCE(p.ifOutOctets_rate,0)) * 8 / p.ifSpeed * 100, 1) as util_pct, '
                    .'(COALESCE(p.ifInErrors_delta,0) + COALESCE(p.ifOutErrors_delta,0) + COALESCE(ps.ifInDiscards_delta,0) + COALESCE(ps.ifOutDiscards_delta,0)) as err_discards'
                )
                ->orderByDesc('util_pct')
                ->limit(25)
                ->get()->map(static fn ($r): array => (array) $r)->all();
        } catch (Throwable) {
            $topPorts = [];
        }

        return ['section' => 'traffic', 'top_ports' => $topPorts];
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
            ->map(static fn ($r): array => (array) $r)->all();

        return ['section' => 'changes', 'events' => $events];
    }

    /** @param array<int, int> $deviceIds @return array<string, mixed> */
    private function loadIncidentsSection(array $deviceIds): array
    {
        $alerts = DB::table('alerts as a')
            ->join('devices as d', 'd.device_id', '=', 'a.device_id')
            ->leftJoin('alert_rules as r', 'r.id', '=', 'a.rule_id')
            ->whereIn('a.device_id', $deviceIds)
            ->where('d.disabled', 0)
            ->where('d.ignore', 0)
            ->where('a.state', '>', 0)
            ->orderByDesc('a.timestamp')
            ->limit(50)
            ->get(['a.id', 'a.timestamp', 'a.state', 'd.device_id', 'd.hostname', 'r.name as rule_name', 'r.severity'])
            ->map(static fn ($r): array => (array) $r)->all();

        return ['section' => 'incidents', 'active_alerts' => $alerts];
    }

    /** @param array<int, int> $deviceIds @return array<string, mixed> */
    private function loadSecurityLifecycleSection(array $deviceIds): array
    {
        $devices = DB::table('devices')->whereIn('device_id', $deviceIds)->where('disabled', 0)->get(['device_id', 'hostname', 'os', 'version', 'snmpver']);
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
        $missingQuery = DB::table('devices')
            ->whereIn('device_id', $deviceIds)->where('disabled', 0)
            ->where(function ($q): void { $q->whereNull('serial')->orWhere('serial', ''); });
        $missingSerial = (int) (clone $missingQuery)->count();
        $missingRows = $missingQuery
            ->limit(30)
            ->get(['device_id', 'hostname', 'os', 'hardware'])
            ->map(static fn ($r): array => (array) $r)
            ->all();
        $monitoredTotal = max(1, (int) DB::table('devices')->whereIn('device_id', $deviceIds)->where('disabled', 0)->count());

        return [
            'section' => 'compliance',
            'location_id' => $locationId,
            'authoritative_compliance_sot' => (string) ($settings['sot_compliance'] ?? 'nautobot'),
            'inventory_serial_completeness_pct' => round((($monitoredTotal - $missingSerial) / $monitoredTotal) * 100, 1),
            'missing_serial_count' => $missingSerial,
            'total_devices' => $monitoredTotal,
            'missing_serial_devices' => $missingRows,
        ];
    }

    /** @param array<int, int> $deviceIds @return array<string, mixed> */
    private function loadContactsAndAppSection(int $locationId, array $deviceIds): array
    {
        $services = [];
        try {
            $services = DB::table('services as s')
                ->join('devices as d', 'd.device_id', '=', 's.device_id')
                ->whereIn('s.device_id', $deviceIds)->limit(40)
                ->get(['d.device_id', 'd.hostname', 's.service_type', 's.service_desc', 's.service_status', 's.service_message'])
                ->map(static fn ($r): array => (array) $r)->all();
        } catch (Throwable) {
            // Non-fatal
        }

        $contacts = DB::table('devices')
            ->whereIn('device_id', $deviceIds)->whereNotNull('sysContact')->where('sysContact', '!=', '')
            ->distinct()->limit(15)->pluck('sysContact')->all();

        return ['section' => 'contacts', 'location_id' => $locationId, 'snmp_contacts' => $contacts, 'application_services' => $services];
    }

    /** @param array<string, mixed> $d */
    private static function isCoreOrDistribution(array $d): bool
    {
        $name = strtolower((string) (($d['sysName'] ?? '').' '.($d['hostname'] ?? '')));

        return (bool) preg_match('/(^|[-_.])(core|cr|dist|spine)([-_.]?\d+)?($|[-_.])/i', $name);
    }

    private static function extractSiteGroupPrefix(string $locationName): string
    {
        if (str_contains($locationName, ' - ')) {
            return trim(explode(' - ', $locationName, 2)[0]);
        }
        if (str_contains($locationName, '/')) {
            return trim(explode('/', $locationName, 2)[0]);
        }
        if (str_contains($locationName, ',')) {
            $parts = explode(',', $locationName);

            return trim((string) end($parts));
        }

        return 'General';
    }

    private static function statusSeverityRank(string $status): int
    {
        return match ($status) {
            'critical' => 5,
            'degraded' => 4,
            'unknown' => 3,
            'maintenance' => 2,
            'unmonitored' => 1,
            default => 0,
        };
    }

    /**
     * @param array{active:int, critical:int} $alerts
     * @param array{total:int, degraded:int, down:int} $wan
     * @param array{error_ports:int, saturated_ports:int} $ports
     * @param array<string, mixed> $topology
     */
    private function buildDeterministicSummary(
        string $siteName,
        int $monitored,
        int $down,
        array $alerts,
        array $wan,
        array $ports,
        array $topology,
    ): string {
        $parts = [];
        if (($wan['down'] ?? 0) > 0 || ($wan['degraded'] ?? 0) > 0) {
            $parts[] = sprintf('Uplink/WAN degradation detected (%d degraded/down of %d tracked).', $wan['degraded'] + $wan['down'], max(1, $wan['total']));
        }
        if ($ports['error_ports'] > 0) {
            $parts[] = sprintf('Elevated interface errors/discards observed on %d port(s).', $ports['error_ports']);
        }
        if ($down > 0) {
            $parts[] = sprintf('%d of %d monitored devices are currently unreachable.', $down, $monitored);
        } else {
            $parts[] = 'No core or monitored switch outage has been observed.';
        }
        if ($alerts['active'] > 0) {
            $parts[] = sprintf('%d active alert(s) (%d critical) require attention.', $alerts['active'], $alerts['critical']);
        }

        return $parts === []
            ? "{$siteName} is operating normally across {$monitored} monitored devices."
            : implode(' ', $parts);
    }
}

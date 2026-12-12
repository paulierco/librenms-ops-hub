<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services;

use Illuminate\Support\Facades\Cache;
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
        private readonly OxidizedBackupService $oxidized = new OxidizedBackupService(),
    ) {
    }

    /**
     * Fast 600-site directory listing with canonical reconciled device & health states.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listSites(mixed $user = null, bool $forceLive = false): array
    {
        $allowedIds = AccessGuard::authorizedLocationIds($user);
        $allowedDeviceIds = AccessGuard::authorizedDeviceIds($user);
        if ($allowedIds === [] || $allowedDeviceIds === []) {
            return [];
        }

        // Security (3.12): Restricted users with per-device scoping NEVER read global all-device site snapshots!
        $isDeviceRestricted = $allowedDeviceIds !== null;

        if (! $forceLive && ! $isDeviceRestricted) {
            $cached = $this->snapshots->listSiteSnapshots($allowedIds);
            // Only use cached snapshots if they contain v0.4 canonical fields AND are fresh (< 10 min old).
            // If stale (e.g. cron not configured), auto-refresh on demand so sites never turn grey "Unknown".
            if ($cached !== [] && array_key_exists('core_total', $cached[0])) {
                $anyStale = false;
                foreach ($cached as $row) {
                    $f = is_array($row['freshness'] ?? null) ? $row['freshness'] : [];
                    $fState = (string) ($f['state'] ?? '');
                    $age = isset($f['age_seconds']) && is_numeric($f['age_seconds']) ? (int) $f['age_seconds'] : null;
                    if ($age === null || $age > 600 || in_array($fState, ['stale', 'unknown'], true)) {
                        $anyStale = true;
                        break;
                    }
                }
                if (! $anyStale) {
                    return $cached;
                }
            }
        }

        $live = $this->queryLiveSiteSummaries($allowedIds, $allowedDeviceIds);
        if (! $isDeviceRestricted && $allowedIds === null && $live !== []) {
            try {
                $this->snapshots->putSiteSnapshotsBatch($live);
            } catch (Throwable) {
                // Non-fatal
            }
        }

        return $live;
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
        $now = gmdate('Y-m-d H:i:s');
        $historyBatch = [];

        foreach ($live as $site) {
            $locId = (int) ($site['location_id'] ?? 0);
            if ($locId <= 0) {
                continue;
            }
            $historyBatch[] = [
                'location_id' => $locId,
                'health_score' => isset($site['health_score']) && is_numeric($site['health_score']) ? (int) $site['health_score'] : null,
                'status' => (string) ($site['status'] ?? 'healthy'),
                'devices_online' => (int) ($site['devices_online'] ?? 0),
                'devices_down' => (int) ($site['devices_down'] ?? 0),
                'alerts_active' => (int) ($site['alerts_active'] ?? 0),
                'recorded_at' => $now,
            ];
        }

        $count = $this->snapshots->putSiteSnapshotsBatch($live);
        $this->snapshots->appendSiteHealthHistoryBatch($historyBatch);

        $durationMs = (int) round((microtime(true) - $start) * 1000);
        PerformanceMonitorService::record('site_snapshot_refresh', $durationMs, "{$count} sites");

        return [
            'sites_refreshed' => $count,
            'duration_ms' => $durationMs,
        ];
    }

    /**
     * Group 600+ sites into collapsible heatmap bands by real metadata
     * (`region`, `country`, `business_unit`, `site_type`, `criticality`, `network_zone`, `status`, `all`),
     * sorting tiles within each group by severity (Critical -> Degraded -> Unknown -> Maintenance -> Healthy).
     *
     * @param array<int, array<string, mixed>> $sites
     * @return array<string, array<int, array<string, mixed>>>
     */
    public static function groupSitesForHeatmap(array $sites, string $groupBy = 'region'): array
    {
        $groups = [];
        foreach ($sites as $s) {
            $name = trim((string) ($s['location_name'] ?? 'Unknown'));
            $key = match ($groupBy) {
                'status' => ucfirst((string) ($s['status'] ?? 'healthy')),
                'country' => (string) ($s['country'] ?? 'Unassigned'),
                'business_unit' => (string) ($s['business_unit'] ?? 'General'),
                'site_type' => (string) ($s['site_type'] ?? 'Site'),
                'criticality' => (string) ($s['criticality'] ?? 'Standard'),
                'network_zone' => (string) ($s['network_zone'] ?? 'IT'),
                'all' => 'Global Network',
                default => (string) ($s['region'] ?? self::extractSiteGroupPrefix($name)),
            };
            $groups[$key !== '' ? $key : 'Unassigned'][] = $s;
        }

        // Sort tiles within each group: critical -> degraded -> unknown -> maintenance -> unmonitored -> healthy
        foreach ($groups as &$gSites) {
            usort($gSites, static fn (array $a, array $b): int => self::statusSeverityRank((string) ($b['status'] ?? 'healthy')) <=> self::statusSeverityRank((string) ($a['status'] ?? 'healthy'))
                ?: ((int) ($a['health_score'] ?? 101)) <=> ((int) ($b['health_score'] ?? 101))
                ?: strcmp((string) ($a['location_name'] ?? ''), (string) ($b['location_name'] ?? '')));
        }
        unset($gSites);

        // Sort groups by affected sites descending, then count descending
        uksort($groups, static function (string $a, string $b) use ($groups): int {
            $affA = count(array_filter($groups[$a], static fn (array $s): bool => in_array((string) ($s['status'] ?? 'healthy'), ['critical', 'degraded', 'unknown'], true)));
            $affB = count(array_filter($groups[$b], static fn (array $s): bool => in_array((string) ($s['status'] ?? 'healthy'), ['critical', 'degraded', 'unknown'], true)));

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
        $resourceIssues = $this->loadResourceIssuesForDevices($deviceIds);
        $backupInfo = $this->oxidized->getBackupStatus([$locationId]);
        $backupCompliancePct = $backupInfo['has_telemetry']
            ? ($backupInfo['by_location'][$locationId]['pct'] ?? $backupInfo['compliance_pct'])
            : null;
        $recentChanges = $this->countRecentChanges24h($deviceIds);
        $customMaps = $this->discoverSiteCustomMaps($locationId, $deviceIds);
        $allAvailableMaps = $this->listAllCustomMaps();

        $weights = (array) (SettingsStore::all()['health_weights'] ?? SiteHealthScorer::DEFAULT_WEIGHTS);
        $canonical = self::evaluateCanonicalSite(
            $devices,
            $alertStats,
            $portStats,
            $resourceIssues,
            $backupCompliancePct,
            $weights,
        );
        $eval = $canonical['eval'];
        $devicesTotal = $canonical['devices_total'];
        $devicesMonitored = $canonical['devices_monitored'];
        $devicesOnline = $canonical['devices_online'];
        $devicesDown = $canonical['devices_down'];
        $devicesDisabled = $canonical['devices_disabled'];
        $devicesIgnored = $canonical['devices_ignored'];
        $staleDevices = $canonical['stale_devices'];

        $wanSummary = [
            'total' => $portStats['wan_total'],
            'degraded' => $portStats['wan_degraded'],
            'down' => $portStats['wan_down'],
        ];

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

        $localContacts = [];
        foreach ($devices as $dv) {
            $c = trim((string) ($dv['sysContact'] ?? ''));
            if ($c !== '' && ! in_array($c, $localContacts, true)) {
                $localContacts[] = $c;
                if (count($localContacts) >= 3) {
                    break;
                }
            }
        }
        $refreshedIso = gmdate('c');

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
            'core_total' => $canonical['core_total'],
            'core_down' => $canonical['core_down'],
            'stale_devices' => $staleDevices,
            'alerts_active' => $alertStats['active'],
            'alerts_critical' => $alertStats['critical'],
            'wan_total' => $wanSummary['total'],
            'wan_down' => $wanSummary['down'],
            'wan_degraded' => $wanSummary['degraded'] + $wanSummary['down'],
            'wan_max_util_pct' => $portStats['wan_max_util_pct'],
            'resource_issues' => $resourceIssues,
            'documentation_pct' => $existingSnap['documentation_pct'] ?? null,
            'compliance_pct' => $backupCompliancePct,
            'recent_changes_24h' => $recentChanges,
            'error_ports' => $portStats['error_ports'],
            'saturated_ports' => $portStats['saturated_ports'],
            'local_contacts' => $localContacts,
            'current_issue' => $currentIssue,
            'topology' => $topology,
            'health_history' => $this->snapshots->getSiteHealthHistory($locationId, 24),
            'custom_maps' => $customMaps,
            'all_custom_maps' => $allAvailableMaps,
            'devices' => $devices,
            'ai_summary' => $aiSummary,
            'ai_summary_at' => $existingSnap['ai_summary_at'] ?? $refreshedIso,
            'site_tools' => $this->tools->resolveToolsForSite([
                'site' => (string) $loc->location,
                'location_id' => (int) $loc->id,
            ], $user),
            'refreshed_at' => $refreshedIso,
            'freshness' => SnapshotStore::evaluateFreshness($refreshedIso),
        ];

        if ($forceRefresh || $existingSnap === null) {
            $snapToStore = $payload;
            unset($snapToStore['devices'], $snapToStore['all_custom_maps']);
            $this->snapshots->putSiteSnapshot($locationId, $snapToStore);
        }

        return $payload;
    }

    /**
     * Build the 3-question Site Operational Cockpit summary from live site signals (pure & unit-testable):
     *  1. Is the site operational? (status, freshness, uplink utilization, redundancy, planned maintenance)
     *  2. What is currently wrong? (active incidents, critical alerts, NAC/auth issues, SPOFs, recent changes)
     *  3. Where should the engineer investigate? (prioritized starting action, active investigation, local IT contact)
     *
     * @param array<string, mixed> $site
     * @param array<string, mixed> $siteIncidents
     * @param array<string, mixed> $siteLanHealth
     * @param array<string, mixed> $siteRedundancy
     * @param array{active?:array<int, array<string, mixed>>, upcoming?:array<int, array<string, mixed>>} $siteMaintenance
     * @param array<int, array<string, mixed>> $siteInvestigations
     * @param array<string, mixed>|null $siteMeta
     * @return array<string, mixed>
     */
    public static function buildSiteCockpit(
        array $site,
        array $siteIncidents,
        array $siteLanHealth,
        array $siteRedundancy,
        array $siteMaintenance = [],
        array $siteInvestigations = [],
        ?array $siteMeta = null,
    ): array {
        $status = (string) ($site['status'] ?? 'healthy');
        $activeMaint = array_values((array) ($siteMaintenance['active'] ?? []));
        $upcomingMaint = array_values((array) ($siteMaintenance['upcoming'] ?? []));
        $incidentsList = array_values((array) ($siteIncidents['incidents'] ?? []));
        $activeIncidentCount = (int) ($siteIncidents['correlated_count'] ?? count($incidentsList));
        $criticalAlerts = (int) ($site['alerts_critical'] ?? 0);
        $activeAlerts = (int) ($site['alerts_active'] ?? 0);
        $devicesDown = (int) ($site['devices_down'] ?? 0);
        $devicesOnline = (int) ($site['devices_online'] ?? 0);
        $devicesMonitored = (int) ($site['devices_monitored'] ?? 0);
        $staleDevices = (int) ($site['stale_devices'] ?? 0);
        $recentChanges = (int) ($site['recent_changes_24h'] ?? 0);

        // Extract NAC / authentication issues from LAN Health summary
        $nacCount = null;
        $nacHasTelemetry = false;
        foreach ((array) ($siteLanHealth['summary'] ?? []) as $sm) {
            if (($sm['key'] ?? '') === 'nac') {
                $nacHasTelemetry = ! empty($sm['has_telemetry']);
                $nacCount = $nacHasTelemetry ? (int) ($sm['total'] ?? $sm['count'] ?? 0) : null;
                break;
            }
        }

        // Redundancy condition
        $redStatus = (string) ($siteRedundancy['overall_status'] ?? 'resilient');
        $redTotal = (int) ($siteRedundancy['total_findings'] ?? 0);
        $redCrit = (int) ($siteRedundancy['critical_findings'] ?? 0);
        $redEval = (int) ($siteRedundancy['checks_evaluated'] ?? 0);
        $redLabel = $redEval === 0
            ? 'No telemetry'
            : ($redCrit > 0 ? "At risk ({$redCrit} critical SPOF)" : ($redTotal > 0 ? "Degraded ({$redTotal} finding".($redTotal === 1 ? '' : 's').')' : 'Resilient'));
        $redBadge = $redEval === 0 ? 'oh-b-muted' : ($redCrit > 0 ? 'oh-b-crit' : ($redTotal > 0 ? 'oh-b-warn' : 'oh-b-ok'));

        // Uplink utilization
        $wanTotal = (int) ($site['wan_total'] ?? 0);
        $wanDown = (int) ($site['wan_down'] ?? 0);
        $wanDegraded = (int) ($site['wan_degraded'] ?? 0);
        $wanMaxUtil = isset($site['wan_max_util_pct']) && is_numeric($site['wan_max_util_pct'])
            ? round((float) $site['wan_max_util_pct'], 1)
            : null;
        if ($wanTotal === 0) {
            $uplinkLabel = 'No tagged uplinks';
            $uplinkBadge = 'oh-b-muted';
        } elseif ($wanDown > 0) {
            $uplinkLabel = "{$wanDown}/{$wanTotal} down".($wanMaxUtil !== null ? " · {$wanMaxUtil}% peak" : '');
            $uplinkBadge = 'oh-b-crit';
        } elseif ($wanDegraded > 0 || ($wanMaxUtil !== null && $wanMaxUtil >= 80.0)) {
            $uplinkLabel = ($wanMaxUtil !== null ? "{$wanMaxUtil}% peak" : 'Degraded')." · {$wanTotal} uplink".($wanTotal === 1 ? '' : 's');
            $uplinkBadge = 'oh-b-warn';
        } else {
            $uplinkLabel = ($wanMaxUtil !== null ? "{$wanMaxUtil}% peak" : 'Normal')." · {$wanTotal} UP";
            $uplinkBadge = 'oh-b-ok';
        }

        // Monitoring freshness
        $freshInfo = is_array($site['freshness'] ?? null)
            ? $site['freshness']
            : SnapshotStore::evaluateFreshness(isset($site['refreshed_at']) ? (string) $site['refreshed_at'] : null);
        $freshState = (string) ($freshInfo['state'] ?? 'fresh');
        if ($staleDevices > 0 && $freshState === 'fresh') {
            $freshLabel = "Delayed · {$staleDevices} stale device".($staleDevices === 1 ? '' : 's');
            $freshBadge = 'oh-b-warn';
        } else {
            $freshLabel = ucfirst($freshState).($staleDevices > 0 ? " · {$staleDevices} stale" : '');
            $freshBadge = match ($freshState) {
                'fresh' => 'oh-b-ok',
                'delayed' => 'oh-b-warn',
                'stale' => 'oh-b-warn',
                default => 'oh-b-muted',
            };
        }

        // Planned maintenance
        if ($activeMaint !== []) {
            $maintLabel = 'Active: '.(string) ($activeMaint[0]['title'] ?? 'Maintenance window');
            $maintBadge = 'oh-b-info';
        } elseif ($upcomingMaint !== []) {
            $maintLabel = 'Scheduled: '.(string) ($upcomingMaint[0]['title'] ?? 'Upcoming window');
            $maintBadge = 'oh-b-muted';
        } else {
            $maintLabel = 'None scheduled';
            $maintBadge = 'oh-b-muted';
        }

        // Question 1: Is the site operational?
        if ($activeMaint !== [] && $status !== 'critical') {
            $verdict = 'Planned Maintenance';
            $verdictClass = 'oh-b-info';
            $verdictAccent = '#3b82f6';
        } elseif ($status === 'critical') {
            $verdict = 'Outage / Critical';
            $verdictClass = 'oh-b-crit';
            $verdictAccent = '#ef4444';
        } elseif ($status === 'degraded') {
            $verdict = 'Degraded';
            $verdictClass = 'oh-b-warn';
            $verdictAccent = '#f59e0b';
        } elseif (in_array($status, ['unknown', 'unmonitored'], true)) {
            $verdict = $status === 'unmonitored' ? 'Unmonitored' : 'Unknown (Monitoring Gap)';
            $verdictClass = 'oh-b-muted';
            $verdictAccent = '#64748b';
        } else {
            $verdict = 'Operational';
            $verdictClass = 'oh-b-ok';
            $verdictAccent = '#10b981';
        }

        // Question 2: What is currently wrong? (prioritized above-the-fold issues)
        $problems = [];
        if ($devicesDown > 0) {
            $downMsg = ! empty($site['current_issue']['message'])
                ? (string) $site['current_issue']['message']
                : "{$devicesDown} monitored device(s) unreachable";
            $problems[] = [
                'severity' => 'critical',
                'label' => 'Device availability',
                'detail' => $devicesDown > 1 ? "{$devicesDown} devices unreachable (e.g. {$downMsg})" : $downMsg,
                'tab' => 'devices',
            ];
        }
        if ($activeIncidentCount > 0) {
            $topInc = $incidentsList[0] ?? [];
            $incOwner = trim((string) ($topInc['owner'] ?? ''));
            $incId = (string) ($topInc['incident_code'] ?? $topInc['incident_key'] ?? '');
            $incCat = (string) ($topInc['category_label'] ?? $topInc['title'] ?? 'Active incident');
            $problems[] = [
                'severity' => (string) ($topInc['severity'] ?? 'warning'),
                'label' => $activeIncidentCount === 1 ? 'Active incident' : "{$activeIncidentCount} active incidents",
                'detail' => trim(($incId !== '' ? "{$incId}: " : '').$incCat.($incOwner !== '' ? " (owner: {$incOwner})" : ' (unassigned)')),
                'tab' => 'incidents',
            ];
        } elseif ($criticalAlerts > 0 || $activeAlerts > 0) {
            $problems[] = [
                'severity' => $criticalAlerts > 0 ? 'critical' : 'warning',
                'label' => $criticalAlerts > 0 ? "{$criticalAlerts} critical alert(s)" : "{$activeAlerts} active alert(s)",
                'detail' => ! empty($site['primary_issue']) ? (string) $site['primary_issue'] : 'Review active alerts in Incidents tab',
                'tab' => 'incidents',
            ];
        }
        if ($nacCount !== null && $nacCount > 0) {
            $problems[] = [
                'severity' => $nacCount >= 10 ? 'critical' : 'warning',
                'label' => 'Authentication (NAC)',
                'detail' => "{$nacCount} rejected/failed 802.1X / MAB port authentication(s)",
                'tab' => 'lan',
            ];
        }
        if ($wanDown > 0 || $wanDegraded > 0) {
            $problems[] = [
                'severity' => $wanDown > 0 ? 'critical' : 'warning',
                'label' => 'Uplink health',
                'detail' => $wanDown > 0 ? "{$wanDown} WAN/uplink port(s) down" : "{$wanDegraded} WAN/uplink port(s) degraded ({$uplinkLabel})",
                'tab' => 'wan',
            ];
        }
        if ($redTotal > 0) {
            $topRed = (array) ($siteRedundancy['findings'][0] ?? []);
            $problems[] = [
                'severity' => $redCrit > 0 ? 'critical' : 'warning',
                'label' => 'Redundancy SPOF',
                'detail' => ! empty($topRed['summary'])
                    ? (string) $topRed['summary'].($redTotal > 1 ? ' (+'.($redTotal - 1).' more)' : '')
                    : "{$redTotal} redundancy risk(s) detected",
                'tab' => 'redundancy',
            ];
        }
        if ($staleDevices > 0) {
            $problems[] = [
                'severity' => 'warning',
                'label' => 'Monitoring freshness',
                'detail' => "{$staleDevices} device(s) have stale polling telemetry",
                'tab' => 'devices',
            ];
        }
        if ($recentChanges > 0 && ($problems !== [] || $status !== 'healthy')) {
            $problems[] = [
                'severity' => 'info',
                'label' => 'Recent config changes',
                'detail' => "{$recentChanges} configuration/system change event(s) in last 24h — check correlation",
                'tab' => 'changes',
            ];
        }

        // Question 3: Where should the engineer investigate?
        $primaryTargetHost = (string) ($site['current_issue']['hostname'] ?? '');
        if ($devicesDown > 0) {
            $startingPoint = $primaryTargetHost !== ''
                ? "Start with unreachable device {$primaryTargetHost} — verify power/uplink in Topology, then check Syslog and recent Changes."
                : "Inspect the {$devicesDown} unreachable device(s) in Devices and verify upstream path in Topology.";
            $recommendedTab = 'devices';
            $recommendedActionLabel = 'Inspect Down Devices';
        } elseif ($activeIncidentCount > 0) {
            $topInc = $incidentsList[0] ?? [];
            $startingPoint = 'Review correlated incident '.trim((string) ($topInc['incident_code'] ?? '')).' ('.(string) ($topInc['category_label'] ?? 'active').') and verify related alerts & recent changes.';
            $recommendedTab = 'incidents';
            $recommendedActionLabel = 'Open Site Incidents';
        } elseif ($nacCount !== null && $nacCount > 0) {
            $startingPoint = "Check {$nacCount} NAC/802.1X authentication failure(s) in LAN Health and verify RADIUS reachability & Graylog AAA logs.";
            $recommendedTab = 'lan';
            $recommendedActionLabel = 'Open LAN Health (NAC)';
        } elseif ($wanDown > 0 || $wanDegraded > 0) {
            $startingPoint = 'Inspect degraded WAN / uplink circuits, BGP sessions, and interface error counters.';
            $recommendedTab = 'wan';
            $recommendedActionLabel = 'Open WAN & BGP';
        } elseif ($redTotal > 0) {
            $startingPoint = "Address {$redTotal} redundancy single-point-of-failure finding(s) before a secondary fault causes an outage.";
            $recommendedTab = 'redundancy';
            $recommendedActionLabel = 'Review Redundancy';
        } elseif ($recentChanges > 0) {
            $startingPoint = "Site is healthy with {$recentChanges} change event(s) in the last 24h — verify expected config diffs if troubleshooting a user report.";
            $recommendedTab = 'changes';
            $recommendedActionLabel = 'View Recent Changes';
        } else {
            $startingPoint = 'Site is operating normally. Use Endpoint Finder, Path Explorer, or Topology below for ad-hoc troubleshooting.';
            $recommendedTab = 'endpoints';
            $recommendedActionLabel = 'Open Endpoint Finder';
        }

        // Current investigation (latest AI investigation OR assigned active incident)
        $latestAi = $siteInvestigations[0] ?? null;
        $assignedInc = null;
        foreach ($incidentsList as $inc) {
            if (trim((string) ($inc['owner'] ?? '')) !== '' || in_array((string) ($inc['state'] ?? ''), ['acknowledged', 'investigating', 'mitigated'], true)) {
                $assignedInc = $inc;
                break;
            }
        }
        $currentInvestigation = null;
        if ($latestAi !== null) {
            $currentInvestigation = [
                'type' => 'ai',
                'status' => (string) ($latestAi['status'] ?? 'completed'),
                'title' => (string) ($latestAi['report']['summary'] ?? $latestAi['title'] ?? 'Read-only AI investigation'),
                'owner' => (string) ($latestAi['requested_by'] ?? 'AI Bridge'),
                'updated_at' => (string) ($latestAi['updated_at'] ?? $latestAi['created_at'] ?? ''),
                'tab' => 'ai',
            ];
        } elseif ($assignedInc !== null) {
            $currentInvestigation = [
                'type' => 'incident',
                'status' => (string) ($assignedInc['state'] ?? 'investigating'),
                'title' => (string) ($assignedInc['title'] ?? $assignedInc['category_label'] ?? 'Assigned incident'),
                'owner' => (string) ($assignedInc['owner'] ?: 'Assigned engineer'),
                'updated_at' => (string) ($assignedInc['last_seen'] ?? ''),
                'tab' => 'incidents',
            ];
        }

        // Local IT contact (prefer Nautobot site contact if present, else LibreNMS sysContact)
        $contacts = array_values(array_filter(array_map('trim', (array) ($site['local_contacts'] ?? []))));
        $metaContact = trim((string) ($siteMeta['contact'] ?? $siteMeta['local_contact'] ?? ''));
        if ($metaContact !== '' && ! in_array($metaContact, $contacts, true)) {
            array_unshift($contacts, $metaContact);
        }

        return [
            'verdict' => $verdict,
            'verdict_class' => $verdictClass,
            'verdict_accent' => $verdictAccent,
            'devices_online' => $devicesOnline,
            'devices_monitored' => $devicesMonitored,
            'devices_down' => $devicesDown,
            'active_incidents_count' => $activeIncidentCount,
            'critical_alerts_count' => $criticalAlerts,
            'active_alerts_count' => $activeAlerts,
            'uplink_label' => $uplinkLabel,
            'uplink_badge' => $uplinkBadge,
            'uplink_max_util_pct' => $wanMaxUtil,
            'redundancy_label' => $redLabel,
            'redundancy_badge' => $redBadge,
            'redundancy_status' => $redStatus,
            'redundancy_findings_count' => $redTotal,
            'freshness_label' => $freshLabel,
            'freshness_badge' => $freshBadge,
            'freshness_state' => $freshState,
            'nac_has_telemetry' => $nacHasTelemetry,
            'nac_issues_count' => $nacCount,
            'recent_changes_24h' => $recentChanges,
            'maintenance_active_count' => count($activeMaint),
            'maintenance_upcoming_count' => count($upcomingMaint),
            'maintenance_label' => $maintLabel,
            'maintenance_badge' => $maintBadge,
            'maintenance_active' => $activeMaint,
            'maintenance_upcoming' => $upcomingMaint,
            'local_contacts' => $contacts,
            'local_contact_primary' => $contacts[0] ?? null,
            'current_investigation' => $currentInvestigation,
            'problems' => array_slice($problems, 0, 5),
            'is_clean' => $problems === [],
            'starting_point' => $startingPoint,
            'recommended_tab' => $recommendedTab,
            'recommended_action_label' => $recommendedActionLabel,
        ];
    }

    /**
     * Build the Global NOC Operations Dashboard view-model (3 primary views: noc | engineering | tools).
     * Pure & unit-testable so KPI counts, regional health bars, and assigned investigations stay deterministic.
     *
     * @param array<string, mixed> $fleet
     * @param array<int, array<string, mixed>> $sites
     * @param array<string, mixed> $incidents
     * @param array<string, mixed> $lanHealth
     * @param array<int, array<string, mixed>> $recentInvestigations
     * @return array<string, mixed>
     */
    public static function buildNocDashboardModel(
        string $requestedView,
        array $fleet,
        array $sites,
        array $incidents,
        array $lanHealth,
        array $recentInvestigations = [],
    ): array {
        $view = in_array($requestedView, ['noc', 'engineering', 'tools'], true) ? $requestedView : 'noc';

        $monitoringGaps = (int) ($fleet['sites_unknown'] ?? 0) + (int) ($fleet['sites_unmonitored'] ?? 0);
        $kpis = [
            'critical_sites' => (int) ($fleet['sites_critical'] ?? 0),
            'degraded_sites' => (int) ($fleet['sites_degraded'] ?? 0),
            'active_incidents' => (int) ($incidents['correlated_count'] ?? 0),
            'monitoring_gaps' => $monitoringGaps,
            'healthy_sites' => (int) ($fleet['sites_healthy'] ?? 0),
        ];

        // Compact regional health breakdown for Secondary area
        $grouped = self::groupSitesForHeatmap($sites, 'region');
        $regions = [];
        foreach ($grouped as $regionName => $regionSites) {
            $tot = count($regionSites);
            if ($tot === 0) {
                continue;
            }
            $crit = 0;
            $deg = 0;
            $unk = 0;
            $hlth = 0;
            foreach ($regionSites as $rs) {
                $st = (string) ($rs['status'] ?? 'healthy');
                if ($st === 'critical') {
                    $crit++;
                } elseif ($st === 'degraded') {
                    $deg++;
                } elseif (in_array($st, ['unknown', 'unmonitored'], true)) {
                    $unk++;
                } else {
                    $hlth++;
                }
            }
            $regions[] = [
                'name' => (string) $regionName,
                'total' => $tot,
                'healthy' => $hlth,
                'degraded' => $deg,
                'critical' => $crit,
                'unknown' => $unk,
                'healthy_pct' => round(($hlth / $tot) * 100, 1),
            ];
        }

        // Infrastructure problem categories (operational LAN modules only, sorted worst-first)
        $infraProblems = [];
        foreach ((array) ($lanHealth['summary'] ?? []) as $m) {
            if (! empty($m['is_compliance'])) {
                continue;
            }
            $infraProblems[] = [
                'key' => (string) ($m['key'] ?? ''),
                'label' => (string) ($m['label'] ?? ''),
                'icon' => (string) ($m['icon'] ?? 'fa-wrench'),
                'count' => ! empty($m['has_telemetry']) ? (int) ($m['total'] ?? $m['count'] ?? 0) : null,
                'has_telemetry' => ! empty($m['has_telemetry']),
                'severity' => (string) ($m['severity'] ?? 'healthy'),
            ];
        }
        usort($infraProblems, static fn (array $a, array $b): int => ((int) ($b['count'] ?? -1)) <=> ((int) ($a['count'] ?? -1)));

        // Assigned investigations: assigned/active correlated incidents + persisted AI investigations
        $assigned = [];
        foreach ((array) ($incidents['incidents'] ?? []) as $inc) {
            $owner = trim((string) ($inc['owner'] ?? ''));
            $state = (string) ($inc['state'] ?? 'new');
            if ($owner !== '' || in_array($state, ['acknowledged', 'investigating', 'mitigated'], true)) {
                $assigned[] = [
                    'kind' => 'incident',
                    'id' => (string) ($inc['incident_code'] ?? $inc['incident_key'] ?? ''),
                    'site' => (string) ($inc['site'] ?? $inc['location_name'] ?? 'Site'),
                    'location_id' => (int) ($inc['location_id'] ?? 0),
                    'title' => (string) ($inc['title'] ?? $inc['category_label'] ?? 'Incident'),
                    'owner' => $owner !== '' ? $owner : 'In progress',
                    'status' => $state,
                    'severity' => (string) ($inc['severity'] ?? 'warning'),
                    'updated_at' => (string) ($inc['last_seen'] ?? ''),
                ];
            }
        }
        foreach ($recentInvestigations as $inv) {
            $assigned[] = [
                'kind' => 'ai',
                'id' => 'AI-#'.(int) ($inv['id'] ?? 0),
                'site' => (string) ($inv['site_name'] ?? 'Site'),
                'location_id' => (int) ($inv['location_id'] ?? 0),
                'title' => (string) ($inv['report']['summary'] ?? $inv['title'] ?? 'Read-only AI investigation'),
                'owner' => (string) ($inv['requested_by'] ?? 'Engineer'),
                'status' => (string) ($inv['status'] ?? 'completed'),
                'severity' => (string) ($inv['status'] === 'failed' ? 'warning' : 'info'),
                'updated_at' => (string) ($inv['updated_at'] ?? $inv['created_at'] ?? ''),
            ];
        }

        return [
            'active_view' => $view,
            'kpis' => $kpis,
            'regions' => array_slice($regions, 0, 8),
            'infra_problems' => $infraProblems,
            'assigned_investigations' => array_slice($assigned, 0, 8),
        ];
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
     * Per-domain fresh TTLs (seconds) for Site 360° async tabs.
     * Shared across engineers who have identical authorized device scopes to prevent
     * 25+ concurrent operators from stampeding MySQL / Oxidized / Nautobot / Graylog.
     *
     * @var array<string, int>
     */
    public const SECTION_FRESH_TTLS = [
        'wan' => 45,
        'traffic' => 45,
        'incidents' => 45,
        'security' => 90,
        'contacts' => 90,
        'compliance' => 90,
        'changes' => 90,
    ];

    public const SECTION_STALE_TTL = 300;

    /**
     * Build a deterministic, RBAC-isolated cache key for a Site 360° async domain section.
     * Two engineers with identical authorized device lists share one snapshot; a restricted
     * engineer with a subset of devices always hashes to an isolated cache entry.
     *
     * @param array<int, int> $deviceIds
     * @return array{cache_key:string, lock_key:string, scope_hash:string}
     */
    public static function buildSectionCacheKeys(int $locationId, string $section, array $deviceIds): array
    {
        $sorted = array_values(array_unique(array_map('intval', $deviceIds)));
        sort($sorted, SORT_NUMERIC);
        $scopeHash = substr(sha1(implode(',', $sorted)), 0, 16);

        return [
            'cache_key' => "ops_hub:site_sec:v1:{$locationId}:{$section}:{$scopeHash}",
            'lock_key' => "ops_hub:site_sec_lock:v1:{$locationId}:{$section}:{$scopeHash}",
            'scope_hash' => $scopeHash,
        ];
    }

    /**
     * Shared single-flight cache resolver with stale-while-revalidate stampede protection.
     *
     * Under a burst of N simultaneous requests for the same `(site, section, scope)`:
     *  - Fresh hit (`age <= freshTtl`): served immediately from shared cache (0 backend queries).
     *  - Expired / cold miss: acquires single-flight distributed lock (`Cache::lock`):
     *      - Winner refreshes once and writes shared snapshot for `$staleTtl`.
     *      - Contending workers immediately serve the stale snapshot (`stale=true, coalesced=true`)
     *        when available, or wait briefly for the winner's cold-start write instead of piling onto PHP-FPM/DB.
     *
     * @param callable(): array<string, mixed> $compute
     * @param array{
     *   get?: callable(string): mixed,
     *   put?: callable(string, mixed, int): void,
     *   lock_acquire?: callable(string, int): bool,
     *   lock_release?: callable(string): void,
     *   wait_for_fill?: callable(string): mixed
     * }|null $driver Optional injectable cache/lock driver for deterministic unit & concurrency tests.
     * @return array<string, mixed>
     */
    public static function resolveCachedSection(
        string $cacheKey,
        string $lockKey,
        int $freshTtl,
        int $staleTtl,
        callable $compute,
        bool $forceRefresh = false,
        ?array $driver = null,
        ?int $nowTs = null,
    ): array {
        $now = $nowTs ?? time();
        $freshTtl = max(5, $freshTtl);
        $staleTtl = max($freshTtl, $staleTtl);

        $laravelLock = null;
        $get = $driver['get'] ?? static function (string $k): mixed {
            if (! class_exists(Cache::class)) {
                return null;
            }
            try {
                return Cache::get($k);
            } catch (Throwable) {
                return null;
            }
        };
        $put = $driver['put'] ?? static function (string $k, mixed $v, int $ttl): void {
            if (! class_exists(Cache::class)) {
                return;
            }
            try {
                Cache::put($k, $v, $ttl);
            } catch (Throwable) {
                // Non-fatal
            }
        };
        $acquireLock = $driver['lock_acquire'] ?? static function (string $k, int $ttl) use (&$laravelLock): bool {
            if (! class_exists(Cache::class)) {
                return true;
            }
            try {
                $laravelLock = Cache::lock($k, $ttl);

                return (bool) $laravelLock->get();
            } catch (Throwable) {
                $laravelLock = null;

                return true;
            }
        };
        $releaseLock = $driver['lock_release'] ?? static function (string $k) use (&$laravelLock): void {
            if ($laravelLock !== null) {
                try {
                    $laravelLock->release();
                } catch (Throwable) {
                    // Non-fatal
                }
                $laravelLock = null;
            }
        };

        $attachMeta = static function (array $payload, bool $cached, bool $stale, bool $coalesced, int $refreshedTs) use ($now, $freshTtl): array {
            $age = max(0, $now - $refreshedTs);
            $payload['_meta'] = [
                'cached' => $cached,
                'stale' => $stale,
                'coalesced' => $coalesced,
                'freshness' => $stale ? 'stale' : 'fresh',
                'refreshed_at' => gmdate('c', $refreshedTs),
                'age_seconds' => $age,
                'ttl_seconds' => $freshTtl,
            ];

            return $payload;
        };

        $existing = $get($cacheKey);
        $hasValidEnvelope = is_array($existing) && is_array($existing['data'] ?? null) && isset($existing['refreshed_ts']);

        if (! $forceRefresh && $hasValidEnvelope) {
            $age = max(0, $now - (int) $existing['refreshed_ts']);
            if ($age <= $freshTtl) {
                return $attachMeta($existing['data'], true, false, false, (int) $existing['refreshed_ts']);
            }
        }

        // Single-flight refresh lock to prevent stampedes when 25+ engineers open the same site tab together
        $acquired = (bool) $acquireLock($lockKey, 15);
        if (! $acquired) {
            // Stale-while-revalidate: immediately return last known snapshot without stalling the worker
            if ($hasValidEnvelope) {
                return $attachMeta($existing['data'], true, true, true, (int) $existing['refreshed_ts']);
            }

            // Cold-start contention: wait briefly for the winning worker to populate the shared cache
            if (isset($driver['wait_for_fill'])) {
                $filled = ($driver['wait_for_fill'])($cacheKey);
                if (is_array($filled) && is_array($filled['data'] ?? null) && isset($filled['refreshed_ts'])) {
                    return $attachMeta($filled['data'], true, false, true, (int) $filled['refreshed_ts']);
                }
            } else {
                for ($attempt = 0; $attempt < 6; $attempt++) {
                    usleep(150_000);
                    $filled = $get($cacheKey);
                    if (is_array($filled) && is_array($filled['data'] ?? null) && isset($filled['refreshed_ts'])) {
                        return $attachMeta($filled['data'], true, false, true, (int) $filled['refreshed_ts']);
                    }
                }
            }

            // Fallback compute if lock holder failed or timed out without writing
            $fresh = $compute();
            $put($cacheKey, ['data' => $fresh, 'refreshed_ts' => $now], $staleTtl);

            return $attachMeta($fresh, false, false, false, $now);
        }

        try {
            // Double-check cache after acquiring lock in case another worker just populated it
            if (! $forceRefresh) {
                $rechecked = $get($cacheKey);
                if (is_array($rechecked) && is_array($rechecked['data'] ?? null) && isset($rechecked['refreshed_ts'])) {
                    $age = max(0, $now - (int) $rechecked['refreshed_ts']);
                    if ($age <= $freshTtl) {
                        return $attachMeta($rechecked['data'], true, false, true, (int) $rechecked['refreshed_ts']);
                    }
                }
            }

            $fresh = $compute();
            $put($cacheKey, ['data' => $fresh, 'refreshed_ts' => $now], $staleTtl);

            return $attachMeta($fresh, false, false, false, $now);
        } finally {
            $releaseLock($lockKey);
        }
    }

    /**
     * Progressive async loader for heavy per-domain Site Detail tabs with RBAC-scoped shared
     * caching, single-flight stampede locking, and stale-while-revalidate metadata.
     *
     * @return array<string, mixed>
     */
    public function loadSiteSection(int $locationId, string $section, mixed $user = null, bool $forceRefresh = false): array
    {
        $deviceIds = AccessGuard::authorizedDeviceIdsForLocation($locationId, $user);
        if ($deviceIds === []) {
            return [
                'section' => $section,
                'items' => [],
                'note' => 'No authorized devices in this site.',
                '_meta' => [
                    'cached' => false,
                    'stale' => false,
                    'coalesced' => false,
                    'freshness' => 'fresh',
                    'refreshed_at' => gmdate('c'),
                    'age_seconds' => 0,
                    'ttl_seconds' => 0,
                ],
            ];
        }

        $keys = self::buildSectionCacheKeys($locationId, $section, $deviceIds);
        $freshTtl = self::SECTION_FRESH_TTLS[$section] ?? 60;

        return self::resolveCachedSection(
            $keys['cache_key'],
            $keys['lock_key'],
            $freshTtl,
            self::SECTION_STALE_TTL,
            fn (): array => match ($section) {
                'wan' => $this->loadWanSection($deviceIds),
                'traffic' => $this->loadTrafficSection($deviceIds),
                'changes' => $this->loadChangesSection($deviceIds),
                'incidents' => $this->loadIncidentsSection($deviceIds),
                'security' => $this->loadSecurityLifecycleSection($deviceIds),
                'compliance' => $this->loadComplianceDocsSection($locationId, $deviceIds),
                'contacts' => $this->loadContactsAndAppSection($locationId, $deviceIds),
                default => ['section' => $section, 'items' => [], 'note' => 'Unknown section'],
            },
            $forceRefresh,
        );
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
                        'embed_url' => "/maps/custom/{$id}?bare=yes",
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
                        'embed_url' => "/maps/custom/{$id}?bare=yes",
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
     * Single canonical site-health evaluator used by ALL Ops Hub views:
     * Global Overview, Site Directory, Site 360°, Heatmap, Wallboard,
     * Historical Health, and AI Investigations.
     *
     * @param array<int, array<string, mixed>> $devices
     * @param array{active:int, critical:int, earliest_at:?string} $alertStats
     * @param array{wan_total:int, wan_degraded:int, wan_down:int, error_ports:int, saturated_ports:int} $portStats
     * @param array<string, int|float> $weights
     * @return array{
     *   devices_total:int, devices_monitored:int, devices_online:int, devices_down:int,
     *   devices_disabled:int, devices_ignored:int, stale_devices:int,
     *   core_total:int, core_down:int, access_total:int, access_down:int,
     *   eval: array<string, mixed>
     * }
     */
    public static function evaluateCanonicalSite(
        array $devices,
        array $alertStats,
        array $portStats,
        int $resourceIssues,
        ?float $backupCompliancePct,
        array $weights,
        ?int $now = null,
    ): array {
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
        $staleCutoff = ($now ?? time()) - 1200;

        foreach ($devices as $d) {
            if ((int) ($d['disabled'] ?? 0) === 1) {
                $devicesDisabled++;
                continue;
            }
            if ((int) ($d['ignore'] ?? 0) === 1) {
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

            if ((int) ($d['status'] ?? 0) === 1) {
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

        $eval = SiteHealthScorer::evaluate([
            'devices_monitored' => $devicesMonitored,
            'devices_disabled' => $devicesDisabled,
            'devices_ignored' => $devicesIgnored,
            'devices_down' => $devicesDown,
            'core_total' => $coreTotal,
            'core_down' => $coreDown,
            'access_total' => $accessTotal,
            'access_down' => $accessDown,
            'alerts_active' => (int) ($alertStats['active'] ?? 0),
            'alerts_critical' => (int) ($alertStats['critical'] ?? 0),
            'wan_total' => (int) ($portStats['wan_total'] ?? 0),
            'wan_down' => (int) ($portStats['wan_down'] ?? 0),
            'wan_degraded' => (int) ($portStats['wan_degraded'] ?? 0),
            'error_ports' => (int) ($portStats['error_ports'] ?? 0),
            'saturated_ports' => (int) ($portStats['saturated_ports'] ?? 0),
            'resource_issues' => max(0, $resourceIssues),
            'compliance_pct' => $backupCompliancePct,
            'stale_devices' => $staleDevices,
        ], $weights);

        return [
            'devices_total' => $devicesTotal,
            'devices_monitored' => $devicesMonitored,
            'devices_online' => $devicesOnline,
            'devices_down' => $devicesDown,
            'devices_disabled' => $devicesDisabled,
            'devices_ignored' => $devicesIgnored,
            'stale_devices' => $staleDevices,
            'core_total' => $coreTotal,
            'core_down' => $coreDown,
            'access_total' => $accessTotal,
            'access_down' => $accessDown,
            'eval' => $eval,
        ];
    }

    /**
     * Batch-aggregated canonical evaluation across all 600+ locations (4 fast queries, zero N+1).
     * Guaranteed to match Site 360° for every site under the same snapshot and permission scope.
     *
     * @param array<int, int>|null $allowedIds
     * @return array<int, array<string, mixed>>
     */
    private function queryLiveSiteSummaries(?array $allowedIds, ?array $allowedDeviceIds = null): array
    {
        try {
            $locQuery = DB::table('locations')->orderBy('location')->limit(2000);
            if ($allowedIds !== null) {
                $locQuery->whereIn('id', $allowedIds);
            }
            $locations = $locQuery->get(['id', 'location']);
            if ($locations->isEmpty()) {
                return [];
            }

            // 1. All authorized devices per location (strictly device-scoped for restricted users!)
            $devQuery = DB::table('devices')->whereNotNull('location_id');
            if ($allowedIds !== null) {
                $devQuery->whereIn('location_id', $allowedIds);
            }
            if ($allowedDeviceIds !== null) {
                $devQuery->whereIn('device_id', $allowedDeviceIds);
            }
            $devicesByLoc = [];
            foreach ($devQuery->get(['device_id', 'location_id', 'hostname', 'sysName', 'status', 'disabled', 'ignore', 'last_polled']) as $d) {
                $devicesByLoc[(int) $d->location_id][] = [
                    'device_id' => (int) $d->device_id,
                    'hostname' => (string) ($d->hostname ?? ''),
                    'sysName' => (string) ($d->sysName ?? ''),
                    'status' => (int) ($d->status ?? 0),
                    'disabled' => (int) ($d->disabled ?? 0),
                    'ignore' => (int) ($d->ignore ?? 0),
                    'last_polled' => $d->last_polled ? (string) $d->last_polled : null,
                ];
            }

            // 2. Active alerts + earliest timestamp per location (only monitored & authorized devices!)
            $alertCounts = [];
            try {
                $aq = DB::table('alerts as a')
                    ->join('devices as d', 'd.device_id', '=', 'a.device_id')
                    ->leftJoin('alert_rules as r', 'r.id', '=', 'a.rule_id')
                    ->where('a.state', '>', 0)
                    ->where('d.disabled', 0)
                    ->where('d.ignore', 0)
                    ->whereNotNull('d.location_id');
                if ($allowedIds !== null) {
                    $aq->whereIn('d.location_id', $allowedIds);
                }
                if ($allowedDeviceIds !== null) {
                    $aq->whereIn('d.device_id', $allowedDeviceIds);
                }
                $alertRows = $aq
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

            // 3. Batch WAN / uplink / error / saturated port stats per location
            $portStatsByLoc = $this->loadPortStatsByLocation($allowedIds, $allowedDeviceIds);

            // 4. Batch CPU / Memory resource issues (>=90%) per location
            $resourceIssuesByLoc = $this->loadResourceIssuesByLocation($allowedIds, $allowedDeviceIds);

            // 5. Cached Oxidized backup compliance per location (null if Oxidized not configured)
            $backupStatus = $this->oxidized->getBackupStatus($allowedIds);
            $backupByLoc = ! empty($backupStatus['has_telemetry']) ? ($backupStatus['by_location'] ?? []) : [];

            $weights = (array) (SettingsStore::all()['health_weights'] ?? SiteHealthScorer::DEFAULT_WEIGHTS);
            $emptyPort = ['wan_total' => 0, 'wan_degraded' => 0, 'wan_down' => 0, 'error_ports' => 0, 'saturated_ports' => 0];
            $emptyAlert = ['active' => 0, 'critical' => 0, 'earliest_at' => null];
            $out = [];

            foreach ($locations as $loc) {
                $locId = (int) $loc->id;
                $name = trim((string) ($loc->location ?? ''));
                if ($name === '') {
                    continue;
                }

                $locDevices = $devicesByLoc[$locId] ?? [];
                $locAlerts = $alertCounts[$locId] ?? $emptyAlert;
                $locPorts = $portStatsByLoc[$locId] ?? $emptyPort;
                $locRes = $resourceIssuesByLoc[$locId] ?? 0;
                $locBackupPct = isset($backupByLoc[$locId]['pct']) ? (float) $backupByLoc[$locId]['pct'] : null;

                $canonical = self::evaluateCanonicalSite(
                    $locDevices,
                    $locAlerts,
                    $locPorts,
                    $locRes,
                    $locBackupPct,
                    $weights,
                );
                $eval = $canonical['eval'];

                $earliestAt = $locAlerts['earliest_at'];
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
                    'devices_total' => $canonical['devices_total'],
                    'devices_monitored' => $canonical['devices_monitored'],
                    'devices_online' => $canonical['devices_online'],
                    'devices_down' => $canonical['devices_down'],
                    'devices_disabled' => $canonical['devices_disabled'],
                    'devices_ignored' => $canonical['devices_ignored'],
                    'core_total' => $canonical['core_total'],
                    'core_down' => $canonical['core_down'],
                    'stale_devices' => $canonical['stale_devices'],
                    'alerts_active' => $locAlerts['active'],
                    'alerts_critical' => $locAlerts['critical'],
                    'wan_total' => $locPorts['wan_total'],
                    'wan_down' => $locPorts['wan_down'],
                    'wan_degraded' => $locPorts['wan_degraded'] + $locPorts['wan_down'],
                    'resource_issues' => $locRes,
                    'documentation_pct' => null,
                    'compliance_pct' => $locBackupPct,
                    'recent_changes_24h' => 0,
                    'refreshed_at' => gmdate('c'),
                    'last_known_status' => $eval['status'],
                    'last_known_score' => $eval['score'],
                    'freshness' => SnapshotStore::evaluateFreshness(gmdate('c')),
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
            ->get(['device_id', 'hostname', 'sysName', 'sysContact', 'ip', 'status', 'disabled', 'ignore', 'os', 'version', 'hardware', 'type', 'uptime', 'last_polled']);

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
                'sysContact' => trim((string) ($d->sysContact ?? '')),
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

    /** @param array<int, int> $deviceIds @return array{wan_total:int, wan_degraded:int, wan_down:int, wan_max_util_pct:?float, error_ports:int, saturated_ports:int} */
    private function loadPortStats(array $deviceIds): array
    {
        if ($deviceIds === []) {
            return ['wan_total' => 0, 'wan_degraded' => 0, 'wan_down' => 0, 'wan_max_util_pct' => null, 'error_ports' => 0, 'saturated_ports' => 0];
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

            return self::aggregatePortRows($ports);
        } catch (Throwable) {
            return ['wan_total' => 0, 'wan_degraded' => 0, 'wan_down' => 0, 'wan_max_util_pct' => null, 'error_ports' => 0, 'saturated_ports' => 0];
        }
    }

    /**
     * Batch WAN / error / saturated port statistics per location (same logic as Site 360°).
     *
     * @param array<int, int>|null $allowedIds
     * @return array<int, array{wan_total:int, wan_degraded:int, wan_down:int, error_ports:int, saturated_ports:int}>
     */
    private function loadPortStatsByLocation(?array $allowedIds, ?array $allowedDeviceIds = null): array
    {
        try {
            $q = DB::table('ports as p')
                ->join('devices as d', 'd.device_id', '=', 'p.device_id')
                ->leftJoin('ports_statistics as ps', 'ps.port_id', '=', 'p.port_id')
                ->where('d.disabled', 0)
                ->where('d.ignore', 0)
                ->whereNotNull('d.location_id')
                ->where('p.deleted', 0)
                ->where('p.disabled', 0)
                ->where('p.ignore', 0)
                ->where(function ($w): void {
                    // Only pull rows that can affect WAN, error, or saturation counters (fast at 300k+ ports)
                    $w->whereRaw('(COALESCE(p.ifInErrors_delta,0) + COALESCE(p.ifOutErrors_delta,0) + COALESCE(ps.ifInDiscards_delta,0) + COALESCE(ps.ifOutDiscards_delta,0)) > 0')
                        ->orWhereRaw('(p.ifSpeed > 0 AND (GREATEST(COALESCE(p.ifInOctets_rate,0), COALESCE(p.ifOutOctets_rate,0)) * 8 / p.ifSpeed * 100) >= 80)')
                        ->orWhere('p.ifAlias', 'like', '%WAN%')
                        ->orWhere('p.ifAlias', 'like', '%ISP%')
                        ->orWhere('p.ifAlias', 'like', '%Transit%')
                        ->orWhere('p.ifAlias', 'like', '%DIA%')
                        ->orWhere('p.ifAlias', 'like', '%MPLS%')
                        ->orWhere('p.ifAlias', 'like', '%Internet%')
                        ->orWhere('p.ifAlias', 'like', '%Circuit%')
                        ->orWhere('p.ifAlias', 'like', '%Peering%')
                        ->orWhere('p.ifAlias', 'like', '%Uplink%')
                        ->orWhere('p.ifDescr', 'like', '%wan%');
                });
            if ($allowedIds !== null) {
                $q->whereIn('d.location_id', $allowedIds);
            }
            if ($allowedDeviceIds !== null) {
                $q->whereIn('d.device_id', $allowedDeviceIds);
            }

            $grouped = [];
            foreach ($q->get(['d.location_id', 'p.ifAlias', 'p.ifDescr', 'p.ifOperStatus', 'p.ifAdminStatus', 'p.ifSpeed', 'p.ifInOctets_rate', 'p.ifOutOctets_rate', 'p.ifInErrors_delta', 'p.ifOutErrors_delta', 'ps.ifInDiscards_delta', 'ps.ifOutDiscards_delta']) as $row) {
                $grouped[(int) $row->location_id][] = $row;
            }

            $out = [];
            foreach ($grouped as $locId => $rows) {
                $out[$locId] = self::aggregatePortRows($rows);
            }

            return $out;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @param iterable<object> $ports
     * @return array{wan_total:int, wan_degraded:int, wan_down:int, wan_max_util_pct:?float, error_ports:int, saturated_ports:int}
     */
    private static function aggregatePortRows(iterable $ports): array
    {
        $wanTotal = 0;
        $wanDegraded = 0;
        $wanDown = 0;
        $wanMaxUtil = null;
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
                if ($speed > 0) {
                    $wanMaxUtil = $wanMaxUtil === null ? round($utilPct, 1) : max($wanMaxUtil, round($utilPct, 1));
                }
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
            'wan_max_util_pct' => $wanMaxUtil,
            'error_ports' => $errorPorts,
            'saturated_ports' => $saturatedPorts,
        ];
    }

    /** @param array<int, int> $deviceIds */
    private function loadResourceIssuesForDevices(array $deviceIds): int
    {
        if ($deviceIds === []) {
            return 0;
        }
        $issues = 0;
        try {
            $issues += (int) DB::table('processors as pr')
                ->join('devices as d', 'd.device_id', '=', 'pr.device_id')
                ->whereIn('pr.device_id', $deviceIds)
                ->where('d.disabled', 0)->where('d.ignore', 0)
                ->where('pr.processor_usage', '>=', 90)
                ->distinct('pr.device_id')->count('pr.device_id');
        } catch (Throwable) {
            // Non-fatal
        }
        try {
            $issues += (int) DB::table('mempools as mp')
                ->join('devices as d', 'd.device_id', '=', 'mp.device_id')
                ->whereIn('mp.device_id', $deviceIds)
                ->where('d.disabled', 0)->where('d.ignore', 0)
                ->where('mp.mempool_deleted', 0)
                ->where('mp.mempool_perc', '>=', 90)
                ->distinct('mp.device_id')->count('mp.device_id');
        } catch (Throwable) {
            // Non-fatal
        }

        return $issues;
    }

    /** @param array<int, int>|null $allowedIds @return array<int, int> */
    private function loadResourceIssuesByLocation(?array $allowedIds, ?array $allowedDeviceIds = null): array
    {
        $counts = [];
        try {
            $q = DB::table('processors as pr')
                ->join('devices as d', 'd.device_id', '=', 'pr.device_id')
                ->where('d.disabled', 0)->where('d.ignore', 0)
                ->whereNotNull('d.location_id')
                ->where('pr.processor_usage', '>=', 90)
                ->selectRaw('d.location_id, COUNT(DISTINCT pr.device_id) as cnt')
                ->groupBy('d.location_id');
            if ($allowedIds !== null) {
                $q->whereIn('d.location_id', $allowedIds);
            }
            if ($allowedDeviceIds !== null) {
                $q->whereIn('d.device_id', $allowedDeviceIds);
            }
            foreach ($q->get() as $r) {
                $counts[(int) $r->location_id] = ($counts[(int) $r->location_id] ?? 0) + (int) $r->cnt;
            }
        } catch (Throwable) {
            // Non-fatal
        }
        try {
            $q = DB::table('mempools as mp')
                ->join('devices as d', 'd.device_id', '=', 'mp.device_id')
                ->where('d.disabled', 0)->where('d.ignore', 0)
                ->whereNotNull('d.location_id')
                ->where('mp.mempool_deleted', 0)
                ->where('mp.mempool_perc', '>=', 90)
                ->selectRaw('d.location_id, COUNT(DISTINCT mp.device_id) as cnt')
                ->groupBy('d.location_id');
            if ($allowedIds !== null) {
                $q->whereIn('d.location_id', $allowedIds);
            }
            if ($allowedDeviceIds !== null) {
                $q->whereIn('d.device_id', $allowedDeviceIds);
            }
            foreach ($q->get() as $r) {
                $counts[(int) $r->location_id] = ($counts[(int) $r->location_id] ?? 0) + (int) $r->cnt;
            }
        } catch (Throwable) {
            // Non-fatal
        }

        return $counts;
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
        $events = [];
        try {
            $since = gmdate('Y-m-d H:i:s', time() - 7 * 86400);
            $events = DB::table('eventlog as e')
                ->leftJoin('devices as d', 'd.device_id', '=', 'e.device_id')
                ->whereIn('e.device_id', $deviceIds)
                ->where('e.datetime', '>=', $since)
                ->orderByDesc('e.datetime')
                ->limit(50)
                ->get(['e.datetime', 'e.type', 'e.message', 'e.username', 'd.device_id', 'd.hostname'])
                ->map(static fn ($r): array => (array) $r)->all();
        } catch (Throwable) {
            $events = [];
        }

        $changeIntel = [];
        try {
            $changeIntel = (new ChangeIntelligenceService($this->oxidized))->getSiteChangeIntelligence($deviceIds, 72);
        } catch (Throwable) {
            $changeIntel = [];
        }

        return [
            'section' => 'changes',
            'events' => $events,
            'change_intelligence' => $changeIntel,
        ];
    }

    /** @param array<int, int> $deviceIds @return array<string, mixed> */
    private function loadIncidentsSection(array $deviceIds): array
    {
        $alerts = [];
        try {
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
        } catch (Throwable) {
            $alerts = [];
        }

        return ['section' => 'incidents', 'active_alerts' => $alerts];
    }

    /** @var bool|null */
    private static ?bool $hasDevicesSnmpVerCol = null;

    public static function hasDevicesSnmpVerColumn(): bool
    {
        if (self::$hasDevicesSnmpVerCol !== null) {
            return self::$hasDevicesSnmpVerCol;
        }
        try {
            return self::$hasDevicesSnmpVerCol = Schema::hasTable('devices') && Schema::hasColumn('devices', 'snmpver');
        } catch (Throwable) {
            return self::$hasDevicesSnmpVerCol = false;
        }
    }

    /**
     * Resolve per-device SNMP version ('v1', 'v2c', 'v3') across BOTH modern LibreNMS 2026+
     * (`device_polling_methods` + encrypted `App\Models\Secret`) and legacy `devices.snmpver`.
     * Never exposes community strings or auth/priv passphrases.
     *
     * @param array<int, int> $deviceIds
     * @param array<int, string> $legacyByDevice
     * @return array{versions: array<int, string>, available: bool}
     */
    public static function resolveSnmpVersions(array $deviceIds, array $legacyByDevice = []): array
    {
        $versions = [];
        $available = false;

        foreach ($legacyByDevice as $did => $ver) {
            $v = strtolower(trim($ver));
            if ($v !== '') {
                $versions[(int) $did] = $v;
                $available = true;
            }
        }

        if ($deviceIds === []) {
            return ['versions' => $versions, 'available' => $available];
        }

        try {
            if (
                Schema::hasTable('device_polling_methods')
                && Schema::hasTable('secrets')
                && class_exists(\App\Models\Secret::class)
            ) {
                $methods = DB::table('device_polling_methods')
                    ->whereIn('device_id', $deviceIds)
                    ->where('method_type', 'snmp')
                    ->where('enabled', 1)
                    ->whereNotNull('secret_id')
                    ->get(['device_id', 'secret_id']);

                $secretIds = array_values(array_unique(array_filter(
                    $methods->pluck('secret_id')->map(static fn ($id): int => (int) $id)->all(),
                    static fn (int $id): bool => $id > 0
                )));

                if ($secretIds !== []) {
                    $verBySecret = [];
                    foreach (\App\Models\Secret::query()->whereIn('id', $secretIds)->get(['id', 'data']) as $sec) {
                        $data = is_array($sec->data) ? $sec->data : [];
                        $v = strtolower(trim((string) ($data['version'] ?? '')));
                        if ($v !== '') {
                            $verBySecret[(int) $sec->id] = $v;
                        }
                    }
                    foreach ($methods as $m) {
                        $sid = (int) $m->secret_id;
                        if (isset($verBySecret[$sid])) {
                            $versions[(int) $m->device_id] = $verBySecret[$sid];
                            $available = true;
                        }
                    }
                } else {
                    // Modern schema present; site devices simply have no enabled SNMP methods (e.g. ICMP-only)
                    $available = true;
                }
            }
        } catch (Throwable) {
            // Fall back cleanly to any legacy column values
        }

        return ['versions' => $versions, 'available' => $available];
    }

    /**
     * Pure evaluator for the Site 360° Firmware & Security section (unit-testable).
     *
     * @param array<int, array{device_id:int, hostname:string, os:?string, version:?string, snmpver?:?string}> $devices
     * @param array<int, string> $snmpVersions
     * @return array<string, mixed>
     */
    public static function buildSecurityLifecyclePayload(
        array $devices,
        array $snmpVersions,
        bool $snmpAvailable,
        string $firmwareSot = 'nautobot',
    ): array {
        $snmpLegacy = [];
        $osMatrix = [];
        foreach ($devices as $d) {
            $did = (int) ($d['device_id'] ?? 0);
            $ver = strtolower(trim((string) ($snmpVersions[$did] ?? ($d['snmpver'] ?? ''))));
            if ($ver === 'v1' || $ver === 'v2c') {
                $snmpLegacy[] = [
                    'device_id' => $did,
                    'hostname' => (string) ($d['hostname'] ?? ''),
                    'snmpver' => $ver,
                ];
            }
            $os = trim((string) ($d['os'] ?? '')) ?: 'unknown';
            $fw = trim((string) ($d['version'] ?? '')) ?: 'unknown';
            $osKey = mb_substr($os.' '.$fw, 0, 120);
            $osMatrix[$osKey] = ($osMatrix[$osKey] ?? 0) + 1;
        }
        arsort($osMatrix);

        return [
            'section' => 'security',
            'legacy_snmp_count' => count($snmpLegacy),
            'legacy_snmp_devices' => array_slice($snmpLegacy, 0, 20),
            'snmp_telemetry_available' => $snmpAvailable,
            'firmware_matrix' => array_slice($osMatrix, 0, 20, true),
            'authoritative_firmware_sot' => $firmwareSot,
        ];
    }

    /** @param array<int, int> $deviceIds @return array<string, mixed> */
    private function loadSecurityLifecycleSection(array $deviceIds): array
    {
        $firmwareSot = (string) (SettingsStore::all()['sot_firmware'] ?? 'nautobot');
        try {
            $hasLegacySnmp = self::hasDevicesSnmpVerColumn();
            $cols = ['device_id', 'hostname', 'os', 'version'];
            if ($hasLegacySnmp) {
                $cols[] = 'snmpver';
            }

            $rows = DB::table('devices')
                ->whereIn('device_id', $deviceIds)
                ->where('disabled', 0)
                ->get($cols);

            $devices = [];
            $legacyMap = [];
            foreach ($rows as $r) {
                $did = (int) $r->device_id;
                $ver = $hasLegacySnmp ? (string) ($r->snmpver ?? '') : '';
                if ($ver !== '') {
                    $legacyMap[$did] = $ver;
                }
                $devices[] = [
                    'device_id' => $did,
                    'hostname' => (string) $r->hostname,
                    'os' => (string) ($r->os ?? ''),
                    'version' => (string) ($r->version ?? ''),
                    'snmpver' => $ver,
                ];
            }

            $resolved = self::resolveSnmpVersions($deviceIds, $legacyMap);

            return self::buildSecurityLifecyclePayload(
                $devices,
                $resolved['versions'],
                $resolved['available'] || $hasLegacySnmp,
                $firmwareSot,
            );
        } catch (Throwable) {
            return self::buildSecurityLifecyclePayload([], [], false, $firmwareSot);
        }
    }

    /** @param array<int, int> $deviceIds @return array<string, mixed> */
    private function loadComplianceDocsSection(int $locationId, array $deviceIds): array
    {
        $settings = SettingsStore::all();
        $missingQuery = DB::table('devices')
            ->whereIn('device_id', $deviceIds)->where('disabled', 0)
            ->where(function ($q): void {
                $q->whereNull('serial')->orWhere('serial', '')
                    ->orWhereNull('hardware')->orWhere('hardware', '')
                    ->orWhereNull('type')->orWhere('type', '')->orWhere('type', 'unknown');
            });
        $missingSerialQuery = DB::table('devices')
            ->whereIn('device_id', $deviceIds)->where('disabled', 0)
            ->where(function ($q): void { $q->whereNull('serial')->orWhere('serial', ''); });
        $missingSerial = (int) $missingSerialQuery->count();
        $missingRows = $missingQuery
            ->limit(30)
            ->get(['device_id', 'hostname', 'os', 'hardware', 'serial', 'type'])
            ->map(static fn ($r): array => (array) $r)
            ->all();
        $monitoredTotal = max(1, (int) DB::table('devices')->whereIn('device_id', $deviceIds)->where('disabled', 0)->count());

        $backups = $this->oxidized->getBackupStatus([$locationId]);
        $goldenConfig = (new ConfigComplianceService($this->oxidized))->getComplianceOverview([$locationId], $deviceIds, $locationId);

        return [
            'section' => 'compliance',
            'location_id' => $locationId,
            'authoritative_compliance_sot' => (string) ($settings['sot_compliance'] ?? 'nautobot'),
            'golden_config' => $goldenConfig,
            'backups' => [
                'has_telemetry' => (bool) $backups['has_telemetry'],
                'source' => (string) $backups['source'],
                'stale_hours' => (int) $backups['stale_hours'],
                'total_devices' => (int) $backups['total_devices'],
                'compliant_count' => (int) $backups['compliant_count'],
                'failed_count' => (int) $backups['failed_count'],
                'stale_count' => (int) $backups['stale_count'],
                'missing_count' => (int) $backups['missing_count'],
                'changed_24h_count' => (int) $backups['changed_24h_count'],
                'compliance_pct' => $backups['compliance_pct'],
                'items' => array_slice($backups['items'], 0, 30),
            ],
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

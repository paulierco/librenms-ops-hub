<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * 5.2 Network Change Intelligence.
 *
 * Correlates recent network changes across:
 *  - Semaphore (Ansible deployment runs in `semaphore_runs` / eventlog)
 *  - Oxidized (recent configuration backup diffs via OxidizedBackupService / eventlog)
 *  - Graylog / Syslog (STP topology changes, config commits, link/routing events in `syslog` & `eventlog`)
 *  - LibreNMS (alerts & device availability events)
 *  - LibreNMS AI (synthesized correlation insight — explicitly distinguishing
 *    potential correlation from confirmed causation)
 */
final class ChangeIntelligenceService
{
    public const DEFAULT_WINDOW_MINUTES = 120;

    public function __construct(
        private readonly OxidizedBackupService $oxidized = new OxidizedBackupService(),
    ) {}

    /**
     * Enrich a list of correlated incidents with change-correlation timelines.
     *
     * @param array<int, array<string, mixed>> $incidents
     * @return array<int, array<string, mixed>>
     */
    public function enrichIncidentsWithChangeCorrelation(array $incidents, int $windowMinutes = self::DEFAULT_WINDOW_MINUTES): array
    {
        if ($incidents === []) {
            return [];
        }

        // Collect all unique device IDs & hostnames across active incidents for single-pass queries
        $allDeviceIds = [];
        $allHostnames = [];
        $earliestTs = time();

        foreach ($incidents as $inc) {
            foreach ((array) ($inc['devices'] ?? []) as $d) {
                $did = (int) ($d['device_id'] ?? 0);
                if ($did > 0) {
                    $allDeviceIds[$did] = $did;
                }
                $hn = strtolower(trim((string) ($d['hostname'] ?? '')));
                if ($hn !== '') {
                    $allHostnames[$hn] = $did;
                }
            }
            $ts = strtotime((string) ($inc['first_occurrence_at'] ?? $inc['started_at'] ?? 'now')) ?: time();
            if ($ts < $earliestTs) {
                $earliestTs = $ts;
            }
        }

        // Also include devices from the same locations so site-level changes (e.g. Access-03 config push)
        // correlate with downstream unreachable devices at the same factory
        $locationIds = array_values(array_unique(array_filter(array_map(
            static fn (array $inc): int => (int) ($inc['location_id'] ?? 0),
            $incidents
        ), static fn (int $id): bool => $id > 0)));

        $locDeviceMap = [];
        $deviceInfoMap = [];
        try {
            if ($locationIds !== []) {
                $rows = DB::table('devices')
                    ->whereIn('location_id', $locationIds)
                    ->where('disabled', 0)
                    ->get(['device_id', 'hostname', 'location_id']);
                foreach ($rows as $r) {
                    $did = (int) $r->device_id;
                    $lid = (int) ($r->location_id ?? 0);
                    $hn = (string) ($r->hostname ?? '');
                    $allDeviceIds[$did] = $did;
                    if ($hn !== '') {
                        $allHostnames[strtolower($hn)] = $did;
                    }
                    $locDeviceMap[$lid][] = $did;
                    $deviceInfoMap[$did] = ['device_id' => $did, 'hostname' => $hn, 'location_id' => $lid];
                }
            }
        } catch (Throwable) {
            // Non-fatal
        }

        $windowSeconds = max(900, min(86400, $windowMinutes * 60));
        $sinceTs = max(time() - 86400, $earliestTs - $windowSeconds);
        $sinceSql = gmdate('Y-m-d H:i:s', $sinceTs);

        $changeEvents = $this->gatherChangeEvents(array_values($allDeviceIds), $allHostnames, $deviceInfoMap, $sinceSql, $sinceTs);

        foreach ($incidents as &$inc) {
            $locId = (int) ($inc['location_id'] ?? 0);
            $incDeviceIds = array_map(static fn (array $d): int => (int) ($d['device_id'] ?? 0), (array) ($inc['devices'] ?? []));
            $siteDeviceIds = $locId > 0 ? ($locDeviceMap[$locId] ?? $incDeviceIds) : $incDeviceIds;

            $correlation = self::correlateEvents($inc, $changeEvents, $siteDeviceIds, $windowMinutes);
            $inc['change_correlation'] = $correlation;
        }
        unset($inc);

        return $incidents;
    }

    /**
     * Load change-intelligence feed for a specific site (used in Site 360° Changes tab).
     *
     * @param array<int, int> $deviceIds
     * @return array<string, mixed>
     */
    public function getSiteChangeIntelligence(array $deviceIds, int $hours = 24): array
    {
        if ($deviceIds === []) {
            return ['events' => [], 'sources' => [], 'recent_change_count' => 0];
        }

        $sinceTs = time() - (max(1, min(168, $hours)) * 3600);
        $sinceSql = gmdate('Y-m-d H:i:s', $sinceTs);

        $allHostnames = [];
        $deviceInfoMap = [];
        try {
            $rows = DB::table('devices')
                ->whereIn('device_id', $deviceIds)
                ->get(['device_id', 'hostname', 'location_id']);
            foreach ($rows as $r) {
                $did = (int) $r->device_id;
                $hn = (string) ($r->hostname ?? '');
                if ($hn !== '') {
                    $allHostnames[strtolower($hn)] = $did;
                }
                $deviceInfoMap[$did] = ['device_id' => $did, 'hostname' => $hn, 'location_id' => (int) ($r->location_id ?? 0)];
            }
        } catch (Throwable) {
            // Non-fatal
        }

        $events = $this->gatherChangeEvents($deviceIds, $allHostnames, $deviceInfoMap, $sinceSql, $sinceTs);
        usort($events, static fn (array $a, array $b): int => ((int) ($b['timestamp'] ?? 0)) <=> ((int) ($a['timestamp'] ?? 0)));

        $bySource = [];
        foreach ($events as $ev) {
            $src = (string) ($ev['source'] ?? 'LibreNMS');
            $bySource[$src] = ($bySource[$src] ?? 0) + 1;
        }

        return [
            'hours' => $hours,
            'recent_change_count' => count($events),
            'sources' => $bySource,
            'events' => array_slice($events, 0, 50),
        ];
    }

    /**
     * Pure correlation engine (unit-testable).
     *
     * Matches Semaphore deployments, Oxidized config diffs, and Graylog/Syslog events
     * against an incident's start timestamp and affected devices/site, producing a
     * chronological correlation timeline plus an explicit non-causal LibreNMS AI hypothesis.
     *
     * @param array<string, mixed> $incident
     * @param array<int, array<string, mixed>> $changeEvents
     * @param array<int, int> $siteDeviceIds
     * @return array<string, mixed>
     */
    public static function correlateEvents(
        array $incident,
        array $changeEvents,
        array $siteDeviceIds = [],
        int $windowMinutes = self::DEFAULT_WINDOW_MINUTES,
    ): array {
        $incStart = strtotime((string) ($incident['first_occurrence_at'] ?? $incident['started_at'] ?? '')) ?: time();
        $windowSec = max(300, $windowMinutes * 60);
        $afterGraceSec = 900; // 15m after incident start for lagging Oxidized diff or syslog arrival

        $incDeviceIds = [];
        foreach ((array) ($incident['devices'] ?? []) as $d) {
            $did = (int) ($d['device_id'] ?? 0);
            if ($did > 0) {
                $incDeviceIds[$did] = true;
            }
        }
        $siteDeviceSet = $incDeviceIds;
        foreach ($siteDeviceIds as $did) {
            if ($did > 0) {
                $siteDeviceSet[(int) $did] = true;
            }
        }
        $incLocId = (int) ($incident['location_id'] ?? 0);

        $matched = [];
        $score = 0;
        $sourcesHit = [];
        $hasConfigChange = false;
        $hasDirectDeviceMatch = false;
        $earliestLeadMinutes = null;

        foreach ($changeEvents as $ev) {
            $evTs = (int) ($ev['timestamp'] ?? 0);
            if ($evTs <= 0 && ! empty($ev['time'])) {
                $evTs = strtotime((string) $ev['time']) ?: 0;
            }
            if ($evTs <= 0) {
                continue;
            }

            // Must occur within [incStart - windowSec, incStart + afterGraceSec]
            $deltaSec = $incStart - $evTs; // positive = event occurred BEFORE incident
            if ($deltaSec < -$afterGraceSec || $deltaSec > $windowSec) {
                continue;
            }

            // Must match at least one affected device, same site device, or same location_id
            $evDevIds = array_map('intval', (array) ($ev['device_ids'] ?? []));
            if (! empty($ev['device_id'])) {
                $evDevIds[] = (int) $ev['device_id'];
            }
            $evLocId = (int) ($ev['location_id'] ?? 0);

            $directMatch = false;
            $siteMatch = ($incLocId > 0 && $evLocId === $incLocId);
            foreach ($evDevIds as $edid) {
                if (isset($incDeviceIds[$edid])) {
                    $directMatch = true;
                    $siteMatch = true;
                    break;
                }
                if (isset($siteDeviceSet[$edid])) {
                    $siteMatch = true;
                }
            }

            if (! $siteMatch) {
                continue;
            }

            $src = (string) ($ev['source'] ?? 'LibreNMS');
            $kind = (string) ($ev['kind'] ?? 'event');
            $sourcesHit[$src] = true;

            if ($directMatch) {
                $hasDirectDeviceMatch = true;
            }
            if (in_array($kind, ['deployment', 'config_diff', 'config_change'], true)) {
                $hasConfigChange = true;
            }

            // Temporal proximity scoring (events right before the incident score highest)
            $absMin = (int) round(abs($deltaSec) / 60);
            if ($deltaSec >= 0) {
                $proxPoints = $absMin <= 10 ? 35 : ($absMin <= 30 ? 25 : ($absMin <= 60 ? 15 : 8));
                if ($earliestLeadMinutes === null || $absMin < $earliestLeadMinutes) {
                    $earliestLeadMinutes = $absMin;
                }
            } else {
                $proxPoints = 10;
            }

            $sourceWeight = match ($src) {
                'Semaphore' => 25,
                'Oxidized' => 25,
                'Graylog', 'Syslog' => 15,
                default => 10,
            };
            $scopeBonus = $directMatch ? 15 : 5;
            $score += min(50, $proxPoints + $sourceWeight + $scopeBonus);

            $matched[] = [
                'time' => (string) ($ev['time'] ?? gmdate('Y-m-d H:i:s', $evTs)),
                'time_hhmm' => gmdate('H:i', $evTs),
                'timestamp' => $evTs,
                'source' => $src,
                'kind' => $kind,
                'severity' => (string) ($ev['severity'] ?? 'info'),
                'title' => (string) ($ev['title'] ?? 'Network change event'),
                'detail' => (string) ($ev['detail'] ?? ''),
                'hostname' => (string) ($ev['hostname'] ?? ''),
                'direct_device_match' => $directMatch,
                'offset_minutes' => (int) round(-$deltaSec / 60),
            ];
        }

        if ($matched === []) {
            return [
                'has_correlation' => false,
                'confidence' => 'none',
                'score' => 0,
                'sources' => [],
                'summary' => '',
                'disclaimer' => '',
                'timeline' => [],
            ];
        }

        // Add the LibreNMS incident trigger event into the unified chronological sequence
        $deviceCount = (int) ($incident['device_count'] ?? count($incDeviceIds));
        $symptom = (string) ($incident['confirmed_symptom'] ?? $incident['title'] ?? 'Incident triggered');
        $matched[] = [
            'time' => gmdate('Y-m-d H:i:s', $incStart),
            'time_hhmm' => gmdate('H:i', $incStart),
            'timestamp' => $incStart,
            'source' => 'LibreNMS',
            'kind' => 'incident',
            'severity' => (string) ($incident['severity'] ?? 'critical'),
            'title' => $symptom,
            'detail' => $deviceCount.' affected device(s) · '.(int) ($incident['raw_alert_count'] ?? 1).' alert(s)',
            'hostname' => '',
            'direct_device_match' => true,
            'offset_minutes' => 0,
        ];

        usort($matched, static fn (array $a, array $b): int => ((int) $a['timestamp']) <=> ((int) $b['timestamp']));

        // Multi-source bonus (e.g. Semaphore + Oxidized + Graylog/Syslog before incident)
        $distinctSources = array_keys($sourcesHit);
        if (count($distinctSources) >= 2) {
            $score += 20;
        }
        $score = min(100, $score);

        $confidence = $score >= 70 ? 'high' : ($score >= 40 ? 'medium' : 'low');

        $aiHeadline = $hasConfigChange
            ? 'Potential correlation with recent configuration change'
            : 'Potential correlation with recent network control-plane / syslog activity';

        $leadText = $earliestLeadMinutes !== null
            ? "Observed {$earliestLeadMinutes}m before incident via ".implode(', ', $distinctSources).'. '
            : 'Observed across '.implode(', ', $distinctSources).'. ';

        $aiDetail = $leadText.'Investigation recommended; causation not yet confirmed.';

        // Append the LibreNMS AI synthesis node right after the incident event
        $aiTs = $incStart + 60;
        $matched[] = [
            'time' => gmdate('Y-m-d H:i:s', $aiTs),
            'time_hhmm' => gmdate('H:i', $aiTs),
            'timestamp' => $aiTs,
            'source' => 'LibreNMS AI',
            'kind' => 'ai_insight',
            'severity' => 'ai',
            'title' => $aiHeadline,
            'detail' => $aiDetail,
            'hostname' => '',
            'direct_device_match' => $hasDirectDeviceMatch,
            'offset_minutes' => 1,
        ];

        return [
            'has_correlation' => true,
            'confidence' => $confidence,
            'score' => $score,
            'has_config_change' => $hasConfigChange,
            'sources' => $distinctSources,
            'summary' => $aiHeadline,
            'disclaimer' => $aiDetail,
            'timeline' => array_slice($matched, 0, 12),
        ];
    }

    /**
     * Gather candidate change events from Semaphore, Oxidized, Syslog/Graylog, and Eventlog.
     *
     * @param array<int, int> $deviceIds
     * @param array<string, int> $hostnameToDeviceId
     * @param array<int, array{device_id:int, hostname:string, location_id:int}> $deviceInfoMap
     * @return array<int, array<string, mixed>>
     */
    private function gatherChangeEvents(
        array $deviceIds,
        array $hostnameToDeviceId,
        array $deviceInfoMap,
        string $sinceSql,
        int $sinceTs,
    ): array {
        $events = [];
        $deviceSet = array_flip($deviceIds);

        // 1. Semaphore deployment runs (from librenms-semaphore `semaphore_runs` table if installed)
        try {
            if (Schema::hasTable('semaphore_runs')) {
                $rows = DB::table('semaphore_runs')
                    ->where('created_at', '>=', $sinceSql)
                    ->orderByDesc('created_at')
                    ->limit(80)
                    ->get();

                foreach ($rows as $r) {
                    $runDevs = json_decode((string) ($r->device_ids ?? '[]'), true);
                    $runDevIds = is_array($runDevs) ? array_values(array_filter(array_map('intval', $runDevs))) : [];
                    $matchingDevs = array_values(array_filter($runDevIds, static fn (int $id): bool => isset($deviceSet[$id])));
                    if ($deviceIds !== [] && $matchingDevs === []) {
                        continue;
                    }

                    $firstDev = $matchingDevs[0] ?? ($runDevIds[0] ?? 0);
                    $hn = (string) ($deviceInfoMap[$firstDev]['hostname'] ?? '');
                    $locId = (int) ($deviceInfoMap[$firstDev]['location_id'] ?? 0);
                    $tsStr = (string) ($r->updated_at ?? $r->created_at ?? gmdate('Y-m-d H:i:s'));
                    $ts = strtotime($tsStr) ?: time();
                    $status = (string) ($r->status ?? 'completed');
                    $ticket = trim((string) ($r->change_ticket ?? ''));
                    $user = trim((string) ($r->username ?? ''));

                    $detailParts = [];
                    if ($hn !== '') {
                        $detailParts[] = count($matchingDevs) > 1 ? $hn.' +'.(count($matchingDevs) - 1).' more' : $hn;
                    }
                    if ($user !== '') {
                        $detailParts[] = 'by '.$user;
                    }
                    if ($ticket !== '') {
                        $detailParts[] = 'Ticket '.$ticket;
                    }

                    $events[] = [
                        'time' => $tsStr,
                        'timestamp' => $ts,
                        'source' => 'Semaphore',
                        'kind' => 'deployment',
                        'severity' => $status === 'error' ? 'warning' : 'info',
                        'title' => 'Configuration deployment '.($status === 'success' ? 'completed' : $status),
                        'detail' => implode(' · ', $detailParts) ?: 'Ansible task #'.(int) ($r->task_id ?? $r->id),
                        'device_id' => $firstDev,
                        'device_ids' => $matchingDevs,
                        'location_id' => $locId,
                        'hostname' => $hn,
                    ];

                    // If Semaphore recorded Oxidized revisions directly, emit config diff event
                    $oxRev = json_decode((string) ($r->oxidized_revisions ?? 'null'), true);
                    if (is_array($oxRev) && $oxRev !== []) {
                        $events[] = [
                            'time' => gmdate('Y-m-d H:i:s', $ts + 30),
                            'timestamp' => $ts + 30,
                            'source' => 'Oxidized',
                            'kind' => 'config_diff',
                            'severity' => 'info',
                            'title' => 'Configuration difference detected',
                            'detail' => 'Post-deployment Oxidized revision captured'.($hn !== '' ? ' on '.$hn : ''),
                            'device_id' => $firstDev,
                            'device_ids' => $matchingDevs,
                            'location_id' => $locId,
                            'hostname' => $hn,
                        ];
                    }
                }
            }
        } catch (Throwable) {
            // Non-fatal
        }

        // 2. Oxidized recent configuration diffs (from cached /nodes.json index)
        try {
            $oxIndex = $this->oxidized->loadIndex();
            if (! empty($oxIndex['configured']) && ! empty($oxIndex['nodes'])) {
                foreach ($oxIndex['nodes'] as $nodeNameLower => $node) {
                    $did = $hostnameToDeviceId[$nodeNameLower] ?? null;
                    if ($did === null) {
                        $short = explode('.', (string) $nodeNameLower)[0];
                        $did = $hostnameToDeviceId[$short] ?? null;
                    }
                    if ($did === null) {
                        continue;
                    }
                    $lastTs = (int) ($node['last_end_ts'] ?? 0);
                    if ($lastTs < $sinceTs) {
                        continue;
                    }
                    // Only flag as config diff if recently changed (< 24h) or backup failed
                    $changedRecently = ! empty($node['changed_24h']);
                    if (! $changedRecently) {
                        continue;
                    }
                    $info = $deviceInfoMap[$did] ?? ['hostname' => (string) ($node['name'] ?? $nodeNameLower), 'location_id' => 0];
                    $events[] = [
                        'time' => gmdate('Y-m-d H:i:s', $lastTs),
                        'timestamp' => $lastTs,
                        'source' => 'Oxidized',
                        'kind' => 'config_diff',
                        'severity' => 'info',
                        'title' => 'Configuration difference detected',
                        'detail' => 'Oxidized captured updated running configuration on '.$info['hostname'],
                        'device_id' => $did,
                        'device_ids' => [$did],
                        'location_id' => (int) ($info['location_id'] ?? 0),
                        'hostname' => (string) $info['hostname'],
                    ];
                }
            }
        } catch (Throwable) {
            // Non-fatal
        }

        // 3. Graylog / Syslog operational control-plane events (STP, config commit, BGP, LACP, reboot)
        try {
            if ($deviceIds !== [] && Schema::hasTable('syslog')) {
                $rows = DB::table('syslog as s')
                    ->join('devices as d', 'd.device_id', '=', 's.device_id')
                    ->whereIn('s.device_id', $deviceIds)
                    ->where('s.timestamp', '>=', $sinceSql)
                    ->where(function ($w): void {
                        $w->where('s.msg', 'like', '%STP%')
                            ->orWhere('s.msg', 'like', '%SPANTREE%')
                            ->orWhere('s.msg', 'like', '%topology%')
                            ->orWhere('s.msg', 'like', '%CONFIG_I%')
                            ->orWhere('s.msg', 'like', '%Configured from%')
                            ->orWhere('s.msg', 'like', '%COMMIT%')
                            ->orWhere('s.msg', 'like', '%LACP%')
                            ->orWhere('s.msg', 'like', '%RADIUS%')
                            ->orWhere('s.msg', 'like', '%DOT1X%')
                            ->orWhere('s.msg', 'like', '%LINK-3-UPDOWN%')
                            ->orWhere('s.msg', 'like', '%RELOAD%');
                    })
                    ->orderByDesc('s.timestamp')
                    ->limit(80)
                    ->get(['s.device_id', 'd.hostname', 'd.location_id', 's.timestamp', 's.program', 's.msg', 's.level']);

                $hasGraylog = Schema::hasTable('plugins')
                    && DB::table('plugins')->where('plugin_name', 'graylog')->where('plugin_active', 1)->exists();
                $syslogSource = $hasGraylog ? 'Graylog' : 'Syslog';

                foreach ($rows as $r) {
                    $msg = trim((string) ($r->msg ?? ''));
                    $upper = strtoupper($msg);
                    [$title, $kind, $sev] = match (true) {
                        str_contains($upper, 'STP') || str_contains($upper, 'SPANTREE') || str_contains($upper, 'TOPOLOGY') => ['STP topology change', 'stp_change', 'warning'],
                        str_contains($upper, 'CONFIG') || str_contains($upper, 'COMMIT') => ['Device configuration committed', 'config_change', 'info'],
                        str_contains($upper, 'LACP') => ['LACP / LAG state change', 'lacp_change', 'warning'],
                        str_contains($upper, 'RADIUS') || str_contains($upper, 'DOT1X') => ['802.1X / RADIUS syslog event', 'nac_event', 'warning'],
                        str_contains($upper, 'RELOAD') => ['Switch reload / reboot', 'reboot', 'critical'],
                        default => ['Interface / control-plane syslog', 'syslog', 'warning'],
                    };

                    $tsStr = (string) ($r->timestamp ?? gmdate('Y-m-d H:i:s'));
                    $events[] = [
                        'time' => $tsStr,
                        'timestamp' => strtotime($tsStr) ?: time(),
                        'source' => $syslogSource,
                        'kind' => $kind,
                        'severity' => $sev,
                        'title' => $title,
                        'detail' => (string) $r->hostname.': '.mb_substr($msg, 0, 140),
                        'device_id' => (int) $r->device_id,
                        'device_ids' => [(int) $r->device_id],
                        'location_id' => (int) ($r->location_id ?? 0),
                        'hostname' => (string) $r->hostname,
                    ];
                }
            }
        } catch (Throwable) {
            // Non-fatal
        }

        // 4. LibreNMS eventlog change entries (Semaphore/Oxidized/Nautobot/WebSSH/reboot/STP)
        try {
            if ($deviceIds !== [] && Schema::hasTable('eventlog')) {
                $rows = DB::table('eventlog as e')
                    ->join('devices as d', 'd.device_id', '=', 'e.device_id')
                    ->whereIn('e.device_id', $deviceIds)
                    ->where('e.datetime', '>=', $sinceSql)
                    ->where(function ($w): void {
                        $w->whereIn('e.type', ['semaphore', 'oxidized', 'nautobot', 'webssh', 'stp', 'reboot', 'system'])
                            ->orWhere('e.message', 'like', '%reboot%')
                            ->orWhere('e.message', 'like', '%STP%')
                            ->orWhere('e.message', 'like', '%config%');
                    })
                    ->orderByDesc('e.datetime')
                    ->limit(80)
                    ->get(['e.device_id', 'd.hostname', 'd.location_id', 'e.datetime', 'e.type', 'e.message', 'e.severity']);

                foreach ($rows as $r) {
                    $type = strtolower((string) ($r->type ?? 'system'));
                    $source = match ($type) {
                        'semaphore' => 'Semaphore',
                        'oxidized' => 'Oxidized',
                        'nautobot' => 'Nautobot',
                        'webssh' => 'WebSSH',
                        default => 'LibreNMS',
                    };
                    $kind = match ($type) {
                        'semaphore' => 'deployment',
                        'oxidized' => 'config_diff',
                        'stp' => 'stp_change',
                        'reboot' => 'reboot',
                        default => 'config_change',
                    };
                    $tsStr = (string) ($r->datetime ?? gmdate('Y-m-d H:i:s'));
                    $events[] = [
                        'time' => $tsStr,
                        'timestamp' => strtotime($tsStr) ?: time(),
                        'source' => $source,
                        'kind' => $kind,
                        'severity' => ((int) ($r->severity ?? 2)) >= 4 ? 'warning' : 'info',
                        'title' => match ($type) {
                            'semaphore' => 'Configuration deployment event',
                            'oxidized' => 'Configuration difference detected',
                            'stp' => 'STP topology event',
                            'reboot' => 'Device reboot detected',
                            default => 'System / configuration change',
                        },
                        'detail' => (string) $r->hostname.': '.mb_substr((string) ($r->message ?? ''), 0, 140),
                        'device_id' => (int) $r->device_id,
                        'device_ids' => [(int) $r->device_id],
                        'location_id' => (int) ($r->location_id ?? 0),
                        'hostname' => (string) $r->hostname,
                    ];
                }
            }
        } catch (Throwable) {
            // Non-fatal
        }

        return $events;
    }
}

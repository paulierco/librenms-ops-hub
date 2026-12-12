<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Global Change Calendar Service.
 *
 * Aggregates planned and active operational changes from 6 authoritative sources:
 *  1. Semaphore deployments (`semaphore`)
 *  2. ServiceNow changes (`servicenow`)
 *  3. Nautobot maintenance information (`nautobot`)
 *  4. LibreNMS maintenance schedules (`librenms`)
 *  5. Planned site shutdowns (`site_shutdown`)
 *  6. Firmware campaigns (`firmware_campaign`)
 *
 * Automatically detects overlapping change windows affecting common infrastructure
 * (shared devices, same site, shared infrastructure tags, or regional/global overlap).
 */
final class GlobalChangeCalendarService
{
    /**
     * Canonical 6 change calendar sources.
     *
     * @var array<string, array{label:string, short:string, icon:string, color:string}>
     */
    public const SOURCES = [
        'semaphore' => [
            'label' => 'Semaphore deployments',
            'short' => 'Semaphore',
            'icon' => 'fa-cogs',
            'color' => '#3b82f6',
        ],
        'servicenow' => [
            'label' => 'ServiceNow changes',
            'short' => 'ServiceNow',
            'icon' => 'fa-ticket',
            'color' => '#8b5cf6',
        ],
        'nautobot' => [
            'label' => 'Nautobot maintenance',
            'short' => 'Nautobot',
            'icon' => 'fa-database',
            'color' => '#06b6d4',
        ],
        'librenms' => [
            'label' => 'LibreNMS maintenance',
            'short' => 'LibreNMS',
            'icon' => 'fa-wrench',
            'color' => '#10b981',
        ],
        'site_shutdown' => [
            'label' => 'Planned site shutdowns',
            'short' => 'Site Shutdown',
            'icon' => 'fa-power-off',
            'color' => '#ef4444',
        ],
        'firmware_campaign' => [
            'label' => 'Firmware campaigns',
            'short' => 'Firmware',
            'icon' => 'fa-microchip',
            'color' => '#f59e0b',
        ],
    ];

    private const FALLBACK_FILE = 'ops-hub/change_calendar.json';

    /**
     * Pure overlap & shared-infrastructure conflict detector (unit-testable).
     *
     * Two non-cancelled events conflict when their time intervals overlap (`startA < endB && startB < endA`)
     * AND they affect common infrastructure:
     *  - Shared device ID(s) -> `critical`
     *  - Same site (`location_id > 0`) -> `critical` if either is a site shutdown/firmware campaign/high-risk, else `warning`
     *  - Shared `infrastructure_tags` (e.g. `wan-core`, `radius`, `ot-ring`) -> `warning`
     *  - Global / regional change (`location_id === 0`) overlapping same-region or global event -> `warning`
     *
     * @param array<int, array<string, mixed>> $events
     * @return array{events:array<int, array<string, mixed>>, conflicts:array<int, array<string, mixed>>, summary:array<string, int>}
     */
    public static function detectOverlappingChanges(array $events): array
    {
        $normalized = [];
        foreach ($events as $idx => $ev) {
            $startTs = self::toTimestamp($ev['start_at'] ?? null);
            $endTs = self::toTimestamp($ev['end_at'] ?? null);
            if ($startTs === null) {
                continue;
            }
            if ($endTs === null || $endTs <= $startTs) {
                $endTs = $startTs + 3600; // Default 1h window when end timestamp omitted
            }
            $src = isset(self::SOURCES[(string) ($ev['source'] ?? '')])
                ? (string) $ev['source']
                : 'librenms';
            $devIds = array_values(array_unique(array_filter(array_map('intval', (array) ($ev['device_ids'] ?? [])), static fn (int $d): bool => $d > 0)));
            $tags = array_values(array_unique(array_filter(array_map(
                static fn ($t): string => strtolower(trim((string) $t)),
                (array) ($ev['infrastructure_tags'] ?? [])
            ), static fn (string $t): bool => $t !== '')));

            $normalized[] = array_merge($ev, [
                'event_key' => (string) ($ev['event_key'] ?? ($src.':'.($ev['id'] ?? $idx))),
                'source' => $src,
                'source_label' => self::SOURCES[$src]['label'],
                'source_short' => self::SOURCES[$src]['short'],
                'source_color' => self::SOURCES[$src]['color'],
                'source_icon' => self::SOURCES[$src]['icon'],
                'location_id' => (int) ($ev['location_id'] ?? 0),
                'site_name' => (string) ($ev['site_name'] ?? ''),
                'region' => (string) ($ev['region'] ?? ''),
                'device_ids' => $devIds,
                'infrastructure_tags' => $tags,
                'start_at' => gmdate('Y-m-d H:i:s', $startTs),
                'end_at' => gmdate('Y-m-d H:i:s', $endTs),
                'start_ts' => $startTs,
                'end_ts' => $endTs,
                'status' => strtolower(trim((string) ($ev['status'] ?? 'scheduled'))),
                'risk_level' => strtolower(trim((string) ($ev['risk_level'] ?? 'medium'))),
                'has_conflict' => false,
                'conflict_count' => 0,
            ]);
        }

        usort($normalized, static fn (array $a, array $b): int => $a['start_ts'] <=> $b['start_ts']
            ?: strcmp((string) $a['title'], (string) $b['title']));

        $conflicts = [];
        $n = count($normalized);

        for ($i = 0; $i < $n; $i++) {
            $a = $normalized[$i];
            if ($a['status'] === 'cancelled') {
                continue;
            }
            for ($j = $i + 1; $j < $n; $j++) {
                $b = $normalized[$j];
                if ($b['status'] === 'cancelled') {
                    continue;
                }
                // Sorted by start_ts: once b starts at/after a ends, no later event can overlap a
                if ($b['start_ts'] >= $a['end_ts']) {
                    break;
                }

                $overlapSec = min($a['end_ts'], $b['end_ts']) - max($a['start_ts'], $b['start_ts']);
                if ($overlapSec <= 0) {
                    continue;
                }

                $sharedDevices = array_values(array_intersect($a['device_ids'], $b['device_ids']));
                $sameSite = $a['location_id'] > 0 && $a['location_id'] === $b['location_id'];
                $sharedTags = array_values(array_intersect($a['infrastructure_tags'], $b['infrastructure_tags']));
                $globalOverlap = ($a['location_id'] === 0 || $b['location_id'] === 0)
                    && (
                        ($a['region'] === '' || $b['region'] === '')
                        || strcasecmp($a['region'], $b['region']) === 0
                    )
                    && ($sharedTags !== [] || in_array('global', [$a['region'], $b['region']], true) || $a['source'] === 'firmware_campaign' || $b['source'] === 'firmware_campaign');

                if ($sharedDevices === [] && ! $sameSite && $sharedTags === [] && ! $globalOverlap) {
                    continue;
                }

                $highImpactPair = in_array('site_shutdown', [$a['source'], $b['source']], true)
                    || in_array('firmware_campaign', [$a['source'], $b['source']], true)
                    || in_array('critical', [$a['risk_level'], $b['risk_level']], true);

                $reasons = [];
                $severity = 'warning';
                if ($sharedDevices !== []) {
                    $severity = 'critical';
                    $reasons[] = count($sharedDevices).' shared device(s)';
                }
                if ($sameSite) {
                    if ($highImpactPair) {
                        $severity = 'critical';
                    }
                    $reasons[] = 'same site ('.($a['site_name'] ?: ('Site #'.$a['location_id'])).')';
                }
                if ($sharedTags !== []) {
                    $reasons[] = 'shared infrastructure ('.implode(', ', $sharedTags).')';
                }
                if ($reasons === [] && $globalOverlap) {
                    $reasons[] = 'regional/global maintenance overlap';
                }

                $normalized[$i]['has_conflict'] = true;
                $normalized[$i]['conflict_count']++;
                $normalized[$j]['has_conflict'] = true;
                $normalized[$j]['conflict_count']++;

                $conflicts[] = [
                    'severity' => $severity,
                    'overlap_minutes' => (int) max(1, round($overlapSec / 60)),
                    'overlap_start' => gmdate('Y-m-d H:i:s', max($a['start_ts'], $b['start_ts'])),
                    'overlap_end' => gmdate('Y-m-d H:i:s', min($a['end_ts'], $b['end_ts'])),
                    'reason' => ucfirst(implode(' · ', $reasons)),
                    'shared_device_ids' => $sharedDevices,
                    'shared_location_id' => $sameSite ? $a['location_id'] : 0,
                    'shared_site_name' => $sameSite ? ($a['site_name'] ?: $b['site_name']) : '',
                    'shared_tags' => $sharedTags,
                    'event_a' => [
                        'event_key' => $a['event_key'],
                        'source' => $a['source'],
                        'source_short' => $a['source_short'],
                        'title' => (string) ($a['title'] ?? ''),
                        'start_at' => $a['start_at'],
                        'end_at' => $a['end_at'],
                    ],
                    'event_b' => [
                        'event_key' => $b['event_key'],
                        'source' => $b['source'],
                        'source_short' => $b['source_short'],
                        'title' => (string) ($b['title'] ?? ''),
                        'start_at' => $b['start_at'],
                        'end_at' => $b['end_at'],
                    ],
                ];
            }
        }

        usort($conflicts, static fn (array $a, array $b): int => ($b['severity'] === 'critical' ? 1 : 0) <=> ($a['severity'] === 'critical' ? 1 : 0)
            ?: strcmp((string) $a['overlap_start'], (string) $b['overlap_start']));

        $criticalConflicts = count(array_filter($conflicts, static fn (array $c): bool => $c['severity'] === 'critical'));

        return [
            'events' => $normalized,
            'conflicts' => $conflicts,
            'summary' => [
                'total_events' => count($normalized),
                'total_conflicts' => count($conflicts),
                'critical_conflicts' => $criticalConflicts,
                'warning_conflicts' => count($conflicts) - $criticalConflicts,
            ],
        ];
    }

    /**
     * Aggregate the live Global Change Calendar across all 6 sources with strict RBAC scoping.
     *
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function getCalendar(mixed $user = null, array $filters = []): array
    {
        $scope = AccessGuard::scopeFor($user);
        $daysAhead = max(7, min(180, (int) ($filters['days'] ?? 30)));
        $daysBack = max(1, min(30, (int) ($filters['past_days'] ?? 7)));
        $sourceFilter = strtolower(trim((string) ($filters['source'] ?? '')));
        $locationFilter = (int) ($filters['location_id'] ?? 0);

        $nowTs = time();
        $fromTs = $nowTs - ($daysBack * 86400);
        $toTs = $nowTs + ($daysAhead * 86400);
        $fromSql = gmdate('Y-m-d H:i:s', $fromTs);
        $toSql = gmdate('Y-m-d H:i:s', $toTs);

        // Location name lookup for friendly display
        $locNames = [];
        try {
            if (Schema::hasTable('locations')) {
                foreach (DB::table('locations')->get(['id', 'location']) as $l) {
                    $locNames[(int) $l->id] = (string) $l->location;
                }
            }
        } catch (Throwable) {
            // Non-fatal
        }

        $events = [];

        // 1. Persisted Ops Hub calendar items (Planned site shutdowns, Firmware campaigns, ServiceNow CHGs, Nautobot maint)
        foreach ($this->loadPersistedEntries($fromSql, $toSql) as $row) {
            $lid = (int) ($row['location_id'] ?? 0);
            if ($lid > 0 && empty($row['site_name']) && isset($locNames[$lid])) {
                $row['site_name'] = $locNames[$lid];
            }
            $events[] = $row;
        }

        // 2. Native LibreNMS maintenance schedules (`alert_schedule` + `alert_schedulables`)
        $events = array_merge($events, $this->loadLibreNmsSchedules($fromSql, $toSql, $locNames));

        // 3. Semaphore deployments (`semaphore_runs`, classifying firmware jobs into `firmware_campaign`)
        $events = array_merge($events, $this->loadSemaphoreDeployments($fromSql, $toSql, $locNames));

        // 4. ServiceNow change tickets referenced in active/recent Ops Hub incidents (`servicenow_ticket` starting with CHG)
        $events = array_merge($events, $this->loadServiceNowIncidentChanges($fromSql, $toSql, $locNames));

        // 5. Nautobot planned maintenance metadata from cached site metadata
        $events = array_merge($events, $this->loadNautobotMaintenance($locNames));

        // Enforce strict RBAC scoping (locations & devices)
        $events = array_values(array_filter($events, static function (array $ev) use ($scope, $locationFilter, $sourceFilter): bool {
            $lid = (int) ($ev['location_id'] ?? 0);
            $devIds = array_map('intval', (array) ($ev['device_ids'] ?? []));

            if ($scope->locationIds !== null && $lid > 0 && ! in_array($lid, $scope->locationIds, true)) {
                return false;
            }
            if ($scope->deviceIds !== null && $devIds !== []) {
                $allowedDevs = array_intersect($devIds, $scope->deviceIds);
                if ($allowedDevs === []) {
                    return false;
                }
            }
            if ($locationFilter > 0 && $lid !== $locationFilter) {
                return false;
            }
            if ($sourceFilter !== '' && ($ev['source'] ?? '') !== $sourceFilter) {
                return false;
            }

            return true;
        }));

        $detected = self::detectOverlappingChanges($events);

        // Source counts across visible events
        $sourceCounts = [];
        foreach (array_keys(self::SOURCES) as $sk) {
            $sourceCounts[$sk] = 0;
        }
        $activeNow = 0;
        $upcoming = 0;
        foreach ($detected['events'] as $ev) {
            $sk = (string) $ev['source'];
            $sourceCounts[$sk] = ($sourceCounts[$sk] ?? 0) + 1;
            if ($ev['start_ts'] <= $nowTs && $ev['end_ts'] >= $nowTs && $ev['status'] !== 'cancelled') {
                $activeNow++;
            } elseif ($ev['start_ts'] > $nowTs && $ev['status'] !== 'cancelled') {
                $upcoming++;
            }
        }

        // Group events by UTC calendar day (YYYY-MM-DD) for clean calendar rendering
        $byDay = [];
        foreach ($detected['events'] as $ev) {
            $day = substr((string) $ev['start_at'], 0, 10);
            $byDay[$day][] = $ev;
        }
        ksort($byDay);

        return [
            'window' => ['from' => $fromSql, 'to' => $toSql, 'days_ahead' => $daysAhead, 'days_back' => $daysBack],
            'sources' => self::SOURCES,
            'source_counts' => $sourceCounts,
            'summary' => array_merge($detected['summary'], [
                'active_now' => $activeNow,
                'upcoming' => $upcoming,
            ]),
            'conflicts' => $detected['conflicts'],
            'events' => $detected['events'],
            'by_day' => $byDay,
            'locations' => $locNames,
        ];
    }

    /**
     * Create a persisted calendar entry (Planned site shutdown, Firmware campaign, ServiceNow CHG, Nautobot maint).
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function createEntry(array $input, string $createdBy = ''): array
    {
        $source = strtolower(trim((string) ($input['source'] ?? 'site_shutdown')));
        if (! isset(self::SOURCES[$source])) {
            $source = 'site_shutdown';
        }
        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '') {
            return ['ok' => false, 'error' => 'Title is required.'];
        }
        $startTs = self::toTimestamp($input['start_at'] ?? null);
        $endTs = self::toTimestamp($input['end_at'] ?? null);
        if ($startTs === null || $endTs === null || $endTs <= $startTs) {
            return ['ok' => false, 'error' => 'Valid start and end times (end after start) are required.'];
        }

        $locId = max(0, (int) ($input['location_id'] ?? 0));
        $siteName = trim((string) ($input['site_name'] ?? ''));
        if ($locId > 0 && $siteName === '') {
            try {
                if (Schema::hasTable('locations')) {
                    $siteName = (string) (DB::table('locations')->where('id', $locId)->value('location') ?? '');
                }
            } catch (Throwable) {
                // Non-fatal
            }
        }

        $devIds = array_values(array_unique(array_filter(array_map('intval', (array) ($input['device_ids'] ?? [])), static fn (int $d): bool => $d > 0)));
        $rawTags = is_string($input['infrastructure_tags'] ?? null)
            ? explode(',', (string) $input['infrastructure_tags'])
            : (array) ($input['infrastructure_tags'] ?? []);
        $tags = array_values(array_unique(array_filter(array_map(
            static fn ($t): string => strtolower(trim((string) $t)),
            $rawTags
        ), static fn (string $t): bool => $t !== '')));

        $risk = strtolower(trim((string) ($input['risk_level'] ?? ($source === 'site_shutdown' ? 'critical' : 'medium'))));
        if (! in_array($risk, ['low', 'medium', 'high', 'critical'], true)) {
            $risk = 'medium';
        }

        $now = gmdate('Y-m-d H:i:s');
        $record = [
            'source' => $source,
            'external_ref' => mb_substr(trim((string) ($input['external_ref'] ?? '')), 0, 120) ?: null,
            'title' => mb_substr($title, 0, 200),
            'description' => trim((string) ($input['description'] ?? '')) ?: null,
            'location_id' => $locId,
            'site_name' => mb_substr($siteName, 0, 180),
            'region' => mb_substr(trim((string) ($input['region'] ?? '')), 0, 80),
            'device_ids_json' => json_encode($devIds),
            'infrastructure_tags_json' => json_encode($tags),
            'start_at' => gmdate('Y-m-d H:i:s', $startTs),
            'end_at' => gmdate('Y-m-d H:i:s', $endTs),
            'status' => 'scheduled',
            'risk_level' => $risk,
            'owner' => mb_substr(trim((string) ($input['owner'] ?? $createdBy)), 0, 120),
            'url' => mb_substr(trim((string) ($input['url'] ?? '')), 0, 512) ?: null,
            'created_by' => mb_substr($createdBy, 0, 120),
            'created_at' => $now,
            'updated_at' => $now,
        ];

        try {
            if (Schema::hasTable('ops_hub_change_calendar')) {
                $id = (int) DB::table('ops_hub_change_calendar')->insertGetId($record);

                return ['ok' => true, 'id' => $id];
            }
        } catch (Throwable) {
            // Fall through to JSON fallback
        }

        $all = $this->readFallbackEntries();
        $nextId = 1;
        foreach ($all as $item) {
            $nextId = max($nextId, ((int) ($item['id'] ?? 0)) + 1);
        }
        $record['id'] = $nextId;
        $record['device_ids'] = $devIds;
        $record['infrastructure_tags'] = $tags;
        $all[] = $record;
        $this->writeFallbackEntries($all);

        return ['ok' => true, 'id' => $nextId];
    }

    public function deleteEntry(int $entryId): bool
    {
        if ($entryId <= 0) {
            return false;
        }
        try {
            if (Schema::hasTable('ops_hub_change_calendar')) {
                return DB::table('ops_hub_change_calendar')->where('id', $entryId)->delete() > 0;
            }
        } catch (Throwable) {
            // Fall through
        }

        $all = $this->readFallbackEntries();
        $filtered = array_values(array_filter($all, static fn (array $e): bool => (int) ($e['id'] ?? 0) !== $entryId));
        if (count($filtered) === count($all)) {
            return false;
        }
        $this->writeFallbackEntries($filtered);

        return true;
    }

    /** @return array<int, array<string, mixed>> */
    private function loadPersistedEntries(string $fromSql, string $toSql): array
    {
        $out = [];
        try {
            if (Schema::hasTable('ops_hub_change_calendar')) {
                $rows = DB::table('ops_hub_change_calendar')
                    ->where('end_at', '>=', $fromSql)
                    ->where('start_at', '<=', $toSql)
                    ->orderBy('start_at')
                    ->limit(300)
                    ->get();
                foreach ($rows as $r) {
                    $out[] = [
                        'id' => (int) $r->id,
                        'event_key' => 'cal:'.(int) $r->id,
                        'editable' => true,
                        'source' => (string) $r->source,
                        'external_ref' => (string) ($r->external_ref ?? ''),
                        'title' => (string) $r->title,
                        'description' => (string) ($r->description ?? ''),
                        'location_id' => (int) ($r->location_id ?? 0),
                        'site_name' => (string) ($r->site_name ?? ''),
                        'region' => (string) ($r->region ?? ''),
                        'device_ids' => (array) (json_decode((string) ($r->device_ids_json ?? '[]'), true) ?: []),
                        'infrastructure_tags' => (array) (json_decode((string) ($r->infrastructure_tags_json ?? '[]'), true) ?: []),
                        'start_at' => (string) $r->start_at,
                        'end_at' => (string) $r->end_at,
                        'status' => (string) ($r->status ?? 'scheduled'),
                        'risk_level' => (string) ($r->risk_level ?? 'medium'),
                        'owner' => (string) ($r->owner ?? ''),
                        'url' => (string) ($r->url ?? ''),
                    ];
                }

                return $out;
            }
        } catch (Throwable) {
            // Fall through
        }

        foreach ($this->readFallbackEntries() as $item) {
            $st = (string) ($item['start_at'] ?? '');
            $en = (string) ($item['end_at'] ?? '');
            if ($en >= $fromSql && $st <= $toSql) {
                $item['event_key'] = 'cal:'.(int) ($item['id'] ?? 0);
                $item['editable'] = true;
                $out[] = $item;
            }
        }

        return $out;
    }

    /**
     * @param array<int, string> $locNames
     * @return array<int, array<string, mixed>>
     */
    private function loadLibreNmsSchedules(string $fromSql, string $toSql, array $locNames): array
    {
        $out = [];
        try {
            if (! Schema::hasTable('alert_schedule')) {
                return [];
            }
            $rows = DB::table('alert_schedule')
                ->where('end', '>=', $fromSql)
                ->where('start', '<=', $toSql)
                ->orderBy('start')
                ->limit(150)
                ->get(['schedule_id', 'title', 'notes', 'start', 'end']);

            $schedIds = $rows->pluck('schedule_id')->map(static fn ($id): int => (int) $id)->all();
            $targetsBySched = [];
            if ($schedIds !== [] && Schema::hasTable('alert_schedulables')) {
                $tRows = DB::table('alert_schedulables')
                    ->whereIn('schedule_id', $schedIds)
                    ->get(['schedule_id', 'alert_schedulable_type', 'alert_schedulable_id']);
                foreach ($tRows as $tr) {
                    $sid = (int) $tr->schedule_id;
                    $type = (string) $tr->alert_schedulable_type;
                    $tid = (int) $tr->alert_schedulable_id;
                    if ($type === 'location') {
                        $targetsBySched[$sid]['location_id'] = $tid;
                    } elseif ($type === 'device') {
                        $targetsBySched[$sid]['device_ids'][] = $tid;
                    }
                }
            }

            foreach ($rows as $r) {
                $sid = (int) $r->schedule_id;
                $tgt = $targetsBySched[$sid] ?? [];
                $lid = (int) ($tgt['location_id'] ?? 0);
                $devIds = (array) ($tgt['device_ids'] ?? []);
                $title = (string) ($r->title ?? 'LibreNMS Maintenance #'.$sid);
                $low = strtolower($title.' '.(string) ($r->notes ?? ''));
                $source = str_contains($low, 'shutdown') || str_contains($low, 'power outage')
                    ? 'site_shutdown'
                    : (str_contains($low, 'firmware') || str_contains($low, 'upgrade') ? 'firmware_campaign' : 'librenms');

                $out[] = [
                    'id' => $sid,
                    'event_key' => 'librenms:'.$sid,
                    'editable' => false,
                    'source' => $source,
                    'external_ref' => 'SCHED-'.$sid,
                    'title' => $title,
                    'description' => (string) ($r->notes ?? ''),
                    'location_id' => $lid,
                    'site_name' => $lid > 0 ? ($locNames[$lid] ?? ('Site #'.$lid)) : 'Multi-site / Device scope',
                    'region' => '',
                    'device_ids' => $devIds,
                    'infrastructure_tags' => $source === 'site_shutdown' ? ['site-power'] : [],
                    'start_at' => (string) $r->start,
                    'end_at' => (string) $r->end,
                    'status' => 'scheduled',
                    'risk_level' => $source === 'site_shutdown' ? 'critical' : 'medium',
                    'owner' => 'LibreNMS Scheduler',
                    'url' => '/alert-schedule',
                ];
            }
        } catch (Throwable) {
            // Non-fatal
        }

        return $out;
    }

    /**
     * @param array<int, string> $locNames
     * @return array<int, array<string, mixed>>
     */
    private function loadSemaphoreDeployments(string $fromSql, string $toSql, array $locNames): array
    {
        $out = [];
        try {
            if (! Schema::hasTable('semaphore_runs')) {
                return [];
            }
            $rows = DB::table('semaphore_runs')
                ->where('created_at', '>=', $fromSql)
                ->where('created_at', '<=', $toSql)
                ->orderByDesc('created_at')
                ->limit(100)
                ->get();

            foreach ($rows as $r) {
                $startStr = (string) ($r->created_at ?? gmdate('Y-m-d H:i:s'));
                $startTs = strtotime($startStr) ?: time();
                $endStr = ! empty($r->updated_at) && strtotime((string) $r->updated_at) > $startTs
                    ? (string) $r->updated_at
                    : gmdate('Y-m-d H:i:s', $startTs + 1800);
                $tpl = (string) ($r->template_name ?? $r->playbook ?? ('Semaphore Task #'.(int) ($r->task_id ?? $r->id)));
                $isFw = str_contains(strtolower($tpl), 'firmware') || str_contains(strtolower($tpl), 'upgrade') || str_contains(strtolower($tpl), 'ios');
                $devId = (int) ($r->device_id ?? 0);
                $lid = (int) ($r->location_id ?? 0);
                $st = strtolower((string) ($r->status ?? 'completed'));

                $out[] = [
                    'id' => (int) ($r->id ?? 0),
                    'event_key' => 'sem:'.(int) ($r->id ?? 0),
                    'editable' => false,
                    'source' => $isFw ? 'firmware_campaign' : 'semaphore',
                    'external_ref' => (string) ($r->ticket_ref ?? ('TASK-'.(int) ($r->task_id ?? $r->id))),
                    'title' => $tpl,
                    'description' => 'Semaphore status: '.$st,
                    'location_id' => $lid,
                    'site_name' => $lid > 0 ? ($locNames[$lid] ?? '') : '',
                    'region' => '',
                    'device_ids' => $devId > 0 ? [$devId] : [],
                    'infrastructure_tags' => $isFw ? ['firmware'] : ['automation'],
                    'start_at' => $startStr,
                    'end_at' => $endStr,
                    'status' => in_array($st, ['running', 'waiting'], true) ? 'in_progress' : 'completed',
                    'risk_level' => $isFw ? 'high' : 'medium',
                    'owner' => (string) ($r->username ?? $r->triggered_by ?? 'Semaphore'),
                    'url' => '/plugin/semaphore',
                ];
            }
        } catch (Throwable) {
            // Non-fatal
        }

        return $out;
    }

    /**
     * @param array<int, string> $locNames
     * @return array<int, array<string, mixed>>
     */
    private function loadServiceNowIncidentChanges(string $fromSql, string $toSql, array $locNames): array
    {
        $out = [];
        try {
            if (! Schema::hasTable('ops_hub_incidents')) {
                return [];
            }
            $rows = DB::table('ops_hub_incidents')
                ->whereNotNull('servicenow_ticket')
                ->where('servicenow_ticket', 'like', 'CHG%')
                ->where('updated_at', '>=', $fromSql)
                ->where('updated_at', '<=', $toSql)
                ->limit(60)
                ->get(['id', 'location_id', 'site_name', 'title', 'servicenow_ticket', 'assigned_engineer', 'first_occurrence_at', 'resolved_at', 'updated_at', 'state']);

            foreach ($rows as $r) {
                $lid = (int) ($r->location_id ?? 0);
                $st = (string) ($r->first_occurrence_at ?? $r->updated_at);
                $en = (string) ($r->resolved_at ?? gmdate('Y-m-d H:i:s', (strtotime($st) ?: time()) + 7200));
                $out[] = [
                    'id' => (int) $r->id,
                    'event_key' => 'snow:'.(string) $r->servicenow_ticket,
                    'editable' => false,
                    'source' => 'servicenow',
                    'external_ref' => (string) $r->servicenow_ticket,
                    'title' => (string) $r->servicenow_ticket.' — '.(string) ($r->title ?? 'Linked ServiceNow Change'),
                    'description' => 'Linked via Incident Center (state: '.(string) ($r->state ?? 'open').')',
                    'location_id' => $lid,
                    'site_name' => (string) ($r->site_name ?: ($locNames[$lid] ?? '')),
                    'region' => '',
                    'device_ids' => [],
                    'infrastructure_tags' => ['change-ticket'],
                    'start_at' => $st,
                    'end_at' => $en,
                    'status' => in_array((string) $r->state, ['resolved', 'archived'], true) ? 'completed' : 'in_progress',
                    'risk_level' => 'high',
                    'owner' => (string) ($r->assigned_engineer ?? 'ServiceNow'),
                    'url' => '/plugin/ops-hub/incidents',
                ];
            }
        } catch (Throwable) {
            // Non-fatal
        }

        return $out;
    }

    /**
     * @param array<int, string> $locNames
     * @return array<int, array<string, mixed>>
     */
    private function loadNautobotMaintenance(array $locNames): array
    {
        $out = [];
        try {
            if ($locNames === []) {
                return [];
            }
            $seed = [];
            foreach ($locNames as $lid => $name) {
                $seed[] = ['location_id' => $lid, 'location_name' => $name];
            }
            $enriched = (new NautobotSiteMetadataService())->enrichSites($seed);
            foreach ($enriched as $s) {
                $m = (array) ($s['metadata'] ?? []);
                $mStart = trim((string) ($m['maintenance_start'] ?? ($s['maintenance_start'] ?? '')));
                $mEnd = trim((string) ($m['maintenance_end'] ?? ($s['maintenance_end'] ?? '')));
                if ($mStart === '') {
                    continue;
                }
                $lid = (int) ($s['location_id'] ?? 0);
                $sName = (string) ($s['location_name'] ?? ('Site #'.$lid));
                $out[] = [
                    'id' => $lid,
                    'event_key' => 'nb:'.$lid.':'.$mStart,
                    'editable' => false,
                    'source' => 'nautobot',
                    'external_ref' => (string) ($m['nautobot_uuid'] ?? ''),
                    'title' => (string) ($m['maintenance_title'] ?? ('Nautobot Planned Maintenance — '.$sName)),
                    'description' => (string) ($m['maintenance_notes'] ?? 'Synchronized from Nautobot site metadata'),
                    'location_id' => $lid,
                    'site_name' => $sName,
                    'region' => (string) ($m['region'] ?? ($s['region'] ?? '')),
                    'device_ids' => [],
                    'infrastructure_tags' => ['nautobot-site'],
                    'start_at' => $mStart,
                    'end_at' => $mEnd !== '' ? $mEnd : gmdate('Y-m-d H:i:s', (strtotime($mStart) ?: time()) + 7200),
                    'status' => 'scheduled',
                    'risk_level' => 'medium',
                    'owner' => (string) ($m['local_it_contact'] ?? 'Nautobot'),
                    'url' => '/plugin/nautobot',
                ];
            }
        } catch (Throwable) {
            // Non-fatal
        }

        return $out;
    }

    private static function toTimestamp(mixed $value): ?int
    {
        if (is_int($value) || is_float($value)) {
            return (int) $value;
        }
        $s = trim((string) $value);
        if ($s === '') {
            return null;
        }
        $ts = strtotime($s);

        return $ts === false ? null : $ts;
    }

    /** @return array<int, array<string, mixed>> */
    private function readFallbackEntries(): array
    {
        $path = $this->fallbackPath();
        if (! is_file($path)) {
            return [];
        }
        $decoded = json_decode((string) file_get_contents($path), true);

        return is_array($decoded) ? $decoded : [];
    }

    /** @param array<int, array<string, mixed>> $entries */
    private function writeFallbackEntries(array $entries): void
    {
        $path = $this->fallbackPath();
        $dir = dirname($path);
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($path, (string) json_encode($entries, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
    }

    private function fallbackPath(): string
    {
        $base = function_exists('storage_path') ? storage_path('app') : sys_get_temp_dir();

        return rtrim($base, '/').'/'.self::FALLBACK_FILE;
    }
}

<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Topology-Aware Alert Correlation, Honest Incident Lifecycle & Global Shift Handover.
 *
 * P0 Data Correctness guarantees:
 *  - Incidents default to `new` (never hardcoded `investigating`) until acknowledged by an operator.
 *  - Escalations from raw alert severity include an explicit `escalation_reason`.
 *  - Single-device outages are labeled as `confirmed_symptom` with `probable_root_cause = null`
 *    (root cause unknown) rather than falsely claiming the symptom is the root cause.
 *  - Raw alerts are always preserved.
 */
final class IncidentHandoverService
{
    public const SHIFT_DIRECTIONS = [
        'EMEA -> Americas',
        'Americas -> APAC',
        'APAC -> EMEA',
    ];

    /**
     * @param array<int, int>|null $allowedLocationIds
     * @return array{
     *   raw_alert_count: int,
     *   correlated_count: int,
     *   critical_count: int,
     *   new_count: int,
     *   investigating_count: int,
     *   incidents: array<int, array<string, mixed>>
     * }
     */
    public function getCorrelatedIncidents(?array $allowedLocationIds = null): array
    {
        if ($allowedLocationIds === []) {
            return ['raw_alert_count' => 0, 'correlated_count' => 0, 'critical_count' => 0, 'new_count' => 0, 'investigating_count' => 0, 'incidents' => []];
        }

        try {
            $q = DB::table('alerts as a')
                ->join('devices as d', 'd.device_id', '=', 'a.device_id')
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->leftJoin('alert_rules as r', 'r.id', '=', 'a.rule_id')
                ->where('a.state', '>', 0)
                ->where('d.disabled', 0)
                ->where('d.ignore', 0)
                ->orderBy('a.timestamp')
                ->limit(500);

            if ($allowedLocationIds !== null) {
                $q->whereIn('d.location_id', $allowedLocationIds);
            }

            $raw = $q->get([
                'a.id as alert_id',
                'a.timestamp',
                'a.state',
                'd.device_id',
                'd.hostname',
                'd.sysName',
                'd.status as device_status',
                'd.type as device_type',
                'd.location_id',
                'l.location as site_name',
                'r.name as rule_name',
                'r.severity',
            ])->map(static fn ($r): array => (array) $r)->all();

            return self::correlateAlerts($raw, null, $this->loadIncidentStates());
        } catch (Throwable) {
            return ['raw_alert_count' => 0, 'correlated_count' => 0, 'critical_count' => 0, 'new_count' => 0, 'investigating_count' => 0, 'incidents' => []];
        }
    }

    /**
     * Pure deterministic alert correlation grouping (directly unit-testable).
     *
     * @param array<int, array<string, mixed>> $rawAlerts
     * @param array<string, array{state:string, owner:?string, notes:?string}> $persistedStates
     * @return array{
     *   raw_alert_count: int,
     *   correlated_count: int,
     *   critical_count: int,
     *   new_count: int,
     *   investigating_count: int,
     *   incidents: array<int, array<string, mixed>>
     * }
     */
    public static function correlateAlerts(array $rawAlerts, ?int $now = null, array $persistedStates = []): array
    {
        $tsNow = $now ?? time();
        $groups = [];

        foreach ($rawAlerts as $a) {
            $locId = (int) ($a['location_id'] ?? 0);
            $site = trim((string) ($a['site_name'] ?? '')) ?: 'Unassigned Site';
            $key = $locId > 0 ? 'loc:'.$locId : 'site:'.$site;

            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'incident_key' => $key,
                    'incident_id' => 'INC-'.str_pad((string) ($locId > 0 ? $locId : abs(crc32($site)) % 9000 + 1000), 4, '0', STR_PAD_LEFT),
                    'location_id' => $locId,
                    'site_name' => $site,
                    'raw_max_severity' => 'warning',
                    'severity' => 'warning',
                    'escalation_reason' => null,
                    'started_at' => (string) ($a['timestamp'] ?? ''),
                    'raw_alerts' => [],
                    'devices' => [],
                    'down_devices' => [],
                ];
            }

            $groups[$key]['raw_alerts'][] = $a;
            $devId = (int) ($a['device_id'] ?? 0);
            $hostname = (string) ($a['hostname'] ?? '');
            $rawSev = strtolower((string) ($a['severity'] ?? 'warning'));
            $isDown = ((int) ($a['device_status'] ?? 1)) === 0;

            if ($rawSev === 'critical') {
                $groups[$key]['raw_max_severity'] = 'critical';
                $groups[$key]['severity'] = 'critical';
            } elseif ($isDown && $groups[$key]['severity'] !== 'critical') {
                $groups[$key]['severity'] = 'critical';
                $groups[$key]['escalation_reason'] = 'Escalated to Critical: monitored device unreachable (raw alert severity: '.$rawSev.')';
            }

            if ($devId > 0) {
                $groups[$key]['devices'][$devId] = [
                    'device_id' => $devId,
                    'hostname' => $hostname,
                    'status' => (int) ($a['device_status'] ?? 1),
                    'type' => (string) ($a['device_type'] ?? ''),
                ];
                if ($isDown) {
                    $groups[$key]['down_devices'][$devId] = $hostname;
                }
            }
        }

        $incidents = [];
        $critCount = 0;
        $newCount = 0;
        $invCount = 0;

        foreach ($groups as $g) {
            $deviceCount = count($g['devices']);
            $downCount = count($g['down_devices']);
            $rawCount = count($g['raw_alerts']);
            $startedTs = $g['started_at'] !== '' ? strtotime($g['started_at']) : false;
            $durationMin = $startedTs !== false ? max(1, (int) floor(($tsNow - $startedTs) / 60)) : 0;

            $firstRule = (string) ($g['raw_alerts'][0]['rule_name'] ?? 'Active Alert');
            $firstDownHost = $downCount > 0 ? (string) reset($g['down_devices']) : null;

            $title = $firstDownHost !== null
                ? ($downCount > 1 ? "Multiple devices unreachable ({$downCount}) — {$g['site_name']}" : "{$firstDownHost} unreachable — {$g['site_name']}")
                : "{$firstRule} — {$g['site_name']}";

            // Honest symptom vs probable root cause distinction
            if ($downCount > 1) {
                $confirmedSymptom = "{$downCount} monitored devices unreachable across {$g['site_name']}.";
                $probableCause = "Possible common upstream switch, uplink, or power outage (earliest affected: {$firstDownHost}).";
            } elseif ($firstDownHost !== null) {
                $confirmedSymptom = "Device {$firstDownHost} is unreachable.";
                $probableCause = null; // Root cause unknown without upstream/syslog evidence
            } else {
                $confirmedSymptom = "{$rawCount} alert(s) active on {$deviceCount} device(s): {$firstRule}.";
                $probableCause = null;
            }

            $persisted = $persistedStates[$g['incident_key']] ?? null;
            $state = $persisted ? (string) ($persisted['state'] ?? 'new') : 'new';
            $owner = $persisted ? ($persisted['owner'] ?? null) : null;

            if ($state === 'investigating') {
                $invCount++;
            } else {
                $newCount++;
            }

            $timeline = [];
            foreach (array_slice($g['raw_alerts'], 0, 6) as $ev) {
                $timeline[] = [
                    'time' => (string) ($ev['timestamp'] ?? ''),
                    'source' => 'LibreNMS',
                    'message' => ((string) ($ev['hostname'] ?? '')).': '.((string) ($ev['rule_name'] ?? 'Alert')),
                ];
            }
            if ($rawCount > 1) {
                $timeline[] = [
                    'time' => gmdate('Y-m-d H:i:s', $tsNow),
                    'source' => 'Ops Hub',
                    'message' => "{$rawCount} raw alerts grouped into 1 site incident.",
                ];
            }

            if ($g['severity'] === 'critical') {
                $critCount++;
            }

            $incidents[] = [
                'incident_key' => $g['incident_key'],
                'incident_id' => $g['incident_id'],
                'location_id' => $g['location_id'],
                'site_name' => $g['site_name'],
                'title' => $title,
                'severity' => $g['severity'],
                'raw_max_severity' => $g['raw_max_severity'],
                'escalation_reason' => $g['escalation_reason'],
                'status' => $state,
                'owner' => $owner,
                'raw_alert_count' => $rawCount,
                'device_count' => $deviceCount,
                'duration_minutes' => $durationMin,
                'duration_human' => self::formatDuration($durationMin),
                'started_at' => $g['started_at'],
                'confirmed_symptom' => $confirmedSymptom,
                'probable_root_cause' => $probableCause,
                'devices' => array_values($g['devices']),
                'timeline' => $timeline,
                'raw_alerts' => $g['raw_alerts'],
            ];
        }

        usort($incidents, static fn (array $a, array $b): int => ($b['severity'] === 'critical' ? 1 : 0) <=> ($a['severity'] === 'critical' ? 1 : 0)
            ?: $b['raw_alert_count'] <=> $a['raw_alert_count']);

        return [
            'raw_alert_count' => count($rawAlerts),
            'correlated_count' => count($incidents),
            'critical_count' => $critCount,
            'new_count' => $newCount,
            'investigating_count' => $invCount,
            'incidents' => $incidents,
        ];
    }

    /**
     * Update an incident's lifecycle state (`new` | `investigating` | `mitigated`) & owner.
     */
    public function updateIncidentState(string $incidentKey, string $state, ?string $owner = null): void
    {
        $validState = in_array($state, ['new', 'investigating', 'mitigated'], true) ? $state : 'investigating';
        $now = gmdate('Y-m-d H:i:s');

        if ($this->hasIncidentStateTable()) {
            DB::table('ops_hub_incident_states')->updateOrInsert(
                ['incident_key' => mb_substr($incidentKey, 0, 96)],
                [
                    'state' => $validState,
                    'owner' => $owner !== null ? mb_substr(trim($owner), 0, 120) : null,
                    'updated_at' => $now,
                    'created_at' => $now,
                ]
            );

            return;
        }

        $path = (new SnapshotStore())->storageDirectory().'/incident_states.json';
        $all = is_file($path) ? (json_decode((string) @file_get_contents($path), true) ?: []) : [];
        $all[$incidentKey] = ['state' => $validState, 'owner' => $owner, 'notes' => null];
        file_put_contents($path, json_encode($all, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}');
    }

    /** @return array<int, array<string, mixed>> */
    public function getActiveMaintenanceWindows(): array
    {
        try {
            if (! Schema::hasTable('alert_schedule')) {
                return [];
            }
            $now = gmdate('Y-m-d H:i:s');

            return DB::table('alert_schedule')
                ->where('start', '<=', $now)
                ->where('end', '>=', $now)
                ->orderBy('end')
                ->limit(30)
                ->get(['schedule_id', 'title', 'notes', 'start', 'end'])
                ->map(static fn ($r): array => (array) $r)
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    /** @return array<int, array<string, mixed>> */
    public function listHandoverNotes(bool $onlyOpen = true): array
    {
        if ($this->hasHandoverTable()) {
            try {
                $q = DB::table('ops_hub_shift_handover')->orderByDesc('created_at')->limit(50);
                if ($onlyOpen) {
                    $q->where('status', 'open');
                }

                return $q->get()->map(static fn ($r): array => (array) $r)->all();
            } catch (Throwable) {
                // Fallback
            }
        }

        $path = (new SnapshotStore())->storageDirectory().'/shift_handover.json';
        if (! is_file($path)) {
            return [];
        }
        $all = json_decode((string) @file_get_contents($path), true);
        if (! is_array($all)) {
            return [];
        }

        return array_values(array_filter($all, static fn ($n): bool => is_array($n) && (! $onlyOpen || ($n['status'] ?? 'open') === 'open')));
    }

    /** @param array<string, mixed> $input */
    public function addHandoverNote(array $input): void
    {
        $note = trim((string) ($input['note'] ?? ''));
        if ($note === '') {
            return;
        }
        $now = gmdate('Y-m-d H:i:s');
        $row = [
            'shift_direction' => in_array($input['shift_direction'] ?? '', self::SHIFT_DIRECTIONS, true)
                ? (string) $input['shift_direction'] : self::SHIFT_DIRECTIONS[0],
            'location_id' => ! empty($input['location_id']) ? (int) $input['location_id'] : null,
            'site_name' => mb_substr(trim((string) ($input['site_name'] ?? '')), 0, 160) ?: null,
            'author' => mb_substr(trim((string) ($input['author'] ?? 'operator')), 0, 120),
            'owner' => mb_substr(trim((string) ($input['owner'] ?? '')), 0, 120) ?: null,
            'severity' => in_array($input['severity'] ?? '', ['critical', 'degraded', 'info'], true)
                ? (string) $input['severity'] : 'info',
            'status' => 'open',
            'note' => mb_substr($note, 0, 2000),
            'created_at' => $now,
            'updated_at' => $now,
        ];

        if ($this->hasHandoverTable()) {
            DB::table('ops_hub_shift_handover')->insert($row);

            return;
        }

        $path = (new SnapshotStore())->storageDirectory().'/shift_handover.json';
        $all = is_file($path) ? (json_decode((string) @file_get_contents($path), true) ?: []) : [];
        $row['id'] = count($all) + 1;
        array_unshift($all, $row);
        file_put_contents($path, json_encode(array_slice($all, 0, 100), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '[]');
    }

    public function resolveHandoverNote(int $id): void
    {
        if ($this->hasHandoverTable()) {
            DB::table('ops_hub_shift_handover')->where('id', $id)->update(['status' => 'resolved', 'updated_at' => gmdate('Y-m-d H:i:s')]);

            return;
        }
        $path = (new SnapshotStore())->storageDirectory().'/shift_handover.json';
        if (! is_file($path)) {
            return;
        }
        $all = json_decode((string) @file_get_contents($path), true);
        if (! is_array($all)) {
            return;
        }
        foreach ($all as &$n) {
            if ((int) ($n['id'] ?? 0) === $id) {
                $n['status'] = 'resolved';
            }
        }
        file_put_contents($path, json_encode($all, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '[]');
    }

    /**
     * @param array<string, mixed> $incidentsData
     * @param array<int, array<string, mixed>> $notes
     * @param array<int, array<string, mixed>> $maint
     */
    public static function buildMarkdownSummary(string $direction, array $incidentsData, array $notes, array $maint): string
    {
        $lines = [
            "# Global NOC Shift Handover ({$direction})",
            '_Generated: '.gmdate('Y-m-d H:i').' UTC_',
            '',
            '## Operational Summary',
            sprintf('- **Critical incidents:** %d', (int) ($incidentsData['critical_count'] ?? 0)),
            sprintf('- **Total correlated incidents:** %d (from %d raw alerts; %d new, %d investigating)', (int) ($incidentsData['correlated_count'] ?? 0), (int) ($incidentsData['raw_alert_count'] ?? 0), (int) ($incidentsData['new_count'] ?? 0), (int) ($incidentsData['investigating_count'] ?? 0)),
            sprintf('- **Active maintenance windows:** %d', count($maint)),
            '',
            '## Active Incidents',
        ];

        $incs = (array) ($incidentsData['incidents'] ?? []);
        if ($incs === []) {
            $lines[] = '- No active correlated incidents.';
        } else {
            foreach (array_slice($incs, 0, 15) as $inc) {
                $detail = (string) ($inc['probable_root_cause'] ?: $inc['confirmed_symptom'] ?? '');
                $lines[] = sprintf(
                    '- **[%s | %s] %s** (%s, %d alerts, %s) — %s',
                    strtoupper((string) ($inc['severity'] ?? 'warn')),
                    strtoupper((string) ($inc['status'] ?? 'new')),
                    (string) ($inc['title'] ?? ''),
                    (string) ($inc['incident_id'] ?? ''),
                    (int) ($inc['raw_alert_count'] ?? 0),
                    (string) ($inc['duration_human'] ?? ''),
                    $detail
                );
            }
        }

        $lines[] = '';
        $lines[] = '## Shift Handover Notes';
        if ($notes === []) {
            $lines[] = '- No open handover notes.';
        } else {
            foreach ($notes as $n) {
                $sitePrefix = ! empty($n['site_name']) ? '**'.$n['site_name'].'**: ' : '';
                $owner = ! empty($n['owner']) ? ' _(Owner: '.$n['owner'].')_' : '';
                $lines[] = "- {$sitePrefix}{$n['note']}{$owner}";
            }
        }

        if ($maint !== []) {
            $lines[] = '';
            $lines[] = '## Active Maintenance Windows';
            foreach ($maint as $m) {
                $lines[] = sprintf('- **%s** (ends %s)', (string) ($m['title'] ?? 'Maintenance'), (string) ($m['end'] ?? ''));
            }
        }

        return implode("\n", $lines)."\n";
    }

    public static function formatDuration(int $minutes): string
    {
        if ($minutes < 60) {
            return $minutes.'m';
        }
        $hours = intdiv($minutes, 60);
        $rem = $minutes % 60;
        if ($hours < 24) {
            return $rem > 0 ? "{$hours}h {$rem}m" : "{$hours}h";
        }
        $days = intdiv($hours, 24);
        $remH = $hours % 24;

        return $remH > 0 ? "{$days}d {$remH}h" : "{$days}d";
    }

    /** @return array<string, array{state:string, owner:?string, notes:?string}> */
    private function loadIncidentStates(): array
    {
        if ($this->hasIncidentStateTable()) {
            try {
                $out = [];
                foreach (DB::table('ops_hub_incident_states')->get() as $r) {
                    $out[(string) $r->incident_key] = [
                        'state' => (string) $r->state,
                        'owner' => $r->owner !== null ? (string) $r->owner : null,
                        'notes' => $r->notes !== null ? (string) $r->notes : null,
                    ];
                }

                return $out;
            } catch (Throwable) {
                // Fallback
            }
        }

        $path = (new SnapshotStore())->storageDirectory().'/incident_states.json';
        if (! is_file($path)) {
            return [];
        }
        $decoded = json_decode((string) @file_get_contents($path), true);

        return is_array($decoded) ? $decoded : [];
    }

    private function hasHandoverTable(): bool
    {
        try {
            return class_exists(Schema::class) && Schema::hasTable('ops_hub_shift_handover');
        } catch (Throwable) {
            return false;
        }
    }

    private function hasIncidentStateTable(): bool
    {
        try {
            return class_exists(Schema::class) && Schema::hasTable('ops_hub_incident_states');
        } catch (Throwable) {
            return false;
        }
    }
}

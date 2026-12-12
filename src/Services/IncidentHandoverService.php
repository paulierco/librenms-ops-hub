<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Multi-Signal Topology-Aware Alert Correlation, Independent Incident Identity,
 * 7-State Incident Lifecycle & Global Follow-the-Sun Shift Handover.
 *
 * Lifecycle states:
 *   new -> acknowledged -> investigating -> mitigated -> monitoring_recovery -> resolved -> archived
 *                                 ^                            |
 *                                 +---- (recurrence loop) -----+
 *   (resolved can also be explicitly reopened back to investigating with reopened_count++)
 *
 * Guarantees:
 *  - Independent auto-increment incident ID (`INC-000001`), never tied to `loc:ID`.
 *  - Resolved / archived incidents are NEVER inherited by unrelated future outages at the same site.
 *  - `created_at` and `first_occurrence_at` are set once on creation and never overwritten on update.
 *  - Multi-signal topology correlation keeps unrelated same-site failures separated.
 */
final class IncidentHandoverService
{
    public const SHIFT_DIRECTIONS = [
        'EMEA -> Americas',
        'Americas -> APAC',
        'APAC -> EMEA',
    ];

    public const STATE_NEW = 'new';
    public const STATE_ACKNOWLEDGED = 'acknowledged';
    public const STATE_INVESTIGATING = 'investigating';
    public const STATE_MITIGATED = 'mitigated';
    public const STATE_MONITORING_RECOVERY = 'monitoring_recovery';
    public const STATE_RESOLVED = 'resolved';
    public const STATE_ARCHIVED = 'archived';

    /** @var array<int, string> */
    public const VALID_STATES = [
        self::STATE_NEW,
        self::STATE_ACKNOWLEDGED,
        self::STATE_INVESTIGATING,
        self::STATE_MITIGATED,
        self::STATE_MONITORING_RECOVERY,
        self::STATE_RESOLVED,
        self::STATE_ARCHIVED,
    ];

    /** @var array<int, string> */
    public const CLOSED_STATES = [
        self::STATE_RESOLVED,
        self::STATE_ARCHIVED,
    ];

    /**
     * Allowed forward/recovery transitions per state (enforcing the 7-state lifecycle).
     *
     * @var array<string, array<int, string>>
     */
    public const ALLOWED_TRANSITIONS = [
        self::STATE_NEW => [self::STATE_ACKNOWLEDGED, self::STATE_INVESTIGATING, self::STATE_MONITORING_RECOVERY, self::STATE_RESOLVED],
        self::STATE_ACKNOWLEDGED => [self::STATE_INVESTIGATING, self::STATE_MITIGATED, self::STATE_MONITORING_RECOVERY, self::STATE_RESOLVED],
        self::STATE_INVESTIGATING => [self::STATE_MITIGATED, self::STATE_MONITORING_RECOVERY, self::STATE_RESOLVED],
        self::STATE_MITIGATED => [self::STATE_MONITORING_RECOVERY, self::STATE_INVESTIGATING, self::STATE_RESOLVED],
        self::STATE_MONITORING_RECOVERY => [self::STATE_RESOLVED, self::STATE_INVESTIGATING],
        self::STATE_RESOLVED => [self::STATE_ARCHIVED, self::STATE_INVESTIGATING],
        self::STATE_ARCHIVED => [],
    ];

    /**
     * @param array<int, int>|null $allowedLocationIds
     * @return array{
     *   raw_alert_count: int,
     *   correlated_count: int,
     *   critical_count: int,
     *   new_count: int,
     *   acknowledged_count: int,
     *   investigating_count: int,
     *   mitigated_count: int,
     *   monitoring_recovery_count: int,
     *   incidents: array<int, array<string, mixed>>,
     *   recent_closed: array<int, array<string, mixed>>
     * }
     */
    public function getCorrelatedIncidents(?array $allowedLocationIds = null, ?array $allowedDeviceIds = null, int $page = 1, int $perPage = 25): array
    {
        if ($allowedLocationIds === [] || $allowedDeviceIds === []) {
            return $this->emptyCorrelatedResult();
        }

        try {
            $base = DB::table('alerts as a')
                ->join('devices as d', 'd.device_id', '=', 'a.device_id')
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->leftJoin('alert_rules as r', 'r.id', '=', 'a.rule_id')
                ->where('a.state', '>', 0)
                ->where('d.disabled', 0)
                ->where('d.ignore', 0);

            if ($allowedLocationIds !== null) {
                $base->whereIn('d.location_id', $allowedLocationIds);
            }
            if ($allowedDeviceIds !== null) {
                $base->whereIn('d.device_id', $allowedDeviceIds);
            }

            // Scalability (3.7): calculate real uncapped raw alert count separately, then fetch newest critical alerts first!
            $totalRawAlerts = (int) (clone $base)->count();

            $raw = (clone $base)
                ->orderByRaw("CASE WHEN r.severity = 'critical' THEN 0 ELSE 1 END ASC")
                ->orderByDesc('a.timestamp')
                ->limit(2000)
                ->get([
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

            $deviceIds = array_values(array_unique(array_filter(array_map(static fn (array $r): int => (int) ($r['device_id'] ?? 0), $raw))));
            $topology = $this->loadTopologyForDevices($deviceIds);

            $openPersisted = $this->loadOpenIncidents($allowedLocationIds);
            $correlated = self::correlateAlerts($raw, null, $openPersisted, $topology);

            // 4.4: HTTP GET is strictly read-only! Never mutate canonical shared incidents on page load.
            // Canonical incident creation, updates, and recovery transitions run in `ops-hub:refresh --sites`.
            $allIncidents = $correlated['incidents'];
            $totalIncidents = count($allIncidents);
            $safePage = max(1, $page);
            $safePerPage = max(5, min(100, $perPage));
            $offset = ($safePage - 1) * $safePerPage;
            $pageIncidents = array_slice($allIncidents, $offset, $safePerPage);

            $correlated['raw_alert_count'] = $totalRawAlerts;
            $correlated['raw_alerts_sampled'] = count($raw);
            $correlated['storm_truncated'] = $totalRawAlerts > count($raw);
            $correlated['correlated_count'] = $totalIncidents;
            $correlated['page'] = $safePage;
            $correlated['per_page'] = $safePerPage;
            $correlated['has_more'] = ($offset + count($pageIncidents)) < $totalIncidents;
            $correlated['incidents'] = $pageIncidents;
            $correlated['recent_closed'] = $this->listRecentClosedIncidents($allowedLocationIds, 15, $allowedDeviceIds);

            return $correlated;
        } catch (Throwable) {
            return $this->emptyCorrelatedResult();
        }
    }

    /**
     * Background canonical incident synchronization & automatic recovery reconciliation (4.4 & 4.5).
     * Invoked exclusively by `ops-hub:refresh --sites` with global (unscoped) visibility.
     *
     * @return array{
     *   synced: int,
     *   moved_to_recovery: int,
     *   auto_resolved: int,
     *   reopened_recurrence: int,
     *   recovery_skipped_reason: string|null,
     *   storm_truncated: bool
     * }
     */
    public function syncCanonicalIncidentsInBackground(int $defaultStabilityMinutes = 10, bool $monitoringFresh = true): array
    {
        $summary = [
            'synced' => 0,
            'moved_to_recovery' => 0,
            'auto_resolved' => 0,
            'reopened_recurrence' => 0,
            'recovery_skipped_reason' => null,
            'storm_truncated' => false,
        ];

        try {
            $base = DB::table('alerts as a')
                ->join('devices as d', 'd.device_id', '=', 'a.device_id')
                ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
                ->leftJoin('alert_rules as r', 'r.id', '=', 'a.rule_id')
                ->where('a.state', '>', 0)
                ->where('d.disabled', 0)
                ->where('d.ignore', 0);

            $totalRawAlerts = (int) (clone $base)->count();
            $raw = (clone $base)
                ->orderByRaw("CASE WHEN r.severity = 'critical' THEN 0 ELSE 1 END ASC")
                ->orderByDesc('a.timestamp')
                ->limit(2000)
                ->get([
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

            $stormTruncated = $totalRawAlerts > count($raw);
            $summary['storm_truncated'] = $stormTruncated;

            $deviceIds = array_values(array_unique(array_filter(array_map(static fn (array $r): int => (int) ($r['device_id'] ?? 0), $raw))));
            $topology = $this->loadTopologyForDevices($deviceIds);

            $openPersisted = $this->loadOpenIncidents(null);
            $correlated = self::correlateAlerts($raw, null, $openPersisted, $topology);
            $synced = $this->syncActiveIncidents($correlated['incidents']);
            $summary['synced'] = count($synced);

            $activeFingerprints = array_values(array_unique(array_filter(array_map(
                static fn (array $i): string => (string) ($i['fingerprint'] ?? ''),
                $synced
            ))));

            // Re-read open persisted incidents after upsert and run safe recovery reconciliation (4.5)
            $plan = self::reconcileRecoveredIncidents(
                $openPersisted,
                $activeFingerprints,
                [
                    'query_failed' => false,
                    'monitoring_fresh' => $monitoringFresh,
                    'scoped_view' => false,
                    'storm_truncated' => $stormTruncated,
                ],
                time(),
                $defaultStabilityMinutes
            );

            $summary['recovery_skipped_reason'] = $plan['skipped_reason'];
            foreach ($plan['transitions'] as $tr) {
                $ok = $this->transitionIncident(
                    (int) $tr['incident_db_id'],
                    (string) $tr['fingerprint'],
                    (string) $tr['to_state'],
                    'Ops Hub Recovery',
                    null,
                    null,
                    (string) $tr['reason']
                );
                if (! $ok) {
                    continue;
                }
                if ($tr['action'] === 'enter_monitoring_recovery') {
                    $summary['moved_to_recovery']++;
                } elseif ($tr['action'] === 'auto_resolved') {
                    $summary['auto_resolved']++;
                } elseif ($tr['action'] === 'recurrence_detected') {
                    $summary['reopened_recurrence']++;
                }
            }
        } catch (Throwable) {
            $summary['recovery_skipped_reason'] = 'query_failed';
        }

        return $summary;
    }

    /**
     * Pure deterministic recovery reconciliation planner (4.5 — directly unit-testable).
     *
     * Safety rules:
     *  - NEVER auto-resolves if `query_failed`, `monitoring_fresh === false`, `scoped_view === true`,
     *    or `storm_truncated === true`.
     *  - Cleared active incidents first enter `monitoring_recovery` for a stability window (default 10m).
     *  - Only after remaining clear across the full stability window do they auto-transition to `resolved`.
     *  - If an alert recurs while in `monitoring_recovery`, it immediately loops back to `investigating`.
     *
     * @param array<int, array<string, mixed>> $openPersistedIncidents
     * @param array<int, string> $activeFingerprints
     * @param array{query_failed?:bool, monitoring_fresh?:bool, scoped_view?:bool, storm_truncated?:bool} $safetyContext
     * @return array{
     *   skipped_reason: string|null,
     *   transitions: array<int, array{incident_db_id:int, fingerprint:string, from_state:string, to_state:string, action:string, reason:string}>
     * }
     */
    public static function reconcileRecoveredIncidents(
        array $openPersistedIncidents,
        array $activeFingerprints,
        array $safetyContext = [],
        ?int $now = null,
        int $defaultStabilityMinutes = 10,
    ): array {
        if (! empty($safetyContext['query_failed'])) {
            return ['skipped_reason' => 'query_failed', 'transitions' => []];
        }
        if (array_key_exists('monitoring_fresh', $safetyContext) && $safetyContext['monitoring_fresh'] === false) {
            return ['skipped_reason' => 'stale_monitoring', 'transitions' => []];
        }
        if (! empty($safetyContext['scoped_view'])) {
            return ['skipped_reason' => 'scoped_view', 'transitions' => []];
        }
        if (! empty($safetyContext['storm_truncated'])) {
            return ['skipped_reason' => 'alert_storm_truncated', 'transitions' => []];
        }

        $tsNow = $now ?? time();
        $activeSet = array_flip($activeFingerprints);
        $categoryWindows = [
            'availability' => max(5, $defaultStabilityMinutes),
            'optical_physical' => max(15, $defaultStabilityMinutes),
            'power_hardware' => max(15, $defaultStabilityMinutes),
            'security_nac' => max(10, $defaultStabilityMinutes),
        ];

        $transitions = [];
        foreach ($openPersistedIncidents as $inc) {
            $id = (int) ($inc['id'] ?? 0);
            $fp = (string) ($inc['fingerprint'] ?? '');
            $state = self::normalizeState((string) ($inc['state'] ?? self::STATE_NEW));
            if ($id <= 0 || $fp === '' || in_array($state, self::CLOSED_STATES, true)) {
                continue;
            }

            $stillActive = isset($activeSet[$fp]);
            if ($stillActive) {
                if ($state === self::STATE_MONITORING_RECOVERY) {
                    $transitions[] = [
                        'incident_db_id' => $id,
                        'fingerprint' => $fp,
                        'from_state' => $state,
                        'to_state' => self::STATE_INVESTIGATING,
                        'action' => 'recurrence_detected',
                        'reason' => 'Underlying alert recurred during monitoring recovery window.',
                    ];
                }
                continue;
            }

            // Underlying alerts are gone!
            if ($state !== self::STATE_MONITORING_RECOVERY) {
                // Only transition states that allow monitoring_recovery directly (or route new/ack safely)
                $transitions[] = [
                    'incident_db_id' => $id,
                    'fingerprint' => $fp,
                    'from_state' => $state,
                    'to_state' => self::STATE_MONITORING_RECOVERY,
                    'action' => 'enter_monitoring_recovery',
                    'reason' => 'All correlated LibreNMS alerts cleared; entering stability verification window.',
                ];
                continue;
            }

            // Already in monitoring_recovery — check stability window before auto-resolving
            $cat = (string) ($inc['category'] ?? 'other');
            $windowMin = $categoryWindows[$cat] ?? max(5, $defaultStabilityMinutes);
            $enteredAtTs = self::findRecoveryEnteredTimestamp($inc);
            if ($enteredAtTs !== null && ($tsNow - $enteredAtTs) >= ($windowMin * 60)) {
                $transitions[] = [
                    'incident_db_id' => $id,
                    'fingerprint' => $fp,
                    'from_state' => $state,
                    'to_state' => self::STATE_RESOLVED,
                    'action' => 'auto_resolved',
                    'reason' => "Auto-resolved after {$windowMin}m stable alert-free recovery window.",
                ];
            }
        }

        return ['skipped_reason' => null, 'transitions' => $transitions];
    }

    /** @param array<string, mixed> $inc */
    private static function findRecoveryEnteredTimestamp(array $inc): ?int
    {
        $hist = (array) ($inc['investigation_history'] ?? []);
        for ($i = count($hist) - 1; $i >= 0; $i--) {
            $h = $hist[$i] ?? null;
            if (is_array($h) && ($h['to_state'] ?? '') === self::STATE_MONITORING_RECOVERY && ! empty($h['at'])) {
                $ts = strtotime((string) $h['at']);
                if ($ts !== false) {
                    return $ts;
                }
            }
        }
        $fallback = (string) ($inc['updated_at'] ?? $inc['last_occurrence_at'] ?? '');
        if ($fallback !== '') {
            $ts = strtotime($fallback);
            if ($ts !== false) {
                return $ts;
            }
        }

        return null;
    }

    /**
     * Verify whether the user is authorized to manage a specific persisted incident (location & device RBAC — 4.3).
     */
    public function canUserAccessIncident(mixed $user, ?int $incidentDbId, string $fingerprint): bool
    {
        $scope = AccessGuard::scopeFor($user);
        if ($scope->isGlobal()) {
            return true;
        }
        if ($scope->locationIds === [] || $scope->deviceIds === []) {
            return false;
        }

        $row = null;
        if ($this->hasIncidentsTable()) {
            try {
                if ($incidentDbId !== null && $incidentDbId > 0) {
                    $row = DB::table('ops_hub_incidents')
                        ->where('id', $incidentDbId)
                        ->first(['location_id', 'related_alert_ids_json']);
                } elseif ($fingerprint !== '') {
                    $row = DB::table('ops_hub_incidents')
                        ->where('fingerprint', $fingerprint)
                        ->whereNotIn('state', self::CLOSED_STATES)
                        ->orderByDesc('id')
                        ->first(['location_id', 'related_alert_ids_json']);
                }
            } catch (Throwable) {
                $row = null;
            }
        }

        if ($row !== null) {
            $locId = (int) $row->location_id;
            if (! $scope->canAccessLocation($locId)) {
                return false;
            }
            if (! $scope->isDeviceRestricted()) {
                return true;
            }
            $alertIds = json_decode((string) ($row->related_alert_ids_json ?? '[]'), true);
            $deviceIds = $this->resolveDeviceIdsForAlerts(is_array($alertIds) ? $alertIds : []);

            return $scope->canAccessDeviceSet($deviceIds, $locId);
        }

        if (! $scope->isDeviceRestricted() && preg_match('/^loc:(\d+):/', $fingerprint, $m)) {
            return $scope->canAccessLocation((int) $m[1]);
        }

        return false;
    }

    /**
     * Resolve device IDs from LibreNMS `alerts` rows for device-level incident RBAC (4.3).
     *
     * @param array<int, mixed> $alertIds
     * @return array<int, int>
     */
    private function resolveDeviceIdsForAlerts(array $alertIds): array
    {
        $clean = array_values(array_unique(array_filter(array_map('intval', $alertIds), static fn (int $id): bool => $id > 0)));
        if ($clean === []) {
            return [];
        }
        try {
            return DB::table('alerts')
                ->whereIn('id', $clean)
                ->distinct()
                ->pluck('device_id')
                ->map(static fn ($id): int => (int) $id)
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Pure deterministic multi-signal alert correlation + lifecycle binding (directly unit-testable).
     *
     * @param array<int, array<string, mixed>> $rawAlerts
     * @param array<int|string, array<string, mixed>> $openPersistedIncidents Only OPEN persisted incidents (closed ones are ignored).
     * @param array{parents_by_child?:array<int, array<int, int>>, lldp_neighbors?:array<int, array<int, int>>} $topology
     * @return array<string, mixed>
     */
    public static function correlateAlerts(
        array $rawAlerts,
        ?int $now = null,
        array $openPersistedIncidents = [],
        array $topology = [],
    ): array {
        $tsNow = $now ?? time();
        $clusters = IncidentCorrelator::cluster($rawAlerts, $topology);

        // Index open persisted incidents by fingerprint (ignore any resolved/archived record!)
        $openByFingerprint = [];
        $openByAlertId = [];
        foreach ($openPersistedIncidents as $key => $rec) {
            if (! is_array($rec)) {
                continue;
            }
            $st = strtolower((string) ($rec['state'] ?? self::STATE_NEW));
            if (in_array($st, self::CLOSED_STATES, true)) {
                continue; // Closed incidents NEVER bleed into new outages!
            }
            $fp = (string) ($rec['fingerprint'] ?? (is_string($key) ? $key : ''));
            if ($fp !== '') {
                $openByFingerprint[$fp] = $rec;
            }
            foreach ((array) ($rec['related_alert_ids'] ?? []) as $aid) {
                $openByAlertId[(int) $aid] = $rec;
            }
        }

        $incidents = [];
        $critCount = 0;
        $counts = [
            self::STATE_NEW => 0,
            self::STATE_ACKNOWLEDGED => 0,
            self::STATE_INVESTIGATING => 0,
            self::STATE_MITIGATED => 0,
            self::STATE_MONITORING_RECOVERY => 0,
        ];

        foreach ($clusters as $idx => $cl) {
            $alerts = $cl['raw_alerts'];
            $rawCount = count($alerts);
            $locId = (int) $cl['location_id'];
            $site = (string) $cl['site_name'];
            $category = (string) $cl['category'];
            $fingerprint = (string) $cl['fingerprint'];

            $devices = [];
            $downDevices = [];
            $alertIds = [];
            $rawMaxSev = 'warning';
            $severity = 'warning';
            $escalationReason = null;
            $firstTs = null;
            $lastTs = null;
            $firstAt = '';
            $lastAt = '';

            foreach ($alerts as $a) {
                $aid = (int) ($a['alert_id'] ?? 0);
                if ($aid > 0) {
                    $alertIds[] = $aid;
                }
                $tsStr = (string) ($a['timestamp'] ?? '');
                $ts = $tsStr !== '' ? strtotime($tsStr) : false;
                if ($ts !== false) {
                    if ($firstTs === null || $ts < $firstTs) {
                        $firstTs = $ts;
                        $firstAt = $tsStr;
                    }
                    if ($lastTs === null || $ts > $lastTs) {
                        $lastTs = $ts;
                        $lastAt = $tsStr;
                    }
                }

                $devId = (int) ($a['device_id'] ?? 0);
                $hostname = (string) ($a['hostname'] ?? '');
                $rawSev = strtolower((string) ($a['severity'] ?? 'warning'));
                $isDown = ((int) ($a['device_status'] ?? 1)) === 0;

                if ($rawSev === 'critical') {
                    $rawMaxSev = 'critical';
                    $severity = 'critical';
                } elseif ($isDown && $severity !== 'critical') {
                    $severity = 'critical';
                    $escalationReason = 'Escalated to Critical: monitored device unreachable (raw alert severity: '.$rawSev.')';
                }

                if ($devId > 0) {
                    $devices[$devId] = [
                        'device_id' => $devId,
                        'hostname' => $hostname,
                        'status' => (int) ($a['device_status'] ?? 1),
                        'type' => (string) ($a['device_type'] ?? ''),
                    ];
                    if ($isDown) {
                        $downDevices[$devId] = $hostname;
                    }
                }
            }

            $deviceCount = count($devices);
            $downCount = count($downDevices);
            $firstRule = (string) ($alerts[0]['rule_name'] ?? 'Active Alert');
            $firstDownHost = $downCount > 0 ? (string) reset($downDevices) : null;
            $rootHost = $cl['root_hostname'];

            $title = $firstDownHost !== null
                ? ($downCount > 1
                    ? ($rootHost ? "{$rootHost} + ".($downCount - 1)." downstream unreachable — {$site}" : "Multiple devices unreachable ({$downCount}) — {$site}")
                    : "{$firstDownHost} unreachable — {$site}")
                : "{$firstRule} — {$site}";

            if ($rootHost !== null && $downCount > 1) {
                $confirmedSymptom = "{$downCount} monitored devices unreachable across {$site}.";
                $probableCause = "Upstream dependency {$rootHost} is impacted; ".($downCount - 1).' downstream device(s) affected ('.implode(', ', $cl['correlation_reasons']).').';
            } elseif ($downCount > 1) {
                $confirmedSymptom = "{$downCount} monitored devices unreachable across {$site}.";
                $probableCause = "Possible common upstream switch, uplink, or power outage (earliest affected: {$firstDownHost}).";
            } elseif ($firstDownHost !== null) {
                $confirmedSymptom = "Device {$firstDownHost} is unreachable.";
                $probableCause = null;
            } else {
                $confirmedSymptom = "{$rawCount} alert(s) active on {$deviceCount} device(s): {$firstRule}.";
                $probableCause = $deviceCount > 1 && $cl['correlation_reasons'] !== []
                    ? 'Correlated across '.$deviceCount.' devices via '.implode(', ', $cl['correlation_reasons']).'.'
                    : null;
            }

            // Match ONLY an existing OPEN incident by fingerprint or overlapping active alert_id
            $persisted = $openByFingerprint[$fingerprint] ?? null;
            if ($persisted === null) {
                foreach ($alertIds as $aid) {
                    if (isset($openByAlertId[$aid])) {
                        $persisted = $openByAlertId[$aid];
                        break;
                    }
                }
            }

            $dbId = $persisted !== null && ! empty($persisted['id']) ? (int) $persisted['id'] : null;
            $state = $persisted !== null ? self::normalizeState((string) ($persisted['state'] ?? self::STATE_NEW)) : self::STATE_NEW;
            if (in_array($state, self::CLOSED_STATES, true)) {
                $state = self::STATE_NEW;
                $persisted = null;
                $dbId = null;
            }

            $owner = $persisted ? ($persisted['assigned_engineer'] ?? $persisted['owner'] ?? null) : null;
            $ackBy = $persisted ? ($persisted['acknowledged_by'] ?? null) : null;
            $ackAt = $persisted ? ($persisted['acknowledged_at'] ?? null) : null;
            $snowTicket = $persisted ? ($persisted['servicenow_ticket'] ?? null) : null;
            $reopenedCount = $persisted ? (int) ($persisted['reopened_count'] ?? 0) : 0;
            $reopenedAt = $persisted ? ($persisted['reopened_at'] ?? null) : null;
            $history = $persisted && is_array($persisted['investigation_history'] ?? null) ? $persisted['investigation_history'] : [];

            $effectiveFirstAt = ($persisted && ! empty($persisted['first_occurrence_at']))
                ? (string) $persisted['first_occurrence_at']
                : ($firstAt ?: gmdate('Y-m-d H:i:s', $tsNow));
            $effectiveLastAt = $lastAt ?: gmdate('Y-m-d H:i:s', $tsNow);
            $effectiveStartTs = strtotime($effectiveFirstAt);
            $durationMin = $effectiveStartTs !== false ? max(1, (int) floor(($tsNow - $effectiveStartTs) / 60)) : 0;

            if (isset($counts[$state])) {
                $counts[$state]++;
            }
            if ($severity === 'critical') {
                $critCount++;
            }

            $timeline = [];
            foreach (array_slice($alerts, 0, 6) as $ev) {
                $timeline[] = [
                    'time' => (string) ($ev['timestamp'] ?? ''),
                    'source' => 'LibreNMS',
                    'message' => ((string) ($ev['hostname'] ?? '')).': '.((string) ($ev['rule_name'] ?? 'Alert')),
                ];
            }
            if ($rawCount > 1 && $cl['correlation_reasons'] !== []) {
                $timeline[] = [
                    'time' => gmdate('Y-m-d H:i:s', $tsNow),
                    'source' => 'Correlator',
                    'message' => sprintf('%d raw alerts correlated (%s).', $rawCount, implode('; ', $cl['correlation_reasons'])),
                ];
            }
            foreach (array_slice($history, -5) as $h) {
                $timeline[] = [
                    'time' => (string) ($h['at'] ?? ''),
                    'source' => (string) ($h['actor'] ?? 'Operator'),
                    'message' => trim(((string) ($h['action'] ?? 'Updated')).(! empty($h['note']) ? ': '.$h['note'] : '')),
                ];
            }

            $incidentCode = $dbId !== null
                ? self::formatIncidentId($dbId)
                : 'INC-'.strtoupper(substr(md5($fingerprint.'|'.$idx), 0, 6));

            $incidents[] = [
                'id' => $dbId,
                'incident_id' => $incidentCode,
                'incident_key' => $fingerprint,
                'fingerprint' => $fingerprint,
                'location_id' => $locId,
                'site_name' => $site,
                'category' => $category,
                'category_label' => self::categoryLabel($category),
                'correlation_reasons' => $cl['correlation_reasons'],
                'title' => $title,
                'severity' => $severity,
                'raw_max_severity' => $rawMaxSev,
                'escalation_reason' => $escalationReason,
                'status' => $state,
                'allowed_transitions' => self::ALLOWED_TRANSITIONS[$state] ?? [],
                'acknowledged_by' => $ackBy,
                'acknowledged_at' => $ackAt,
                'owner' => $owner,
                'assigned_engineer' => $owner,
                'servicenow_ticket' => $snowTicket,
                'reopened_count' => $reopenedCount,
                'reopened_at' => $reopenedAt,
                'resolved_at' => null,
                'first_occurrence_at' => $effectiveFirstAt,
                'last_occurrence_at' => $effectiveLastAt,
                'started_at' => $effectiveFirstAt,
                'raw_alert_count' => $rawCount,
                'related_alert_ids' => $alertIds,
                'device_count' => $deviceCount,
                'duration_minutes' => $durationMin,
                'duration_human' => self::formatDuration($durationMin),
                'confirmed_symptom' => $confirmedSymptom,
                'probable_root_cause' => $probableCause,
                'devices' => array_values($devices),
                'timeline' => $timeline,
                'investigation_history' => $history,
                'raw_alerts' => $alerts,
            ];
        }

        usort($incidents, static fn (array $a, array $b): int => ($b['severity'] === 'critical' ? 1 : 0) <=> ($a['severity'] === 'critical' ? 1 : 0)
            ?: $b['raw_alert_count'] <=> $a['raw_alert_count']
            ?: strcmp($a['site_name'], $b['site_name']));

        return [
            'raw_alert_count' => count($rawAlerts),
            'correlated_count' => count($incidents),
            'critical_count' => $critCount,
            'new_count' => $counts[self::STATE_NEW],
            'acknowledged_count' => $counts[self::STATE_ACKNOWLEDGED],
            'investigating_count' => $counts[self::STATE_INVESTIGATING],
            'mitigated_count' => $counts[self::STATE_MITIGATED],
            'monitoring_recovery_count' => $counts[self::STATE_MONITORING_RECOVERY],
            'incidents' => $incidents,
            'recent_closed' => [],
        ];
    }

    /**
     * Transition an independent incident by its numeric DB `id` (or fingerprint fallback),
     * preserving `created_at` & `first_occurrence_at` and appending to `investigation_history`.
     */
    public function transitionIncident(
        ?int $incidentDbId,
        string $fingerprint,
        string $targetState,
        string $actor,
        ?string $assignedEngineer = null,
        ?string $servicenowTicket = null,
        ?string $note = null,
    ): bool {
        $nextState = self::normalizeState($targetState);
        $now = gmdate('Y-m-d H:i:s');
        $cleanActor = mb_substr(trim($actor) ?: 'operator', 0, 120);
        $cleanOwner = $assignedEngineer !== null && trim($assignedEngineer) !== ''
            ? mb_substr(trim($assignedEngineer), 0, 120)
            : null;
        $cleanSnow = $servicenowTicket !== null && trim($servicenowTicket) !== ''
            ? mb_substr(trim($servicenowTicket), 0, 64)
            : null;
        $cleanNote = $note !== null && trim($note) !== ''
            ? mb_substr(trim($note), 0, 1000)
            : null;

        if ($this->hasIncidentsTable()) {
            $row = null;
            if ($incidentDbId !== null && $incidentDbId > 0) {
                $row = DB::table('ops_hub_incidents')->where('id', $incidentDbId)->first();
            }
            if ($row === null && $fingerprint !== '') {
                $row = DB::table('ops_hub_incidents')
                    ->where('fingerprint', $fingerprint)
                    ->whereNotIn('state', self::CLOSED_STATES)
                    ->orderByDesc('id')
                    ->first();
            }

            if ($row === null) {
                return false;
            }

            $fromState = self::normalizeState((string) ($row->state ?? self::STATE_NEW));
            if ($fromState !== $nextState && ! in_array($nextState, self::ALLOWED_TRANSITIONS[$fromState] ?? [], true)) {
                return false;
            }

            $history = is_string($row->investigation_history_json)
                ? (json_decode($row->investigation_history_json, true) ?: [])
                : [];
            $isReopen = $fromState === self::STATE_RESOLVED && $nextState === self::STATE_INVESTIGATING;

            $actionLabel = $isReopen
                ? 'Reopened incident (resolved -> investigating)'
                : ($fromState !== $nextState
                    ? sprintf('State %s -> %s', self::stateLabel($fromState), self::stateLabel($nextState))
                    : 'Updated incident metadata');

            $history[] = [
                'at' => $now,
                'actor' => $cleanActor,
                'action' => $actionLabel,
                'from_state' => $fromState,
                'to_state' => $nextState,
                'note' => $cleanNote,
            ];

            // NEVER overwrite `created_at` or `first_occurrence_at`!
            $update = [
                'state' => $nextState,
                'investigation_history_json' => json_encode(array_slice($history, -50), JSON_UNESCAPED_SLASHES),
                'updated_at' => $now,
            ];

            if ($cleanOwner !== null) {
                $update['assigned_engineer'] = $cleanOwner;
            } elseif (in_array($nextState, [self::STATE_ACKNOWLEDGED, self::STATE_INVESTIGATING], true) && empty($row->assigned_engineer)) {
                $update['assigned_engineer'] = $cleanActor;
            }

            if ($cleanSnow !== null) {
                $update['servicenow_ticket'] = $cleanSnow;
            }

            if (in_array($nextState, [self::STATE_ACKNOWLEDGED, self::STATE_INVESTIGATING], true) && empty($row->acknowledged_by)) {
                $update['acknowledged_by'] = $cleanActor;
                $update['acknowledged_at'] = $now;
            }

            if ($nextState === self::STATE_RESOLVED) {
                $update['resolved_at'] = $now;
            } elseif ($nextState === self::STATE_ARCHIVED) {
                $update['archived_at'] = $now;
                if (empty($row->resolved_at)) {
                    $update['resolved_at'] = $now;
                }
            } elseif ($isReopen) {
                $update['reopened_count'] = ((int) ($row->reopened_count ?? 0)) + 1;
                $update['reopened_at'] = $now;
                $update['resolved_at'] = null;
            }

            DB::table('ops_hub_incidents')->where('id', (int) $row->id)->update($update);

            return true;
        }

        // JSON file fallback (when migration 000006 has not been run yet)
        return $this->transitionIncidentInJson($incidentDbId, $fingerprint, $nextState, $cleanActor, $cleanOwner, $cleanSnow, $cleanNote, $now);
    }

    /**
     * Backward-compatible shim for callers using the v0.3 signature.
     */
    public function updateIncidentState(string $incidentKey, string $state, ?string $owner = null): void
    {
        $this->transitionIncident(null, $incidentKey, $state, $owner ?: 'operator', $owner);
    }

    /** @param array<int, int>|null $allowedLocationIds @return array<int, array<string, mixed>> */
    /**
     * @param array<int, int>|null $allowedLocationIds
     * @param array<int, int>|null $allowedDeviceIds
     * @return array<int, array<string, mixed>>
     */
    public function listRecentClosedIncidents(?array $allowedLocationIds = null, int $limit = 15, ?array $allowedDeviceIds = null): array
    {
        if ($allowedLocationIds === [] || $allowedDeviceIds === []) {
            return [];
        }
        if (! $this->hasIncidentsTable()) {
            $all = $this->readJsonIncidents();
            $closed = array_values(array_filter($all, static function (array $r) use ($allowedLocationIds): bool {
                if (! in_array($r['state'] ?? '', self::CLOSED_STATES, true)) {
                    return false;
                }

                return $allowedLocationIds === null || in_array((int) ($r['location_id'] ?? 0), $allowedLocationIds, true);
            }));

            return array_slice($closed, 0, $limit);
        }

        try {
            $fetchLimit = $allowedDeviceIds !== null ? max($limit * 4, 40) : $limit;
            $q = DB::table('ops_hub_incidents')
                ->whereIn('state', self::CLOSED_STATES)
                ->orderByDesc('updated_at')
                ->limit($fetchLimit);
            if ($allowedLocationIds !== null) {
                $q->whereIn('location_id', $allowedLocationIds);
            }

            $rows = $q->get()->map(fn ($r): array => $this->hydrateRow((array) $r))->all();
            if ($allowedDeviceIds !== null) {
                $scope = new OpsHubAccessScope($allowedLocationIds, $allowedDeviceIds);
                $rows = array_values(array_filter($rows, function (array $rec) use ($scope): bool {
                    $devIds = $this->resolveDeviceIdsForAlerts((array) ($rec['related_alert_ids'] ?? []));

                    return $scope->canAccessDeviceSet($devIds, (int) ($rec['location_id'] ?? 0));
                }));
            }

            return array_slice($rows, 0, $limit);
        } catch (Throwable) {
            return [];
        }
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

    /**
     * Classify LibreNMS `alert_schedule` rows into currently active vs upcoming (next 24h) windows.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array{active:array<int, array<string, mixed>>, upcoming:array<int, array<string, mixed>>}
     */
    public static function classifyMaintenanceWindows(array $rows, ?int $nowTs = null, int $upcomingHorizonSeconds = 86400): array
    {
        $now = $nowTs ?? time();
        $horizon = $now + max(3600, $upcomingHorizonSeconds);
        $active = [];
        $upcoming = [];

        foreach ($rows as $row) {
            $startTs = ! empty($row['start']) ? strtotime((string) $row['start']) : false;
            $endTs = ! empty($row['end']) ? strtotime((string) $row['end']) : false;
            if ($startTs === false || $endTs === false || $endTs < $now) {
                continue;
            }
            if ($startTs <= $now && $endTs >= $now) {
                $active[] = $row;
            } elseif ($startTs > $now && $startTs <= $horizon) {
                $upcoming[] = $row;
            }
        }

        usort($active, static fn (array $a, array $b): int => strcmp((string) ($a['end'] ?? ''), (string) ($b['end'] ?? '')));
        usort($upcoming, static fn (array $a, array $b): int => strcmp((string) ($a['start'] ?? ''), (string) ($b['start'] ?? '')));

        return ['active' => $active, 'upcoming' => $upcoming];
    }

    /**
     * Fetch active and upcoming (next 24h) planned maintenance windows scoped to a specific site
     * via LibreNMS `alert_schedule` + `alert_schedulables` (location, site devices, or their device groups).
     *
     * @param array<int, int> $deviceIds
     * @return array{active:array<int, array<string, mixed>>, upcoming:array<int, array<string, mixed>>}
     */
    public function getMaintenanceWindowsForSite(int $locationId, array $deviceIds = []): array
    {
        $empty = ['active' => [], 'upcoming' => []];
        if ($locationId <= 0) {
            return $empty;
        }

        try {
            if (! Schema::hasTable('alert_schedule')) {
                return $empty;
            }
            $nowIso = gmdate('Y-m-d H:i:s');
            $horizonIso = gmdate('Y-m-d H:i:s', time() + 86400);

            $q = DB::table('alert_schedule as s')
                ->where('s.end', '>=', $nowIso)
                ->where('s.start', '<=', $horizonIso);

            if (Schema::hasTable('alert_schedulables')) {
                $groupIds = [];
                if ($deviceIds !== [] && Schema::hasTable('device_group_device')) {
                    $groupIds = DB::table('device_group_device')
                        ->whereIn('device_id', $deviceIds)
                        ->pluck('device_group_id')
                        ->map(static fn ($id): int => (int) $id)
                        ->unique()
                        ->values()
                        ->all();
                }

                $q->join('alert_schedulables as sc', 'sc.schedule_id', '=', 's.schedule_id')
                    ->where(static function ($w) use ($locationId, $deviceIds, $groupIds): void {
                        $w->where(static function ($lw) use ($locationId): void {
                            $lw->where('sc.alert_schedulable_type', 'location')
                                ->where('sc.alert_schedulable_id', $locationId);
                        });
                        if ($deviceIds !== []) {
                            $w->orWhere(static function ($dw) use ($deviceIds): void {
                                $dw->where('sc.alert_schedulable_type', 'device')
                                    ->whereIn('sc.alert_schedulable_id', $deviceIds);
                            });
                        }
                        if ($groupIds !== []) {
                            $w->orWhere(static function ($gw) use ($groupIds): void {
                                $gw->where('sc.alert_schedulable_type', 'device_group')
                                    ->whereIn('sc.alert_schedulable_id', $groupIds);
                            });
                        }
                    })
                    ->distinct();
            }

            $rows = $q->orderBy('s.start')
                ->limit(15)
                ->get(['s.schedule_id', 's.title', 's.notes', 's.start', 's.end'])
                ->map(static fn ($r): array => (array) $r)
                ->all();

            return self::classifyMaintenanceWindows($rows);
        } catch (Throwable) {
            return $empty;
        }
    }

    /** @param array<int, int>|null $allowedLocationIds @return array<int, array<string, mixed>> */
    public function listHandoverNotes(bool $onlyOpen = true, ?array $allowedLocationIds = null): array
    {
        if ($allowedLocationIds === []) {
            return [];
        }

        if ($this->hasHandoverTable()) {
            try {
                $q = DB::table('ops_hub_shift_handover')->orderByDesc('created_at')->limit(50);
                if ($onlyOpen) {
                    $q->where('status', 'open');
                }
                if ($allowedLocationIds !== null) {
                    $q->where(static function ($w) use ($allowedLocationIds): void {
                        $w->whereNull('location_id')->orWhereIn('location_id', $allowedLocationIds);
                    });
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

        return array_values(array_filter($all, static function ($n) use ($onlyOpen, $allowedLocationIds): bool {
            if (! is_array($n) || ($onlyOpen && ($n['status'] ?? 'open') !== 'open')) {
                return false;
            }
            if ($allowedLocationIds !== null && ! empty($n['location_id'])) {
                return in_array((int) $n['location_id'], $allowedLocationIds, true);
            }

            return true;
        }));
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
            sprintf(
                '- **Total correlated incidents:** %d (from %d raw alerts; %d new, %d ack, %d investigating, %d mitigated, %d monitoring)',
                (int) ($incidentsData['correlated_count'] ?? 0),
                (int) ($incidentsData['raw_alert_count'] ?? 0),
                (int) ($incidentsData['new_count'] ?? 0),
                (int) ($incidentsData['acknowledged_count'] ?? 0),
                (int) ($incidentsData['investigating_count'] ?? 0),
                (int) ($incidentsData['mitigated_count'] ?? 0),
                (int) ($incidentsData['monitoring_recovery_count'] ?? 0),
            ),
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
                $snow = ! empty($inc['servicenow_ticket']) ? ' · Ticket '.$inc['servicenow_ticket'] : '';
                $owner = ! empty($inc['assigned_engineer']) ? ' · Owner '.$inc['assigned_engineer'] : '';
                $lines[] = sprintf(
                    '- **[%s | %s] %s** (%s%s%s, %d alerts, %s) — %s',
                    strtoupper((string) ($inc['severity'] ?? 'warn')),
                    strtoupper(self::stateLabel((string) ($inc['status'] ?? 'new'))),
                    (string) ($inc['title'] ?? ''),
                    (string) ($inc['incident_id'] ?? ''),
                    $owner,
                    $snow,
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

    public static function formatIncidentId(int $id): string
    {
        return 'INC-'.str_pad((string) $id, 6, '0', STR_PAD_LEFT);
    }

    public static function normalizeState(string $state): string
    {
        $s = strtolower(trim($state));

        return in_array($s, self::VALID_STATES, true) ? $s : self::STATE_NEW;
    }

    public static function stateLabel(string $state): string
    {
        return match ($state) {
            self::STATE_NEW => 'New',
            self::STATE_ACKNOWLEDGED => 'Acknowledged',
            self::STATE_INVESTIGATING => 'Investigating',
            self::STATE_MITIGATED => 'Mitigated',
            self::STATE_MONITORING_RECOVERY => 'Monitoring recovery',
            self::STATE_RESOLVED => 'Resolved',
            self::STATE_ARCHIVED => 'Archived',
            default => ucfirst($state),
        };
    }

    public static function categoryLabel(string $cat): string
    {
        return match ($cat) {
            'availability' => 'Availability',
            'optical_physical' => 'Optical / Physical',
            'power_hardware' => 'Power / Hardware',
            'security_nac' => 'Security / NAC',
            'routing_wan' => 'Routing / WAN',
            'performance' => 'Performance',
            default => 'General',
        };
    }

    /**
     * Load device_relationships + LLDP/CDP links for active alerted devices (2 fast queries).
     *
     * @param array<int, int> $deviceIds
     * @return array{parents_by_child:array<int, array<int, int>>, lldp_neighbors:array<int, array<int, int>>}
     */
    private function loadTopologyForDevices(array $deviceIds): array
    {
        if ($deviceIds === []) {
            return ['parents_by_child' => [], 'lldp_neighbors' => []];
        }

        $parentsByChild = [];
        try {
            if (Schema::hasTable('device_relationships')) {
                $rows = DB::table('device_relationships')
                    ->whereIn('child_device_id', $deviceIds)
                    ->orWhereIn('parent_device_id', $deviceIds)
                    ->get(['parent_device_id', 'child_device_id']);
                foreach ($rows as $r) {
                    $p = (int) $r->parent_device_id;
                    $c = (int) $r->child_device_id;
                    if ($p > 0 && $c > 0 && $p !== $c) {
                        $parentsByChild[$c][] = $p;
                    }
                }
            }
        } catch (Throwable) {
            // Non-fatal
        }

        $lldpNeighbors = [];
        try {
            if (Schema::hasTable('links')) {
                $rows = DB::table('links')
                    ->whereIn('local_device_id', $deviceIds)
                    ->where('active', 1)
                    ->where('remote_device_id', '>', 0)
                    ->get(['local_device_id', 'remote_device_id']);
                foreach ($rows as $r) {
                    $a = (int) $r->local_device_id;
                    $b = (int) $r->remote_device_id;
                    if ($a > 0 && $b > 0 && $a !== $b) {
                        $lldpNeighbors[$a][] = $b;
                        $lldpNeighbors[$b][] = $a;
                    }
                }
            }
        } catch (Throwable) {
            // Non-fatal
        }

        return ['parents_by_child' => $parentsByChild, 'lldp_neighbors' => $lldpNeighbors];
    }

    /**
     * Upsert active correlated clusters into `ops_hub_incidents` without overwriting `created_at`
     * or `first_occurrence_at`, and assigning independent auto-increment `INC-xxxxxx` IDs.
     *
     * @param array<int, array<string, mixed>> $incidents
     * @return array<int, array<string, mixed>>
     */
    private function syncActiveIncidents(array $incidents): array
    {
        if ($incidents === []) {
            return [];
        }

        $now = gmdate('Y-m-d H:i:s');

        if ($this->hasIncidentsTable()) {
            foreach ($incidents as &$inc) {
                try {
                    if ($inc['id'] !== null) {
                        // Update ONLY mutable metadata — NEVER overwrite `created_at` or `first_occurrence_at`!
                        DB::table('ops_hub_incidents')->where('id', (int) $inc['id'])->update([
                            'title' => mb_substr((string) $inc['title'], 0, 255),
                            'severity' => (string) $inc['severity'],
                            'escalation_reason' => $inc['escalation_reason'] ? mb_substr((string) $inc['escalation_reason'], 0, 255) : null,
                            'last_occurrence_at' => (string) $inc['last_occurrence_at'],
                            'related_alert_ids_json' => json_encode($inc['related_alert_ids'] ?? [], JSON_UNESCAPED_SLASHES),
                            'updated_at' => $now,
                        ]);
                    } else {
                        $newId = (int) DB::table('ops_hub_incidents')->insertGetId([
                            'fingerprint' => mb_substr((string) $inc['fingerprint'], 0, 128),
                            'location_id' => (int) $inc['location_id'],
                            'site_name' => mb_substr((string) $inc['site_name'], 0, 180),
                            'category' => mb_substr((string) $inc['category'], 0, 32),
                            'title' => mb_substr((string) $inc['title'], 0, 255),
                            'severity' => (string) $inc['severity'],
                            'escalation_reason' => $inc['escalation_reason'] ? mb_substr((string) $inc['escalation_reason'], 0, 255) : null,
                            'state' => self::STATE_NEW,
                            'first_occurrence_at' => (string) $inc['first_occurrence_at'],
                            'last_occurrence_at' => (string) $inc['last_occurrence_at'],
                            'related_alert_ids_json' => json_encode($inc['related_alert_ids'] ?? [], JSON_UNESCAPED_SLASHES),
                            'investigation_history_json' => json_encode([[
                                'at' => $now,
                                'actor' => 'Ops Hub',
                                'action' => 'Incident opened',
                                'from_state' => null,
                                'to_state' => self::STATE_NEW,
                                'note' => null,
                            ]], JSON_UNESCAPED_SLASHES),
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                        $inc['id'] = $newId;
                        $inc['incident_id'] = self::formatIncidentId($newId);
                    }
                } catch (Throwable) {
                    // Non-fatal
                }
            }
            unset($inc);

            return $incidents;
        }

        // JSON file fallback
        $all = $this->readJsonIncidents();
        $maxId = 0;
        foreach ($all as $r) {
            $maxId = max($maxId, (int) ($r['id'] ?? 0));
        }

        foreach ($incidents as &$inc) {
            if ($inc['id'] !== null) {
                foreach ($all as &$r) {
                    if ((int) ($r['id'] ?? 0) === (int) $inc['id']) {
                        $r['title'] = $inc['title'];
                        $r['severity'] = $inc['severity'];
                        $r['last_occurrence_at'] = $inc['last_occurrence_at'];
                        $r['related_alert_ids'] = $inc['related_alert_ids'];
                        $r['updated_at'] = $now;
                        break;
                    }
                }
                unset($r);
            } else {
                $maxId++;
                $inc['id'] = $maxId;
                $inc['incident_id'] = self::formatIncidentId($maxId);
                $all[] = [
                    'id' => $maxId,
                    'fingerprint' => $inc['fingerprint'],
                    'location_id' => $inc['location_id'],
                    'site_name' => $inc['site_name'],
                    'category' => $inc['category'],
                    'title' => $inc['title'],
                    'severity' => $inc['severity'],
                    'state' => self::STATE_NEW,
                    'first_occurrence_at' => $inc['first_occurrence_at'],
                    'last_occurrence_at' => $inc['last_occurrence_at'],
                    'acknowledged_by' => null,
                    'acknowledged_at' => null,
                    'assigned_engineer' => null,
                    'servicenow_ticket' => null,
                    'related_alert_ids' => $inc['related_alert_ids'],
                    'investigation_history' => [['at' => $now, 'actor' => 'Ops Hub', 'action' => 'Incident opened', 'from_state' => null, 'to_state' => self::STATE_NEW, 'note' => null]],
                    'resolved_at' => null,
                    'archived_at' => null,
                    'reopened_count' => 0,
                    'reopened_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }
        unset($inc);
        $this->writeJsonIncidents(array_slice($all, -200));

        return $incidents;
    }

    /** @param array<int, int>|null $allowedLocationIds @return array<int, array<string, mixed>> */
    private function loadOpenIncidents(?array $allowedLocationIds): array
    {
        if ($this->hasIncidentsTable()) {
            try {
                $q = DB::table('ops_hub_incidents')->whereNotIn('state', self::CLOSED_STATES);
                if ($allowedLocationIds !== null) {
                    $q->whereIn('location_id', $allowedLocationIds);
                }

                return $q->get()->map(fn ($r): array => $this->hydrateRow((array) $r))->all();
            } catch (Throwable) {
                return [];
            }
        }

        return array_values(array_filter(
            $this->readJsonIncidents(),
            static fn (array $r): bool => ! in_array($r['state'] ?? '', self::CLOSED_STATES, true)
        ));
    }

    /** @param array<string, mixed> $r @return array<string, mixed> */
    private function hydrateRow(array $r): array
    {
        $id = (int) ($r['id'] ?? 0);
        $alerts = isset($r['related_alert_ids_json']) && is_string($r['related_alert_ids_json'])
            ? (json_decode($r['related_alert_ids_json'], true) ?: [])
            : ((array) ($r['related_alert_ids'] ?? []));
        $hist = isset($r['investigation_history_json']) && is_string($r['investigation_history_json'])
            ? (json_decode($r['investigation_history_json'], true) ?: [])
            : ((array) ($r['investigation_history'] ?? []));

        return [
            'id' => $id,
            'incident_id' => self::formatIncidentId($id),
            'fingerprint' => (string) ($r['fingerprint'] ?? ''),
            'location_id' => (int) ($r['location_id'] ?? 0),
            'site_name' => (string) ($r['site_name'] ?? ''),
            'category' => (string) ($r['category'] ?? 'other'),
            'title' => (string) ($r['title'] ?? ''),
            'severity' => (string) ($r['severity'] ?? 'warning'),
            'state' => self::normalizeState((string) ($r['state'] ?? self::STATE_NEW)),
            'first_occurrence_at' => $r['first_occurrence_at'] ?? null,
            'last_occurrence_at' => $r['last_occurrence_at'] ?? null,
            'acknowledged_by' => $r['acknowledged_by'] ?? null,
            'acknowledged_at' => $r['acknowledged_at'] ?? null,
            'assigned_engineer' => $r['assigned_engineer'] ?? null,
            'servicenow_ticket' => $r['servicenow_ticket'] ?? null,
            'related_alert_ids' => $alerts,
            'investigation_history' => $hist,
            'resolved_at' => $r['resolved_at'] ?? null,
            'archived_at' => $r['archived_at'] ?? null,
            'reopened_count' => (int) ($r['reopened_count'] ?? 0),
            'reopened_at' => $r['reopened_at'] ?? null,
        ];
    }

    private function transitionIncidentInJson(
        ?int $incidentDbId,
        string $fingerprint,
        string $nextState,
        string $actor,
        ?string $owner,
        ?string $snowTicket,
        ?string $note,
        string $now,
    ): bool {
        $all = $this->readJsonIncidents();
        foreach ($all as &$r) {
            $matchId = $incidentDbId !== null && (int) ($r['id'] ?? 0) === $incidentDbId;
            $matchFp = $incidentDbId === null && ($r['fingerprint'] ?? '') === $fingerprint && ! in_array($r['state'] ?? '', self::CLOSED_STATES, true);
            if (! $matchId && ! $matchFp) {
                continue;
            }
            $from = self::normalizeState((string) ($r['state'] ?? self::STATE_NEW));
            if ($from !== $nextState && ! in_array($nextState, self::ALLOWED_TRANSITIONS[$from] ?? [], true)) {
                return false;
            }
            $isReopen = $from === self::STATE_RESOLVED && $nextState === self::STATE_INVESTIGATING;
            $r['state'] = $nextState;
            $r['updated_at'] = $now;
            if ($owner !== null) {
                $r['assigned_engineer'] = $owner;
            } elseif (in_array($nextState, [self::STATE_ACKNOWLEDGED, self::STATE_INVESTIGATING], true) && empty($r['assigned_engineer'])) {
                $r['assigned_engineer'] = $actor;
            }
            if ($snowTicket !== null) {
                $r['servicenow_ticket'] = $snowTicket;
            }
            if (in_array($nextState, [self::STATE_ACKNOWLEDGED, self::STATE_INVESTIGATING], true) && empty($r['acknowledged_by'])) {
                $r['acknowledged_by'] = $actor;
                $r['acknowledged_at'] = $now;
            }
            if ($nextState === self::STATE_RESOLVED) {
                $r['resolved_at'] = $now;
            } elseif ($nextState === self::STATE_ARCHIVED) {
                $r['archived_at'] = $now;
            } elseif ($isReopen) {
                $r['reopened_count'] = ((int) ($r['reopened_count'] ?? 0)) + 1;
                $r['reopened_at'] = $now;
                $r['resolved_at'] = null;
            }
            $r['investigation_history'][] = [
                'at' => $now,
                'actor' => $actor,
                'action' => $isReopen ? 'Reopened incident' : sprintf('State %s -> %s', self::stateLabel($from), self::stateLabel($nextState)),
                'from_state' => $from,
                'to_state' => $nextState,
                'note' => $note,
            ];
            $this->writeJsonIncidents($all);

            return true;
        }

        return false;
    }

    /** @return array<int, array<string, mixed>> */
    private function readJsonIncidents(): array
    {
        $path = (new SnapshotStore())->storageDirectory().'/incidents.json';
        if (! is_file($path)) {
            return [];
        }
        $decoded = json_decode((string) @file_get_contents($path), true);

        return is_array($decoded) ? $decoded : [];
    }

    /** @param array<int, array<string, mixed>> $rows */
    private function writeJsonIncidents(array $rows): void
    {
        $path = (new SnapshotStore())->storageDirectory().'/incidents.json';
        file_put_contents($path, json_encode(array_values($rows), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '[]');
    }

    /** @return array<string, mixed> */
    private function emptyCorrelatedResult(): array
    {
        return [
            'raw_alert_count' => 0,
            'correlated_count' => 0,
            'critical_count' => 0,
            'new_count' => 0,
            'acknowledged_count' => 0,
            'investigating_count' => 0,
            'mitigated_count' => 0,
            'monitoring_recovery_count' => 0,
            'incidents' => [],
            'recent_closed' => [],
        ];
    }

    private function hasHandoverTable(): bool
    {
        try {
            return class_exists(Schema::class) && Schema::hasTable('ops_hub_shift_handover');
        } catch (Throwable) {
            return false;
        }
    }

    private function hasIncidentsTable(): bool
    {
        try {
            return class_exists(Schema::class) && Schema::hasTable('ops_hub_incidents');
        } catch (Throwable) {
            return false;
        }
    }
}

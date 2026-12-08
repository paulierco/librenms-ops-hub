<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * 6. AI Integration Bridge — Delegates to `librenms-ai` (Zero Duplicate AI Engine).
 *
 * Architecture:
 *   Ops Hub (Incident / Site Context)
 *     -> LibreNMS AI (`LibreNMS\Plugins\Ai\Services\AiAgentService`)
 *     -> MCP Gateway & Plugin Bridges (LibreNMS / Nautobot / Graylog / Akvorado / Oxidized / MTR)
 *     -> Evidence Collection & LLM Analysis (strictly read-only by default)
 *     -> Ops Hub Structured 9-Section Investigation Report
 *     -> Engineer Review Gate -> Optional Approved Execution via Semaphore
 */
final class AiInvestigationBridgeService
{
    public const TABLE = 'ops_hub_ai_investigations';

    public const REVIEW_PENDING = 'pending_review';
    public const REVIEW_APPROVED = 'approved_for_remediation';
    public const REVIEW_NO_ACTION = 'reviewed_no_action';
    public const REVIEW_DISMISSED = 'dismissed';

    public const VALID_REVIEW_STATUSES = [
        self::REVIEW_PENDING,
        self::REVIEW_APPROVED,
        self::REVIEW_NO_ACTION,
        self::REVIEW_DISMISSED,
    ];

    /** Config-mutating CLI patterns stripped from read-only diagnostic commands. */
    private const WRITE_COMMAND_PATTERNS = [
        '/\bconf(?:igure)?\s+t(?:erminal)?\b/i',
        '/\bwrite\s+(?:mem(?:ory)?|erase)\b/i',
        '/\breload\b/i',
        '/\breboot\b/i',
        '/\b(?:no\s+)?shutdown\b/i',
        '/\bdelete\s+/i',
        '/\berase\s+/i',
        '/\bcommit\b/i',
        '/\bcopy\s+running/i',
        '/\bset\s+(?:interfaces|vlans|system|protocols)\b/i',
        '/\bansible-playbook\b/i',
    ];

    /**
     * Run a strictly read-only structured AI investigation via `librenms-ai` for an incident or site.
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function runInvestigation(mixed $user, array $context): array
    {
        $actor = (string) ($user?->username ?? $user?->realname ?? 'operator');
        $incidentDbId = isset($context['incident_db_id']) && (int) $context['incident_db_id'] > 0
            ? (int) $context['incident_db_id'] : null;
        $incidentKey = trim((string) ($context['incident_key'] ?? ''));
        $locationId = (int) ($context['location_id'] ?? 0);
        $siteName = trim((string) ($context['site_name'] ?? 'Site'));
        $scopeTitle = trim((string) ($context['title'] ?? ($siteName !== '' ? $siteName.' Investigation' : 'Network Investigation')));

        // 1. Assemble rich deterministic Ops Hub context & real previous similar incidents
        $similarIncidents = $this->findPreviousSimilarIncidents(
            $locationId,
            (string) ($context['category'] ?? ''),
            (array) ($context['device_ids'] ?? []),
            $incidentDbId
        );
        $context['previous_similar_incidents'] = $similarIncidents;
        $semaphoreUrl = $this->resolveSemaphoreUrl($locationId, (array) ($context['device_ids'] ?? []));

        // 2. Build read-only structured prompt for `librenms-ai`
        $prompt = self::buildReadOnlyPrompt($context);
        $pageContext = [
            'source' => 'ops-hub',
            'read_only_enforced' => true,
            'location_id' => $locationId,
            'site_name' => $siteName,
            'incident_key' => $incidentKey,
            'device_id' => ! empty($context['device_ids'][0]) ? (int) $context['device_ids'][0] : null,
        ];

        // 3. Delegate directly to `librenms-ai` (never build a separate LLM engine in Ops Hub)
        $aiClass = 'LibreNMS\\Plugins\\Ai\\Services\\AiAgentService';
        $engine = 'librenms-ai';
        $status = 'completed';
        $rawReply = '';
        $toolsUsed = [];
        $errorMessage = null;

        if (! class_exists($aiClass)) {
            $engine = 'librenms-ai-unavailable';
            $status = 'unavailable';
            $errorMessage = 'The `librenms-ai` plugin is not installed or enabled. Ops Hub delegates AI investigations to `librenms-ai` rather than duplicating an LLM engine.';
        } else {
            try {
                /** @var object $agent */
                $agent = $aiClass::fromSettingsForQuery(
                    user: $user,
                    question: $prompt,
                    pageContext: $pageContext,
                    modelProfileId: 'auto',
                    userPrefs: ['response_style' => 'structured', 'read_only' => true],
                    personaId: null,
                    investigationMode: 'investigate',
                );
                $res = $agent->ask($prompt, [], $pageContext);
                $rawReply = trim((string) ($res['reply'] ?? ''));
                $toolsUsed = is_array($res['tools_used'] ?? null) ? $res['tools_used'] : [];
                if ($rawReply === '') {
                    $status = 'failed';
                    $errorMessage = 'librenms-ai returned an empty response.';
                }
            } catch (Throwable $e) {
                $status = 'failed';
                $errorMessage = mb_substr($e->getMessage(), 0, 260);
            }
        }

        // 4. Parse & validate all 9 mandatory structured sections (merging deterministic facts & history)
        $report = self::parseStructuredInvestigation($rawReply, $context, $toolsUsed, $errorMessage);

        // 5. Persist auditable investigation record for Engineer Review
        $persisted = $this->persistInvestigation([
            'incident_db_id' => $incidentDbId,
            'incident_key' => $incidentKey,
            'location_id' => $locationId,
            'site_name' => $siteName,
            'scope_title' => $scopeTitle,
            'execution_mode' => 'read_only',
            'engine' => $engine,
            'status' => $status,
            'confidence_level' => (string) ($report['confidence']['level'] ?? 'medium'),
            'confidence_pct' => (int) ($report['confidence']['pct'] ?? 50),
            'report' => $report,
            'tools_used' => self::summarizeToolsUsed($toolsUsed),
            'raw_reply' => $rawReply,
            'requested_by' => $actor,
            'semaphore_url' => $semaphoreUrl,
        ]);

        // Append audit note to the incident timeline if linked to a persisted incident
        if ($incidentDbId !== null) {
            $this->appendIncidentAuditEntry(
                $incidentDbId,
                $actor,
                "Read-only AI investigation {$persisted['investigation_ref']} ({$engine}) completed — Confidence: ".ucfirst((string) $persisted['confidence_level'])." ({$persisted['confidence_pct']}%). Pending engineer review."
            );
        }

        return $persisted;
    }

    /**
     * Load latest persisted AI investigations keyed by `incident_key` and `incident_db_id`.
     *
     * @param array<int, string> $incidentKeys
     * @param array<int, int> $incidentIds
     * @return array<string, array<string, mixed>>
     */
    public function getLatestForIncidents(array $incidentKeys, array $incidentIds = []): array
    {
        if (($incidentKeys === [] && $incidentIds === []) || ! Schema::hasTable(self::TABLE)) {
            return [];
        }

        try {
            $q = DB::table(self::TABLE)
                ->where(function ($w) use ($incidentKeys, $incidentIds): void {
                    if ($incidentKeys !== []) {
                        $w->orWhereIn('incident_key', $incidentKeys);
                    }
                    if ($incidentIds !== []) {
                        $w->orWhereIn('incident_db_id', $incidentIds);
                    }
                })
                ->orderByDesc('id')
                ->limit(150);

            $map = [];
            foreach ($q->get() as $row) {
                $rec = self::hydrateRow((array) $row);
                $k = (string) ($rec['incident_key'] ?? '');
                $id = (int) ($rec['incident_db_id'] ?? 0);
                if ($k !== '' && ! isset($map[$k])) {
                    $map[$k] = $rec;
                }
                if ($id > 0 && ! isset($map['id:'.$id])) {
                    $map['id:'.$id] = $rec;
                }
            }

            return $map;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Load recent AI investigations for a specific site (Site 360°).
     *
     * @return array<int, array<string, mixed>>
     */
    public function getLatestForSite(int $locationId, int $limit = 3): array
    {
        if ($locationId <= 0 || ! Schema::hasTable(self::TABLE)) {
            return [];
        }

        try {
            return DB::table(self::TABLE)
                ->where('location_id', $locationId)
                ->orderByDesc('id')
                ->limit($limit)
                ->get()
                ->map(static fn ($r): array => self::hydrateRow((array) $r))
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Fetch a single investigation by DB ID (for RBAC & review).
     *
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array
    {
        if ($id <= 0 || ! Schema::hasTable(self::TABLE)) {
            return null;
        }
        try {
            $row = DB::table(self::TABLE)->where('id', $id)->first();

            return $row !== null ? self::hydrateRow((array) $row) : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Record an engineer's review decision on a read-only AI investigation.
     */
    public function recordEngineerReview(int $investigationId, string $reviewStatus, string $reviewer, string $notes = ''): bool
    {
        if (! in_array($reviewStatus, self::VALID_REVIEW_STATUSES, true) || ! Schema::hasTable(self::TABLE)) {
            return false;
        }

        try {
            $existing = DB::table(self::TABLE)->where('id', $investigationId)->first();
            if ($existing === null) {
                return false;
            }
            $now = gmdate('Y-m-d H:i:s');
            DB::table(self::TABLE)->where('id', $investigationId)->update([
                'review_status' => $reviewStatus,
                'reviewed_by' => mb_substr(trim($reviewer), 0, 120),
                'review_notes' => $notes !== '' ? mb_substr(trim($notes), 0, 1000) : null,
                'reviewed_at' => $now,
                'updated_at' => $now,
            ]);

            if (! empty($existing->incident_db_id)) {
                $label = self::reviewStatusLabel($reviewStatus);
                $this->appendIncidentAuditEntry(
                    (int) $existing->incident_db_id,
                    $reviewer,
                    "Engineer review on {$existing->investigation_ref}: {$label}".($notes !== '' ? ' — '.$notes : '')
                );
            }

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Build the strict read-only structured investigation prompt sent to `librenms-ai`.
     *
     * @param array<string, mixed> $context
     */
    public static function buildReadOnlyPrompt(array $context): string
    {
        $site = trim((string) ($context['site_name'] ?? 'Unknown site'));
        $title = trim((string) ($context['title'] ?? 'Network incident'));
        $symptom = trim((string) ($context['confirmed_symptom'] ?? ''));
        $devices = array_slice((array) ($context['device_hostnames'] ?? []), 0, 15);
        $changes = array_slice((array) ($context['recent_changes'] ?? []), 0, 8);
        $similar = array_slice((array) ($context['previous_similar_incidents'] ?? []), 0, 5);

        $lines = [
            'STRICT READ-ONLY ENTERPRISE INCIDENT INVESTIGATION (initiated by LibreNMS Ops Hub).',
            'GOVERNANCE POLICY: Read-only telemetry & diagnostic tools ONLY. Do NOT execute or attempt any configuration-changing or write action. Any configuration change must be explicitly approved by an engineer and executed through Semaphore with auditing.',
            '',
            "Target Site: {$site}",
            "Incident / Scope: {$title}",
        ];
        if ($symptom !== '') {
            $lines[] = "Confirmed Symptom: {$symptom}";
        }
        if ($devices !== []) {
            $lines[] = 'Affected Devices: '.implode(', ', $devices);
        }
        if ($changes !== []) {
            $lines[] = 'Correlated Recent Changes (Semaphore / Oxidized / Graylog / Syslog):';
            foreach ($changes as $ch) {
                $lines[] = ' - ['.((string) ($ch['time'] ?? '')).'] '.((string) ($ch['source'] ?? 'Change')).': '.((string) ($ch['title'] ?? '')).' — '.((string) ($ch['detail'] ?? ''));
            }
        }
        if ($similar !== []) {
            $lines[] = 'Historical Similar Incidents in Ops Hub:';
            foreach ($similar as $sim) {
                $lines[] = ' - '.((string) ($sim['incident_id'] ?? '')).' ('.((string) ($sim['occurred_at'] ?? '')).'): '.((string) ($sim['title'] ?? '')).' — '.((string) ($sim['resolution'] ?? 'Recorded'));
            }
        }

        $lines[] = '';
        $lines[] = 'Use available read-only LibreNMS / MCP Gateway / Nautobot / Graylog / Akvorado / Oxidized / MTR tools to gather evidence, then respond with a single valid JSON object inside a ```json fenced block using EXACTLY these 9 keys:';
        $lines[] = '{';
        $lines[] = '  "confirmed_facts": ["Verifiable facts directly observed in telemetry"],';
        $lines[] = '  "possible_root_causes": [{"cause": "...", "likelihood": "high|medium|low", "explanation": "..."}],';
        $lines[] = '  "supporting_evidence": [{"source": "LibreNMS|Nautobot|Graylog|Oxidized|Akvorado|MTR|Semaphore", "detail": "..."}],';
        $lines[] = '  "contradictory_evidence": ["Evidence that weakens or rules out alternative hypotheses"],';
        $lines[] = '  "missing_information": ["Telemetry or checks still needed to confirm root cause"],';
        $lines[] = '  "recommended_diagnostic_commands": ["Strictly READ-ONLY show/diagnostic CLI commands only"],';
        $lines[] = '  "suggested_resolution": ["Step-by-step engineer-reviewed remediation (note Semaphore approval for config changes)"],';
        $lines[] = '  "confidence": {"level": "high|medium|low", "pct": 75, "rationale": "Why this confidence level applies"},';
        $lines[] = '  "previous_similar_incidents": [{"incident_id": "INC-...", "title": "...", "similarity": "..."}]';
        $lines[] = '}';

        return implode("\n", $lines);
    }

    /**
     * Parse and normalize `librenms-ai` output into the strict 9-section Ops Hub contract (unit-testable).
     *
     * @param array<string, mixed> $context
     * @param array<int, array<string, mixed>> $toolsUsed
     * @return array<string, mixed>
     */
    public static function parseStructuredInvestigation(
        string $rawReply,
        array $context,
        array $toolsUsed = [],
        ?string $errorMessage = null,
    ): array {
        $parsed = self::extractJsonObject($rawReply);

        // Deterministic baseline facts from Ops Hub so Confirmed Facts are never empty
        $defaultFacts = [];
        if (! empty($context['confirmed_symptom'])) {
            $defaultFacts[] = (string) $context['confirmed_symptom'];
        }
        if (! empty($context['site_name'])) {
            $devCnt = count((array) ($context['device_hostnames'] ?? []));
            if ($devCnt > 0) {
                $defaultFacts[] = "Site {$context['site_name']} has {$devCnt} affected device(s): ".implode(', ', array_slice((array) $context['device_hostnames'], 0, 6));
            }
        }

        $confirmedFacts = self::normalizeStringList($parsed['confirmed_facts'] ?? []);
        if ($confirmedFacts === []) {
            $confirmedFacts = $defaultFacts !== [] ? $defaultFacts : ['Investigation scoped from Ops Hub telemetry.'];
        }

        $rootCauses = [];
        foreach ((array) ($parsed['possible_root_causes'] ?? []) as $rc) {
            if (is_string($rc) && trim($rc) !== '') {
                $rootCauses[] = ['cause' => trim($rc), 'likelihood' => 'medium', 'explanation' => ''];
            } elseif (is_array($rc) && ! empty($rc['cause'])) {
                $lk = strtolower((string) ($rc['likelihood'] ?? 'medium'));
                $rootCauses[] = [
                    'cause' => trim((string) $rc['cause']),
                    'likelihood' => in_array($lk, ['high', 'medium', 'low'], true) ? $lk : 'medium',
                    'explanation' => trim((string) ($rc['explanation'] ?? $rc['detail'] ?? '')),
                ];
            }
        }
        if ($rootCauses === [] && $rawReply !== '' && $parsed === null) {
            $rootCauses[] = [
                'cause' => 'See unstructured AI narrative below',
                'likelihood' => 'low',
                'explanation' => mb_substr(trim(strip_tags($rawReply)), 0, 320),
            ];
        }

        $supporting = [];
        foreach ((array) ($parsed['supporting_evidence'] ?? []) as $ev) {
            if (is_string($ev) && trim($ev) !== '') {
                $supporting[] = ['source' => 'LibreNMS AI', 'detail' => trim($ev)];
            } elseif (is_array($ev) && (! empty($ev['detail']) || ! empty($ev['evidence']))) {
                $supporting[] = [
                    'source' => trim((string) ($ev['source'] ?? 'Telemetry')),
                    'detail' => trim((string) ($ev['detail'] ?? $ev['evidence'] ?? '')),
                ];
            }
        }
        if ($supporting === [] && ! empty($context['recent_changes'])) {
            foreach (array_slice((array) $context['recent_changes'], 0, 3) as $ch) {
                $supporting[] = [
                    'source' => (string) ($ch['source'] ?? 'Change Intelligence'),
                    'detail' => trim(((string) ($ch['title'] ?? '')).' — '.((string) ($ch['detail'] ?? ''))),
                ];
            }
        }

        $contradictory = self::normalizeStringList($parsed['contradictory_evidence'] ?? []);
        $missing = self::normalizeStringList($parsed['missing_information'] ?? []);
        if ($errorMessage !== null) {
            array_unshift($missing, $errorMessage);
        }

        // Enforce strictly read-only diagnostic commands (strip any write/mutating CLI command!)
        $rawCmds = self::normalizeStringList($parsed['recommended_diagnostic_commands'] ?? []);
        $safeCmds = self::sanitizeReadOnlyCommands($rawCmds);

        $resolution = self::normalizeStringList($parsed['suggested_resolution'] ?? []);

        // Confidence level + clamped percentage
        $confRaw = is_array($parsed['confidence'] ?? null) ? $parsed['confidence'] : [];
        $confLevel = strtolower(trim((string) ($confRaw['level'] ?? ($errorMessage !== null ? 'low' : 'medium'))));
        if (! in_array($confLevel, ['high', 'medium', 'low'], true)) {
            $confLevel = 'medium';
        }
        $defaultPct = match ($confLevel) {
            'high' => 82,
            'low' => 30,
            default => 58,
        };
        $confPct = isset($confRaw['pct']) && is_numeric($confRaw['pct'])
            ? max(5, min(98, (int) round((float) $confRaw['pct'])))
            : $defaultPct;
        $confRationale = trim((string) ($confRaw['rationale'] ?? (
            $errorMessage !== null
                ? 'Deterministic Ops Hub context only (librenms-ai LLM analysis did not complete).'
                : 'Based on '.count($supporting).' supporting evidence item(s) and '.count($toolsUsed).' read-only tool call(s).'
        )));

        // Merge real historical similar incidents from Ops Hub + any AI-identified parallels
        $similar = [];
        $seenSim = [];
        foreach ((array) ($context['previous_similar_incidents'] ?? []) as $hs) {
            $iid = (string) ($hs['incident_id'] ?? '');
            if ($iid !== '') {
                $seenSim[$iid] = true;
            }
            $similar[] = [
                'incident_id' => $iid !== '' ? $iid : 'Historical',
                'title' => (string) ($hs['title'] ?? 'Previous incident'),
                'occurred_at' => (string) ($hs['occurred_at'] ?? ''),
                'similarity' => (string) ($hs['similarity'] ?? 'Same site / alert category'),
                'resolution' => (string) ($hs['resolution'] ?? ''),
            ];
        }
        foreach ((array) ($parsed['previous_similar_incidents'] ?? []) as $ps) {
            if (is_array($ps) && ! empty($ps['title'])) {
                $iid = (string) ($ps['incident_id'] ?? '');
                if ($iid !== '' && isset($seenSim[$iid])) {
                    continue;
                }
                $similar[] = [
                    'incident_id' => $iid !== '' ? $iid : 'AI Match',
                    'title' => (string) $ps['title'],
                    'occurred_at' => (string) ($ps['occurred_at'] ?? ''),
                    'similarity' => (string) ($ps['similarity'] ?? 'Identified by LibreNMS AI'),
                    'resolution' => (string) ($ps['resolution'] ?? ''),
                ];
            }
        }

        return [
            'governance' => [
                'access_mode' => 'read_only',
                'execution_policy' => 'Read-only AI investigation. Configuration changes require explicit engineer approval and audited execution via Semaphore.',
            ],
            'confirmed_facts' => $confirmedFacts,
            'possible_root_causes' => $rootCauses,
            'supporting_evidence' => $supporting,
            'contradictory_evidence' => $contradictory,
            'missing_information' => $missing,
            'recommended_diagnostic_commands' => $safeCmds,
            'suggested_resolution' => $resolution,
            'confidence' => [
                'level' => $confLevel,
                'pct' => $confPct,
                'rationale' => $confRationale,
            ],
            'previous_similar_incidents' => array_slice($similar, 0, 8),
            'error' => $errorMessage,
        ];
    }

    /**
     * Filter out any config-mutating or destructive CLI commands so recommended diagnostic
     * commands remain strictly read-only (unit-testable).
     *
     * @param array<int, string> $commands
     * @return array<int, string>
     */
    public static function sanitizeReadOnlyCommands(array $commands): array
    {
        $safe = [];
        foreach ($commands as $cmd) {
            $c = trim($cmd);
            if ($c === '') {
                continue;
            }
            $blocked = false;
            foreach (self::WRITE_COMMAND_PATTERNS as $pat) {
                if (preg_match($pat, $c) === 1) {
                    $blocked = true;
                    break;
                }
            }
            if (! $blocked) {
                $safe[] = $c;
            }
        }

        return array_values(array_unique($safe));
    }

    public static function reviewStatusLabel(string $status): string
    {
        return match ($status) {
            self::REVIEW_APPROVED => 'Approved for Semaphore Execution',
            self::REVIEW_NO_ACTION => 'Reviewed — No Config Change',
            self::REVIEW_DISMISSED => 'Dismissed',
            default => 'Pending Engineer Review',
        };
    }

    /**
     * Find previous similar incidents from `ops_hub_incidents` matching same site or category.
     *
     * @param array<int, int> $deviceIds
     * @return array<int, array<string, string>>
     */
    private function findPreviousSimilarIncidents(int $locationId, string $category, array $deviceIds, ?int $excludeIncidentId): array
    {
        if (! Schema::hasTable('ops_hub_incidents')) {
            return [];
        }

        try {
            $q = DB::table('ops_hub_incidents')
                ->where(function ($w) use ($locationId, $category): void {
                    if ($locationId > 0) {
                        $w->orWhere('location_id', $locationId);
                    }
                    if ($category !== '') {
                        $w->orWhere('category', $category);
                    }
                })
                ->orderByDesc('last_occurrence_at')
                ->limit(10);

            if ($excludeIncidentId !== null && $excludeIncidentId > 0) {
                $q->where('id', '!=', $excludeIncidentId);
            }

            $out = [];
            foreach ($q->get() as $r) {
                $sameSite = $locationId > 0 && ((int) ($r->location_id ?? 0) === $locationId);
                $sameCat = $category !== '' && ((string) ($r->category ?? '') === $category);
                $simLabel = match (true) {
                    $sameSite && $sameCat => 'Same site & incident category',
                    $sameSite => 'Same site',
                    $sameCat => 'Same incident category',
                    default => 'Historical match',
                };
                $out[] = [
                    'incident_id' => (string) ($r->incident_code ?? ('INC-'.str_pad((string) $r->id, 6, '0', STR_PAD_LEFT))),
                    'title' => (string) ($r->title ?? 'Incident'),
                    'occurred_at' => (string) ($r->first_occurrence_at ?? $r->created_at ?? ''),
                    'similarity' => $simLabel,
                    'resolution' => (string) ($r->state === 'resolved' || $r->state === 'archived'
                        ? 'Resolved'.(! empty($r->servicenow_ticket) ? ' (Ticket '.$r->servicenow_ticket.')' : '')
                        : ucfirst((string) ($r->state ?? 'recorded'))),
                ];
            }

            return array_slice($out, 0, 5);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function persistInvestigation(array $data): array
    {
        $now = gmdate('Y-m-d H:i:s');
        $ref = 'INV-'.strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
        $id = 0;

        if (Schema::hasTable(self::TABLE)) {
            try {
                $id = (int) DB::table(self::TABLE)->insertGetId([
                    'investigation_ref' => $ref,
                    'incident_db_id' => $data['incident_db_id'],
                    'incident_key' => (string) $data['incident_key'],
                    'location_id' => (int) $data['location_id'],
                    'site_name' => mb_substr((string) $data['site_name'], 0, 180),
                    'scope_title' => mb_substr((string) $data['scope_title'], 0, 255),
                    'execution_mode' => 'read_only',
                    'engine' => (string) $data['engine'],
                    'status' => (string) $data['status'],
                    'confidence_level' => (string) $data['confidence_level'],
                    'confidence_pct' => (int) $data['confidence_pct'],
                    'report_json' => (string) json_encode($data['report']),
                    'tools_used_json' => (string) json_encode($data['tools_used']),
                    'raw_reply' => (string) $data['raw_reply'],
                    'requested_by' => mb_substr((string) $data['requested_by'], 0, 120),
                    'review_status' => self::REVIEW_PENDING,
                    'semaphore_url' => $data['semaphore_url'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $ref = 'INV-'.str_pad((string) $id, 6, '0', STR_PAD_LEFT);
                DB::table(self::TABLE)->where('id', $id)->update(['investigation_ref' => $ref]);
            } catch (Throwable) {
                // Non-fatal; still return in-memory report
            }
        }

        return [
            'id' => $id,
            'investigation_ref' => $ref,
            'incident_db_id' => $data['incident_db_id'],
            'incident_key' => $data['incident_key'],
            'location_id' => $data['location_id'],
            'site_name' => $data['site_name'],
            'scope_title' => $data['scope_title'],
            'execution_mode' => 'read_only',
            'engine' => $data['engine'],
            'status' => $data['status'],
            'confidence_level' => $data['confidence_level'],
            'confidence_pct' => $data['confidence_pct'],
            'report' => $data['report'],
            'tools_used' => $data['tools_used'],
            'requested_by' => $data['requested_by'],
            'review_status' => self::REVIEW_PENDING,
            'reviewed_by' => null,
            'review_notes' => null,
            'reviewed_at' => null,
            'semaphore_url' => $data['semaphore_url'],
            'created_at' => $now,
        ];
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private static function hydrateRow(array $row): array
    {
        $report = json_decode((string) ($row['report_json'] ?? '{}'), true);
        $tools = json_decode((string) ($row['tools_used_json'] ?? '[]'), true);

        return [
            'id' => (int) ($row['id'] ?? 0),
            'investigation_ref' => (string) ($row['investigation_ref'] ?? ''),
            'incident_db_id' => isset($row['incident_db_id']) ? (int) $row['incident_db_id'] : null,
            'incident_key' => (string) ($row['incident_key'] ?? ''),
            'location_id' => (int) ($row['location_id'] ?? 0),
            'site_name' => (string) ($row['site_name'] ?? ''),
            'scope_title' => (string) ($row['scope_title'] ?? ''),
            'execution_mode' => (string) ($row['execution_mode'] ?? 'read_only'),
            'engine' => (string) ($row['engine'] ?? 'librenms-ai'),
            'status' => (string) ($row['status'] ?? 'completed'),
            'confidence_level' => (string) ($row['confidence_level'] ?? 'medium'),
            'confidence_pct' => (int) ($row['confidence_pct'] ?? 50),
            'report' => is_array($report) ? $report : [],
            'tools_used' => is_array($tools) ? $tools : [],
            'requested_by' => (string) ($row['requested_by'] ?? ''),
            'review_status' => (string) ($row['review_status'] ?? self::REVIEW_PENDING),
            'reviewed_by' => $row['reviewed_by'] ?? null,
            'review_notes' => $row['review_notes'] ?? null,
            'reviewed_at' => $row['reviewed_at'] ?? null,
            'semaphore_url' => $row['semaphore_url'] ?? null,
            'created_at' => (string) ($row['created_at'] ?? ''),
        ];
    }

    /** @param array<int, int> $deviceIds */
    private function resolveSemaphoreUrl(int $locationId, array $deviceIds): ?string
    {
        try {
            $hasSem = Schema::hasTable('plugins')
                && DB::table('plugins')->where('plugin_name', 'semaphore')->where('plugin_active', 1)->exists();
            if (! $hasSem) {
                return null;
            }
            if (! empty($deviceIds[0])) {
                return '/device/'.((int) $deviceIds[0]).'/tab=semaphore';
            }

            return '/plugin/semaphore'.($locationId > 0 ? '?location_id='.$locationId : '');
        } catch (Throwable) {
            return null;
        }
    }

    private function appendIncidentAuditEntry(int $incidentDbId, string $actor, string $message): void
    {
        if (! Schema::hasTable('ops_hub_incidents')) {
            return;
        }
        try {
            $row = DB::table('ops_hub_incidents')->where('id', $incidentDbId)->first();
            if ($row === null) {
                return;
            }
            $hist = json_decode((string) ($row->investigation_history_json ?? '[]'), true);
            if (! is_array($hist)) {
                $hist = [];
            }
            $hist[] = [
                'time' => gmdate('Y-m-d H:i:s'),
                'actor' => $actor,
                'source' => 'LibreNMS AI',
                'message' => $message,
            ];
            DB::table('ops_hub_incidents')->where('id', $incidentDbId)->update([
                'investigation_history_json' => (string) json_encode(array_slice($hist, -60)),
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ]);
        } catch (Throwable) {
            // Non-fatal
        }
    }

    /** @return array<string, mixed>|null */
    private static function extractJsonObject(string $text): ?array
    {
        $t = trim($text);
        if ($t === '') {
            return null;
        }
        // Prefer fenced ```json ... ``` block
        if (preg_match('/```(?:json)?\s*(\{.*\})\s*```/is', $t, $m) === 1) {
            $dec = json_decode($m[1], true);
            if (is_array($dec)) {
                return $dec;
            }
        }
        // Fallback to outermost {...}
        $start = strpos($t, '{');
        $end = strrpos($t, '}');
        if ($start !== false && $end !== false && $end > $start) {
            $dec = json_decode(substr($t, $start, $end - $start + 1), true);
            if (is_array($dec)) {
                return $dec;
            }
        }

        return null;
    }

    /** @param mixed $raw @return array<int, string> */
    private static function normalizeStringList(mixed $raw): array
    {
        if (! is_array($raw)) {
            return is_string($raw) && trim($raw) !== '' ? [trim($raw)] : [];
        }
        $out = [];
        foreach ($raw as $item) {
            if (is_string($item) && trim($item) !== '') {
                $out[] = trim($item);
            } elseif (is_array($item)) {
                $txt = trim((string) ($item['text'] ?? $item['detail'] ?? $item['command'] ?? $item['step'] ?? ''));
                if ($txt !== '') {
                    $out[] = $txt;
                }
            }
        }

        return array_values($out);
    }

    /** @param array<int, array<string, mixed>> $toolsUsed @return array<int, array{name:string, status:string}> */
    private static function summarizeToolsUsed(array $toolsUsed): array
    {
        $out = [];
        foreach (array_slice($toolsUsed, 0, 25) as $t) {
            if (! is_array($t)) {
                continue;
            }
            $name = (string) ($t['tool'] ?? $t['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $out[] = [
                'name' => $name,
                'status' => ! empty($t['error']) ? 'error' : 'ok',
            ];
        }

        return $out;
    }
}

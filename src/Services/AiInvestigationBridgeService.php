<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionObject;
use RuntimeException;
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
     * Queue a read-only AI investigation for detached background CLI execution so web requests
     * return in <100 ms and NEVER hit Cloudflare (100s) or nginx/PHP-FPM (60s) 504 Gateway Timeouts.
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function queueInvestigation(mixed $user, array $context): array
    {
        if (! Schema::hasTable(self::TABLE)) {
            return $this->runInvestigation($user, $context);
        }

        $actor = (string) ($user?->username ?? $user?->realname ?? 'operator');
        $incidentDbId = isset($context['incident_db_id']) && (int) $context['incident_db_id'] > 0
            ? (int) $context['incident_db_id'] : null;
        $incidentKey = trim((string) ($context['incident_key'] ?? ''));
        $locationId = (int) ($context['location_id'] ?? 0);
        $siteName = trim((string) ($context['site_name'] ?? 'Site'));
        $scopeTitle = trim((string) ($context['title'] ?? ($siteName !== '' ? $siteName.' Investigation' : 'Network Investigation')));
        $semaphoreUrl = $this->resolveSemaphoreUrl($locationId, (array) ($context['device_ids'] ?? []));

        $contextDeviceIds = array_values(array_unique(array_filter(
            array_map('intval', (array) ($context['device_ids'] ?? [])),
            static fn (int $id): bool => $id > 0
        )));

        $pendingReport = [
            'context_device_ids' => $contextDeviceIds,
            'pending_context' => $context,
            'queued_at' => gmdate('c'),
            'governance' => [
                'access_mode' => 'read_only',
                'execution_policy' => 'Read-only AI investigation running asynchronously in background.',
            ],
        ];

        $persisted = $this->persistInvestigation([
            'incident_db_id' => $incidentDbId,
            'incident_key' => $incidentKey,
            'location_id' => $locationId,
            'site_name' => $siteName,
            'scope_title' => $scopeTitle,
            'execution_mode' => 'read_only',
            'engine' => 'librenms-ai',
            'status' => 'running',
            'confidence_level' => 'medium',
            'confidence_pct' => 0,
            'report' => $pendingReport,
            'tools_used' => [],
            'raw_reply' => '',
            'requested_by' => $actor,
            'semaphore_url' => $semaphoreUrl,
        ]);

        $id = (int) ($persisted['id'] ?? 0);
        if ($id > 0 && $this->spawnBackgroundWorker($id)) {
            return $persisted;
        }

        // Fallback to inline execution only if detached CLI spawn is unavailable
        if ($id > 0) {
            return $this->executeQueuedInvestigation($id, $user) ?? $persisted;
        }

        return $this->runInvestigation($user, $context);
    }

    /**
     * Execute a previously queued `running` investigation record in the background CLI worker.
     *
     * @return array<string, mixed>|null
     */
    public function executeQueuedInvestigation(int $investigationId, mixed $user = null): ?array
    {
        if ($investigationId <= 0 || ! Schema::hasTable(self::TABLE)) {
            return null;
        }

        try {
            $row = DB::table(self::TABLE)->where('id', $investigationId)->first();
            if ($row === null) {
                return null;
            }
            $existing = self::hydrateRow((array) $row);
            $context = is_array($existing['report']['pending_context'] ?? null)
                ? $existing['report']['pending_context']
                : [
                    'incident_db_id' => $existing['incident_db_id'],
                    'incident_key' => $existing['incident_key'],
                    'location_id' => $existing['location_id'],
                    'site_name' => $existing['site_name'],
                    'title' => $existing['scope_title'],
                    'device_ids' => (array) ($existing['report']['context_device_ids'] ?? []),
                ];

            $actor = (string) ($existing['requested_by'] ?: 'operator');
            $effectiveUser = $user ?? (object) ['user_id' => 0, 'username' => $actor, 'realname' => $actor];
            $outcome = $this->executeAiPipeline($effectiveUser, $context);

            $now = gmdate('Y-m-d H:i:s');
            DB::table(self::TABLE)->where('id', $investigationId)->update([
                'engine' => $outcome['engine'],
                'status' => $outcome['status'],
                'confidence_level' => (string) ($outcome['report']['confidence']['level'] ?? 'medium'),
                'confidence_pct' => (int) ($outcome['report']['confidence']['pct'] ?? 50),
                'report_json' => (string) json_encode($outcome['report'], JSON_UNESCAPED_SLASHES),
                'tools_used_json' => (string) json_encode($outcome['tools_used'], JSON_UNESCAPED_SLASHES),
                'raw_reply' => mb_substr($outcome['raw_reply'], 0, 16000),
                'updated_at' => $now,
            ]);

            $updated = $this->findById($investigationId);
            if ($updated !== null && ! empty($updated['incident_db_id'])) {
                $this->appendIncidentAuditEntry(
                    (int) $updated['incident_db_id'],
                    $actor,
                    "Read-only AI investigation {$updated['investigation_ref']} ({$updated['engine']}) finished ({$updated['status']}) — Confidence: ".ucfirst((string) $updated['confidence_level'])." ({$updated['confidence_pct']}%)."
                );
            }

            return $updated;
        } catch (Throwable $e) {
            try {
                DB::table(self::TABLE)->where('id', $investigationId)->update([
                    'status' => 'failed',
                    'report_json' => (string) json_encode([
                        'error' => mb_substr($e->getMessage(), 0, 260),
                        'confirmed_facts' => [],
                    ], JSON_UNESCAPED_SLASHES),
                    'updated_at' => gmdate('Y-m-d H:i:s'),
                ]);
            } catch (Throwable) {
                // Ignore
            }

            return $this->findById($investigationId);
        }
    }

    /**
     * Resolve the PHP CLI binary safely (PHP_BINARY under PHP-FPM points to php-fpm, not php CLI).
     */
    public static function resolvePhpCliBinary(): string
    {
        if (PHP_SAPI === 'cli' && defined('PHP_BINARY') && is_executable(PHP_BINARY)) {
            return PHP_BINARY;
        }
        $candidates = [
            defined('PHP_BINDIR') ? PHP_BINDIR.'/php' : '',
            '/usr/bin/php',
            '/usr/local/bin/php',
        ];
        foreach ($candidates as $bin) {
            if ($bin !== '' && @is_executable($bin)) {
                return $bin;
            }
        }

        return 'php';
    }

    private function spawnBackgroundWorker(int $investigationId): bool
    {
        if (! function_exists('exec') || ! function_exists('base_path')) {
            return false;
        }
        $artisan = base_path('artisan');
        if (! is_file($artisan)) {
            return false;
        }
        $php = self::resolvePhpCliBinary();
        $cmd = sprintf(
            'nohup %s %s ops-hub:ai-investigate %d >/dev/null 2>&1 &',
            escapeshellarg($php),
            escapeshellarg($artisan),
            $investigationId
        );
        @exec($cmd, $out, $code);

        return $code === 0;
    }

    /**
     * Core read-only AI execution pipeline shared by synchronous and background runners.
     *
     * @param array<string, mixed> $context
     * @return array{engine:string, status:string, raw_reply:string, tools_used:array<int, array{name:string, status:string}>, report:array<string, mixed>}
     */
    private function executeAiPipeline(mixed $user, array $context): array
    {
        $incidentDbId = isset($context['incident_db_id']) && (int) $context['incident_db_id'] > 0
            ? (int) $context['incident_db_id'] : null;
        $incidentKey = trim((string) ($context['incident_key'] ?? ''));
        $locationId = (int) ($context['location_id'] ?? 0);
        $siteName = trim((string) ($context['site_name'] ?? 'Site'));

        $similarIncidents = $this->findPreviousSimilarIncidents(
            $locationId,
            (string) ($context['category'] ?? ''),
            (array) ($context['device_ids'] ?? []),
            $incidentDbId
        );
        $context['previous_similar_incidents'] = $similarIncidents;

        $prompt = self::buildReadOnlyPrompt($context);
        $pageContext = [
            'source' => 'ops-hub',
            'read_only_enforced' => true,
            'location_id' => $locationId,
            'site_name' => $siteName,
            'incident_key' => $incidentKey,
            'device_id' => ! empty($context['device_ids'][0]) ? (int) $context['device_ids'][0] : null,
        ];

        $aiClass = 'LibreNMS\\Plugins\\Ai\\Services\\AiAgentService';
        $engine = 'librenms-ai';
        $status = 'completed';
        $rawReply = '';
        $toolsUsed = [];
        $errorMessage = null;
        $toolLayerVerified = false;
        $writeToolViolations = [];

        if (! class_exists($aiClass)) {
            $engine = 'librenms-ai-unavailable';
            $status = 'unavailable';
            $errorMessage = 'The `librenms-ai` plugin is not installed or enabled. Ops Hub delegates AI investigations to `librenms-ai` rather than duplicating an LLM engine.';
        } else {
            try {
                $readOnlyUser = self::buildReadOnlyUserProxy($user);
                /** @var object $agent */
                $agent = $aiClass::fromSettingsForQuery(
                    user: $readOnlyUser,
                    question: $prompt,
                    pageContext: $pageContext,
                    modelProfileId: 'auto',
                    userPrefs: ['response_style' => 'structured', 'read_only' => true],
                    personaId: null,
                    investigationMode: 'investigate',
                );
                self::assertAgentIsReadOnly($agent);
                $toolLayerVerified = true;

                $res = $agent->ask($prompt, [], $pageContext);
                $rawReply = trim((string) ($res['reply'] ?? ''));
                $toolsUsed = is_array($res['tools_used'] ?? null) ? $res['tools_used'] : [];
                $writeToolViolations = self::detectWriteToolCalls($toolsUsed);
                if ($writeToolViolations !== []) {
                    $status = 'policy_violation';
                    $errorMessage = 'Read-only policy violation detected: write-capable tool(s) invoked ('.implode(', ', $writeToolViolations).').';
                } elseif ($rawReply === '') {
                    $status = 'failed';
                    $errorMessage = 'librenms-ai returned an empty response.';
                }
            } catch (Throwable $e) {
                $status = 'failed';
                $errorMessage = mb_substr($e->getMessage(), 0, 260);
            }
        }

        $report = self::parseStructuredInvestigation($rawReply, $context, $toolsUsed, $errorMessage);
        $report['context_device_ids'] = array_values(array_unique(array_filter(
            array_map('intval', (array) ($context['device_ids'] ?? [])),
            static fn (int $id): bool => $id > 0
        )));
        $report['tool_layer_read_only_verified'] = $toolLayerVerified;
        $report['write_tool_violations'] = $writeToolViolations;

        return [
            'engine' => $engine,
            'status' => $status,
            'raw_reply' => $rawReply,
            'tools_used' => self::summarizeToolsUsed($toolsUsed),
            'report' => $report,
        ];
    }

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

        // 3. Delegate directly to `librenms-ai` with hard tool-layer read-only enforcement (4.9)
        $aiClass = 'LibreNMS\\Plugins\\Ai\\Services\\AiAgentService';
        $engine = 'librenms-ai';
        $status = 'completed';
        $rawReply = '';
        $toolsUsed = [];
        $errorMessage = null;
        $toolLayerVerified = false;
        $writeToolViolations = [];

        if (! class_exists($aiClass)) {
            $engine = 'librenms-ai-unavailable';
            $status = 'unavailable';
            $errorMessage = 'The `librenms-ai` plugin is not installed or enabled. Ops Hub delegates AI investigations to `librenms-ai` rather than duplicating an LLM engine.';
        } else {
            try {
                // Enforce tool-layer read-only execution by passing a non-admin read-only user proxy
                // so `librenms-ai` `SettingsStore::canUserWrite()` is guaranteed FALSE even when an
                // admin triggers the investigation from Ops Hub (4.9).
                $readOnlyUser = self::buildReadOnlyUserProxy($user);
                /** @var object $agent */
                $agent = $aiClass::fromSettingsForQuery(
                    user: $readOnlyUser,
                    question: $prompt,
                    pageContext: $pageContext,
                    modelProfileId: 'auto',
                    userPrefs: ['response_style' => 'structured', 'read_only' => true],
                    personaId: null,
                    investigationMode: 'investigate',
                );
                self::assertAgentIsReadOnly($agent);
                $toolLayerVerified = true;

                $res = $agent->ask($prompt, [], $pageContext);
                $rawReply = trim((string) ($res['reply'] ?? ''));
                $toolsUsed = is_array($res['tools_used'] ?? null) ? $res['tools_used'] : [];
                $writeToolViolations = self::detectWriteToolCalls($toolsUsed);
                if ($writeToolViolations !== []) {
                    $status = 'policy_violation';
                    $errorMessage = 'Read-only policy violation detected: write-capable tool(s) invoked ('.implode(', ', $writeToolViolations).').';
                } elseif ($rawReply === '') {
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
        $report['context_device_ids'] = array_values(array_unique(array_filter(
            array_map('intval', (array) ($context['device_ids'] ?? [])),
            static fn (int $id): bool => $id > 0
        )));
        $report['tool_layer_read_only_verified'] = $toolLayerVerified;
        $report['write_tool_violations'] = $writeToolViolations;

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
     * Load recent AI investigations for a specific site (Site 360°), enforcing device-level RBAC (4.3).
     *
     * @return array<int, array<string, mixed>>
     */
    public function getLatestForSite(int $locationId, int $limit = 3, ?OpsHubAccessScope $scope = null): array
    {
        if ($locationId <= 0 || ! Schema::hasTable(self::TABLE)) {
            return [];
        }
        if ($scope !== null && ! $scope->canAccessLocation($locationId)) {
            return [];
        }

        try {
            $fetchLimit = ($scope !== null && $scope->isDeviceRestricted()) ? max($limit * 5, 20) : $limit;
            $rows = DB::table(self::TABLE)
                ->where('location_id', $locationId)
                ->orderByDesc('id')
                ->limit($fetchLimit)
                ->get()
                ->map(static fn ($r): array => self::hydrateRow((array) $r))
                ->all();

            if ($scope !== null && $scope->isDeviceRestricted()) {
                $rows = array_values(array_filter(
                    $rows,
                    static fn (array $rec): bool => self::canScopeAccessInvestigation($scope, $rec)
                ));
            }

            return array_slice($rows, 0, $limit);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Load recent AI investigations across authorized sites/devices for the Global NOC Dashboard
     * and Engineering Workspace, strictly enforcing per-device RBAC scope.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listRecent(int $limit = 8, ?OpsHubAccessScope $scope = null): array
    {
        if (! Schema::hasTable(self::TABLE)) {
            return [];
        }
        if ($scope !== null && ($scope->locationIds === [] || $scope->deviceIds === [])) {
            return [];
        }

        try {
            $fetchLimit = ($scope !== null && $scope->isDeviceRestricted()) ? max($limit * 4, 24) : $limit;
            $q = DB::table(self::TABLE)->orderByDesc('id')->limit($fetchLimit);
            if ($scope !== null && $scope->locationIds !== null) {
                $q->whereIn('location_id', $scope->locationIds);
            }

            $rows = $q->get()
                ->map(static fn ($r): array => self::hydrateRow((array) $r))
                ->all();

            if ($scope !== null && $scope->isDeviceRestricted()) {
                $rows = array_values(array_filter(
                    $rows,
                    static fn (array $rec): bool => self::canScopeAccessInvestigation($scope, $rec)
                ));
            }

            return array_slice($rows, 0, $limit);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Device-level RBAC check for a persisted AI investigation record (4.3).
     *
     * @param array<string, mixed> $investigation
     */
    public static function canScopeAccessInvestigation(OpsHubAccessScope $scope, array $investigation): bool
    {
        $locId = (int) ($investigation['location_id'] ?? 0);
        if ($scope->isGlobal()) {
            return true;
        }
        $deviceIds = (array) ($investigation['report']['context_device_ids'] ?? []);

        return $scope->canAccessDeviceSet($deviceIds, $locId);
    }

    /**
     * Build a non-admin read-only user proxy so `librenms-ai` disables write tools at the tool layer (4.9).
     */
    public static function buildReadOnlyUserProxy(mixed $user): object
    {
        $userId = is_object($user) ? (int) ($user->user_id ?? $user->id ?? 0) : 0;
        $username = is_object($user) ? (string) ($user->username ?? 'ops-hub-ro') : 'ops-hub-ro';
        $realname = is_object($user) ? (string) ($user->realname ?? $username) : $username;

        return new class($userId, $username, $realname) {
            public int $level = 5; // LibreNMS normal read-only user level (admin = 10)

            public function __construct(
                public int $user_id,
                public string $username,
                public string $realname,
            ) {}

            public function isAdmin(): bool
            {
                return false;
            }

            public function hasGlobalRead(): bool
            {
                return false;
            }

            public function can(string $ability): bool
            {
                return false;
            }
        };
    }

    /**
     * Verify at runtime that the instantiated `librenms-ai` agent has `canWrite === false` before calling `ask()` (4.9).
     */
    public static function assertAgentIsReadOnly(object $agent): void
    {
        if (method_exists($agent, 'isReadOnly') && $agent->isReadOnly() === false) {
            throw new RuntimeException('Blocked AI execution: agent reports read-only mode disabled.');
        }

        $ref = new ReflectionObject($agent);
        foreach (['canWrite', 'writeEnabled', 'allowWrite'] as $propName) {
            if ($ref->hasProperty($propName)) {
                $prop = $ref->getProperty($propName);
                if ($prop->isInitialized($agent) && $prop->getValue($agent) === true) {
                    throw new RuntimeException("Blocked AI execution: agent property {$propName} is enabled (write tools must be disabled).");
                }
            }
        }
    }

    /**
     * Audit `tools_used` returned by `librenms-ai` to detect any write/mutating tool invocation (4.9).
     *
     * @param array<int, array<string, mixed>> $toolsUsed
     * @return array<int, string>
     */
    public static function detectWriteToolCalls(array $toolsUsed): array
    {
        $violations = [];
        $writePattern = '/(?:^|_|-)(?:write|exec|ssh_command|deploy|playbook|modify|update|delete|create|set|remediate|config_push|run_task|acknowledge|mute|unmute)(?:$|_|-)/i';
        foreach ($toolsUsed as $t) {
            if (! is_array($t)) {
                continue;
            }
            $name = trim((string) ($t['tool'] ?? $t['name'] ?? ''));
            if ($name !== '' && preg_match($writePattern, $name) === 1) {
                $violations[] = $name;
            }
        }

        return array_values(array_unique($violations));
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
        $lines[] = 'CONCISENESS REQUIREMENT: Keep every section crisp and scannable for NOC engineers — at most 3 to 5 concise bullet points per list (1–2 short sentences each), at most 5 read-only diagnostic commands, and never repeat the same fact across multiple items.';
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

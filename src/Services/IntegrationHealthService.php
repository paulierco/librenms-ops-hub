<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use LibreNMS\Plugins\OpsHub\Contracts\HealthCheckable;
use LibreNMS\Plugins\OpsHub\Services\Adapters\ExternalHttpProber;
use LibreNMS\Plugins\OpsHub\Services\Adapters\PluginDiscovery;
use Throwable;

/**
 * Integration Health 2.0 Engine:
 *  - Evaluates Connectivity, Authentication, and Functional check separately
 *  - Clean 5-state model: operational | degraded | unavailable | disabled | unknown
 *  - Excludes disabled / not_installed integrations from negatively impacting health scoring
 *  - Tracks latency, P95, errors, TLS cert expiry, credential rotation & scheduled-job heartbeats
 */
final class IntegrationHealthService
{
    public function __construct(
        private readonly PluginDiscovery $discovery = new PluginDiscovery(),
        private readonly ExternalHttpProber $prober = new ExternalHttpProber(),
        private readonly SnapshotStore $snapshots = new SnapshotStore(),
        private readonly ToolCatalogStore $tools = new ToolCatalogStore(),
    ) {
    }

    /**
     * @return array{checked_at:?string, summary:array<string,int>, items:array<int, array<string, mixed>>, jobs:array<string, array<string, mixed>>}
     */
    public function getHealth(bool $forceRefresh = false): array
    {
        if (! $forceRefresh) {
            $cached = $this->snapshots->getIntegrationHealth();
            if ($cached !== null && $cached['items'] !== []) {
                return [
                    'checked_at' => $cached['checked_at'],
                    'summary' => self::summarize($cached['items']),
                    'items' => $cached['items'],
                    'jobs' => $this->snapshots->getJobHeartbeats(),
                ];
            }
        }

        return $this->refreshAll();
    }

    /**
     * @return array{checked_at:string, summary:array<string,int>, items:array<int, array<string, mixed>>, jobs:array<string, array<string, mixed>>}
     */
    public function refreshAll(): array
    {
        $refreshStart = microtime(true);
        $settings = SettingsStore::all();
        $plugins = $this->discovery->discover();
        $items = [];

        foreach ($plugins as $key => $meta) {
            $items[] = $this->probePlugin($key, $meta, $settings);
        }

        $items[] = $this->probeLlmEndpoint(
            $settings,
            $plugins['ai']['settings'] ?? [],
            $plugins['ai']['settings_url'] ?? null,
        );

        $items[] = $this->probeInfrastructureEndpoint(
            'mcp_gateway',
            'MCP Gateway',
            'Enterprise tool registry',
            $this->resolveMcpUrl($settings, $plugins['ai']['settings'] ?? []),
            $settings
        );

        $oxidizedUrl = trim((string) ($settings['oxidized_url'] ?? ''));
        if ($oxidizedUrl !== '') {
            $items[] = $this->probeInfrastructureEndpoint(
                'oxidized',
                'Oxidized',
                'Configuration backup & version store',
                $oxidizedUrl,
                $settings
            );
        }

        $items[] = $this->probeLibreNmsCore();

        // Probe all enabled external tools concurrently with bounded concurrency (max 6)
        $toolTargets = [];
        $toolsByKey = [];
        foreach ($this->tools->listGlobalTools(null) as $tool) {
            if (empty($tool['probe_enabled'])) {
                continue;
            }
            $probeUrl = trim((string) ($tool['probe_url'] ?: $tool['url']));
            if ($probeUrl === '') {
                continue;
            }
            $tKey = 'tool:'.(string) $tool['slug'];
            $toolsByKey[$tKey] = $tool;
            $toolTargets[$tKey] = [
                'url' => $probeUrl,
                'timeout' => (int) ($settings['probe_timeout_seconds'] ?? 3),
                'verify_ssl' => (bool) ($settings['probe_verify_ssl'] ?? true),
                'allow_private' => (bool) ($settings['probe_allow_private_ips'] ?? true),
            ];
        }

        $toolProbeResults = $this->prober->probeConcurrent($toolTargets, 6);
        foreach ($toolsByKey as $tKey => $tool) {
            $res = $toolProbeResults[$tKey] ?? ['ok' => false, 'status' => 'down', 'http_code' => 0, 'latency_ms' => 0, 'tls_days_remaining' => null, 'error' => 'Probe failed'];
            $st = self::normalizeStatus((string) ($res['status'] ?? 'down'));
            $items[] = [
                'key' => $tKey,
                'name' => (string) $tool['name'],
                'category' => 'external_tool',
                'status' => $st,
                'summary' => ! empty($res['ok'])
                    ? ('HTTP '.$res['http_code'].' · '.$res['latency_ms'].' ms'.($res['tls_days_remaining'] !== null ? ' · TLS '.$res['tls_days_remaining'].'d' : ''))
                    : ($res['error'] ?? 'Unreachable'),
                'checks' => [
                    'connectivity' => ! empty($res['ok']) ? 'ok' : 'fail',
                    'authentication' => ($res['http_code'] === 401 || $res['http_code'] === 403) ? 'auth_required' : (! empty($res['ok']) ? 'ok' : 'unknown'),
                    'functional' => ! empty($res['ok']) ? 'ok' : 'fail',
                ],
                'latency_ms' => (int) ($res['latency_ms'] ?? 0),
                'p95_latency_ms' => (int) ($res['latency_ms'] ?? 0),
                'error_count_1h' => ! empty($res['ok']) ? 0 : 1,
                'version' => null,
                'last_success_at' => ! empty($res['ok']) ? gmdate('c') : null,
                'credential_rotation' => ['status' => 'na', 'days_remaining' => null, 'rotated_at' => null],
                'tls_days_remaining' => $res['tls_days_remaining'] ?? null,
                'url' => (string) $tool['url'],
                'settings_url' => null,
            ];
        }

        if (function_exists('app')) {
            try {
                foreach (app()->tagged('ops-hub.health-providers') as $provider) {
                    if ($provider instanceof HealthCheckable) {
                        $h = $provider->checkHealth();
                        $h['status'] = self::normalizeStatus((string) ($h['status'] ?? 'unknown'));
                        $items[] = array_merge([
                            'key' => $provider->integrationKey(),
                            'name' => $provider->integrationName(),
                            'category' => 'plugin',
                            'checks' => [
                                'connectivity' => $h['status'] === 'operational' ? 'ok' : 'warn',
                                'authentication' => 'ok',
                                'functional' => $h['status'] === 'operational' ? 'ok' : 'warn',
                            ],
                            'credential_rotation' => self::evaluateCredentialRotation(
                                $h['credential_rotated_at'] ?? null,
                                (int) ($settings['credential_rotation_days'] ?? 90),
                                (int) ($settings['credential_warn_days'] ?? 14),
                            ),
                        ], $h);
                    }
                }
            } catch (Throwable) {
                // Non-fatal
            }
        }

        $this->snapshots->putIntegrationHealth($items);
        PerformanceMonitorService::record(
            'integration_refresh',
            (int) round((microtime(true) - $refreshStart) * 1000),
            count($items).' integrations'
        );

        return [
            'checked_at' => gmdate('c'),
            'summary' => self::summarize($items),
            'items' => $items,
            'jobs' => $this->snapshots->getJobHeartbeats(),
        ];
    }

    public static function normalizeStatus(string $status): string
    {
        return match (strtolower(trim($status))) {
            'connected', 'operational', 'ok', 'healthy' => 'operational',
            'degraded', 'warning' => 'degraded',
            'down', 'unavailable', 'critical', 'error' => 'unavailable',
            'disabled', 'not_installed' => 'disabled',
            default => 'unknown',
        };
    }

    /**
     * Summarize integration states. Disabled & unknown/unconfigured integrations are tracked
     * separately and excluded from `active_total` so they never drag down operational health.
     *
     * @param array<int, array<string, mixed>> $items
     * @return array{
     *   total:int, active_total:int, operational:int, connected:int,
     *   degraded:int, unavailable:int, down:int, disabled:int, unknown:int
     * }
     */
    public static function summarize(array $items): array
    {
        $summary = [
            'total' => count($items),
            'active_total' => 0,
            'operational' => 0,
            'connected' => 0,
            'degraded' => 0,
            'unavailable' => 0,
            'down' => 0,
            'disabled' => 0,
            'unknown' => 0,
        ];

        foreach ($items as $item) {
            $st = self::normalizeStatus((string) ($item['status'] ?? 'unknown'));
            $summary[$st]++;
            if (in_array($st, ['operational', 'degraded', 'unavailable'], true)) {
                $summary['active_total']++;
            }
        }

        // Backward-compatible aliases
        $summary['connected'] = $summary['operational'];
        $summary['down'] = $summary['unavailable'];

        return $summary;
    }

    /**
     * @return array{status:'ok'|'warning'|'overdue'|'unknown', days_remaining:?int, rotated_at:?string}
     */
    public static function evaluateCredentialRotation(?string $rotatedAt, int $maxDays = 90, int $warnDays = 14, ?int $now = null): array
    {
        if ($rotatedAt === null || trim($rotatedAt) === '') {
            return ['status' => 'unknown', 'days_remaining' => null, 'rotated_at' => null];
        }

        $ts = strtotime($rotatedAt);
        if ($ts === false) {
            return ['status' => 'unknown', 'days_remaining' => null, 'rotated_at' => $rotatedAt];
        }

        $elapsedDays = (int) floor((($now ?? time()) - $ts) / 86400);
        $remaining = $maxDays - $elapsedDays;

        $status = $remaining <= 0 ? 'overdue' : ($remaining <= $warnDays ? 'warning' : 'ok');

        return [
            'status' => $status,
            'days_remaining' => $remaining,
            'rotated_at' => gmdate('Y-m-d', $ts),
        ];
    }

    /**
     * #17 Integration Dependency & Operational Impact Graph:
     * Translates integration health states into concrete operational consequences,
     * trustworthy vs. degraded evidence dimensions, and a deterministic Mermaid flowchart.
     *
     * @param array<int, array<string, mixed>> $items
     * @return array{
     *   ops_hub_status: 'operational'|'partially_operational'|'degraded',
     *   ops_hub_label: string,
     *   ai_evidence_coverage: 'full'|'reduced'|'unavailable',
     *   ai_coverage_label: string,
     *   coverage_pct: int,
     *   affected_integrations: array<int, array{
     *     key: string,
     *     name: string,
     *     status: string,
     *     summary: string,
     *     consequences: array<int, string>,
     *     degraded_dimensions: array<int, string>
     *   }>,
     *   trustworthy_dimensions: array<int, string>,
     *   degraded_dimensions: array<int, string>,
     *   mermaid: string
     * }
     */
    public static function buildDependencyImpactGraph(array $items): array
    {
        $catalog = [
            'librenms_core' => [
                'dimension' => 'SNMP, Device & Poller Telemetry',
                'consequences' => [
                    'Live device availability stale',
                    'Interface counters and alerts unavailable',
                    'Site health scores cannot refresh',
                ],
                'critical' => true,
            ],
            'nautobot' => [
                'dimension' => 'Physical Inventory, Cabling & Lifecycle',
                'consequences' => [
                    'Physical documentation stale',
                    'Cable traces unavailable',
                    'Lifecycle information unavailable',
                ],
                'critical' => false,
            ],
            'graylog' => [
                'dimension' => 'Centralized Syslog & Event Correlation',
                'consequences' => [
                    'Syslog correlation unavailable',
                    'Historical flap and NAC logs missing',
                    'Cross-device event timeline incomplete',
                ],
                'critical' => false,
            ],
            'akvorado-flow' => [
                'dimension' => 'NetFlow / sFlow Traffic & Capacity',
                'consequences' => [
                    'Top-talker and flow breakdown unavailable',
                    'Congestion attribution limited to SNMP counters',
                    'Traffic anomaly verification degraded',
                ],
                'critical' => false,
            ],
            'mtr' => [
                'dimension' => 'Active Path & Latency Probing',
                'consequences' => [
                    'Live hop-by-hop loss and latency unavailable',
                    'Asymmetric path verification degraded',
                ],
                'critical' => false,
            ],
            'semaphore' => [
                'dimension' => 'Change & Automation History',
                'consequences' => [
                    'Recent deployment correlation unavailable',
                    'Automated pre/post-change checks unavailable',
                ],
                'critical' => false,
            ],
            'webssh' => [
                'dimension' => 'Live CLI Verification',
                'consequences' => [
                    'Direct browser SSH console unavailable',
                    'Live show-command verification degraded',
                ],
                'critical' => false,
            ],
            'oxidized' => [
                'dimension' => 'Config Backup & Drift Diffs',
                'consequences' => [
                    'Configuration diff history unavailable',
                    'Change regression detection degraded',
                ],
                'critical' => false,
            ],
            'ai' => [
                'dimension' => 'AI Synthesis & Root-Cause Reasoning',
                'consequences' => [
                    'Automated AI triage unavailable',
                    'Structured RCA reports paused',
                ],
                'critical' => false,
            ],
            'llm_endpoint' => [
                'dimension' => 'LLM Inference Backend',
                'consequences' => [
                    'Model inference unavailable',
                    'AI incident summarization paused',
                ],
                'critical' => false,
            ],
            'local_llm' => [
                'dimension' => 'LLM Inference Backend',
                'consequences' => [
                    'Local model inference unavailable',
                    'AI incident summarization paused',
                ],
                'critical' => false,
            ],
            'mcp_gateway' => [
                'dimension' => 'External MCP Tool Registry',
                'consequences' => [
                    'External MCP tools unavailable',
                    'AI falls back to native LibreNMS tools only',
                ],
                'critical' => false,
            ],
        ];

        $affected = [];
        $trustworthyDimensions = [];
        $degradedDimensions = [];
        $coreAffected = false;
        $aiAffected = false;
        $activeOperational = [];

        foreach ($items as $item) {
            $key = strtolower(trim((string) ($item['key'] ?? '')));
            if ($key === '') {
                continue;
            }
            $status = self::normalizeStatus((string) ($item['status'] ?? 'unknown'));
            if (in_array($status, ['disabled', 'unknown'], true)) {
                continue;
            }

            $meta = $catalog[$key] ?? null;
            $name = trim((string) ($item['name'] ?? $key));
            $dimension = $meta['dimension'] ?? ($name.' Telemetry');

            if ($status === 'operational') {
                $trustworthyDimensions[] = $dimension;
                $activeOperational[] = ['key' => $key, 'name' => $name];
                continue;
            }

            $consequences = $meta['consequences'] ?? [
                $name.' telemetry degraded',
                'Cross-plugin context incomplete',
            ];
            if (! empty($meta['critical'])) {
                $coreAffected = true;
            }
            if (in_array($key, ['ai', 'llm_endpoint', 'local_llm'], true)) {
                $aiAffected = true;
            }

            $degradedDimensions[] = $dimension;
            $affected[] = [
                'key' => $key,
                'name' => $name,
                'status' => $status,
                'summary' => trim((string) ($item['summary'] ?? '')),
                'consequences' => $consequences,
                'degraded_dimensions' => [$dimension],
            ];
        }

        $trustworthyDimensions = array_values(array_unique($trustworthyDimensions));
        $degradedDimensions = array_values(array_unique($degradedDimensions));
        $totalDims = count($trustworthyDimensions) + count($degradedDimensions);
        $coveragePct = $totalDims > 0 ? (int) round((count($trustworthyDimensions) / $totalDims) * 100) : 100;

        if ($affected === []) {
            $opsStatus = 'operational';
            $opsLabel = 'Ops Hub fully operational';
        } elseif ($coreAffected || count($affected) >= 3) {
            $opsStatus = 'degraded';
            $opsLabel = 'Ops Hub degraded';
        } else {
            $opsStatus = 'partially_operational';
            $opsLabel = 'Ops Hub partially operational';
        }

        if ($aiAffected) {
            $aiCoverage = 'unavailable';
            $aiLabel = 'AI investigation engine unavailable';
        } elseif ($affected !== []) {
            $aiCoverage = 'reduced';
            $aiLabel = 'AI reports reduced evidence coverage ('.$coveragePct.'%)';
        } else {
            $aiCoverage = 'full';
            $aiLabel = 'AI reports full evidence coverage (100%)';
        }

        $mermaid = self::renderDependencyMermaid($affected, $activeOperational, $opsStatus, $opsLabel, $aiCoverage, $aiLabel);

        return [
            'ops_hub_status' => $opsStatus,
            'ops_hub_label' => $opsLabel,
            'ai_evidence_coverage' => $aiCoverage,
            'ai_coverage_label' => $aiLabel,
            'coverage_pct' => $coveragePct,
            'affected_integrations' => $affected,
            'trustworthy_dimensions' => $trustworthyDimensions,
            'degraded_dimensions' => $degradedDimensions,
            'mermaid' => $mermaid,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $affected
     * @param array<int, array{key:string, name:string}> $operational
     */
    private static function renderDependencyMermaid(
        array $affected,
        array $operational,
        string $opsStatus,
        string $opsLabel,
        string $aiCoverage,
        string $aiLabel,
    ): string {
        $esc = static fn (string $s): string => str_replace(['"', "\r", "\n"], ["'", ' ', ' '], $s);
        $lines = ['flowchart TD'];

        if ($affected === []) {
            $shown = array_slice($operational, 0, 6);
            if ($shown === []) {
                $lines[] = '    CORE["LibreNMS Core DB & Pollers"] --> OPS["'.$esc($opsLabel).'"]';
            } else {
                foreach ($shown as $i => $op) {
                    $id = 'OK'.$i;
                    $lines[] = '    '.$id.'["'.$esc($op['name']).' operational"] --> OPS["'.$esc($opsLabel).'"]';
                }
            }
            $lines[] = '    OPS --> AI["'.$esc($aiLabel).'"]';
            $lines[] = '    classDef ok fill:#065f46,stroke:#10b981,color:#ecfdf5,stroke-width:2px';
            $lines[] = '    classDef hub fill:#1e3a5f,stroke:#3b82f6,color:#eff6ff,stroke-width:2px';
            $okIds = array_map(static fn (int $i): string => 'OK'.$i, array_keys($shown));
            if ($okIds !== []) {
                $lines[] = '    class '.implode(',', $okIds).' ok';
            } else {
                $lines[] = '    class CORE ok';
            }
            $lines[] = '    class OPS,AI hub';

            return implode("\n", $lines);
        }

        $critIds = [];
        $warnIds = [];
        $effectIds = [];
        $idx = 0;

        foreach (array_slice($affected, 0, 4) as $aff) {
            $srcId = 'INT'.$idx;
            $statusWord = ($aff['status'] ?? 'unavailable') === 'degraded' ? 'degraded' : 'unavailable';
            $lines[] = '    '.$srcId.'["'.$esc((string) $aff['name'].' '.$statusWord).'"]';
            if ($statusWord === 'degraded') {
                $warnIds[] = $srcId;
            } else {
                $critIds[] = $srcId;
            }

            foreach (array_slice((array) ($aff['consequences'] ?? []), 0, 3) as $cIdx => $consequence) {
                $effId = 'EFF'.$idx.'_'.$cIdx;
                $lines[] = '    '.$srcId.' --> '.$effId.'["'.$esc((string) $consequence).'"]';
                $lines[] = '    '.$effId.' --> OPS["'.$esc($opsLabel).'"]';
                $effectIds[] = $effId;
            }
            $idx++;
        }

        $lines[] = '    OPS --> AI["'.$esc($aiLabel).'"]';
        $lines[] = '    classDef crit fill:#7f1d1d,stroke:#ef4444,color:#fef2f2,stroke-width:2px';
        $lines[] = '    classDef warn fill:#78350f,stroke:#f59e0b,color:#fffbeb,stroke-width:2px';
        $lines[] = '    classDef effect fill:#1e293b,stroke:#64748b,color:#f1f5f9,stroke-width:1.5px';
        $lines[] = '    classDef hub fill:#1e3a5f,stroke:#3b82f6,color:#eff6ff,stroke-width:2px';

        if ($critIds !== []) {
            $lines[] = '    class '.implode(',', $critIds).' crit';
        }
        if ($warnIds !== []) {
            $lines[] = '    class '.implode(',', $warnIds).' warn';
        }
        if ($effectIds !== []) {
            $lines[] = '    class '.implode(',', $effectIds).' effect';
        }
        $lines[] = '    class OPS,'.($aiCoverage === 'unavailable' ? '' : 'AI').' hub';
        if ($aiCoverage === 'unavailable') {
            $lines[count($lines) - 1] = '    class OPS hub';
            $lines[] = '    class AI crit';
        }

        return implode("\n", $lines);
    }

    /**
     * Derive a region label for regional wallboard filtering.
     *
     * @param array<string, mixed> $site
     */
    public static function resolveSiteRegion(array $site): string
    {
        foreach (['region', 'country', 'site_group'] as $k) {
            $v = trim((string) ($site[$k] ?? ''));
            if ($v !== '') {
                return $v;
            }
        }
        $name = trim((string) ($site['location_name'] ?? ''));
        if ($name === '') {
            return '';
        }
        if (str_contains($name, ' - ')) {
            return trim(explode(' - ', $name, 2)[0]);
        }
        if (str_contains($name, ',')) {
            return trim(explode(',', $name, 2)[0]);
        }

        return $name;
    }

    /**
     * @param array<int, array<string, mixed>> $items
     */
    public static function toPrometheus(array $items): string
    {
        $lines = [
            '# HELP librenms_opshub_integration_status Integration health status (1=operational, 0.5=degraded, 0=unavailable, -1=disabled/unknown)',
            '# TYPE librenms_opshub_integration_status gauge',
            '# HELP librenms_opshub_integration_latency_ms Integration probe latency in milliseconds',
            '# TYPE librenms_opshub_integration_latency_ms gauge',
        ];

        foreach ($items as $item) {
            $key = preg_replace('/[^a-zA-Z0-9_:-]/', '_', (string) ($item['key'] ?? 'unknown'));
            $cat = preg_replace('/[^a-zA-Z0-9_-]/', '_', (string) ($item['category'] ?? 'plugin'));
            $st = self::normalizeStatus((string) ($item['status'] ?? 'unknown'));
            $val = match ($st) {
                'operational' => '1',
                'degraded' => '0.5',
                'unavailable' => '0',
                default => '-1',
            };
            $lines[] = sprintf('librenms_opshub_integration_status{integration="%s",category="%s"} %s', $key, $cat, $val);
            if (isset($item['latency_ms']) && is_numeric($item['latency_ms'])) {
                $lines[] = sprintf('librenms_opshub_integration_latency_ms{integration="%s",category="%s"} %d', $key, $cat, (int) $item['latency_ms']);
            }
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $hubSettings
     * @return array<string, mixed>
     */
    private function probePlugin(string $key, array $meta, array $hubSettings): array
    {
        $credDates = is_array($hubSettings['credential_dates'] ?? null) ? $hubSettings['credential_dates'] : [];
        $credRot = self::evaluateCredentialRotation(
            isset($credDates[$key]) ? (string) $credDates[$key] : null,
            (int) ($hubSettings['credential_rotation_days'] ?? 90),
            (int) ($hubSettings['credential_warn_days'] ?? 14),
        );

        $base = [
            'key' => $key,
            'name' => (string) $meta['label'],
            'category' => 'plugin',
            'status' => 'disabled',
            'summary' => (string) $meta['description'],
            'checks' => [
                'connectivity' => 'na',
                'authentication' => 'na',
                'functional' => 'na',
            ],
            'functional_label' => self::functionalLabelFor($key),
            'latency_ms' => null,
            'p95_latency_ms' => null,
            'error_count_1h' => 0,
            'version' => $meta['version'] ?? null,
            'last_success_at' => null,
            'credential_rotation' => $credRot,
            'url' => $meta['url'] ?? null,
            'settings_url' => $meta['settings_url'] ?? null,
            'icon' => $meta['icon'] ?? 'fa-plug',
            'accent' => $meta['accent'] ?? '#3b82f6',
        ];

        if (empty($meta['installed'])) {
            $base['status'] = 'disabled';
            $base['summary'] = 'Plugin not installed';

            return $base;
        }

        if (empty($meta['enabled'])) {
            $base['status'] = 'disabled';
            $base['summary'] = 'Installed but disabled in Plugin Admin';

            return $base;
        }

        $pSettings = is_array($meta['settings'] ?? null) ? $meta['settings'] : [];
        $timeout = (int) ($hubSettings['probe_timeout_seconds'] ?? 3);
        $verifySsl = (bool) ($hubSettings['probe_verify_ssl'] ?? true);

        if (! empty($pSettings['vantages']) && is_array($pSettings['vantages'])) {
            return $this->probeMtrPlugin($base, $pSettings, $timeout, $verifySsl);
        }

        // Dynamically resolve any configured HTTP endpoint from the plugin's own settings/config (zero static plugin list)
        $probeUrl = '';
        if (! empty($pSettings['proxy_internal_url']) || ! empty($pSettings['proxy_url'])) {
            $probeUrl = self::resolveWebsshHealthUrl(
                $pSettings,
                $this->envOrConfig($key.'.proxy_internal_url', strtoupper(str_replace('-', '_', $key)).'_PROXY_INTERNAL_URL'),
            );
        } else {
            foreach (['url', 'base_url', 'api_url', 'endpoint'] as $urlKey) {
                if (! empty($pSettings[$urlKey]) && is_string($pSettings[$urlKey])) {
                    $probeUrl = trim($pSettings[$urlKey]);
                    break;
                }
            }
            if ($probeUrl === '') {
                $probeUrl = trim($this->envOrConfig($key.'.url', strtoupper(str_replace('-', '_', $key)).'_URL'));
            }
        }

        $hasToken = ! empty($pSettings['token_encrypted']) || ! empty($pSettings['token'])
            || ! empty($pSettings['api_token_encrypted']) || ! empty($pSettings['proxy_internal_url']);

        if ($probeUrl === '') {
            // Pure local LibreNMS plugin with no external HTTP backend — mark operational when enabled
            $base['status'] = 'operational';
            $base['summary'] = ((string) $meta['description'] !== '' ? (string) $meta['description'] : 'Active LibreNMS plugin');
            $base['checks'] = ['connectivity' => 'ok', 'authentication' => 'ok', 'functional' => 'ok'];
            $base['last_success_at'] = gmdate('c');

            return $base;
        }

        $res = $this->prober->probe($probeUrl, $timeout, $verifySsl, true);
        $authState = $res['ok'] ? ($hasToken ? 'ok' : ($res['http_code'] === 401 ? 'warn' : 'ok')) : 'unknown';
        $funcState = $res['ok'] ? ($res['http_code'] >= 200 && $res['http_code'] < 400 ? 'ok' : 'warn') : 'fail';

        $base['status'] = self::normalizeStatus($res['status']);
        $base['checks'] = [
            'connectivity' => $res['ok'] ? 'ok' : 'fail',
            'authentication' => $authState,
            'functional' => $funcState,
        ];
        $base['latency_ms'] = $res['latency_ms'];
        $base['p95_latency_ms'] = $res['latency_ms'];
        $base['error_count_1h'] = $res['ok'] ? 0 : 1;
        $base['last_success_at'] = $res['ok'] ? gmdate('c') : null;
        $base['tls_days_remaining'] = $res['tls_days_remaining'];
        $base['summary'] = $res['ok']
            ? ((string) $meta['description'].' · '.$res['latency_ms'].' ms')
            : ('Unreachable: '.($res['error'] ?? 'timeout'));

        return $base;
    }

    /** @param array<string, mixed> $base @param array<string, mixed> $pSettings @return array<string, mixed> */
    private function probeMtrPlugin(array $base, array $pSettings, int $timeout, bool $verifySsl): array
    {
        $vantages = is_array($pSettings['vantages'] ?? null) ? $pSettings['vantages'] : [];
        $enabledVantages = array_values(array_filter($vantages, static fn ($v): bool => is_array($v) && ! empty($v['enabled']) && ! empty($v['url'])));

        if ($enabledVantages === []) {
            $base['status'] = 'operational';
            $base['summary'] = 'Local poller ready';
            $base['checks'] = ['connectivity' => 'ok', 'authentication' => 'ok', 'functional' => 'ok'];
            $base['last_success_at'] = gmdate('c');

            return $base;
        }

        $reachable = 0;
        $latencies = [];
        foreach (array_slice($enabledVantages, 0, 12) as $v) {
            $r = $this->prober->probe(rtrim((string) $v['url'], '/').'/health', min(2, $timeout), $verifySsl, true);
            if ($r['ok']) {
                $reachable++;
                $latencies[] = $r['latency_ms'];
            }
        }

        $total = count($enabledVantages);
        $avgMs = $latencies !== [] ? (int) round(array_sum($latencies) / count($latencies)) : null;

        $base['status'] = $reachable === $total ? 'operational' : ($reachable > 0 ? 'degraded' : 'unavailable');
        $base['summary'] = "{$reachable} of {$total} locations reachable";
        $base['checks'] = [
            'connectivity' => $reachable > 0 ? ($reachable === $total ? 'ok' : 'warn') : 'fail',
            'authentication' => $reachable > 0 ? 'ok' : 'unknown',
            'functional' => $reachable === $total ? 'ok' : ($reachable > 0 ? 'warn' : 'fail'),
        ];
        $base['latency_ms'] = $avgMs;
        $base['p95_latency_ms'] = $latencies !== [] ? max($latencies) : null;
        $base['error_count_1h'] = $total - $reachable;
        $base['last_success_at'] = $reachable > 0 ? gmdate('c') : null;

        return $base;
    }

    /** @param array<string, mixed> $settings @return array<string, mixed> */
    private function probeInfrastructureEndpoint(string $key, string $name, string $desc, string $url, array $settings): array
    {
        $credDates = is_array($settings['credential_dates'] ?? null) ? $settings['credential_dates'] : [];
        $credRot = self::evaluateCredentialRotation(
            isset($credDates[$key]) ? (string) $credDates[$key] : null,
            (int) ($settings['credential_rotation_days'] ?? 90),
            (int) ($settings['credential_warn_days'] ?? 14),
        );

        if ($url === '') {
            return [
                'key' => $key,
                'name' => $name,
                'category' => 'infrastructure',
                'status' => 'disabled',
                'summary' => $desc.' (not configured)',
                'checks' => ['connectivity' => 'na', 'authentication' => 'na', 'functional' => 'na'],
                'functional_label' => $desc,
                'latency_ms' => null,
                'p95_latency_ms' => null,
                'error_count_1h' => 0,
                'version' => null,
                'last_success_at' => null,
                'credential_rotation' => $credRot,
                'url' => null,
                'settings_url' => null,
            ];
        }

        $res = $this->prober->probe(
            $url,
            (int) ($settings['probe_timeout_seconds'] ?? 3),
            (bool) ($settings['probe_verify_ssl'] ?? true),
            (bool) ($settings['probe_allow_private_ips'] ?? true),
        );

        return [
            'key' => $key,
            'name' => $name,
            'category' => 'infrastructure',
            'status' => self::normalizeStatus($res['status']),
            'summary' => $res['ok'] ? ($desc.' · '.$res['latency_ms'].' ms') : ($res['error'] ?? 'Unreachable'),
            'checks' => [
                'connectivity' => $res['ok'] ? 'ok' : 'fail',
                'authentication' => $res['ok'] ? 'ok' : 'unknown',
                'functional' => $res['ok'] ? 'ok' : 'fail',
            ],
            'functional_label' => $desc,
            'latency_ms' => $res['latency_ms'],
            'p95_latency_ms' => $res['latency_ms'],
            'error_count_1h' => $res['ok'] ? 0 : 1,
            'version' => null,
            'last_success_at' => $res['ok'] ? gmdate('c') : null,
            'credential_rotation' => $credRot,
            'tls_days_remaining' => $res['tls_days_remaining'],
            'url' => $url,
            'settings_url' => null,
        ];
    }

    /** @return array<string, mixed> */
    private function probeLibreNmsCore(): array
    {
        $start = microtime(true);
        try {
            $deviceCount = (int) DB::table('devices')->count();
            $pollerCount = 0;
            try {
                $pollerCount = (int) DB::table('pollers')->count();
            } catch (Throwable) {
                // Non-fatal
            }
            $ms = (int) round((microtime(true) - $start) * 1000);

            return [
                'key' => 'librenms_core',
                'name' => 'LibreNMS Core DB & Pollers',
                'category' => 'infrastructure',
                'status' => $ms > 1500 ? 'degraded' : 'operational',
                'summary' => number_format($deviceCount).' devices'.($pollerCount > 0 ? " · {$pollerCount} pollers" : '')." · {$ms} ms",
                'checks' => ['connectivity' => 'ok', 'authentication' => 'ok', 'functional' => $ms > 1500 ? 'warn' : 'ok'],
                'functional_label' => 'SQL query & poller telemetry',
                'latency_ms' => $ms,
                'p95_latency_ms' => $ms,
                'error_count_1h' => 0,
                'version' => null,
                'last_success_at' => gmdate('c'),
                'credential_rotation' => ['status' => 'na', 'days_remaining' => null, 'rotated_at' => null],
                'url' => null,
                'settings_url' => null,
            ];
        } catch (Throwable $e) {
            return [
                'key' => 'librenms_core',
                'name' => 'LibreNMS Core DB & Pollers',
                'category' => 'infrastructure',
                'status' => 'unavailable',
                'summary' => 'Database error: '.mb_substr($e->getMessage(), 0, 120),
                'checks' => ['connectivity' => 'fail', 'authentication' => 'unknown', 'functional' => 'fail'],
                'functional_label' => 'SQL query & poller telemetry',
                'latency_ms' => null,
                'p95_latency_ms' => null,
                'error_count_1h' => 1,
                'version' => null,
                'last_success_at' => null,
                'credential_rotation' => ['status' => 'na', 'days_remaining' => null, 'rotated_at' => null],
                'url' => null,
                'settings_url' => null,
            ];
        }
    }

    private static function functionalLabelFor(string $key): string
    {
        return match ($key) {
            'akvorado-flow' => 'Recent flows received',
            'nautobot' => 'Inventory query',
            'graylog' => 'Recent log query',
            'semaphore' => 'Runner available',
            'webssh' => 'Proxy & session service',
            'mtr' => 'Distributed probe test',
            'ai' => 'Model & tool engine',
            default => 'Functional check',
        };
    }

    /**
     * Resolve the WebSSH proxy daemon's internal `/healthz` endpoint.
     *
     * @param array<string, mixed> $pSettings
     */
    public static function resolveWebsshHealthUrl(array $pSettings, string $configuredInternalUrl = ''): string
    {
        $base = trim((string) ($pSettings['proxy_internal_url'] ?? ''));
        if ($base === '') {
            $base = trim($configuredInternalUrl);
        }
        if ($base === '') {
            $port = (int) ($pSettings['proxy_port'] ?? 8765);
            $base = 'http://127.0.0.1:'.($port > 0 ? $port : 8765);
        }

        $base = rtrim($base, '/');
        if (str_ends_with($base, '/healthz')) {
            return $base;
        }
        if (str_ends_with($base, '/health')) {
            return substr($base, 0, -7).'/healthz';
        }

        return $base.'/healthz';
    }

    /**
     * Classify the configured LLM backend (Local LLM vs External Cloud LLM API) and build valid probe URLs.
     *
     * @param array<string, mixed> $hubSettings
     * @param array<string, mixed> $aiSettings
     * @return array{
     *   configured: bool,
     *   is_local: bool,
     *   name: string,
     *   description: string,
     *   base_url: string,
     *   probe_urls: array<int, string>,
     *   has_api_key: bool,
     *   model: string
     * }
     */
    public static function resolveLlmTarget(array $hubSettings, array $aiSettings, string $envApiKey = ''): array
    {
        $explicit = trim((string) ($hubSettings['local_llm_url'] ?? ''));
        $model = trim((string) ($aiSettings['llm_model'] ?? ''));
        $provider = strtolower(trim((string) ($aiSettings['llm_provider'] ?? '')));
        $hasApiKey = ! empty($aiSettings['llm_api_key_encrypted'])
            || trim((string) ($aiSettings['llm_api_key'] ?? '')) !== ''
            || trim($envApiKey) !== '';

        if ($explicit !== '') {
            $base = rtrim($explicit, '/');
            $candidates = [$base];
            $path = (string) (parse_url($base, PHP_URL_PATH) ?? '');
            if ($path === '' || $path === '/') {
                $candidates[] = $base.'/v1/models';
                $candidates[] = $base.'/api/tags';
            } elseif (str_ends_with($path, '/v1')) {
                $candidates = [$base.'/models', $base];
            }

            return [
                'configured' => true,
                'is_local' => true,
                'name' => 'Local LLM',
                'description' => 'Local model inference endpoint',
                'base_url' => $base,
                'probe_urls' => array_values(array_unique($candidates)),
                'has_api_key' => $hasApiKey,
                'model' => $model,
            ];
        }

        $aiBase = rtrim(trim((string) ($aiSettings['llm_base_url'] ?? $aiSettings['ollama_url'] ?? '')), '/');
        if ($aiBase === '' && $hasApiKey) {
            $aiBase = match ($provider) {
                'gemini' => 'https://generativelanguage.googleapis.com/v1beta',
                'anthropic' => 'https://api.anthropic.com',
                'openai_compatible' => 'https://api.openai.com/v1',
                default => '',
            };
        }
        if ($aiBase === '') {
            return [
                'configured' => false,
                'is_local' => false,
                'name' => 'LLM Endpoint',
                'description' => 'Model inference endpoint',
                'base_url' => '',
                'probe_urls' => [],
                'has_api_key' => $hasApiKey,
                'model' => $model,
            ];
        }

        $parsed = parse_url($aiBase);
        $host = strtolower((string) ($parsed['host'] ?? ''));
        $port = (int) ($parsed['port'] ?? 0);
        $path = rtrim((string) ($parsed['path'] ?? ''), '/');

        $isLocal = $host === 'localhost'
            || $host === '127.0.0.1'
            || $host === '::1'
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal')
            || str_ends_with($host, '.lan')
            || $port === 11434
            || (filter_var($host, FILTER_VALIDATE_IP) !== false
                && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false);

        if ($isLocal) {
            $candidates = str_ends_with($path, '/v1')
                ? [$aiBase.'/models', $aiBase]
                : [$aiBase, $aiBase.'/v1/models', $aiBase.'/api/tags'];

            return [
                'configured' => true,
                'is_local' => true,
                'name' => 'Local LLM',
                'description' => $model !== '' ? 'Local model · '.$model : 'Local model inference endpoint',
                'base_url' => $aiBase,
                'probe_urls' => array_values(array_unique($candidates)),
                'has_api_key' => $hasApiKey,
                'model' => $model,
            ];
        }

        $providerLabel = match (true) {
            $provider === 'gemini' || str_contains($host, 'generativelanguage.googleapis.com') => 'Gemini',
            $provider === 'anthropic' || str_contains($host, 'anthropic.com') => 'Anthropic',
            str_contains($host, 'api.openai.com') => 'OpenAI',
            str_contains($host, 'openrouter.ai') => 'OpenRouter',
            str_contains($host, 'groq.com') => 'Groq',
            str_contains($host, 'mistral.ai') => 'Mistral',
            str_contains($host, 'deepseek.com') => 'DeepSeek',
            str_contains($host, 'x.ai') => 'xAI',
            $host !== '' => $host,
            default => 'External',
        };

        $candidates = [];
        if (str_ends_with($path, '/models')) {
            $candidates[] = $aiBase;
        } elseif ($provider === 'anthropic' || str_contains($host, 'anthropic.com')) {
            $candidates[] = str_ends_with($path, '/v1') ? $aiBase.'/models' : $aiBase.'/v1/models';
        } elseif ($provider === 'gemini' || str_contains($host, 'generativelanguage.googleapis.com')) {
            $candidates[] = $aiBase.'/models';
        } elseif (preg_match('#/(v1|v1beta|v2|openai)$#i', $path)) {
            $candidates[] = $aiBase.'/models';
        } else {
            $candidates[] = $aiBase.'/v1/models';
            $candidates[] = $aiBase.'/models';
            $candidates[] = $aiBase;
        }

        return [
            'configured' => true,
            'is_local' => false,
            'name' => 'LLM API ('.$providerLabel.')',
            'description' => $model !== '' ? 'External model · '.$model : 'External model inference API',
            'base_url' => $aiBase,
            'probe_urls' => array_values(array_unique($candidates)),
            'has_api_key' => $hasApiKey,
            'model' => $model,
        ];
    }

    /**
     * Pure, unit-testable evaluator for an authenticated LLM `/models` probe response.
     *
     * Verifies DNS, TCP/HTTPS connectivity, TLS, REAL credential acceptance (401/403 when
     * auth headers were sent = Auth FAIL, never false-green!), and model availability.
     *
     * @param array<string, mixed> $target
     * @param array<string, mixed> $probeRes
     * @return array{
     *   status: 'operational'|'degraded'|'unavailable',
     *   summary: string,
     *   checks: array{dns:string, connectivity:string, tls:string, authentication:string, model_availability:string, functional:string},
     *   model_found: ?bool
     * }
     */
    public static function evaluateLlmProbeResult(array $target, array $probeRes, bool $sentAuth): array
    {
        $httpCode = (int) ($probeRes['http_code'] ?? 0);
        $dnsOk = (bool) ($probeRes['dns_ok'] ?? ($httpCode > 0));
        $tlsOk = $probeRes['tls_ok'] ?? null;
        $tlsDays = isset($probeRes['tls_days_remaining']) ? (int) $probeRes['tls_days_remaining'] : null;
        $latency = (int) ($probeRes['latency_ms'] ?? 0);
        $model = trim((string) ($target['model'] ?? ''));

        $dnsCheck = $dnsOk ? 'ok' : 'fail';
        $tlsCheck = $tlsOk === null ? 'na' : (! $tlsOk ? 'fail' : ($tlsDays !== null && $tlsDays <= 14 ? 'warn' : 'ok'));

        if ($httpCode === 0) {
            return [
                'status' => 'unavailable',
                'summary' => (string) ($probeRes['error'] ?? 'Connection failed'),
                'checks' => [
                    'dns' => $dnsCheck,
                    'connectivity' => 'fail',
                    'tls' => $tlsCheck,
                    'authentication' => 'unknown',
                    'model_availability' => 'unknown',
                    'functional' => 'fail',
                ],
                'model_found' => null,
            ];
        }

        // Auth failure: credentials were actually sent and rejected with 401/403!
        if (in_array($httpCode, [401, 403], true)) {
            if ($sentAuth) {
                return [
                    'status' => 'unavailable',
                    'summary' => sprintf('Authentication rejected (HTTP %d — invalid or expired API key)', $httpCode),
                    'checks' => [
                        'dns' => $dnsCheck,
                        'connectivity' => 'ok',
                        'tls' => $tlsCheck,
                        'authentication' => 'fail',
                        'model_availability' => 'unknown',
                        'functional' => 'fail',
                    ],
                    'model_found' => null,
                ];
            }

            return [
                'status' => 'degraded',
                'summary' => sprintf('%s · API key not configured (HTTP %d)', (string) ($target['description'] ?? 'LLM API'), $httpCode),
                'checks' => [
                    'dns' => $dnsCheck,
                    'connectivity' => 'ok',
                    'tls' => $tlsCheck,
                    'authentication' => 'warn',
                    'model_availability' => 'unknown',
                    'functional' => 'warn',
                ],
                'model_found' => null,
            ];
        }

        if ($httpCode < 200 || $httpCode >= 300) {
            return [
                'status' => $httpCode >= 500 ? 'unavailable' : 'degraded',
                'summary' => (string) ($probeRes['error'] ?? ('HTTP '.$httpCode)),
                'checks' => [
                    'dns' => $dnsCheck,
                    'connectivity' => 'ok',
                    'tls' => $tlsCheck,
                    'authentication' => 'unknown',
                    'model_availability' => 'unknown',
                    'functional' => 'fail',
                ],
                'model_found' => null,
            ];
        }

        // HTTP 2xx: credentials accepted! Verify configured model exists in returned catalog (best effort)
        $modelFound = null;
        $body = is_string($probeRes['body'] ?? null) ? $probeRes['body'] : '';
        if ($model !== '' && $body !== '') {
            $decoded = json_decode($body, true);
            if (is_array($decoded)) {
                $available = self::extractModelIds($decoded);
                if ($available !== []) {
                    $modelFound = self::matchesModelId($model, $available);
                }
            }
        }

        $modelCheck = $modelFound === false ? 'warn' : ($modelFound === true ? 'ok' : ($model === '' ? 'na' : 'ok'));
        $degraded = $modelFound === false || $tlsCheck === 'warn' || $latency >= 2500;
        $status = $degraded ? 'degraded' : 'operational';

        $summary = $modelFound === false
            ? sprintf('Auth OK, but configured model "%s" not found in provider list · %d ms', $model, $latency)
            : sprintf('%s · auth verified%s · %d ms', (string) ($target['description'] ?? 'LLM API'), $modelFound === true ? ' · model ready' : '', $latency);

        return [
            'status' => $status,
            'summary' => $summary,
            'checks' => [
                'dns' => $dnsCheck,
                'connectivity' => 'ok',
                'tls' => $tlsCheck,
                'authentication' => 'ok',
                'model_availability' => $modelCheck,
                'functional' => $modelFound === false ? 'warn' : 'ok',
            ],
            'model_found' => $modelFound,
        ];
    }

    /**
     * Probe either a configured Local LLM or LibreNMS AI's external cloud LLM API with real auth headers.
     *
     * @param array<string, mixed> $hubSettings
     * @param array<string, mixed> $aiSettings
     * @return array<string, mixed>
     */
    private function probeLlmEndpoint(array $hubSettings, array $aiSettings, ?string $aiSettingsUrl = null): array
    {
        $envKey = $this->envOrConfig('ai_plugin.llm_api_key', 'AI_LLM_API_KEY');
        $target = self::resolveLlmTarget($hubSettings, $aiSettings, $envKey);

        $credDates = is_array($hubSettings['credential_dates'] ?? null) ? $hubSettings['credential_dates'] : [];
        $credRot = self::evaluateCredentialRotation(
            isset($credDates['local_llm']) ? (string) $credDates['local_llm'] : null,
            (int) ($hubSettings['credential_rotation_days'] ?? 90),
            (int) ($hubSettings['credential_warn_days'] ?? 14),
        );

        if (! $target['configured']) {
            return [
                'key' => 'local_llm',
                'name' => $target['name'],
                'category' => 'infrastructure',
                'status' => 'disabled',
                'summary' => 'No local or external LLM configured',
                'checks' => ['dns' => 'na', 'connectivity' => 'na', 'tls' => 'na', 'authentication' => 'na', 'model_availability' => 'na', 'functional' => 'na'],
                'functional_label' => 'Model inference endpoint',
                'latency_ms' => null,
                'p95_latency_ms' => null,
                'error_count_1h' => 0,
                'version' => null,
                'last_success_at' => null,
                'credential_rotation' => $credRot,
                'url' => null,
                'settings_url' => $aiSettingsUrl,
            ];
        }

        $apiKey = $this->resolveLlmApiKey($aiSettings, $envKey);
        $provider = strtolower(trim((string) ($aiSettings['llm_provider'] ?? '')));
        $authHeaders = self::buildLlmAuthHeaders($provider, $target['base_url'], $apiKey);
        $sentAuth = $authHeaders !== [];

        $timeout = (int) ($hubSettings['probe_timeout_seconds'] ?? 3);
        $verifySsl = (bool) ($hubSettings['probe_verify_ssl'] ?? true);
        $allowPrivate = (bool) ($hubSettings['probe_allow_private_ips'] ?? true);

        $res = null;
        foreach ($target['probe_urls'] as $candidateUrl) {
            $res = $this->prober->probe($candidateUrl, max(4, $timeout), $verifySsl, $allowPrivate, $authHeaders, true);
            if ($res['http_code'] > 0 && $res['http_code'] !== 404) {
                break;
            }
        }
        $res ??= ['ok' => false, 'status' => 'down', 'dns_ok' => false, 'tls_ok' => null, 'http_code' => 0, 'latency_ms' => 0, 'tls_days_remaining' => null, 'body' => null, 'error' => 'Unreachable'];

        $eval = self::evaluateLlmProbeResult($target, $res, $sentAuth);
        $isOperational = $eval['status'] === 'operational';

        // Local LLM extended telemetry (Ollama /api/ps loaded models + last investigation timestamp)
        $localMetrics = null;
        if ($target['is_local']) {
            $localMetrics = $this->collectLocalLlmMetrics($target, $res, $timeout, $verifySsl, $allowPrivate);
        }

        return [
            'key' => 'local_llm',
            'name' => $target['name'],
            'category' => 'infrastructure',
            'status' => $eval['status'],
            'summary' => $eval['summary'],
            'checks' => $eval['checks'],
            'functional_label' => $target['is_local']
                ? ('Local inference · '.($localMetrics['model_loaded'] ? 'model loaded' : ($target['model'] ?: 'ready')))
                : 'Auth & model catalog verified',
            'local_llm_metrics' => $localMetrics,
            'latency_ms' => $res['latency_ms'],
            'p95_latency_ms' => $res['latency_ms'],
            'error_count_1h' => $isOperational ? 0 : 1,
            'version' => null,
            'last_success_at' => $isOperational ? gmdate('c') : null,
            'credential_rotation' => $credRot,
            'tls_days_remaining' => $res['tls_days_remaining'],
            'url' => $target['base_url'],
            'settings_url' => $aiSettingsUrl,
        ];
    }

    /** @return array<int, string> */
    public static function buildLlmAuthHeaders(string $provider, string $baseUrl, string $apiKey): array
    {
        if ($apiKey === '') {
            return [];
        }
        $host = strtolower((string) (parse_url($baseUrl, PHP_URL_HOST) ?? ''));
        if ($provider === 'gemini' || str_contains($host, 'generativelanguage.googleapis.com')) {
            return ['x-goog-api-key: '.$apiKey, 'Accept: application/json'];
        }
        if ($provider === 'anthropic' || str_contains($host, 'anthropic.com')) {
            return ['x-api-key: '.$apiKey, 'anthropic-version: 2023-06-01', 'Accept: application/json'];
        }

        return ['Authorization: Bearer '.$apiKey, 'Accept: application/json'];
    }

    /** @param array<string, mixed> $decoded @return array<int, string> */
    private static function extractModelIds(array $decoded): array
    {
        $ids = [];
        // OpenAI / vLLM / LiteLLM / OpenRouter / Anthropic: { "data": [ { "id": "..." } ] }
        if (isset($decoded['data']) && is_array($decoded['data'])) {
            foreach ($decoded['data'] as $m) {
                if (is_array($m) && ! empty($m['id'])) {
                    $ids[] = (string) $m['id'];
                }
            }
        }
        // Gemini & Ollama: { "models": [ { "name": "models/gemini-..." | "llama3.1:8b" } ] }
        if (isset($decoded['models']) && is_array($decoded['models'])) {
            foreach ($decoded['models'] as $m) {
                if (is_array($m) && ! empty($m['name'])) {
                    $ids[] = (string) preg_replace('#^models/#', '', (string) $m['name']);
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /** @param array<int, string> $available */
    private static function matchesModelId(string $configured, array $available): bool
    {
        $needle = strtolower(trim($configured));
        foreach ($available as $id) {
            $cand = strtolower(trim($id));
            if ($cand === $needle || str_starts_with($cand, $needle.':') || str_starts_with($needle, $cand.':')) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $aiSettings */
    private function resolveLlmApiKey(array $aiSettings, string $envKey): string
    {
        if (! empty($aiSettings['llm_api_key_encrypted']) && is_string($aiSettings['llm_api_key_encrypted'])) {
            try {
                if (class_exists(Crypt::class)) {
                    $dec = Crypt::decryptString($aiSettings['llm_api_key_encrypted']);
                    if (trim($dec) !== '') {
                        return trim($dec);
                    }
                }
            } catch (Throwable) {
                // Non-fatal
            }
        }
        $plain = trim((string) ($aiSettings['llm_api_key'] ?? ''));

        return $plain !== '' ? $plain : trim($envKey);
    }

    /**
     * Collect local LLM operational telemetry (Ollama `/api/ps` active models + last investigation time).
     *
     * @param array<string, mixed> $target
     * @param array<string, mixed> $probeRes
     * @return array{active_model:?string, model_loaded:bool, loaded_models:array<int, string>, latency_ms:int, last_successful_investigation:?string}
     */
    private function collectLocalLlmMetrics(array $target, array $probeRes, int $timeout, bool $verifySsl, bool $allowPrivate): array
    {
        $loaded = [];
        $parsed = parse_url((string) $target['base_url']);
        if (is_array($parsed) && ! empty($parsed['scheme']) && ! empty($parsed['host'])) {
            $origin = $parsed['scheme'].'://'.$parsed['host'].(isset($parsed['port']) ? ':'.$parsed['port'] : '');
            $ps = $this->prober->probe($origin.'/api/ps', min(2, $timeout), $verifySsl, $allowPrivate, [], true);
            if ($ps['http_code'] === 200 && is_string($ps['body'])) {
                $dec = json_decode($ps['body'], true);
                if (is_array($dec) && isset($dec['models']) && is_array($dec['models'])) {
                    foreach ($dec['models'] as $m) {
                        if (is_array($m) && ! empty($m['name'])) {
                            $loaded[] = (string) $m['name'];
                        }
                    }
                }
            }
        }

        $lastInv = null;
        try {
            $ts = DB::table('ops_hub_site_snapshots')->max('refreshed_at');
            if ($ts) {
                $lastInv = (string) $ts;
            }
        } catch (Throwable) {
            // Non-fatal
        }

        $configuredModel = trim((string) ($target['model'] ?? ''));
        $activeModel = $loaded[0] ?? ($configuredModel !== '' ? $configuredModel : null);

        return [
            'active_model' => $activeModel,
            'model_loaded' => $loaded !== [],
            'loaded_models' => $loaded,
            'latency_ms' => (int) ($probeRes['latency_ms'] ?? 0),
            'last_successful_investigation' => $lastInv,
        ];
    }

    /** @param array<string, mixed> $hubSettings @param array<string, mixed> $aiSettings */
    private function resolveMcpUrl(array $hubSettings, array $aiSettings): string
    {
        $explicit = trim((string) ($hubSettings['mcp_gateway_url'] ?? ''));

        return $explicit !== '' ? $explicit : trim((string) ($aiSettings['mcp_url'] ?? ''));
    }

    private function envOrConfig(string $configKey, string $envKey): string
    {
        if (function_exists('config')) {
            try {
                $val = config($configKey);
                if (is_string($val) && trim($val) !== '') {
                    return trim($val);
                }
            } catch (Throwable) {
                // Ignore
            }
        }
        $env = getenv($envKey);

        return is_string($env) ? trim($env) : '';
    }
}

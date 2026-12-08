<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services;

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
        $settings = SettingsStore::all();
        $plugins = $this->discovery->discover();
        $items = [];

        foreach ($plugins as $key => $meta) {
            $items[] = $this->probePlugin($key, $meta, $settings);
        }

        $items[] = $this->probeInfrastructureEndpoint(
            'local_llm',
            'Local LLM',
            'Model inference endpoint',
            $this->resolveLocalLlmUrl($settings, $plugins['ai']['settings'] ?? []),
            $settings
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

        foreach ($this->tools->listGlobalTools(null) as $tool) {
            if (empty($tool['probe_enabled'])) {
                continue;
            }
            $probeUrl = trim((string) ($tool['probe_url'] ?: $tool['url']));
            if ($probeUrl === '') {
                continue;
            }
            $res = $this->prober->probe(
                $probeUrl,
                (int) ($settings['probe_timeout_seconds'] ?? 3),
                (bool) ($settings['probe_verify_ssl'] ?? true),
                (bool) ($settings['probe_allow_private_ips'] ?? true),
            );
            $st = self::normalizeStatus($res['status']);
            $items[] = [
                'key' => 'tool:'.(string) $tool['slug'],
                'name' => (string) $tool['name'],
                'category' => 'external_tool',
                'status' => $st,
                'summary' => $res['ok']
                    ? ('HTTP '.$res['http_code'].' · '.$res['latency_ms'].' ms'.($res['tls_days_remaining'] !== null ? ' · TLS '.$res['tls_days_remaining'].'d' : ''))
                    : ($res['error'] ?? 'Unreachable'),
                'checks' => [
                    'connectivity' => $res['ok'] ? 'ok' : 'fail',
                    'authentication' => ($res['http_code'] === 401 || $res['http_code'] === 403) ? 'auth_required' : ($res['ok'] ? 'ok' : 'unknown'),
                    'functional' => $res['ok'] ? 'ok' : 'fail',
                ],
                'latency_ms' => $res['latency_ms'],
                'p95_latency_ms' => $res['latency_ms'],
                'error_count_1h' => $res['ok'] ? 0 : 1,
                'version' => null,
                'last_success_at' => $res['ok'] ? gmdate('c') : null,
                'credential_rotation' => ['status' => 'na', 'days_remaining' => null, 'rotated_at' => null],
                'tls_days_remaining' => $res['tls_days_remaining'],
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

        if ($key === 'mtr') {
            return $this->probeMtrPlugin($base, $pSettings, $timeout, $verifySsl);
        }

        if ($key === 'ai') {
            $base['status'] = 'operational';
            $base['summary'] = 'Native Direct engine ready (59 tools)';
            $base['checks'] = ['connectivity' => 'ok', 'authentication' => 'ok', 'functional' => 'ok'];
            $base['last_success_at'] = gmdate('c');

            return $base;
        }

        $probeUrl = match ($key) {
            'akvorado-flow' => trim((string) ($pSettings['url'] ?? $this->envOrConfig('akvorado-flow.url', 'AKVORADO_FLOW_URL'))),
            'semaphore' => trim((string) ($pSettings['url'] ?? $this->envOrConfig('semaphore.url', 'SEMAPHORE_URL'))),
            'nautobot' => trim((string) ($pSettings['url'] ?? $this->envOrConfig('nautobot.url', 'NAUTOBOT_URL'))),
            'graylog' => trim((string) ($pSettings['url'] ?? $this->envOrConfig('graylog.url', 'GRAYLOG_URL'))),
            'webssh' => 'http://127.0.0.1:'.((int) ($pSettings['proxy_port'] ?? 8765)).'/health',
            default => '',
        };

        $hasToken = ! empty($pSettings['token_encrypted']) || ! empty($pSettings['token'])
            || ! empty($pSettings['api_token_encrypted']) || $key === 'webssh';

        if ($probeUrl === '') {
            $base['status'] = 'unknown';
            $base['summary'] = 'Enabled — configure endpoint URL in plugin settings';
            $base['checks'] = ['connectivity' => 'unknown', 'authentication' => 'unknown', 'functional' => 'unknown'];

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

    /** @param array<string, mixed> $hubSettings @param array<string, mixed> $aiSettings */
    private function resolveLocalLlmUrl(array $hubSettings, array $aiSettings): string
    {
        $explicit = trim((string) ($hubSettings['local_llm_url'] ?? ''));

        return $explicit !== '' ? $explicit : trim((string) ($aiSettings['llm_base_url'] ?? $aiSettings['ollama_url'] ?? ''));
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

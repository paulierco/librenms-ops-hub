<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Tests;

use LibreNMS\Plugins\OpsHub\Services\IntegrationHealthService;
use PHPUnit\Framework\TestCase;

final class IntegrationHealthServiceTest extends TestCase
{
    public function testCredentialRotationEvaluation(): void
    {
        $now = strtotime('2026-12-08 00:00:00 UTC');

        $ok = IntegrationHealthService::evaluateCredentialRotation('2026-11-20', 90, 14, $now);
        self::assertSame('ok', $ok['status']);
        self::assertSame(72, $ok['days_remaining']);

        $warn = IntegrationHealthService::evaluateCredentialRotation('2026-09-20', 90, 14, $now);
        self::assertSame('warning', $warn['status']);

        $overdue = IntegrationHealthService::evaluateCredentialRotation('2026-08-01', 90, 14, $now);
        self::assertSame('overdue', $overdue['status']);
        self::assertLessThanOrEqual(0, $overdue['days_remaining']);
    }

    public function testDisabledIntegrationsExcludedFromActiveTotal(): void
    {
        $sum = IntegrationHealthService::summarize([
            ['key' => 'akvorado-flow', 'status' => 'operational'],
            ['key' => 'nautobot', 'status' => 'degraded'],
            ['key' => 'webssh', 'status' => 'disabled'],
            ['key' => 'graylog', 'status' => 'not_installed'],
        ]);

        self::assertSame(4, $sum['total']);
        self::assertSame(2, $sum['active_total']);
        self::assertSame(1, $sum['operational']);
        self::assertSame(1, $sum['degraded']);
        self::assertSame(2, $sum['disabled']);
    }

    public function testPrometheusExpositionFormatting(): void
    {
        $prom = IntegrationHealthService::toPrometheus([
            ['key' => 'nautobot', 'category' => 'plugin', 'status' => 'operational', 'latency_ms' => 42],
            ['key' => 'mtr', 'category' => 'plugin', 'status' => 'degraded', 'latency_ms' => 180],
        ]);

        self::assertStringContainsString('librenms_opshub_integration_status{integration="nautobot",category="plugin"} 1', $prom);
        self::assertStringContainsString('librenms_opshub_integration_status{integration="mtr",category="plugin"} 0.5', $prom);
        self::assertStringContainsString('librenms_opshub_integration_latency_ms{integration="nautobot",category="plugin"} 42', $prom);
    }

    public function testWebsshHealthUrlUsesHealthzEndpoint(): void
    {
        self::assertSame(
            'http://127.0.0.1:8765/healthz',
            IntegrationHealthService::resolveWebsshHealthUrl([]),
        );
        self::assertSame(
            'http://127.0.0.1:9000/healthz',
            IntegrationHealthService::resolveWebsshHealthUrl([], 'http://127.0.0.1:9000/'),
        );
        self::assertSame(
            'http://10.0.0.5:8765/healthz',
            IntegrationHealthService::resolveWebsshHealthUrl(['proxy_internal_url' => 'http://10.0.0.5:8765/health']),
        );
    }

    public function testLlmTargetClassifiesCloudApiVsLocalLlm(): void
    {
        // External Gemini API configured via LibreNMS AI
        $gemini = IntegrationHealthService::resolveLlmTarget([], [
            'llm_provider' => 'gemini',
            'llm_base_url' => 'https://generativelanguage.googleapis.com/v1beta',
            'llm_model' => 'gemini-2.5-flash',
            'llm_api_key_encrypted' => 'enc-secret',
        ]);
        self::assertTrue($gemini['configured']);
        self::assertFalse($gemini['is_local']);
        self::assertSame('LLM API (Gemini)', $gemini['name']);
        self::assertSame(['https://generativelanguage.googleapis.com/v1beta/models'], $gemini['probe_urls']);
        self::assertTrue($gemini['has_api_key']);

        // External OpenAI API configured via LibreNMS AI
        $openai = IntegrationHealthService::resolveLlmTarget([], [
            'llm_provider' => 'openai_compatible',
            'llm_base_url' => 'https://api.openai.com/v1',
            'llm_model' => 'gpt-4o-mini',
            'llm_api_key_encrypted' => 'enc-secret',
        ]);
        self::assertFalse($openai['is_local']);
        self::assertSame('LLM API (OpenAI)', $openai['name']);
        self::assertSame(['https://api.openai.com/v1/models'], $openai['probe_urls']);

        // External Anthropic API without /v1 suffix
        $anthropic = IntegrationHealthService::resolveLlmTarget([], [
            'llm_provider' => 'anthropic',
            'llm_base_url' => 'https://api.anthropic.com',
            'llm_api_key_encrypted' => 'enc-secret',
        ]);
        self::assertFalse($anthropic['is_local']);
        self::assertSame('LLM API (Anthropic)', $anthropic['name']);
        self::assertSame(['https://api.anthropic.com/v1/models'], $anthropic['probe_urls']);

        // Local Ollama instance
        $ollama = IntegrationHealthService::resolveLlmTarget([], [
            'llm_provider' => 'openai_compatible',
            'llm_base_url' => 'http://127.0.0.1:11434/v1',
            'llm_model' => 'llama3.1:8b',
        ]);
        self::assertTrue($ollama['is_local']);
        self::assertSame('Local LLM', $ollama['name']);
        self::assertSame(['http://127.0.0.1:11434/v1/models', 'http://127.0.0.1:11434/v1'], $ollama['probe_urls']);

        // Unconfigured
        $none = IntegrationHealthService::resolveLlmTarget([], []);
        self::assertFalse($none['configured']);
    }

    public function testDependencyImpactGraphExplainsNautobotFailureAndCoverage(): void
    {
        $graph = IntegrationHealthService::buildDependencyImpactGraph([
            ['key' => 'librenms_core', 'name' => 'LibreNMS Core DB & Pollers', 'status' => 'operational'],
            ['key' => 'nautobot', 'name' => 'Nautobot', 'status' => 'unavailable', 'summary' => 'Connection timed out'],
            ['key' => 'graylog', 'name' => 'Graylog', 'status' => 'operational'],
            ['key' => 'webssh', 'name' => 'WebSSH', 'status' => 'disabled'],
        ]);

        self::assertSame('partially_operational', $graph['ops_hub_status']);
        self::assertSame('reduced', $graph['ai_evidence_coverage']);
        self::assertSame(67, $graph['coverage_pct']);
        self::assertCount(1, $graph['affected_integrations']);
        self::assertSame('nautobot', $graph['affected_integrations'][0]['key']);
        self::assertContains('Physical documentation stale', $graph['affected_integrations'][0]['consequences']);
        self::assertContains('Cable traces unavailable', $graph['affected_integrations'][0]['consequences']);
        self::assertContains('Lifecycle information unavailable', $graph['affected_integrations'][0]['consequences']);
        self::assertContains('SNMP, Device & Poller Telemetry', $graph['trustworthy_dimensions']);
        self::assertContains('Centralized Syslog & Event Correlation', $graph['trustworthy_dimensions']);
        self::assertStringContainsString('flowchart TD', $graph['mermaid']);
        self::assertStringContainsString('Nautobot unavailable', $graph['mermaid']);
        self::assertStringContainsString('Ops Hub partially operational', $graph['mermaid']);
        self::assertStringContainsString('AI reports reduced evidence coverage', $graph['mermaid']);
    }

    public function testDependencyImpactGraphFullOperationalAndRegionHelper(): void
    {
        $graph = IntegrationHealthService::buildDependencyImpactGraph([
            ['key' => 'librenms_core', 'name' => 'LibreNMS Core DB & Pollers', 'status' => 'operational'],
            ['key' => 'nautobot', 'name' => 'Nautobot', 'status' => 'operational'],
        ]);

        self::assertSame('operational', $graph['ops_hub_status']);
        self::assertSame('full', $graph['ai_evidence_coverage']);
        self::assertSame(100, $graph['coverage_pct']);
        self::assertSame([], $graph['affected_integrations']);
        self::assertStringContainsString('Ops Hub fully operational', $graph['mermaid']);

        self::assertSame('EMEA', IntegrationHealthService::resolveSiteRegion(['region' => 'EMEA', 'location_name' => 'Site-A']));
        self::assertSame('West', IntegrationHealthService::resolveSiteRegion(['location_name' => 'West - Core DC']));
    }
}

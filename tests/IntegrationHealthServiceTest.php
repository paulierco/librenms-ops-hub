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
}

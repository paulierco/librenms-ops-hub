<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Tests;

use LibreNMS\Plugins\OpsHub\Services\SiteHealthScorer;
use PHPUnit\Framework\TestCase;

final class SiteHealthScorerTest extends TestCase
{
    public function testHealthySiteScores100(): void
    {
        $res = SiteHealthScorer::evaluate([
            'devices_monitored' => 124,
            'devices_down' => 0,
            'core_total' => 2,
            'core_down' => 0,
            'alerts_active' => 0,
            'alerts_critical' => 0,
        ]);

        self::assertSame(100, $res['score']);
        self::assertSame('healthy', $res['status']);
        self::assertNull($res['override']);
        self::assertCount(7, $res['dimensions']);
    }

    public function testCriticalAlertNeverClassifiedAsHealthy(): void
    {
        // Regression test for Bocsig / Ineu-Hotel live screenshot bug
        $res = SiteHealthScorer::evaluate([
            'devices_monitored' => 20,
            'devices_down' => 0,
            'alerts_active' => 1,
            'alerts_critical' => 1,
        ]);

        self::assertSame('degraded', $res['status']);
        self::assertLessThanOrEqual(80, $res['score']);
        self::assertSame('Critical alert active', $res['override']);
    }

    public function testCoreSwitchDownForcesCriticalOverride(): void
    {
        $res = SiteHealthScorer::evaluate([
            'devices_monitored' => 100,
            'devices_down' => 1,
            'core_total' => 2,
            'core_down' => 1,
            'alerts_active' => 2,
            'alerts_critical' => 1,
        ]);

        self::assertSame('critical', $res['status']);
        self::assertLessThanOrEqual(55, $res['score']);
        self::assertSame('Core switch down', $res['primary_issue']);
    }

    public function testStaleMonitoringForcesUnknownAndMaintenanceForcesMaintenance(): void
    {
        $stale = SiteHealthScorer::evaluate([
            'devices_monitored' => 10,
            'stale_devices' => 10,
        ]);
        self::assertSame('unknown', $stale['status']);
        self::assertNull($stale['score']);

        $maint = SiteHealthScorer::evaluate([
            'devices_monitored' => 10,
            'devices_down' => 2,
            'in_maintenance' => true,
        ]);
        self::assertSame('maintenance', $maint['status']);
    }

    public function testZeroMonitoredDevicesReturnsUnmonitoredAndNullScore(): void
    {
        // Regression test: Arad - Mokador (0/0 monitored, 21 disabled) must NEVER be 100/100 Healthy
        $res = SiteHealthScorer::evaluate([
            'devices_monitored' => 0,
            'devices_disabled' => 21,
        ]);

        self::assertSame('unmonitored', $res['status']);
        self::assertNull($res['score']);
        self::assertSame('Unmonitored site', $res['primary_issue']);
    }
}

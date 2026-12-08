<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Tests;

use LibreNMS\Plugins\OpsHub\Services\SiteAggregatorService;
use LibreNMS\Plugins\OpsHub\Services\SiteHealthScorer;
use PHPUnit\Framework\TestCase;

final class CanonicalSiteScoringTest extends TestCase
{
    public function testCoreSwitchFailureScoresCriticalConsistently(): void
    {
        $now = strtotime('2026-12-08 17:00:00 UTC');
        $fresh = gmdate('Y-m-d H:i:s', $now - 60);

        $devices = [
            ['device_id' => 1, 'hostname' => 'factory-a-core-01', 'sysName' => 'factory-a-core-01', 'status' => 0, 'disabled' => 0, 'ignore' => 0, 'last_polled' => $fresh],
        ];
        for ($i = 2; $i <= 25; $i++) {
            $devices[] = [
                'device_id' => $i,
                'hostname' => "factory-a-acc-{$i}",
                'sysName' => "factory-a-acc-{$i}",
                'status' => 1,
                'disabled' => 0,
                'ignore' => 0,
                'last_polled' => $fresh,
            ];
        }

        $res = SiteAggregatorService::evaluateCanonicalSite(
            $devices,
            ['active' => 1, 'critical' => 1, 'earliest_at' => $fresh],
            ['wan_total' => 2, 'wan_degraded' => 0, 'wan_down' => 0, 'error_ports' => 0, 'saturated_ports' => 0],
            0,
            100.0,
            SiteHealthScorer::DEFAULT_WEIGHTS,
            $now,
        );

        self::assertSame(1, $res['core_total']);
        self::assertSame(1, $res['core_down']);
        self::assertSame('critical', $res['eval']['status']);
        self::assertLessThanOrEqual(55, $res['eval']['score']);
        self::assertSame('Core/distribution switch down', $res['eval']['override']);
    }

    public function testAccessSwitchFailureScoresDegradedNotCritical(): void
    {
        $now = strtotime('2026-12-08 17:00:00 UTC');
        $fresh = gmdate('Y-m-d H:i:s', $now - 60);

        $devices = [
            ['device_id' => 1, 'hostname' => 'factory-a-core-01', 'sysName' => 'factory-a-core-01', 'status' => 1, 'disabled' => 0, 'ignore' => 0, 'last_polled' => $fresh],
            ['device_id' => 2, 'hostname' => 'factory-a-acc-01', 'sysName' => 'factory-a-acc-01', 'status' => 0, 'disabled' => 0, 'ignore' => 0, 'last_polled' => $fresh],
        ];
        for ($i = 3; $i <= 25; $i++) {
            $devices[] = [
                'device_id' => $i,
                'hostname' => "factory-a-acc-{$i}",
                'sysName' => "factory-a-acc-{$i}",
                'status' => 1,
                'disabled' => 0,
                'ignore' => 0,
                'last_polled' => $fresh,
            ];
        }

        $res = SiteAggregatorService::evaluateCanonicalSite(
            $devices,
            ['active' => 1, 'critical' => 0, 'earliest_at' => $fresh],
            ['wan_total' => 2, 'wan_degraded' => 0, 'wan_down' => 0, 'error_ports' => 0, 'saturated_ports' => 0],
            0,
            95.0,
            SiteHealthScorer::DEFAULT_WEIGHTS,
            $now,
        );

        self::assertSame(1, $res['core_total']);
        self::assertSame(0, $res['core_down']);
        self::assertSame('degraded', $res['eval']['status']);
    }

    public function testBackupComplianceAndResourcesAffectCanonicalScore(): void
    {
        $now = strtotime('2026-12-08 17:00:00 UTC');
        $fresh = gmdate('Y-m-d H:i:s', $now - 60);
        $devices = [
            ['device_id' => 1, 'hostname' => 'sw-01', 'sysName' => 'sw-01', 'status' => 1, 'disabled' => 0, 'ignore' => 0, 'last_polled' => $fresh],
        ];

        $healthy = SiteAggregatorService::evaluateCanonicalSite(
            $devices,
            ['active' => 0, 'critical' => 0, 'earliest_at' => null],
            ['wan_total' => 0, 'wan_degraded' => 0, 'wan_down' => 0, 'error_ports' => 0, 'saturated_ports' => 0],
            0,
            100.0,
            SiteHealthScorer::DEFAULT_WEIGHTS,
            $now,
        );
        $degradedResources = SiteAggregatorService::evaluateCanonicalSite(
            $devices,
            ['active' => 0, 'critical' => 0, 'earliest_at' => null],
            ['wan_total' => 0, 'wan_degraded' => 0, 'wan_down' => 0, 'error_ports' => 0, 'saturated_ports' => 0],
            5,
            50.0,
            SiteHealthScorer::DEFAULT_WEIGHTS,
            $now,
        );

        self::assertSame(100, $healthy['eval']['score']);
        self::assertLessThan($healthy['eval']['score'], $degradedResources['eval']['score']);
    }
}

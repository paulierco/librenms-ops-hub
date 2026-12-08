<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Tests;

use LibreNMS\Plugins\OpsHub\Services\PerformanceMonitorService;
use LibreNMS\Plugins\OpsHub\Services\ScaleBenchmarkService;
use LibreNMS\Plugins\OpsHub\Services\SnapshotStore;
use PHPUnit\Framework\TestCase;

final class ScalabilityV011Test extends TestCase
{
    public function testDeterministicHourlyAndDailyHistoryRollupsAggregateAccurately(): void
    {
        $raw = [
            ['location_id' => 10, 'health_score' => 100, 'devices_down' => 0, 'alerts_active' => 0, 'recorded_at' => '2026-12-08 10:05:00'],
            ['location_id' => 10, 'health_score' => 80, 'devices_down' => 1, 'alerts_active' => 2, 'recorded_at' => '2026-12-08 10:15:00'],
            ['location_id' => 10, 'health_score' => 90, 'devices_down' => 0, 'alerts_active' => 1, 'recorded_at' => '2026-12-08 11:05:00'],
        ];

        $hourly = SnapshotStore::computeRollups($raw, 'hourly');
        self::assertCount(2, $hourly);
        self::assertSame('2026-12-08 10:00:00', $hourly[0]['bucket_start']);
        self::assertSame(90.0, $hourly[0]['avg_score']);
        self::assertSame(80, $hourly[0]['min_score']);
        self::assertSame(100, $hourly[0]['max_score']);
        self::assertSame(1, $hourly[0]['max_devices_down']);
        self::assertSame(2, $hourly[0]['max_active_alerts']);
        self::assertSame(2, $hourly[0]['sample_count']);

        $daily = SnapshotStore::computeRollups($raw, 'daily');
        self::assertCount(1, $daily);
        self::assertSame('2026-12-08 00:00:00', $daily[0]['bucket_start']);
        self::assertSame(90.0, $daily[0]['avg_score']);
        self::assertSame(3, $daily[0]['sample_count']);
    }

    public function testPerformanceMonitorComputesPercentilesAndSloStatus(): void
    {
        $samples = [
            ['ms' => 120],
            ['ms' => 180],
            ['ms' => 240],
            ['ms' => 310],
            ['ms' => 420],
        ];
        $ok = PerformanceMonitorService::summarizeOperation('overview_load', PerformanceMonitorService::TARGETS['overview_load'], $samples);
        self::assertSame('ok', $ok['status']);
        self::assertSame(240, $ok['p50_ms']);
        self::assertSame(420, $ok['p95_ms']);
        self::assertSame(100.0, $ok['slo_pass_pct']);

        $slowSamples = [
            ['ms' => 650],
            ['ms' => 700],
            ['ms' => 810],
        ];
        $breached = PerformanceMonitorService::summarizeOperation('overview_load', PerformanceMonitorService::TARGETS['overview_load'], $slowSamples);
        self::assertSame('breached', $breached['status']);
        self::assertSame(0.0, $breached['slo_pass_pct']);
    }

    public function testSchedulerSelfMonitorFlagsHealthyDelayedAndMissedJobs(): void
    {
        $now = strtotime('2026-12-08 12:00:00 UTC');
        $heartbeats = [
            'ops-hub:refresh-sites' => ['status' => 'ok', 'last_run_at' => gmdate('c', $now - 120), 'message' => '600 sites in 2400ms'],
            'ops-hub:refresh-health' => ['status' => 'ok', 'last_run_at' => gmdate('c', $now - 500), 'message' => '8 ok'], // delayed (> 1.5 * 300s)
            'ops-hub:prune-history' => ['status' => 'ok', 'last_run_at' => gmdate('c', $now - 3600), 'message' => 'hourly=600'],
        ];

        $res = PerformanceMonitorService::evaluateSchedulerHealth($heartbeats, ['schedule_enabled' => true, 'schedule_interval_minutes' => 5], $now);
        self::assertSame('degraded', $res['status']);
        self::assertSame(0, $res['missed_count']);
        self::assertSame(1, $res['delayed_count']);

        // Missing refresh-sites heartbeat -> missed
        $missedRes = PerformanceMonitorService::evaluateSchedulerHealth([], ['schedule_enabled' => true, 'schedule_interval_minutes' => 5], $now);
        self::assertSame('missed', $missedRes['status']);
        self::assertGreaterThanOrEqual(3, $missedRes['missed_count']);
    }

    public function testSyntheticProductionScaleBenchmarkPasses600Sites10000Devices1200Alerts(): void
    {
        $bench = ScaleBenchmarkService::run(600, 10000, 1200);

        self::assertTrue($bench['all_passed'], 'Synthetic 600-site / 10k-device / 1200-alert benchmark exceeded SLO target');
        self::assertCount(4, $bench['stages']);
        self::assertLessThan(5000, $bench['total_ms']);
    }
}

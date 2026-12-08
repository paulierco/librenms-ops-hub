<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Tests;

use LibreNMS\Plugins\OpsHub\Services\SiteHealthScorer;
use PHPUnit\Framework\TestCase;

final class SiteHealthScorerTest extends TestCase
{
    public function testHealthySiteScores100(): void
    {
        $penalties = SiteHealthScorer::penaltiesFromMetrics([
            'devices_total' => 124,
            'devices_down' => 0,
            'alerts_active' => 0,
            'alerts_critical' => 0,
            'wan_total' => 2,
            'wan_degraded' => 0,
        ]);

        $res = SiteHealthScorer::score($penalties);
        self::assertSame(100, $res['score']);
        self::assertSame('healthy', $res['status']);
        self::assertSame([], $res['drivers']);
    }

    public function testDegradedFactoryProducesExpectedScoreAndSortedDrivers(): void
    {
        $penalties = SiteHealthScorer::penaltiesFromMetrics([
            'devices_total' => 124,
            'devices_down' => 2,
            'alerts_active' => 7,
            'alerts_critical' => 2,
            'wan_total' => 2,
            'wan_degraded' => 1,
            'compliance_pct' => 87,
            'documentation_pct' => 91,
        ]);

        $res = SiteHealthScorer::score($penalties);
        self::assertSame('degraded', $res['status']);
        self::assertGreaterThanOrEqual(60, $res['score']);
        self::assertLessThan(85, $res['score']);
        self::assertNotEmpty($res['drivers']);
        self::assertGreaterThanOrEqual($res['drivers'][1]['penalty'], $res['drivers'][0]['penalty']);
    }

    public function testCriticalOutageScoresBelow60(): void
    {
        $penalties = SiteHealthScorer::penaltiesFromMetrics([
            'devices_total' => 40,
            'devices_down' => 20,
            'alerts_active' => 15,
            'alerts_critical' => 8,
            'wan_total' => 2,
            'wan_degraded' => 2,
        ]);

        $res = SiteHealthScorer::score($penalties);
        self::assertSame('critical', $res['status']);
        self::assertLessThan(60, $res['score']);
    }
}

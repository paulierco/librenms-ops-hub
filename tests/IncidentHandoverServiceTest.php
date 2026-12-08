<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Tests;

use LibreNMS\Plugins\OpsHub\Services\IncidentHandoverService;
use PHPUnit\Framework\TestCase;

final class IncidentHandoverServiceTest extends TestCase
{
    public function testCorrelatesSiteAlertsAndPreservesRawAlerts(): void
    {
        $now = strtotime('2026-12-08 14:16:00 UTC');
        $raw = [
            ['alert_id' => 1, 'timestamp' => '2026-12-08 14:02:00', 'device_id' => 10, 'hostname' => 'arad-dist-01', 'device_status' => 0, 'location_id' => 5, 'site_name' => 'Arad', 'rule_name' => 'Device Down', 'severity' => 'critical'],
            ['alert_id' => 2, 'timestamp' => '2026-12-08 14:03:00', 'device_id' => 11, 'hostname' => 'arad-acc-01', 'device_status' => 0, 'location_id' => 5, 'site_name' => 'Arad', 'rule_name' => 'Device Down', 'severity' => 'critical'],
            ['alert_id' => 3, 'timestamp' => '2026-12-08 14:05:00', 'device_id' => 20, 'hostname' => 'tm-sw-01', 'device_status' => 1, 'location_id' => 9, 'site_name' => 'Timisoara', 'rule_name' => 'Port Errors', 'severity' => 'warning'],
        ];

        $res = IncidentHandoverService::correlateAlerts($raw, $now);

        self::assertSame(3, $res['raw_alert_count']);
        self::assertSame(2, $res['correlated_count']);
        self::assertSame(1, $res['critical_count']);
        self::assertSame('Arad', $res['incidents'][0]['site_name']);
        self::assertSame(2, $res['incidents'][0]['raw_alert_count']);
        self::assertSame('14m', $res['incidents'][0]['duration_human']);
        self::assertCount(2, $res['incidents'][0]['raw_alerts']);

        $md = IncidentHandoverService::buildMarkdownSummary('EMEA -> Americas', $res, [
            ['site_name' => 'Arad', 'note' => 'Distribution switch triage ongoing', 'owner' => 'paul'],
        ], []);
        self::assertStringContainsString('Global NOC Shift Handover (EMEA -> Americas)', $md);
        self::assertStringContainsString('Distribution switch triage ongoing', $md);
    }
}

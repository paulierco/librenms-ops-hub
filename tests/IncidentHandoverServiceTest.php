<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Tests;

use LibreNMS\Plugins\OpsHub\Services\IncidentHandoverService;
use PHPUnit\Framework\TestCase;

final class IncidentHandoverServiceTest extends TestCase
{
    public function testCorrelatesSiteAlertsWithHonestLifecycleAndEscalationReason(): void
    {
        $now = strtotime('2026-12-08 14:16:00 UTC');
        $raw = [
            ['alert_id' => 1, 'timestamp' => '2026-12-08 14:02:00', 'device_id' => 10, 'hostname' => 'arad-dist-01', 'device_status' => 0, 'location_id' => 5, 'site_name' => 'Arad', 'rule_name' => 'Device Down', 'severity' => 'warning'],
            ['alert_id' => 2, 'timestamp' => '2026-12-08 14:03:00', 'device_id' => 11, 'hostname' => 'arad-acc-01', 'device_status' => 0, 'location_id' => 5, 'site_name' => 'Arad', 'rule_name' => 'Device Down', 'severity' => 'warning'],
            ['alert_id' => 3, 'timestamp' => '2026-12-08 14:05:00', 'device_id' => 20, 'hostname' => 'tm-sw-01', 'device_status' => 0, 'location_id' => 9, 'site_name' => 'Timisoara', 'rule_name' => 'Device Down', 'severity' => 'critical'],
        ];

        $res = IncidentHandoverService::correlateAlerts($raw, $now, [
            'loc:5' => ['state' => 'investigating', 'owner' => 'paul', 'notes' => null],
        ]);

        self::assertSame(3, $res['raw_alert_count']);
        self::assertSame(2, $res['correlated_count']);
        self::assertSame(2, $res['critical_count']);
        self::assertSame(1, $res['new_count']);
        self::assertSame(1, $res['investigating_count']);

        // Multi-device Arad incident: persisted 'investigating' + escalation reason + probable common cause
        $arad = $res['incidents'][0];
        self::assertSame('Arad', $arad['site_name']);
        self::assertSame('investigating', $arad['status']);
        self::assertNotNull($arad['escalation_reason']);
        self::assertNotNull($arad['probable_root_cause']);
        self::assertCount(2, $arad['raw_alerts']);

        // Single-device Timisoara incident: defaults to 'new', confirmed symptom, root cause unknown (null)
        $tm = $res['incidents'][1];
        self::assertSame('new', $tm['status']);
        self::assertNull($tm['probable_root_cause']);
        self::assertStringContainsString('tm-sw-01', $tm['confirmed_symptom']);

        $md = IncidentHandoverService::buildMarkdownSummary('EMEA -> Americas', $res, [
            ['site_name' => 'Arad', 'note' => 'Distribution switch triage ongoing', 'owner' => 'paul'],
        ], []);
        self::assertStringContainsString('Global NOC Shift Handover (EMEA -> Americas)', $md);
        self::assertStringContainsString('Distribution switch triage ongoing', $md);
    }
}

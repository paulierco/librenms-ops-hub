<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Tests;

use LibreNMS\Plugins\OpsHub\Services\IncidentCorrelator;
use LibreNMS\Plugins\OpsHub\Services\IncidentHandoverService;
use LibreNMS\Plugins\OpsHub\Services\LanOperationsService;
use PHPUnit\Framework\TestCase;

final class IncidentHandoverServiceTest extends TestCase
{
    public function testCorrelatesTopologyLinkedAlertsWithHonestLifecycleAndEscalationReason(): void
    {
        $now = strtotime('2026-12-08 14:16:00 UTC');
        $raw = [
            ['alert_id' => 1, 'timestamp' => '2026-12-08 14:02:00', 'device_id' => 10, 'hostname' => 'arad-dist-01', 'device_status' => 0, 'location_id' => 5, 'site_name' => 'Arad', 'rule_name' => 'Device Down', 'severity' => 'warning'],
            ['alert_id' => 2, 'timestamp' => '2026-12-08 14:03:00', 'device_id' => 11, 'hostname' => 'arad-acc-01', 'device_status' => 0, 'location_id' => 5, 'site_name' => 'Arad', 'rule_name' => 'Device Down', 'severity' => 'warning'],
            ['alert_id' => 3, 'timestamp' => '2026-12-08 14:05:00', 'device_id' => 20, 'hostname' => 'tm-sw-01', 'device_status' => 0, 'location_id' => 9, 'site_name' => 'Timisoara', 'rule_name' => 'Device Down', 'severity' => 'critical'],
        ];

        $topology = [
            'parents_by_child' => [11 => [10]],
            'lldp_neighbors' => [10 => [11], 11 => [10]],
        ];

        // Open incident bound by independent fingerprint + alert ID
        $res = IncidentHandoverService::correlateAlerts($raw, $now, [
            [
                'id' => 42,
                'fingerprint' => 'loc:5:availability:root:10',
                'state' => IncidentHandoverService::STATE_INVESTIGATING,
                'assigned_engineer' => 'paul',
                'acknowledged_by' => 'paul',
                'servicenow_ticket' => 'INC0012345',
                'related_alert_ids' => [1, 2],
            ],
        ], $topology);

        self::assertSame(3, $res['raw_alert_count']);
        self::assertSame(2, $res['correlated_count']);
        self::assertSame(2, $res['critical_count']);
        self::assertSame(1, $res['new_count']);
        self::assertSame(1, $res['investigating_count']);

        $arad = $res['incidents'][0];
        self::assertSame('Arad', $arad['site_name']);
        self::assertSame('INC-000042', $arad['incident_id']);
        self::assertSame('investigating', $arad['status']);
        self::assertSame('INC0012345', $arad['servicenow_ticket']);
        self::assertNotNull($arad['escalation_reason']);
        self::assertStringContainsString('arad-dist-01', (string) $arad['probable_root_cause']);
        self::assertCount(2, $arad['raw_alerts']);

        // Single-device Timisoara incident defaults to 'new', root cause unknown (null)
        $tm = $res['incidents'][1];
        self::assertSame('new', $tm['status']);
        self::assertNull($tm['probable_root_cause']);
        self::assertStringContainsString('tm-sw-01', $tm['confirmed_symptom']);

        $md = IncidentHandoverService::buildMarkdownSummary('EMEA -> Americas', $res, [
            ['site_name' => 'Arad', 'note' => 'Distribution switch triage ongoing', 'owner' => 'paul'],
        ], []);
        self::assertStringContainsString('Global NOC Shift Handover (EMEA -> Americas)', $md);
        self::assertStringContainsString('INC0012345', $md);
    }

    public function testUnrelatedSimultaneousFactoryEventsStaySeparateIncidents(): void
    {
        $now = strtotime('2026-12-08 15:00:00 UTC');
        // Same factory (location_id = 7), same minute, 3 unrelated root causes:
        $raw = [
            // 1. Access switch unavailable (power failure)
            ['alert_id' => 101, 'timestamp' => '2026-12-08 14:55:00', 'device_id' => 100, 'hostname' => 'fac-acc-01', 'device_status' => 0, 'location_id' => 7, 'site_name' => 'Factory A', 'rule_name' => 'Device Down', 'severity' => 'critical'],
            // 2. Optical RX below threshold on a different switch (damaged fiber)
            ['alert_id' => 102, 'timestamp' => '2026-12-08 14:55:30', 'device_id' => 200, 'hostname' => 'fac-dist-02', 'device_status' => 1, 'location_id' => 7, 'site_name' => 'Factory A', 'rule_name' => 'Optical RX dBm Low', 'severity' => 'warning'],
            // 3. NAC authentication errors on another switch (RADIUS config issue)
            ['alert_id' => 103, 'timestamp' => '2026-12-08 14:56:00', 'device_id' => 300, 'hostname' => 'fac-acc-09', 'device_status' => 1, 'location_id' => 7, 'site_name' => 'Factory A', 'rule_name' => 'NAC 802.1X Authentication Failure', 'severity' => 'warning'],
        ];

        $clusters = IncidentCorrelator::cluster($raw, []);
        self::assertCount(3, $clusters, 'Three unrelated factory alerts must NOT collapse into one site incident');

        $cats = array_map(static fn (array $c): string => $c['category'], $clusters);
        sort($cats);
        self::assertSame(['availability', 'optical_physical', 'security_nac'], $cats);

        $res = IncidentHandoverService::correlateAlerts($raw, $now, [], []);
        self::assertSame(3, $res['correlated_count']);
    }

    public function testClosedIncidentStateNeverBleedsIntoFutureOutageAtSameSite(): void
    {
        $now = strtotime('2026-12-08 16:00:00 UTC');
        $raw = [
            ['alert_id' => 999, 'timestamp' => '2026-12-08 15:55:00', 'device_id' => 50, 'hostname' => 'plant-sw-01', 'device_status' => 0, 'location_id' => 12, 'site_name' => 'Plant X', 'rule_name' => 'Device Down', 'severity' => 'critical'],
        ];

        // A previous RESOLVED incident with the exact same fingerprint must NEVER be inherited!
        $res = IncidentHandoverService::correlateAlerts($raw, $now, [
            [
                'id' => 7,
                'fingerprint' => 'loc:12:availability:dev:50',
                'state' => IncidentHandoverService::STATE_RESOLVED,
                'assigned_engineer' => 'old_engineer',
                'acknowledged_by' => 'old_engineer',
                'servicenow_ticket' => 'INC0000001',
                'related_alert_ids' => [111],
            ],
        ]);

        self::assertCount(1, $res['incidents']);
        $inc = $res['incidents'][0];
        self::assertNull($inc['id']); // Must create a brand-new incident record!
        self::assertSame('new', $inc['status']);
        self::assertNull($inc['assigned_engineer']);
        self::assertNull($inc['acknowledged_by']);
        self::assertNull($inc['servicenow_ticket']);
    }

    public function testSevenStateLifecycleTransitionsAndPaginatedLanEnvelope(): void
    {
        // Verify full 7-state lifecycle chain + monitoring_recovery -> investigating recurrence loop
        self::assertContains('acknowledged', IncidentHandoverService::ALLOWED_TRANSITIONS['new']);
        self::assertContains('investigating', IncidentHandoverService::ALLOWED_TRANSITIONS['acknowledged']);
        self::assertContains('mitigated', IncidentHandoverService::ALLOWED_TRANSITIONS['investigating']);
        self::assertContains('monitoring_recovery', IncidentHandoverService::ALLOWED_TRANSITIONS['mitigated']);
        self::assertContains('investigating', IncidentHandoverService::ALLOWED_TRANSITIONS['monitoring_recovery']);
        self::assertContains('resolved', IncidentHandoverService::ALLOWED_TRANSITIONS['monitoring_recovery']);
        self::assertContains('archived', IncidentHandoverService::ALLOWED_TRANSITIONS['resolved']);
        self::assertContains('investigating', IncidentHandoverService::ALLOWED_TRANSITIONS['resolved']); // Reopen

        // Verify uncapped LAN pagination envelope (350 real findings, 40 returned per page)
        $page1 = LanOperationsService::paginatedResult(true, 350, array_fill(0, 40, ['device_id' => 1]), 1, 40);
        self::assertSame(350, $page1['total']);
        self::assertSame(40, $page1['returned']);
        self::assertTrue($page1['has_more']);

        $page9 = LanOperationsService::paginatedResult(true, 350, array_fill(0, 30, ['device_id' => 1]), 9, 40);
        self::assertSame(350, $page9['total']);
        self::assertSame(30, $page9['returned']);
        self::assertFalse($page9['has_more']);
    }
}

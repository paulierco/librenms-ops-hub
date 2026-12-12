<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Tests;

use LibreNMS\Plugins\OpsHub\Services\IncidentHandoverService;
use LibreNMS\Plugins\OpsHub\Services\SiteAggregatorService;
use PHPUnit\Framework\TestCase;

final class OperationalCockpitAndNocViewTest extends TestCase
{
    public function test_site_operational_cockpit_answers_three_questions_for_healthy_and_outage_sites(): void
    {
        $nowIso = gmdate('c');

        // 1. Clean operational site
        $healthySite = [
            'location_id' => 10,
            'location_name' => 'Plant-North',
            'status' => 'healthy',
            'health_score' => 98,
            'devices_online' => 25,
            'devices_monitored' => 25,
            'devices_down' => 0,
            'stale_devices' => 0,
            'alerts_active' => 0,
            'alerts_critical' => 0,
            'wan_total' => 2,
            'wan_down' => 0,
            'wan_degraded' => 0,
            'wan_max_util_pct' => 24.5,
            'recent_changes_24h' => 0,
            'local_contacts' => ['local-it@plant-north.example'],
            'refreshed_at' => $nowIso,
        ];
        $cleanCockpit = SiteAggregatorService::buildSiteCockpit(
            $healthySite,
            ['correlated_count' => 0, 'incidents' => []],
            ['summary' => [['key' => 'nac', 'has_telemetry' => true, 'total' => 0]]],
            ['overall_status' => 'resilient', 'total_findings' => 0, 'critical_findings' => 0, 'checks_evaluated' => 6, 'findings' => []],
            ['active' => [], 'upcoming' => []],
            [],
            null,
        );

        $this->assertSame('Operational', $cleanCockpit['verdict']);
        $this->assertTrue($cleanCockpit['is_clean']);
        $this->assertSame([], $cleanCockpit['problems']);
        $this->assertSame('24.5% peak · 2 UP', $cleanCockpit['uplink_label']);
        $this->assertSame('Resilient', $cleanCockpit['redundancy_label']);
        $this->assertSame('None scheduled', $cleanCockpit['maintenance_label']);
        $this->assertSame('local-it@plant-north.example', $cleanCockpit['local_contact_primary']);
        $this->assertSame('endpoints', $cleanCockpit['recommended_tab']);

        // 2. Outage site with correlated incident, NAC errors, SPOF, recent changes & AI investigation
        $outageSite = [
            'location_id' => 11,
            'location_name' => 'Plant-South',
            'status' => 'critical',
            'health_score' => 41,
            'devices_online' => 23,
            'devices_monitored' => 25,
            'devices_down' => 2,
            'stale_devices' => 1,
            'alerts_active' => 6,
            'alerts_critical' => 3,
            'wan_total' => 2,
            'wan_down' => 1,
            'wan_degraded' => 1,
            'wan_max_util_pct' => 88.2,
            'recent_changes_24h' => 4,
            'local_contacts' => ['snmp-admin@plant-south.example'],
            'current_issue' => ['device_id' => 401, 'hostname' => 'sw-access-04', 'message' => 'sw-access-04 unreachable', 'since' => '14m'],
            'refreshed_at' => $nowIso,
        ];
        $outageCockpit = SiteAggregatorService::buildSiteCockpit(
            $outageSite,
            [
                'correlated_count' => 1,
                'incidents' => [[
                    'incident_code' => 'INC-0042',
                    'severity' => 'critical',
                    'category_label' => 'Access switch outage',
                    'owner' => 'Alice',
                    'state' => 'investigating',
                ]],
            ],
            ['summary' => [['key' => 'nac', 'has_telemetry' => true, 'total' => 12]]],
            ['overall_status' => 'at_risk', 'total_findings' => 2, 'critical_findings' => 1, 'checks_evaluated' => 6, 'findings' => [['summary' => 'Single PSU active on core-01']]],
            ['active' => [['title' => 'Core fiber swap', 'end' => '2026-12-12 08:00:00']], 'upcoming' => []],
            [['id' => 9, 'status' => 'completed', 'requested_by' => 'Alice', 'report' => ['summary' => 'Upstream LACP fiber degraded']]],
            ['contact' => 'oncall-south@corp.example'],
        );

        $this->assertSame('Outage / Critical', $outageCockpit['verdict']);
        $this->assertFalse($outageCockpit['is_clean']);
        $this->assertSame(1, $outageCockpit['active_incidents_count']);
        $this->assertSame(3, $outageCockpit['critical_alerts_count']);
        $this->assertSame(12, $outageCockpit['nac_issues_count']);
        $this->assertSame(4, $outageCockpit['recent_changes_24h']);
        $this->assertStringContainsString('At risk', $outageCockpit['redundancy_label']);
        $this->assertStringContainsString('1/2 down', $outageCockpit['uplink_label']);
        $this->assertStringContainsString('Active: Core fiber swap', $outageCockpit['maintenance_label']);
        $this->assertSame('oncall-south@corp.example', $outageCockpit['local_contact_primary']);
        $this->assertSame('ai', $outageCockpit['current_investigation']['type']);
        $this->assertSame('devices', $outageCockpit['recommended_tab']);
        $this->assertStringContainsString('sw-access-04', $outageCockpit['starting_point']);
        $this->assertGreaterThanOrEqual(4, count($outageCockpit['problems']));

        // 3. Non-critical site during planned maintenance shows Planned Maintenance verdict
        $maintSite = array_merge($healthySite, ['status' => 'degraded', 'health_score' => 82]);
        $maintCockpit = SiteAggregatorService::buildSiteCockpit(
            $maintSite,
            ['correlated_count' => 0, 'incidents' => []],
            ['summary' => []],
            ['overall_status' => 'resilient', 'total_findings' => 0, 'critical_findings' => 0, 'checks_evaluated' => 0, 'findings' => []],
            ['active' => [['title' => 'Switch OS upgrade']], 'upcoming' => []],
            [],
            null,
        );
        $this->assertSame('Planned Maintenance', $maintCockpit['verdict']);
        $this->assertSame('oh-b-info', $maintCockpit['verdict_class']);
    }

    public function test_maintenance_window_classification_separates_active_upcoming_and_expired(): void
    {
        $now = strtotime('2026-12-12 10:00:00');
        $rows = [
            ['schedule_id' => 1, 'title' => 'Expired window', 'start' => '2026-12-12 06:00:00', 'end' => '2026-12-12 08:00:00'],
            ['schedule_id' => 2, 'title' => 'Active window', 'start' => '2026-12-12 09:00:00', 'end' => '2026-12-12 11:30:00'],
            ['schedule_id' => 3, 'title' => 'Upcoming tonight', 'start' => '2026-12-12 22:00:00', 'end' => '2026-12-13 01:00:00'],
            ['schedule_id' => 4, 'title' => 'Next week', 'start' => '2026-12-19 22:00:00', 'end' => '2026-12-20 01:00:00'],
        ];

        $classified = IncidentHandoverService::classifyMaintenanceWindows($rows, $now, 86400);
        $this->assertCount(1, $classified['active']);
        $this->assertSame(2, $classified['active'][0]['schedule_id']);
        $this->assertCount(1, $classified['upcoming']);
        $this->assertSame(3, $classified['upcoming'][0]['schedule_id']);
    }

    public function test_global_noc_dashboard_model_builds_3_views_5_kpis_regions_and_investigations(): void
    {
        $fleet = [
            'sites_critical' => 4,
            'sites_degraded' => 18,
            'sites_unknown' => 5,
            'sites_unmonitored' => 2,
            'sites_healthy' => 571,
        ];
        $sites = [
            ['location_id' => 1, 'location_name' => 'EMEA-01', 'region' => 'EMEA', 'status' => 'critical', 'health_score' => 30],
            ['location_id' => 2, 'location_name' => 'EMEA-02', 'region' => 'EMEA', 'status' => 'healthy', 'health_score' => 100],
            ['location_id' => 3, 'location_name' => 'AMER-01', 'region' => 'AMER', 'status' => 'degraded', 'health_score' => 78],
        ];
        $incidents = [
            'correlated_count' => 12,
            'incidents' => [
                ['incident_code' => 'INC-01', 'site' => 'EMEA-01', 'location_id' => 1, 'title' => 'Core link down', 'owner' => 'Bob', 'state' => 'investigating', 'severity' => 'critical'],
                ['incident_code' => 'INC-02', 'site' => 'AMER-01', 'location_id' => 3, 'title' => 'High optical attenuation', 'owner' => '', 'state' => 'new', 'severity' => 'warning'],
            ],
        ];
        $lanHealth = [
            'summary' => [
                ['key' => 'optics', 'label' => 'Optical RX', 'icon' => 'fa-sun-o', 'has_telemetry' => true, 'total' => 7, 'is_compliance' => false, 'severity' => 'warning'],
                ['key' => 'nac', 'label' => 'NAC', 'icon' => 'fa-shield', 'has_telemetry' => true, 'total' => 14, 'is_compliance' => false, 'severity' => 'critical'],
                ['key' => 'backups', 'label' => 'Backups', 'icon' => 'fa-archive', 'has_telemetry' => true, 'total' => 99, 'is_compliance' => true, 'severity' => 'warning'],
            ],
        ];
        $aiInvs = [
            ['id' => 55, 'site_name' => 'EMEA-01', 'location_id' => 1, 'status' => 'completed', 'requested_by' => 'Bob', 'report' => ['summary' => 'SFP RX drop on port 1/1/49']],
        ];

        $model = SiteAggregatorService::buildNocDashboardModel('invalid-view', $fleet, $sites, $incidents, $lanHealth, $aiInvs);
        $this->assertSame('noc', $model['active_view'], 'Unknown view parameter must default safely to noc');
        $this->assertSame([
            'critical_sites' => 4,
            'degraded_sites' => 18,
            'active_incidents' => 12,
            'monitoring_gaps' => 7,
            'healthy_sites' => 571,
        ], $model['kpis']);

        // Compliance modules excluded from operational infra_problems, sorted worst-first (NAC 14 > Optics 7)
        $this->assertCount(2, $model['infra_problems']);
        $this->assertSame('nac', $model['infra_problems'][0]['key']);
        $this->assertSame('optics', $model['infra_problems'][1]['key']);

        // Assigned investigations include assigned incident + AI investigation (skipping unassigned new INC-02)
        $this->assertCount(2, $model['assigned_investigations']);
        $this->assertSame('incident', $model['assigned_investigations'][0]['kind']);
        $this->assertSame('ai', $model['assigned_investigations'][1]['kind']);

        // Regional health grouped accurately with exact names & status counts
        $this->assertCount(2, $model['regions']);
        $byReg = [];
        foreach ($model['regions'] as $rg) {
            $byReg[$rg['name']] = $rg;
        }
        $this->assertArrayHasKey('EMEA', $byReg);
        $this->assertSame(2, $byReg['EMEA']['total']);
        $this->assertSame(1, $byReg['EMEA']['critical']);
        $this->assertSame(1, $byReg['EMEA']['healthy']);
        $this->assertSame(50.0, $byReg['EMEA']['healthy_pct']);
        $this->assertArrayHasKey('AMER', $byReg);
        $this->assertSame(1, $byReg['AMER']['degraded']);
        $this->assertSame(0, $byReg['AMER']['healthy']);
        $this->assertSame(0.0, $byReg['AMER']['healthy_pct']);
        $this->assertSame('engineering', SiteAggregatorService::buildNocDashboardModel('engineering', $fleet, $sites, $incidents, $lanHealth)['active_view']);
        $this->assertSame('tools', SiteAggregatorService::buildNocDashboardModel('tools', $fleet, $sites, $incidents, $lanHealth)['active_view']);
    }
}

<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Tests;

use LibreNMS\Plugins\OpsHub\Services\EngineeringWorkloadService;
use LibreNMS\Plugins\OpsHub\Services\GlobalChangeCalendarService;
use LibreNMS\Plugins\OpsHub\Services\SiteReadinessReportService;
use PHPUnit\Framework\TestCase;

final class GovernanceReportsAndWorkloadTest extends TestCase
{
    public function test_site_readiness_report_scores_all_eight_categories_and_exports_safe_csv(): void
    {
        $site = [
            'location_id' => 10,
            'location_name' => 'Plant A — Manufacturing',
            'region' => 'EMEA',
            'country' => 'Romania',
            'network_zone' => 'OT',
        ];
        $card = SiteReadinessReportService::computeSiteReadinessScorecard($site, [
            'devices_total' => 25,
            'devices_monitored' => 24,
            'devices_online' => 24,
            'devices_disabled' => 1,
            'devices_stale_polling' => 0,
            'availability_pct' => 99.0,
            'redundancy_score' => 75,
            'capacity_score' => 88,
            'config_compliance_pct' => 92.0,
            'config_compliance_source' => 'Nautobot Golden Config',
            'documentation_score' => 81,
            'backup_compliance_pct' => 100.0,
            'monitoring_coverage_pct' => 96,
            'lifecycle_score' => 68,
        ]);

        $this->assertCount(8, $card['categories']);
        $this->assertSame(99, $card['categories']['availability']['score']);
        $this->assertSame(75, $card['categories']['redundancy']['score']);
        $this->assertSame(88, $card['categories']['capacity']['score']);
        $this->assertSame(92, $card['categories']['configuration_compliance']['score']);
        $this->assertSame(81, $card['categories']['documentation']['score']);
        $this->assertSame(100, $card['categories']['backup_coverage']['score']);
        $this->assertSame(96, $card['categories']['monitoring_coverage']['score']);
        $this->assertSame(68, $card['categories']['lifecycle']['score']);
        $this->assertSame(100, $card['telemetry_completeness_pct']);
        $this->assertSame('B', $card['grade']);
        $this->assertNotEmpty($card['priorities']);
        $this->assertStringContainsString('Lifecycle (68/100)', $card['priorities'][0]);

        // Unconfigured Oxidized / Golden Config must stay null (never fake 100), and missing Nautobot/map lowers documentation to 50
        $unconfigured = SiteReadinessReportService::computeSiteReadinessScorecard(
            ['location_id' => 11, 'location_name' => '=FormulaSite', 'region' => 'AMER'],
            ['devices_total' => 10, 'devices_monitored' => 10, 'devices_online' => 10]
        );
        $this->assertNull($unconfigured['categories']['backup_coverage']['score']);
        $this->assertFalse($unconfigured['categories']['backup_coverage']['telemetry_available']);
        $this->assertNull($unconfigured['categories']['configuration_compliance']['score']);
        $this->assertSame(50, $unconfigured['categories']['documentation']['score']);

        $fleet = SiteReadinessReportService::summarizeFleetReadiness([$card, $unconfigured], '2026-12');
        $this->assertSame(2, $fleet['summary']['total_sites']);
        $this->assertSame('documentation', $fleet['summary']['weakest_category']['key']);

        $singleFleet = SiteReadinessReportService::summarizeFleetReadiness([$card], '2026-12');
        $this->assertSame('lifecycle', $singleFleet['summary']['weakest_category']['key']);

        $csv = SiteReadinessReportService::exportToCsv($fleet);
        $this->assertStringContainsString('Configuration Compliance', $csv);
        $this->assertStringContainsString("'=FormulaSite", $csv, 'CSV export must neutralize formula injection');
    }

    public function test_global_change_calendar_detects_overlapping_common_infrastructure_conflicts(): void
    {
        $this->assertCount(6, GlobalChangeCalendarService::SOURCES);

        $events = [
            // 1. Planned Site Shutdown at Plant A (10:00-14:00)
            [
                'id' => 1,
                'source' => 'site_shutdown',
                'title' => 'Plant A Electrical Maintenance Shutdown',
                'location_id' => 10,
                'site_name' => 'Plant A',
                'region' => 'EMEA',
                'device_ids' => [101, 102],
                'infrastructure_tags' => ['site-power'],
                'start_at' => '2026-12-15 10:00:00',
                'end_at' => '2026-12-15 14:00:00',
                'risk_level' => 'critical',
            ],
            // 2. Overlapping Firmware Campaign targeting same device 101 at Plant A (12:00-15:00) -> CRITICAL conflict
            [
                'id' => 2,
                'source' => 'firmware_campaign',
                'title' => 'IOS-XE 17.12 Core Upgrade Wave 1',
                'location_id' => 10,
                'site_name' => 'Plant A',
                'region' => 'EMEA',
                'device_ids' => [101, 103],
                'infrastructure_tags' => ['core'],
                'start_at' => '2026-12-15 12:00:00',
                'end_at' => '2026-12-15 15:00:00',
                'risk_level' => 'high',
            ],
            // 3. Overlapping ServiceNow CHG on different site sharing RADIUS infrastructure tag (13:00-16:00) -> WARNING conflict with #2 or shared tag
            [
                'id' => 3,
                'source' => 'servicenow',
                'title' => 'CHG0048912 — RADIUS Shared Core Policy Rollout',
                'location_id' => 20,
                'site_name' => 'Plant B',
                'region' => 'EMEA',
                'device_ids' => [201],
                'infrastructure_tags' => ['core', 'radius'],
                'start_at' => '2026-12-15 13:00:00',
                'end_at' => '2026-12-15 16:00:00',
                'risk_level' => 'medium',
            ],
            // 4. Overlapping LibreNMS maintenance on completely independent site/devices/tags -> NO conflict!
            [
                'id' => 4,
                'source' => 'librenms',
                'title' => 'Office C Access Switch Port Patching',
                'location_id' => 30,
                'site_name' => 'Office C',
                'region' => 'APAC',
                'device_ids' => [301],
                'infrastructure_tags' => ['access-office-c'],
                'start_at' => '2026-12-15 11:00:00',
                'end_at' => '2026-12-15 13:00:00',
                'risk_level' => 'low',
            ],
            // 5. Cancelled Semaphore deployment on Plant A overlapping -> MUST NOT conflict
            [
                'id' => 5,
                'source' => 'semaphore',
                'title' => 'Cancelled VLAN Sync',
                'location_id' => 10,
                'site_name' => 'Plant A',
                'device_ids' => [101],
                'start_at' => '2026-12-15 10:30:00',
                'end_at' => '2026-12-15 11:30:00',
                'status' => 'cancelled',
            ],
            // 6. Non-overlapping Nautobot maintenance next day -> NO conflict
            [
                'id' => 6,
                'source' => 'nautobot',
                'title' => 'Fiber Patch Panel Audit',
                'location_id' => 10,
                'site_name' => 'Plant A',
                'device_ids' => [101],
                'start_at' => '2026-12-16 09:00:00',
                'end_at' => '2026-12-16 11:00:00',
            ],
        ];

        $res = GlobalChangeCalendarService::detectOverlappingChanges($events);
        $this->assertSame(6, $res['summary']['total_events']);
        $this->assertSame(2, $res['summary']['total_conflicts']);
        $this->assertSame(1, $res['summary']['critical_conflicts']);
        $this->assertSame(1, $res['summary']['warning_conflicts']);

        // First conflict (sorted critical first) is Plant A Shutdown <-> Firmware Campaign (120m overlap, device 101)
        $crit = $res['conflicts'][0];
        $this->assertSame('critical', $crit['severity']);
        $this->assertSame(120, $crit['overlap_minutes']);
        $this->assertSame([101], $crit['shared_device_ids']);
        $this->assertSame(10, $crit['shared_location_id']);

        // Second conflict is shared `core` infrastructure tag between Firmware Campaign and ServiceNow CHG
        $warn = $res['conflicts'][1];
        $this->assertSame('warning', $warn['severity']);
        $this->assertSame(['core'], $warn['shared_tags']);
    }

    public function test_engineering_workload_dashboard_computes_all_nine_team_metrics(): void
    {
        $res = EngineeringWorkloadService::computeWorkloadMetrics([
            'window_days' => 30,
            'incidents' => [
                // Open & unassigned critical incident
                [
                    'fingerprint' => 'fp-lacp-plant-a',
                    'location_id' => 10,
                    'site_name' => 'Plant A',
                    'category' => 'uplink',
                    'title' => 'LACP member flap on dist-01',
                    'severity' => 'critical',
                    'state' => 'new',
                    'assigned_engineer' => '',
                    'first_occurrence_at' => '2026-12-12 04:00:00',
                    'last_occurrence_at' => '2026-12-12 04:15:00',
                    'reopened_count' => 1,
                ],
                // Open & assigned investigating incident (ack = 10m)
                [
                    'fingerprint' => 'fp-nac-plant-b',
                    'location_id' => 20,
                    'site_name' => 'Plant B',
                    'category' => 'nac',
                    'title' => 'RADIUS auth timeout',
                    'severity' => 'warning',
                    'state' => 'investigating',
                    'assigned_engineer' => 'alex',
                    'first_occurrence_at' => '2026-12-12 03:00:00',
                    'acknowledged_at' => '2026-12-12 03:10:00',
                    'last_occurrence_at' => '2026-12-12 03:30:00',
                    'reopened_count' => 0,
                ],
                // Resolved previous occurrence of same Plant A LACP fingerprint (ack = 30m, inv = 60m)
                [
                    'fingerprint' => 'fp-lacp-plant-a',
                    'location_id' => 10,
                    'site_name' => 'Plant A',
                    'category' => 'uplink',
                    'title' => 'LACP member flap on dist-01',
                    'severity' => 'critical',
                    'state' => 'resolved',
                    'assigned_engineer' => 'maria',
                    'first_occurrence_at' => '2026-12-05 10:00:00',
                    'acknowledged_at' => '2026-12-05 10:30:00',
                    'resolved_at' => '2026-12-05 11:30:00',
                    'last_occurrence_at' => '2026-12-05 11:30:00',
                    'reopened_count' => 0,
                ],
                // Resolved incident at Plant A (ack = 20m, inv = 40m)
                [
                    'fingerprint' => 'fp-opt-plant-a',
                    'location_id' => 10,
                    'site_name' => 'Plant A',
                    'category' => 'optics',
                    'title' => 'Optical RX low on core-01',
                    'severity' => 'warning',
                    'state' => 'resolved',
                    'assigned_engineer' => 'maria',
                    'first_occurrence_at' => '2026-12-08 08:00:00',
                    'acknowledged_at' => '2026-12-08 08:20:00',
                    'resolved_at' => '2026-12-08 09:00:00',
                    'last_occurrence_at' => '2026-12-08 09:00:00',
                    'reopened_count' => 0,
                ],
            ],
            'automation_runs' => [
                ['status' => 'success', 'template_name' => 'VLAN Compliance Sync'],
                ['status' => 'success', 'template_name' => 'VLAN Compliance Sync'],
                ['status' => 'success', 'template_name' => 'NTP Policy Push'],
                ['status' => 'error', 'template_name' => 'IOS-XE Precheck'],
            ],
            'documentation_backlog' => [
                'devices_missing_serial' => 12,
                'devices_missing_hardware' => 4,
                'sites_missing_metadata' => 3,
                'sites_missing_custom_map' => 5,
            ],
            'monitoring_gaps' => [
                'disabled_devices' => 6,
                'stale_polling_devices' => 2,
                'unmonitored_sites' => 1,
                'stale_sites' => 1,
                'degraded_integrations' => 1,
            ],
        ]);

        $k = $res['kpis'];
        $this->assertSame(2, $k['open_incidents']);
        $this->assertSame(1, $k['unassigned_incidents']);
        $this->assertSame(50.0, $k['unassigned_pct']);
        // Ack durations: [10, 20, 30] -> median = 20.0m
        $this->assertSame(20.0, $k['median_ack_minutes']);
        $this->assertSame('20m', $k['median_ack_human']);
        // Investigation durations: [40, 60] -> median = 50.0m
        $this->assertSame(50.0, $k['median_investigation_minutes']);
        $this->assertSame('50m', $k['median_investigation_human']);
        // Repeated incidents: fp-lacp-plant-a occurred twice -> 1 repeat
        $this->assertSame(1, $k['repeated_incidents']);
        $this->assertSame(1, $k['sites_with_recurring_issues']);
        $this->assertSame('Plant A', $res['recurring_sites'][0]['site_name']);
        $this->assertSame(3, $res['recurring_sites'][0]['incident_count']);
        // Automation: 3/4 = 75.0%
        $this->assertSame(75.0, $k['automation_success_pct']);
        $this->assertSame(1, $res['automation']['top_failed_templates']['IOS-XE Precheck']);
        // Documentation backlog: 12 + 3 + 5 = 20
        $this->assertSame(20, $k['documentation_backlog']);
        // Unresolved monitoring gaps: 6 + 2 + 1 + 1 + 1 = 11
        $this->assertSame(11, $k['unresolved_monitoring_gaps']);
        $this->assertNotEmpty($res['recommendations']);
    }
}

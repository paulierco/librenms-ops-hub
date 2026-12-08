<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Tests;

use LibreNMS\Plugins\OpsHub\Services\ChangeIntelligenceService;
use LibreNMS\Plugins\OpsHub\Services\ConfigComplianceService;
use LibreNMS\Plugins\OpsHub\Services\ProactiveLanHealthService;
use LibreNMS\Plugins\OpsHub\Services\RedundancyResilienceService;
use PHPUnit\Framework\TestCase;

final class EnterpriseIntelligenceV09Test extends TestCase
{
    public function testChangeIntelligenceCorrelatesMultiSourceChangesBeforeIncident(): void
    {
        $incTs = strtotime('2026-12-08 09:05:00 UTC');
        $incident = [
            'incident_id' => 'INC-000042',
            'location_id' => 10,
            'severity' => 'critical',
            'title' => 'Arad: 12 devices unreachable',
            'confirmed_symptom' => '12 devices unreachable',
            'device_count' => 12,
            'raw_alert_count' => 14,
            'first_occurrence_at' => '2026-12-08 09:05:00',
            'devices' => [
                ['device_id' => 101, 'hostname' => 'access-03', 'status' => 0],
                ['device_id' => 102, 'hostname' => 'access-04', 'status' => 0],
            ],
        ];

        $changeEvents = [
            [
                'time' => '2026-12-08 09:02:00',
                'timestamp' => $incTs - 180,
                'source' => 'Semaphore',
                'kind' => 'deployment',
                'severity' => 'info',
                'title' => 'Configuration deployment completed',
                'detail' => 'VLAN configuration updated on access-03.',
                'device_id' => 101,
                'device_ids' => [101],
                'location_id' => 10,
                'hostname' => 'access-03',
            ],
            [
                'time' => '2026-12-08 09:03:00',
                'timestamp' => $incTs - 120,
                'source' => 'Oxidized',
                'kind' => 'config_diff',
                'severity' => 'info',
                'title' => 'Configuration difference detected',
                'detail' => 'Oxidized captured updated config on access-03.',
                'device_id' => 101,
                'device_ids' => [101],
                'location_id' => 10,
                'hostname' => 'access-03',
            ],
            [
                'time' => '2026-12-08 09:04:00',
                'timestamp' => $incTs - 60,
                'source' => 'Graylog',
                'kind' => 'stp_change',
                'severity' => 'warning',
                'title' => 'STP topology change',
                'detail' => 'access-03: SPANTREE topology change detected',
                'device_id' => 101,
                'device_ids' => [101],
                'location_id' => 10,
                'hostname' => 'access-03',
            ],
            // Unrelated site event should NOT correlate
            [
                'time' => '2026-12-08 09:01:00',
                'timestamp' => $incTs - 240,
                'source' => 'Semaphore',
                'kind' => 'deployment',
                'severity' => 'info',
                'title' => 'Unrelated site deploy',
                'detail' => 'Other plant',
                'device_id' => 999,
                'device_ids' => [999],
                'location_id' => 99,
                'hostname' => 'other-sw01',
            ],
        ];

        $res = ChangeIntelligenceService::correlateEvents($incident, $changeEvents, [101, 102, 103]);

        self::assertTrue($res['has_correlation']);
        self::assertSame('high', $res['confidence']);
        self::assertTrue($res['has_config_change']);
        self::assertSame(['Semaphore', 'Oxidized', 'Graylog'], $res['sources']);
        self::assertCount(5, $res['timeline']); // Semaphore, Oxidized, Graylog, LibreNMS, LibreNMS AI
        self::assertSame('Semaphore', $res['timeline'][0]['source']);
        self::assertSame('Oxidized', $res['timeline'][1]['source']);
        self::assertSame('Graylog', $res['timeline'][2]['source']);
        self::assertSame('LibreNMS', $res['timeline'][3]['source']);
        self::assertSame('LibreNMS AI', $res['timeline'][4]['source']);
        self::assertStringContainsString('causation not yet confirmed', $res['timeline'][4]['detail']);
    }

    public function testChangeIntelligenceIgnoresOutOfWindowEvents(): void
    {
        $incTs = strtotime('2026-12-08 14:00:00 UTC');
        $incident = [
            'location_id' => 10,
            'first_occurrence_at' => '2026-12-08 14:00:00',
            'devices' => [['device_id' => 101, 'hostname' => 'access-03']],
        ];
        $oldEvent = [[
            'timestamp' => $incTs - (5 * 3600), // 5h earlier, outside 2h window
            'source' => 'Semaphore',
            'kind' => 'deployment',
            'device_id' => 101,
            'location_id' => 10,
        ]];

        $res = ChangeIntelligenceService::correlateEvents($incident, $oldEvent, [101], 120);
        self::assertFalse($res['has_correlation']);
        self::assertSame('none', $res['confidence']);
    }

    public function testRedundancyResilienceDetectsSinglePathAccessSwitchAndSummarizesScore(): void
    {
        $devices = [
            ['device_id' => 1, 'hostname' => 'core-01', 'location_id' => 5, 'site' => 'Plant A', 'role' => 'core', 'status' => 1],
            ['device_id' => 2, 'hostname' => 'core-02', 'location_id' => 5, 'site' => 'Plant A', 'role' => 'core', 'status' => 1],
            ['device_id' => 10, 'hostname' => 'acc-single', 'location_id' => 5, 'site' => 'Plant A', 'role' => 'access', 'status' => 1],
            ['device_id' => 11, 'hostname' => 'acc-dual', 'location_id' => 5, 'site' => 'Plant A', 'role' => 'access', 'status' => 1],
        ];
        $links = [
            // acc-single has only 1 active uplink to core-01
            ['local_device_id' => 10, 'remote_device_id' => 1, 'local_port_id' => 100, 'ifName' => 'Gi1/0/49', 'ifOperStatus' => 'up'],
            // acc-dual is dual-homed to core-01 and core-02
            ['local_device_id' => 11, 'remote_device_id' => 1, 'local_port_id' => 110, 'ifName' => 'Gi1/0/49', 'ifOperStatus' => 'up'],
            ['local_device_id' => 11, 'remote_device_id' => 2, 'local_port_id' => 111, 'ifName' => 'Gi1/0/50', 'ifOperStatus' => 'up'],
        ];

        $uplinkCheck = RedundancyResilienceService::evaluateUplinkRedundancy($devices, $links);
        self::assertSame(1, $uplinkCheck['total']);
        self::assertSame('acc-single', $uplinkCheck['items'][0]['hostname']);
        self::assertStringContainsString('one path', $uplinkCheck['items'][0]['summary']);

        $summary = RedundancyResilienceService::summarizeChecks([
            'core' => ['total' => 1, 'critical' => 1, 'warning' => 0, 'has_telemetry' => true, 'items' => [['severity' => 'critical', 'site' => 'Plant A', 'hostname' => 'core-01', 'summary' => 'Only one core switch remains available']]],
            'lacp' => ['total' => 0, 'critical' => 0, 'warning' => 0, 'has_telemetry' => true, 'items' => []],
            'stack' => ['total' => 1, 'critical' => 0, 'warning' => 1, 'has_telemetry' => true, 'items' => [['severity' => 'warning', 'site' => 'Plant A', 'hostname' => 'acc-01', 'summary' => 'Stack ring operating as chain']]],
            'psu' => ['total' => 0, 'critical' => 0, 'warning' => 0, 'has_telemetry' => true, 'items' => []],
            'firewall_ha' => ['total' => 0, 'critical' => 0, 'warning' => 0, 'has_telemetry' => true, 'items' => []],
            'stp_root' => ['total' => 0, 'critical' => 0, 'warning' => 0, 'has_telemetry' => true, 'items' => []],
            'radius' => ['total' => 0, 'critical' => 0, 'warning' => 0, 'has_telemetry' => false, 'items' => []],
            'uplink' => $uplinkCheck,
        ]);

        self::assertSame('at_risk', $summary['status']);
        self::assertSame(7, $summary['checks_evaluated']);
        self::assertSame(4, $summary['checks_passing']);
        self::assertSame(3, $summary['total_findings']);
        self::assertSame(1, $summary['critical_findings']);
        self::assertSame(80, $summary['resilience_score']); // 100 - 12 (1 crit) - 8 (2 warn)
        self::assertSame('no_telemetry', $summary['checks']['radius']['status']);
    }

    public function testConfigComplianceUsesNautobotGoldenConfigAsAuthoritativeSource(): void
    {
        $devices = [
            ['device_id' => 1, 'hostname' => 'sw-arad-01', 'sysName' => 'sw-arad-01', 'hardware' => 'C9300', 'version' => '17.9.4', 'snmpver' => 'v3', 'location_id' => 5, 'site' => 'Arad'],
            ['device_id' => 2, 'hostname' => 'sw-arad-02', 'sysName' => 'sw-arad-02', 'hardware' => 'C9300', 'version' => '17.9.4', 'snmpver' => 'v3', 'location_id' => 5, 'site' => 'Arad'],
        ];
        $gcFetch = [
            'configured' => true,
            'installed' => true,
            'base_url' => 'https://nautobot.corp.local',
            'error' => null,
            'items' => [
                ['device' => ['id' => 'uuid-1', 'name' => 'sw-arad-01'], 'rule' => ['name' => 'ntp-servers', 'feature' => ['name' => 'NTP']], 'compliance' => true, 'missing' => '', 'extra' => ''],
                ['device' => ['id' => 'uuid-1', 'name' => 'sw-arad-01'], 'rule' => ['name' => 'radius-dual', 'feature' => ['name' => 'RADIUS']], 'compliance' => false, 'missing' => 'radius server RAD-02', 'extra' => ''],
                ['device' => ['id' => 'uuid-2', 'name' => 'sw-arad-02'], 'rule' => ['name' => 'ntp-servers', 'feature' => ['name' => 'NTP']], 'compliance' => true, 'missing' => '', 'extra' => ''],
                // Out-of-scope device must be filtered out
                ['device' => ['id' => 'uuid-9', 'name' => 'sw-other-99'], 'rule' => ['name' => 'ssh-hardening', 'feature' => ['name' => 'SSH']], 'compliance' => false, 'missing' => 'transport input ssh', 'extra' => ''],
            ],
        ];
        $oxIndex = [
            'configured' => true,
            'nodes' => [
                'sw-arad-01' => ['status' => 'ok', 'age_hours' => 2.1, 'changed_24h' => true],
                'sw-arad-02' => ['status' => 'ok', 'age_hours' => 1.5, 'changed_24h' => false],
            ],
        ];

        $report = ConfigComplianceService::assembleComplianceReport($devices, $gcFetch, $oxIndex);

        self::assertSame('nautobot_golden_config', $report['source']);
        self::assertTrue($report['golden_config_installed']);
        self::assertSame(2, $report['summary']['devices_evaluated']);
        self::assertSame(1, $report['summary']['devices_compliant']);
        self::assertSame(1, $report['summary']['devices_non_compliant']);
        self::assertSame(66.7, $report['summary']['compliance_pct']);
        self::assertSame('sw-arad-01', $report['non_compliant_devices'][0]['hostname']);
        self::assertStringContainsString('Missing: radius server RAD-02', $report['non_compliant_devices'][0]['diff_preview']);
    }

    public function testConfigComplianceFallsBackHonestlyWhenGoldenConfigNotInstalled(): void
    {
        $devices = [
            ['device_id' => 1, 'hostname' => 'sw-legacy', 'sysName' => 'sw-legacy', 'hardware' => 'OS6860', 'version' => '8.9', 'snmpver' => 'v2c', 'location_id' => 5, 'site' => 'Arad'],
        ];
        $gcFetch = ['configured' => true, 'installed' => false, 'base_url' => 'https://nautobot.corp.local', 'error' => null, 'items' => []];
        $oxIndex = ['configured' => false, 'nodes' => []];

        $report = ConfigComplianceService::assembleComplianceReport($devices, $gcFetch, $oxIndex);

        self::assertSame('telemetry_baseline', $report['source']);
        self::assertFalse($report['golden_config_installed']);
        self::assertSame(1, $report['summary']['devices_non_compliant']);
        self::assertSame('Legacy SNMP (v2c)', $report['non_compliant_devices'][0]['failed_policies'][0]);
    }

    public function testProactiveOpticalTrendDetectsSteadyDeclineAndRendersSvg(): void
    {
        $decliningSeries = [
            ['date' => '2026-12-01', 'value' => -14.0],
            ['date' => '2026-12-02', 'value' => -15.1],
            ['date' => '2026-12-03', 'value' => -16.4],
            ['date' => '2026-12-04', 'value' => -17.3],
            ['date' => '2026-12-05', 'value' => -18.8],
            ['date' => '2026-12-06', 'value' => -20.1],
            ['date' => '2026-12-07', 'value' => -21.4],
        ];

        $analysis = ProactiveLanHealthService::analyzeOpticalSeries($decliningSeries, -22.0);
        self::assertTrue($analysis['declining']);
        self::assertSame('critical', $analysis['severity']);
        self::assertLessThan(-1.0, $analysis['slope_per_day']);
        self::assertSame(-7.4, $analysis['delta_dbm']);
        self::assertSame(1, $analysis['days_to_threshold']);
        self::assertStringContainsString('Inspect fiber', $analysis['recommendation']);

        $svg = ProactiveLanHealthService::renderOpticalTrendSvg($decliningSeries, -22.0);
        self::assertStringContainsString('<svg', $svg);
        self::assertStringContainsString('#3b82f6', $svg); // Optical RX trendline
        self::assertStringContainsString('#22c55e', $svg); // Warning threshold line

        $stableSeries = [
            ['date' => '2026-12-01', 'value' => -6.2],
            ['date' => '2026-12-02', 'value' => -6.3],
            ['date' => '2026-12-03', 'value' => -6.2],
            ['date' => '2026-12-04', 'value' => -6.3],
        ];
        $stable = ProactiveLanHealthService::analyzeOpticalSeries($stableSeries, -22.0);
        self::assertFalse($stable['declining']);
        self::assertSame('ok', $stable['severity']);
    }
}

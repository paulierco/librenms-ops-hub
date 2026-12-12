<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Tests;

use LibreNMS\Plugins\OpsHub\Services\FailureImpactSimulatorService;
use LibreNMS\Plugins\OpsHub\Services\TopologyEvidenceLayerService;
use LibreNMS\Plugins\OpsHub\Services\TopologyTimeTravelService;
use LibreNMS\Plugins\OpsHub\Services\UniversalEndpointInvestigationService;
use PHPUnit\Framework\TestCase;

final class TopologyIntelligenceAndEndpointInvestigationTest extends TestCase
{
    public function test_topology_evidence_layers_enforce_consistent_visual_language_and_combine_layers(): void
    {
        $this->assertCount(8, TopologyEvidenceLayerService::LAYERS);

        $graph = [
            'nodes' => [
                ['id' => 'd:1', 'device_id' => 1, 'hostname' => 'core-01', 'label' => 'core-01', 'status' => 'healthy', 'role' => 'core', 'cx' => 200, 'cy' => 100],
                ['id' => 'd:2', 'device_id' => 2, 'hostname' => 'core-02', 'label' => 'core-02', 'status' => 'healthy', 'role' => 'core', 'cx' => 400, 'cy' => 100],
                ['id' => 'd:3', 'device_id' => 3, 'hostname' => 'acc-01', 'label' => 'acc-01', 'status' => 'degraded', 'role' => 'access', 'cx' => 300, 'cy' => 250],
                ['id' => 'd:4', 'device_id' => 4, 'hostname' => 'plc-01', 'label' => 'plc-01', 'status' => 'healthy', 'role' => 'server', 'cx' => 300, 'cy' => 400],
            ],
            'edges' => [
                // Redundant triangle (core-01 <-> core-02 <-> acc-01 <-> core-01) -> NOT bridges!
                ['source' => 'd:1', 'target' => 'd:2', 'status' => 'up', 'link_count' => 2, 'inferred' => false, 'util_pct' => 20, 'errors' => 0],
                ['source' => 'd:1', 'target' => 'd:3', 'status' => 'up', 'link_count' => 1, 'inferred' => false, 'util_pct' => 15, 'errors' => 0],
                ['source' => 'd:2', 'target' => 'd:3', 'status' => 'up', 'link_count' => 1, 'inferred' => false, 'util_pct' => 12, 'errors' => 0],
                // Single inferred FDB link acc-01 -> plc-01 (cut-edge bridge!)
                ['source' => 'd:3', 'target' => 'd:4', 'status' => 'up', 'link_count' => 1, 'inferred' => true, 'util_pct' => 2, 'errors' => 0],
            ],
        ];

        $layered = TopologyEvidenceLayerService::applyLayers(
            $graph,
            ['physical', 'discovered', 'inferred', 'resilience', 'incident', 'change'],
            [
                'physical_links' => [
                    ['source' => 'd:2', 'target' => 'd:4', 'label' => 'Fiber-Patch-7', 'cable_id' => 'NB-77'],
                ],
                'incident_device_ids' => [3],
                'changed_device_ids' => [2],
                'selected_path_nodes' => ['d:1', 'd:2'],
            ]
        );

        $edges = $layered['edges'];
        $this->assertCount(5, $edges, 'Must include 4 live edges + 1 documented-only Physical Nautobot cable');

        // Edge 0 (d:1 <-> d:2): solid confirmed + blue selected investigation path!
        $this->assertSame(TopologyEvidenceLayerService::DASH_SOLID, $edges[0]['visual_layer']['stroke_dash']);
        $this->assertSame(TopologyEvidenceLayerService::COLOR_BLUE, $edges[0]['visual_layer']['stroke_color']);
        $this->assertFalse($edges[0]['is_spof_bridge']);

        // Edge 1 (d:1 <-> d:3): solid confirmed + red because d:3 is in incident layer!
        $this->assertSame(TopologyEvidenceLayerService::DASH_SOLID, $edges[1]['visual_layer']['stroke_dash']);
        $this->assertSame(TopologyEvidenceLayerService::COLOR_RED, $edges[1]['visual_layer']['stroke_color']);

        // Edge 3 (d:3 <-> d:4): dashed inferred + detected as SPOF bridge!
        $this->assertSame(TopologyEvidenceLayerService::DASH_DASHED, $edges[3]['visual_layer']['stroke_dash']);
        $this->assertTrue($edges[3]['is_spof_bridge']);

        // Edge 4 (documented physical Nautobot cable d:2 <-> d:4 without live LLDP): dotted grey line!
        $this->assertSame(TopologyEvidenceLayerService::DASH_DOTTED, $edges[4]['visual_layer']['stroke_dash']);
        $this->assertSame(TopologyEvidenceLayerService::COLOR_GREY, $edges[4]['visual_layer']['stroke_color']);
        $this->assertTrue($edges[4]['visual_layer']['visible']);

        // Node annotations: d:2 changed -> blue; d:3 incident -> red
        $nodesById = [];
        foreach ($layered['nodes'] as $n) {
            $nodesById[$n['id']] = $n;
        }
        $this->assertSame(TopologyEvidenceLayerService::COLOR_BLUE, $nodesById['d:1']['visual_layer']['ring_color']);
        $this->assertSame(TopologyEvidenceLayerService::COLOR_RED, $nodesById['d:3']['visual_layer']['ring_color']);

        // Selecting ONLY ['discovered', 'resilience'] hides inferred & physical edges and colors single-path bridge orange
        $resOnly = TopologyEvidenceLayerService::applyLayers($graph, ['discovered', 'resilience']);
        $this->assertTrue($resOnly['edges'][0]['visual_layer']['visible']);
        $this->assertFalse($resOnly['edges'][3]['visual_layer']['visible'], 'Inferred FDB link hidden when Inferred layer is off');
        $this->assertSame(TopologyEvidenceLayerService::COLOR_ORANGE, $resOnly['edges'][3]['visual_layer']['stroke_color'], 'Bridge edge colored orange under Resilience layer');
    }

    public function test_topology_time_travel_detects_all_six_change_types_and_resolves_presets(): void
    {
        $beforeGraph = [
            'nodes' => [
                ['id' => 'd:1', 'device_id' => 1, 'hostname' => 'core-01', 'label' => 'core-01', 'status' => 'healthy', 'role' => 'core'],
                ['id' => 'd:2', 'device_id' => 2, 'hostname' => 'dist-01', 'label' => 'dist-01', 'status' => 'healthy', 'role' => 'distribution'],
                ['id' => 'd:3', 'device_id' => 3, 'hostname' => 'acc-01', 'label' => 'acc-01', 'status' => 'healthy', 'role' => 'access'],
                ['id' => 'd:4', 'device_id' => 4, 'hostname' => 'acc-02', 'label' => 'acc-02', 'status' => 'healthy', 'role' => 'access'],
                ['id' => 'd:5', 'device_id' => 5, 'hostname' => 'plc-01', 'label' => 'plc-01', 'status' => 'healthy', 'role' => 'server'],
            ],
            'edges' => [
                // 2-member LAG core-01 <-> dist-01
                ['source' => 'd:1', 'target' => 'd:2', 'source_ports' => ['1/1/49'], 'target_ports' => ['1/1/49'], 'link_count' => 1, 'inferred' => false, 'status' => 'up'],
                ['source' => 'd:1', 'target' => 'd:2', 'source_ports' => ['1/1/50'], 'target_ports' => ['1/1/50'], 'link_count' => 1, 'inferred' => false, 'status' => 'up'],
                // core-01:1/1/10 -> acc-01:1/1/49 (will change neighbor to acc-02!)
                ['source' => 'd:1', 'target' => 'd:3', 'source_ports' => ['1/1/10'], 'target_ports' => ['1/1/49'], 'link_count' => 1, 'inferred' => false, 'status' => 'up'],
                // dist-01 -> acc-02 (will disappear!)
                ['source' => 'd:2', 'target' => 'd:4', 'source_ports' => ['1/1/20'], 'target_ports' => ['1/1/48'], 'link_count' => 1, 'inferred' => false, 'status' => 'up'],
                // plc-01 attached on acc-01:1/1/12 (will move to acc-02:1/1/17!)
                ['source' => 'd:3', 'target' => 'd:5', 'source_ports' => ['1/1/12'], 'target_ports' => ['eth0'], 'link_count' => 1, 'inferred' => true, 'inferred_protocol' => 'FDB', 'inferred_mac' => 'AA:BB:CC:DD:EE:05', 'status' => 'up'],
            ],
        ];

        $afterGraph = [
            'nodes' => [
                ['id' => 'd:1', 'device_id' => 1, 'hostname' => 'core-01', 'label' => 'core-01', 'status' => 'healthy', 'role' => 'core'],
                ['id' => 'd:2', 'device_id' => 2, 'hostname' => 'dist-01', 'label' => 'dist-01', 'status' => 'healthy', 'role' => 'distribution'],
                ['id' => 'd:3', 'device_id' => 3, 'hostname' => 'acc-01', 'label' => 'acc-01', 'status' => 'critical', 'role' => 'access'], // Became unreachable!
                ['id' => 'd:4', 'device_id' => 4, 'hostname' => 'acc-02', 'label' => 'acc-02', 'status' => 'healthy', 'role' => 'access'],
                ['id' => 'd:5', 'device_id' => 5, 'hostname' => 'plc-01', 'label' => 'plc-01', 'status' => 'healthy', 'role' => 'server'],
            ],
            'edges' => [
                // LAG dropped from 2 members to 1 member (1/1/50 removed!)
                ['source' => 'd:1', 'target' => 'd:2', 'source_ports' => ['1/1/49'], 'target_ports' => ['1/1/49'], 'link_count' => 1, 'inferred' => false, 'status' => 'up'],
                // core-01:1/1/10 now connects to acc-02:1/1/49 (new pair + changed neighbor on 1/1/10!)
                ['source' => 'd:1', 'target' => 'd:4', 'source_ports' => ['1/1/10'], 'target_ports' => ['1/1/49'], 'link_count' => 1, 'inferred' => false, 'status' => 'up'],
                // plc-01 moved to acc-02:1/1/17!
                ['source' => 'd:4', 'target' => 'd:5', 'source_ports' => ['1/1/17'], 'target_ports' => ['eth0'], 'link_count' => 1, 'inferred' => true, 'inferred_protocol' => 'FDB', 'inferred_mac' => 'AA:BB:CC:DD:EE:05', 'status' => 'up'],
            ],
        ];

        $diff = TopologyTimeTravelService::diffSnapshots($beforeGraph, $afterGraph);
        $this->assertTrue($diff['has_changes']);
        $this->assertNotEmpty($diff['disappeared_connections'], 'Must flag disappeared connections');
        $this->assertNotEmpty($diff['new_connections'], 'Must flag new connections');
        $this->assertCount(1, $diff['changed_neighbors'], 'Must detect changed neighbor on core-01:1/1/10');
        $this->assertSame('1/1/10', $diff['changed_neighbors'][0]['local_port']);
        $this->assertCount(1, $diff['lag_membership_changes'], 'Must detect LAG 2 -> 1 member drop');
        $this->assertSame(['1/1/50'], $diff['lag_membership_changes'][0]['removed_ports']);
        $this->assertCount(1, $diff['unreachable_devices'], 'Must flag acc-01 becoming unreachable');
        $this->assertSame('acc-01', $diff['unreachable_devices'][0]['hostname']);
        $this->assertCount(1, $diff['changed_endpoint_attachments'], 'Must flag plc-01 moving switch ports');
        $this->assertSame('acc-01:1/1/12', $diff['changed_endpoint_attachments'][0]['before_attachment']);
        $this->assertSame('acc-02:1/1/17', $diff['changed_endpoint_attachments'][0]['after_attachment']);

        // Preset resolution against incident & change anchors
        $presets = TopologyTimeTravelService::resolveOperationalPresets([
            ['id' => 1, 'captured_at' => '2026-12-12 08:00:00', 'trigger_type' => 'periodic'],
            ['id' => 2, 'captured_at' => '2026-12-12 09:30:00', 'trigger_type' => 'before_change'],
            ['id' => 3, 'captured_at' => '2026-12-12 10:15:00', 'trigger_type' => 'periodic'],
            ['id' => 4, 'captured_at' => '2026-12-12 11:30:00', 'trigger_type' => 'periodic'],
        ], [
            'incident_start' => '2026-12-12 10:00:00',
            'incident_end' => '2026-12-12 11:00:00',
            'change_time' => '2026-12-12 09:45:00',
        ]);
        $this->assertSame(2, $presets['before_incident']['id']);
        $this->assertSame(3, $presets['during_incident']['id']);
        $this->assertSame(4, $presets['after_remediation']['id']);
        $this->assertSame(2, $presets['before_change']['id']);
    }

    public function test_failure_impact_simulation_covers_core_redundancy_dist_isolation_lag_capacity_and_production_uplink(): void
    {
        // Build realistic plant topology:
        // FW-01 -> Core-1 & Core-2 (redundant cores, 2-member LAG between Core-1 & Dist-1)
        // Dist-1 dual-homed to Core-1 & Core-2; Dist-2 single-homed to Core-2 with 12 downstream Access switches!
        // Plus Prod-Switch connected via single Production Uplink carrying 342 learned endpoints!
        $nodes = [
            ['id' => 'd:1', 'device_id' => 1, 'hostname' => 'fw-01', 'label' => 'fw-01', 'role' => 'firewall', 'degree' => 2],
            ['id' => 'd:2', 'device_id' => 2, 'hostname' => 'core-01', 'label' => 'core-01', 'role' => 'core', 'degree' => 3],
            ['id' => 'd:3', 'device_id' => 3, 'hostname' => 'core-02', 'label' => 'core-02', 'role' => 'core', 'degree' => 4],
            ['id' => 'd:4', 'device_id' => 4, 'hostname' => 'dist-01', 'label' => 'dist-01', 'role' => 'distribution', 'degree' => 3],
            ['id' => 'd:5', 'device_id' => 5, 'hostname' => 'dist-02', 'label' => 'dist-02', 'role' => 'distribution', 'degree' => 13],
            ['id' => 'd:6', 'device_id' => 6, 'hostname' => 'prod-sw-01', 'label' => 'prod-sw-01', 'role' => 'industrial', 'degree' => 1],
        ];
        $edges = [
            ['source' => 'd:1', 'target' => 'd:2', 'status' => 'up', 'link_count' => 1, 'speed_bps' => 10e9, 'source_ports' => ['port1'], 'target_ports' => ['1/1/1']],
            ['source' => 'd:1', 'target' => 'd:3', 'status' => 'up', 'link_count' => 1, 'speed_bps' => 10e9, 'source_ports' => ['port2'], 'target_ports' => ['1/1/1']],
            ['source' => 'd:2', 'target' => 'd:3', 'status' => 'up', 'link_count' => 1, 'speed_bps' => 40e9, 'source_ports' => ['1/1/49'], 'target_ports' => ['1/1/49']],
            // 2-member LAG between core-01 and dist-01 (indices 3 & 4)
            ['source' => 'd:2', 'target' => 'd:4', 'status' => 'up', 'link_count' => 1, 'lag_member_count' => 2, 'speed_bps' => 10e9, 'source_ports' => ['1/1/10'], 'target_ports' => ['1/1/49']],
            ['source' => 'd:2', 'target' => 'd:4', 'status' => 'up', 'link_count' => 1, 'lag_member_count' => 2, 'speed_bps' => 10e9, 'source_ports' => ['1/1/11'], 'target_ports' => ['1/1/50']],
            ['source' => 'd:3', 'target' => 'd:4', 'status' => 'up', 'link_count' => 1, 'speed_bps' => 10e9, 'source_ports' => ['1/1/10'], 'target_ports' => ['1/1/48']],
            ['source' => 'd:3', 'target' => 'd:5', 'status' => 'up', 'link_count' => 1, 'speed_bps' => 10e9, 'source_ports' => ['1/1/12'], 'target_ports' => ['1/1/49']],
            // Production uplink (index 7): dist-01 -> prod-sw-01 (carries 342 endpoints!)
            ['source' => 'd:4', 'target' => 'd:6', 'status' => 'up', 'link_count' => 1, 'port_id' => 406, 'speed_bps' => 10e9, 'source_ports' => ['1/1/24'], 'target_ports' => ['1/1/49']],
        ];
        for ($i = 1; $i <= 12; $i++) {
            $id = 100 + $i;
            $nodes[] = ['id' => 'd:'.$id, 'device_id' => $id, 'hostname' => 'acc-'.$i, 'label' => 'acc-'.$i, 'role' => 'access', 'degree' => 1];
            $edges[] = ['source' => 'd:5', 'target' => 'd:'.$id, 'status' => 'up', 'link_count' => 1, 'speed_bps' => 1e9, 'source_ports' => ['1/1/'.$i], 'target_ports' => ['1/1/49']];
        }

        $graph = ['nodes' => $nodes, 'edges' => $edges, 'ambiguous_attachments' => []];
        $telemetry = ['endpoints_by_device' => [6 => 342], 'endpoints_by_port' => [406 => 342], 'monitored_total' => count($nodes)];

        // 1. Core switch 1 -> 0 isolated switches (dual-homed redundancy absorbs failover!)
        $simCore1 = FailureImpactSimulatorService::simulate($graph, 'device', 'core-01', $telemetry);
        $this->assertTrue($simCore1['ok']);
        $this->assertSame(0, $simCore1['isolated_switches']);
        $this->assertSame('redundant_failover', $simCore1['impact_type']);
        $this->assertSame('high', $simCore1['topology_confidence']['confidence']);
        $this->assertSame(100.0, $simCore1['topology_confidence']['completeness_pct']);

        // 2. Distribution switch 2 -> 12 isolated switches!
        $simDist2 = FailureImpactSimulatorService::simulate($graph, 'device', 'dist-02', $telemetry);
        $this->assertSame(12, $simDist2['isolated_switches']);
        $this->assertSame('downstream_isolation', $simDist2['impact_type']);
        $this->assertSame('critical', $simDist2['severity']);
        $this->assertTrue($simDist2['semaphore_plan']['requires_maintenance_window']);

        // 3. LAG member 1 (e:3) -> Reduced capacity (50%), 0 isolated switches!
        $simLag = FailureImpactSimulatorService::simulate($graph, 'link', 'e:3', $telemetry);
        $this->assertSame(0, $simLag['isolated_switches']);
        $this->assertSame('reduced_capacity', $simLag['impact_type']);
        $this->assertSame(50.0, $simLag['capacity_loss_pct']);
        $this->assertSame(1, $simLag['lag_members_after']);
        $this->assertStringContainsString('Reduced capacity', $simLag['headline']);

        // 4. Production uplink (e:7) -> 342 potentially affected endpoints!
        $simProd = FailureImpactSimulatorService::simulate($graph, 'link', 'e:7', $telemetry);
        $this->assertSame(1, $simProd['isolated_switches']);
        $this->assertSame(342, $simProd['potentially_affected_endpoints']);
        $this->assertStringContainsString('342 potentially affected endpoints', $simProd['headline']);
    }

    public function test_universal_endpoint_investigation_classifies_all_six_inputs_and_synthesizes_summary(): void
    {
        $this->assertSame('ipv4', UniversalEndpointInvestigationService::classifyQuery('192.168.10.45'));
        $this->assertSame('ipv6', UniversalEndpointInvestigationService::classifyQuery('2001:db8::42'));
        $this->assertSame('mac', UniversalEndpointInvestigationService::classifyQuery('aa:bb:cc:dd:ee:ff'));
        $this->assertSame('username', UniversalEndpointInvestigationService::classifyQuery('j.doe@corp.example'));
        $this->assertSame('username', UniversalEndpointInvestigationService::classifyQuery('CORP\\jdoe'));
        $this->assertSame('inventory_id', UniversalEndpointInvestigationService::classifyQuery('FCW2142G0AB'));
        $this->assertSame('inventory_id', UniversalEndpointInvestigationService::classifyQuery('ASSET-0412'));
        $this->assertSame('hostname', UniversalEndpointInvestigationService::classifyQuery('plc-line04.plant.local'));
        $this->assertSame('interface_description', UniversalEndpointInvestigationService::classifyQuery('Line 4 Robot Controller'));

        // Synthesize summary with NAC rejection + port flaps -> attention required!
        $summary = UniversalEndpointInvestigationService::synthesizeInvestigationSummary([
            'connected_switch_port' => ['switch' => 'sw-acc-01', 'interface' => '1/1/14', 'is_edge_port' => true, 'confidence' => 94, 'oper_status' => 'up'],
            'authentication' => ['status' => 'rejected', 'username' => 'j.doe@corp.example'],
            'assigned_vlan' => ['vlan_id' => 611, 'vlan_name' => 'OT-Line4'],
            'address_assignment' => ['ip' => '10.44.11.20', 'vrf' => 'OT-A'],
            'traffic_profile' => ['util_pct' => 4.2],
            'physical_location' => ['site_name' => 'Plant-South', 'breadcrumb' => 'EMEA · Plant-South'],
            'port_history' => ['recent_events_count' => 5],
            'connectivity_evidence' => ['switch_port_status' => 'up'],
            'ai_deep_link' => '/device/14/ai',
        ]);

        $this->assertSame('AI', $summary['source']);
        $this->assertSame('attention', $summary['status']);
        $this->assertCount(2, $summary['anomalies']);
        $this->assertStringContainsString('802.1X', $summary['anomalies'][0]);
        $this->assertStringContainsString('Graylog', $summary['next_action']);
        $this->assertSame('/device/14/ai', $summary['deep_link']);
    }
}

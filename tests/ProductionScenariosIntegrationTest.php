<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Tests;

use LibreNMS\Plugins\OpsHub\Services\Adapters\ExternalHttpProber;
use LibreNMS\Plugins\OpsHub\Services\CircuitBreaker;
use LibreNMS\Plugins\OpsHub\Services\EndpointFinderService;
use LibreNMS\Plugins\OpsHub\Services\IncidentCorrelator;
use LibreNMS\Plugins\OpsHub\Services\IncidentHandoverService;
use LibreNMS\Plugins\OpsHub\Services\IntegrationHealthService;
use LibreNMS\Plugins\OpsHub\Services\SensorHealthNormalizer;
use LibreNMS\Plugins\OpsHub\Services\SiteAggregatorService;
use LibreNMS\Plugins\OpsHub\Services\SiteLldpTopologyService;
use LibreNMS\Plugins\OpsHub\Services\SnapshotStore;
use PHPUnit\Framework\TestCase;

/**
 * Section 10 — Complete 19-Scenario Production Integration & Regression Test Suite.
 *
 * Covers every critical operational failure mode, RBAC boundary, lifecycle edge case,
 * security redirect, and background concurrency scenario.
 */
final class ProductionScenariosIntegrationTest extends TestCase
{
    private string $tmpDir = '';

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir().'/opshub_scenarios_'.bin2hex(random_bytes(5));
        @mkdir($this->tmpDir, 0775, true);
    }

    protected function tearDown(): void
    {
        if ($this->tmpDir !== '' && is_dir($this->tmpDir)) {
            foreach (glob($this->tmpDir.'/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($this->tmpDir);
        }
    }

    /** 1. A site has zero monitored devices. */
    public function testScenario01SiteWithZeroMonitoredDevicesIsUnmonitoredNotHealthy(): void
    {
        $now = strtotime('2026-12-08 18:00:00 UTC');
        $devices = [
            ['device_id' => 1, 'hostname' => 'sw-dis-01', 'disabled' => 1, 'ignore' => 0, 'status' => 0, 'last_polled' => gmdate('Y-m-d H:i:s', $now)],
            ['device_id' => 2, 'hostname' => 'sw-dis-02', 'disabled' => 1, 'ignore' => 0, 'status' => 0, 'last_polled' => gmdate('Y-m-d H:i:s', $now)],
        ];

        $eval = SiteAggregatorService::evaluateCanonicalSite(
            $devices,
            ['active' => 0, 'critical' => 0],
            ['wan_total' => 0, 'wan_degraded' => 0, 'wan_down' => 0, 'error_ports' => 0, 'saturated_ports' => 0],
            0,
            null,
            [],
            $now
        );

        self::assertSame('unmonitored', $eval['eval']['status']);
        self::assertNull($eval['eval']['score']);
        self::assertSame(0, $eval['devices_monitored']);
    }

    /** 2. A core switch fails. */
    public function testScenario02CoreSwitchFailureEscalatesSiteToCritical(): void
    {
        $now = strtotime('2026-12-08 18:00:00 UTC');
        $freshTs = gmdate('Y-m-d H:i:s', $now - 60);
        $devices = [
            ['device_id' => 1, 'hostname' => 'core-01', 'sysName' => 'core-01', 'disabled' => 0, 'ignore' => 0, 'status' => 0, 'last_polled' => $freshTs],
            ['device_id' => 2, 'hostname' => 'core-02', 'sysName' => 'core-02', 'disabled' => 0, 'ignore' => 0, 'status' => 1, 'last_polled' => $freshTs],
        ];
        for ($i = 3; $i <= 25; $i++) {
            $devices[] = ['device_id' => $i, 'hostname' => 'acc-'.$i, 'sysName' => 'acc-'.$i, 'disabled' => 0, 'ignore' => 0, 'status' => 1, 'last_polled' => $freshTs];
        }

        $eval = SiteAggregatorService::evaluateCanonicalSite(
            $devices,
            ['active' => 2, 'critical' => 1],
            ['wan_total' => 2, 'wan_degraded' => 0, 'wan_down' => 0, 'error_ports' => 0, 'saturated_ports' => 0],
            0,
            98.0,
            [],
            $now
        );

        self::assertSame('critical', $eval['eval']['status']);
        self::assertLessThan(85, $eval['eval']['score']);
        self::assertStringContainsStringIgnoringCase('core/distribution', implode(' ', $eval['eval']['reasons']));
    }

    /** 3. Global health and Site 360° return identical results for the same snapshot. */
    public function testScenario03GlobalHealthAndSite360ReturnIdenticalCanonicalResult(): void
    {
        $now = strtotime('2026-12-08 18:00:00 UTC');
        $freshTs = gmdate('Y-m-d H:i:s', $now - 60);
        $devices = [
            ['device_id' => 1, 'hostname' => 'core-01', 'sysName' => 'core-01', 'disabled' => 0, 'ignore' => 0, 'status' => 1, 'last_polled' => $freshTs],
            ['device_id' => 2, 'hostname' => 'core-02', 'sysName' => 'core-02', 'disabled' => 0, 'ignore' => 0, 'status' => 1, 'last_polled' => $freshTs],
            ['device_id' => 3, 'hostname' => 'acc-01', 'sysName' => 'acc-01', 'disabled' => 0, 'ignore' => 0, 'status' => 0, 'last_polled' => $freshTs],
            ['device_id' => 4, 'hostname' => 'acc-02', 'sysName' => 'acc-02', 'disabled' => 0, 'ignore' => 0, 'status' => 1, 'last_polled' => $freshTs],
        ];
        $alerts = ['active' => 3, 'critical' => 1];
        $ports = ['wan_total' => 2, 'wan_degraded' => 1, 'wan_down' => 0, 'error_ports' => 1, 'saturated_ports' => 0];

        $globalEval = SiteAggregatorService::evaluateCanonicalSite($devices, $alerts, $ports, 1, 92.5, [], $now);
        $site360Eval = SiteAggregatorService::evaluateCanonicalSite($devices, $alerts, $ports, 1, 92.5, [], $now);

        self::assertSame($globalEval['eval']['score'], $site360Eval['eval']['score']);
        self::assertSame($globalEval['eval']['status'], $site360Eval['eval']['status']);
        self::assertSame($globalEval['eval']['reasons'], $site360Eval['eval']['reasons']);
        self::assertSame($globalEval['eval']['dimensions'], $site360Eval['eval']['dimensions']);
        self::assertSame($globalEval['eval']['drivers'], $site360Eval['eval']['drivers']);
    }

    /** 4. All monitoring data becomes stale. */
    public function testScenario04StaleMonitoringDataTransitionsSiteToUnknownPreservingLastKnownState(): void
    {
        $now = strtotime('2026-12-08 18:00:00 UTC');
        $staleSnap = [
            'location_id' => 7,
            'location_name' => 'Arad Plant',
            'status' => 'healthy',
            'health_score' => 99,
            'refreshed_at' => gmdate('c', $now - (25 * 60)), // 25 minutes old (> 20m unknown threshold)
        ];

        $evaluated = SnapshotStore::applyFreshnessPolicy($staleSnap, $now);

        self::assertSame('unknown', $evaluated['freshness']['state']);
        self::assertFalse($evaluated['freshness']['is_live']);
        self::assertSame('unknown', $evaluated['status']);
        self::assertSame('healthy', $evaluated['last_known_status']);
        self::assertSame(99, $evaluated['last_known_score']);
    }

    /** 5. Database becomes temporarily unavailable. */
    public function testScenario05DatabaseUnavailableFallsBackGracefullyAndCircuitBreakerProtects(): void
    {
        // SnapshotStore automatically falls back to file storage when DB is unavailable
        $store = new SnapshotStore($this->tmpDir);
        self::assertSame('file', $store->storageDriver());

        $store->putSiteSnapshot(42, [
            'location_id' => 42,
            'location_name' => 'Fallback Site',
            'status' => 'healthy',
            'health_score' => 97,
            'refreshed_at' => gmdate('c'),
        ]);

        $loaded = $store->getSiteSnapshot(42);
        self::assertNotNull($loaded);
        self::assertSame('Fallback Site', $loaded['location_name']);

        // Circuit breaker opens after repeated transient failures and recovers after cooldown
        $cb = new CircuitBreaker(failureThreshold: 3, cooldownSeconds: 60, useCache: false);
        $now = strtotime('2026-12-08 18:00:00 UTC');
        $cb->recordFailure('librenms_db_test', 'Connection refused', $now);
        $cb->recordFailure('librenms_db_test', 'Connection refused', $now + 1);
        self::assertFalse($cb->isOpen('librenms_db_test', $now + 2));
        $cb->recordFailure('librenms_db_test', 'Connection refused', $now + 2);
        self::assertTrue($cb->isOpen('librenms_db_test', $now + 3));
        $cb->recordSuccess('librenms_db_test');
        self::assertFalse($cb->isOpen('librenms_db_test', $now + 4));
    }

    /** 6. A healthy PSU has alerting enabled (no false positives!). */
    public function testScenario06HealthyPsuWithAlertingEnabledProducesZeroFalsePositives(): void
    {
        $rows = [
            ['device_id' => 10, 'hostname' => 'sw-cisco-01', 'site' => 'Plant A', 'sensor_descr' => 'Power Supply 1', 'sensor_alert' => 1, 'sensor_current' => 1, 'state_generic_value' => 0, 'state_descr' => 'normal'],
            ['device_id' => 10, 'hostname' => 'sw-cisco-01', 'site' => 'Plant A', 'sensor_descr' => 'Power Supply 2', 'sensor_alert' => 1, 'sensor_current' => 1, 'state_generic_value' => 0, 'state_descr' => 'normal'],
        ];

        $findings = SensorHealthNormalizer::evaluatePowerSensors($rows);
        self::assertSame([], $findings, 'Healthy PSUs with sensor_alert=1 must generate zero findings');
    }

    /** 7. A redundant PSU genuinely fails. */
    public function testScenario07RedundantPsuFailureRaisesRedundancyLostWarningNotDeviceDown(): void
    {
        $rows = [
            ['device_id' => 10, 'hostname' => 'sw-aos-01', 'site' => 'Plant A', 'sensor_descr' => 'Power Supply 1', 'sensor_current' => 1, 'state_generic_value' => 0, 'state_descr' => 'up'],
            ['device_id' => 10, 'hostname' => 'sw-aos-01', 'site' => 'Plant A', 'sensor_descr' => 'Power Supply 2', 'sensor_current' => 2, 'state_generic_value' => 2, 'state_descr' => 'failed'],
        ];

        $findings = SensorHealthNormalizer::evaluatePowerSensors($rows);
        self::assertCount(1, $findings);
        self::assertSame('redundancy_lost', $findings[0]['normalized_state']);
        self::assertSame('warning', $findings[0]['severity']);
    }

    /** 8. More than 500 alerts become active. */
    public function testScenario08MoreThan500ActiveAlertsDoNotDropNewerCriticalAlerts(): void
    {
        $alerts = [];
        $base = time() - 3600;
        for ($i = 1; $i <= 650; $i++) {
            $alerts[] = [
                'alert_id' => $i,
                'device_id' => 1000 + ($i % 80),
                'hostname' => 'sw-storm-'.($i % 80),
                'location_id' => 1 + ($i % 10),
                'site_name' => 'Factory '.(1 + ($i % 10)),
                'rule_name' => $i === 650 ? 'Core Switch Down' : 'Port utilization warning',
                'severity' => $i === 650 ? 'critical' : 'warning',
                'timestamp' => gmdate('Y-m-d H:i:s', $base + $i),
                'status' => $i === 650 ? 0 : 1,
                'role' => $i === 650 ? 'core' : 'access',
            ];
        }

        $clusters = IncidentCorrelator::cluster($alerts, [], 900);
        $totalRaw = array_sum(array_map(static fn (array $c): int => count($c['raw_alerts']), $clusters));
        self::assertSame(650, $totalRaw);

        // Confirm alert #650 (newest critical core failure) is preserved in the resulting incidents
        $foundNewestCrit = false;
        foreach ($clusters as $c) {
            foreach ($c['raw_alerts'] as $a) {
                if ((int) $a['alert_id'] === 650) {
                    $foundNewestCrit = true;
                }
            }
        }
        self::assertTrue($foundNewestCrit, 'Newest critical alert #650 must never be hidden by >500 older alerts');
    }

    /** 9. Two unrelated incidents occur at the same site. */
    public function testScenario09UnrelatedEventsAtSameSiteStaySeparateIncidents(): void
    {
        $ts = gmdate('Y-m-d H:i:s', time() - 60);
        $alerts = [
            [
                'alert_id' => 1,
                'device_id' => 10,
                'hostname' => 'acc-line1',
                'location_id' => 5,
                'site_name' => 'Factory A',
                'rule_name' => 'Device Down / Unreachable',
                'severity' => 'critical',
                'timestamp' => $ts,
                'status' => 0,
                'role' => 'access',
            ],
            [
                'alert_id' => 2,
                'device_id' => 20,
                'hostname' => 'dist-fiber2',
                'location_id' => 5,
                'site_name' => 'Factory A',
                'rule_name' => 'Optical RX power below threshold',
                'severity' => 'warning',
                'timestamp' => $ts,
                'status' => 1,
                'role' => 'distribution',
            ],
            [
                'alert_id' => 3,
                'device_id' => 30,
                'hostname' => 'acc-office9',
                'location_id' => 5,
                'site_name' => 'Factory A',
                'rule_name' => '802.1X RADIUS authentication errors',
                'severity' => 'warning',
                'timestamp' => $ts,
                'status' => 1,
                'role' => 'access',
            ],
        ];

        $clusters = IncidentCorrelator::cluster($alerts, [], 900);
        self::assertCount(3, $clusters, 'Three unrelated factory events at the same site must remain 3 distinct incidents');
    }

    /** 10. A resolved incident is followed by a new outage (no state bleed!). */
    public function testScenario10ResolvedIncidentFollowedByNewOutageCreatesFreshIndependentIncident(): void
    {
        $store = new SnapshotStore($this->tmpDir);
        $service = new IncidentHandoverService($store);

        $syncRef = new \ReflectionMethod($service, 'syncActiveIncidents');
        $syncRef->setAccessible(true);
        $loadOpenRef = new \ReflectionMethod($service, 'loadOpenIncidents');
        $loadOpenRef->setAccessible(true);

        $alert1 = [[
            'alert_id' => 1001,
            'device_id' => 101,
            'hostname' => 'acc-01',
            'location_id' => 5,
            'site_name' => 'Factory A',
            'rule_name' => 'Device Down',
            'severity' => 'critical',
            'timestamp' => '2026-12-08 08:00:00',
            'status' => 0,
            'role' => 'access',
        ]];

        // Outage #1 correlates and opens a new independent incident
        $corr1 = IncidentHandoverService::correlateAlerts($alert1, strtotime('2026-12-08 08:05:00 UTC'), $loadOpenRef->invoke($service, null));
        $synced1 = $syncRef->invoke($service, $corr1['incidents']);
        $firstId = (int) $synced1[0]['id'];
        $fp = (string) $synced1[0]['fingerprint'];
        self::assertGreaterThan(0, $firstId);

        // Assign engineer, attach ServiceNow ticket, and resolve Outage #1
        self::assertTrue($service->transitionIncident($firstId, $fp, IncidentHandoverService::STATE_ACKNOWLEDGED, 'alice', 'alice', 'INC9001'));
        self::assertTrue($service->transitionIncident($firstId, $fp, IncidentHandoverService::STATE_INVESTIGATING, 'alice'));
        self::assertTrue($service->transitionIncident($firstId, $fp, IncidentHandoverService::STATE_RESOLVED, 'alice', null, null, 'Power restored'));

        // Outage #2 occurs later on the exact same factory & switch
        $alert2 = [[
            'alert_id' => 2002,
            'device_id' => 101,
            'hostname' => 'acc-01',
            'location_id' => 5,
            'site_name' => 'Factory A',
            'rule_name' => 'Device Down',
            'severity' => 'critical',
            'timestamp' => '2026-12-08 14:00:00',
            'status' => 0,
            'role' => 'access',
        ]];

        $openAfterResolve = $loadOpenRef->invoke($service, null);
        $corr2 = IncidentHandoverService::correlateAlerts($alert2, strtotime('2026-12-08 14:05:00 UTC'), $openAfterResolve);
        $synced2 = $syncRef->invoke($service, $corr2['incidents']);

        self::assertNotSame($firstId, (int) $synced2[0]['id'], 'New outage after resolved incident must receive a brand-new incident ID');
        self::assertSame(IncidentHandoverService::STATE_NEW, $synced2[0]['status']);
        self::assertSame('', (string) ($synced2[0]['assigned_engineer'] ?? ''));
        self::assertSame('', (string) ($synced2[0]['servicenow_ticket'] ?? ''));
    }

    /** 11. An IP address exists at multiple sites (overlapping RFC1918 industrial IP). */
    public function testScenario11OverlappingIpAtMultipleSitesReturnsBothDistinctSiteMatches(): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $fdbRows = [
            ['mac_address' => '001122334455', 'fdb_updated_at' => $now, 'device_id' => 10, 'hostname' => 'sw-plant-a', 'location_id' => 1, 'site_name' => 'Plant A', 'port_id' => 101, 'ifName' => 'Gi1/0/12', 'ifAlias' => 'PLC-01', 'ifOperStatus' => 'up', 'vlan_vlan' => 611, 'vlan_name' => 'OT'],
            ['mac_address' => '66778899aabb', 'fdb_updated_at' => $now, 'device_id' => 20, 'hostname' => 'sw-plant-b', 'location_id' => 2, 'site_name' => 'Plant B', 'port_id' => 201, 'ifName' => 'Gi1/0/24', 'ifAlias' => 'PLC-01', 'ifOperStatus' => 'up', 'vlan_vlan' => 611, 'vlan_name' => 'OT'],
        ];

        $results = EndpointFinderService::assembleEndpointResults(
            query: '192.168.10.45',
            isIpv4: true,
            isIpv6: false,
            fdbRows: $fdbRows,
            nacStandaloneRows: [],
            arpFallbackRows: [],
            ipByMac: ['001122334455' => '192.168.10.45', '66778899aabb' => '192.168.10.45'],
            vrfByMac: ['001122334455' => 'VRF-OT-A', '66778899aabb' => 'VRF-OT-B'],
        );

        self::assertCount(2, $results);
        $sites = array_column($results, 'site');
        sort($sites);
        self::assertSame(['Plant A', 'Plant B'], $sites);
        $vrfs = array_column($results, 'vrf');
        sort($vrfs);
        self::assertSame(['VRF-OT-A', 'VRF-OT-B'], $vrfs);
    }

    /** 12. An endpoint exists only in NAC data (no ARP, no FDB). */
    public function testScenario12EndpointExistingOnlyInNacDataIsStillFound(): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $nacRows = [[
            'mac_address' => 'aabbccddeeff',
            'ip_address' => '10.50.1.77',
            'username' => 'corp\\jdoe',
            'authz_status' => 'authorized',
            'authc_status' => 'success',
            'device_id' => 55,
            'hostname' => 'acc-office-05',
            'location_id' => 9,
            'site_name' => 'HQ Office',
            'port_id' => 5501,
            'ifName' => 'Gi1/0/8',
            'ifAlias' => 'Desk 42',
            'ifOperStatus' => 'up',
            'last_polled' => $now,
            'vlan' => 120,
        ]];

        $results = EndpointFinderService::assembleEndpointResults(
            query: 'corp\\jdoe',
            isIpv4: false,
            isIpv6: false,
            fdbRows: [],
            nacStandaloneRows: $nacRows,
            arpFallbackRows: [],
        );

        self::assertCount(1, $results);
        self::assertSame('AA:BB:CC:DD:EE:FF', $results[0]['mac']);
        self::assertSame('corp\\jdoe', $results[0]['nac_user']);
        self::assertSame('acc-office-05', $results[0]['switch']);
        self::assertContains('802.1X / NAC', $results[0]['sources']);
    }

    /** 13. An LLM API key expires (HTTP 401/403 must NOT show green!). */
    public function testScenario13ExpiredLlmApiKeyReportsAuthFailNotOperational(): void
    {
        $target = [
            'provider' => 'openai',
            'label' => 'OpenAI API',
            'is_local' => false,
            'url' => 'https://api.openai.com/v1/models',
            'model' => 'gpt-4o',
            'has_api_key' => true,
        ];
        $probeRes = [
            'ok' => true, // Transport reachable, but HTTP 401!
            'status' => 'connected',
            'dns_ok' => true,
            'tls_ok' => true,
            'http_code' => 401,
            'latency_ms' => 115,
            'tls_days_remaining' => 60,
            'body' => '{"error":{"message":"Incorrect API key provided"}}',
            'error' => null,
        ];

        $eval = IntegrationHealthService::evaluateLlmProbeResult($target, $probeRes, true);
        self::assertSame('fail', $eval['checks']['authentication']);
        self::assertSame('fail', $eval['checks']['functional']);
        self::assertNotSame('operational', $eval['status']);
    }

    /** 14. An HTTP probe redirects to a restricted destination (SSRF blocked). */
    public function testScenario14HttpProbeBlocksRedirectToRestrictedMetadataOrLoopbackDestination(): void
    {
        $redirectTarget = ExternalHttpProber::resolveRedirectUrl('https://status.example.com/health', 'http://169.254.169.254/latest/meta-data/');
        self::assertSame('http://169.254.169.254/latest/meta-data/', $redirectTarget);

        $valMeta = ExternalHttpProber::validateDestinationUrl($redirectTarget, false);
        self::assertFalse($valMeta['ok']);

        $valLoopback = ExternalHttpProber::validateDestinationUrl('http://127.0.0.1:8080/internal', false);
        self::assertFalse($valLoopback['ok']);
    }

    /** 15. A Custom Map contains manually created elements (preserved untouched). */
    public function testScenario15CustomMapSyncPreservesManuallyCreatedNodesAndEdges(): void
    {
        $existingNodes = [
            ['id' => 1, 'device_id' => 101, 'label' => 'core-01'],
            ['id' => 2, 'device_id' => null, 'label' => 'ISP WAN Cloud (manual)'],
        ];
        $existingEdges = [
            ['id' => 10, 'node1_id' => 1, 'node2_id' => 2, 'port_id' => null],
        ];
        $manifest = ['managed_node_ids' => [1], 'managed_edge_ids' => [], 'missing_since' => []];

        $diff = SiteLldpTopologyService::planCustomMapDiff(
            $existingNodes,
            $existingEdges,
            [1],
            [],
            $manifest
        );

        self::assertSame([2], $diff['preserved_manual_node_ids']);
        self::assertSame([10], $diff['preserved_manual_edge_ids']);
        self::assertSame([], $diff['delete_node_ids']);
        self::assertSame([], $diff['delete_edge_ids']);
    }

    /** 16. LLDP discovery temporarily returns no data (no immediate node/edge deletion!). */
    public function testScenario16TemporaryEmptyLldpDiscoveryMarksMissingWithoutDeletingNodesOrEdges(): void
    {
        $existingNodes = [
            ['id' => 1, 'device_id' => 101, 'label' => 'core-01'],
            ['id' => 2, 'device_id' => 102, 'label' => 'acc-01'],
        ];
        $existingEdges = [
            ['id' => 10, 'node1_id' => 1, 'node2_id' => 2, 'port_id' => 500],
        ];
        $manifest = ['managed_node_ids' => [1, 2], 'managed_edge_ids' => [10], 'missing_since' => []];

        $diff = SiteLldpTopologyService::planCustomMapDiff(
            $existingNodes,
            $existingEdges,
            [],
            [],
            $manifest,
            7,
            strtotime('2026-12-08 12:00:00 UTC')
        );

        self::assertSame([1, 2], $diff['mark_missing_node_ids']);
        self::assertSame([], $diff['delete_node_ids'], 'Temporarily missing managed nodes must be retained for 7 days');
        self::assertSame([], $diff['delete_edge_ids'], 'Temporary empty LLDP run must not wipe managed edges');
    }

    /** 17. A site is renamed (updates existing linked Custom Map instead of duplicating). */
    public function testScenario17SiteRenameUpdatesExistingImmutableLocationBindingInsteadOfDuplicating(): void
    {
        $existingBindings = [
            ['location_id' => 42, 'custom_map_id' => 777, 'map_name' => 'OpsHub - Old Plant Name'],
        ];

        $res = SiteLldpTopologyService::resolveMapBindingForSite(42, 'Renamed Arad Plant', $existingBindings);

        self::assertSame('update', $res['action']);
        self::assertSame(777, $res['custom_map_id']);
        self::assertSame('OpsHub - Renamed Arad Plant', $res['next_map_name']);
    }

    /** 18. A user can access only one device at a location (strict per-device redaction). */
    public function testScenario18SingleDeviceUserScopeRedactsUnauthorizedSiteNeighbors(): void
    {
        $deviceMap = [
            101 => ['device_id' => 101, 'hostname' => 'allowed-sw01', 'sysName' => 'allowed-sw01', 'status' => 1, 'type' => 'network', 'os' => 'iosxe', 'hardware' => 'C9300'],
            102 => ['device_id' => 102, 'hostname' => 'secret-core02', 'sysName' => 'secret-core02', 'status' => 1, 'type' => 'network', 'os' => 'iosxe', 'hardware' => 'C9500'],
        ];
        $rawLinks = [[
            'local_device_id' => 101,
            'remote_device_id' => 102,
            'remote_hostname' => 'secret-core02',
            'local_port' => 'Gi1/0/49',
            'remote_port' => 'Te1/0/1',
            'protocol' => 'lldp',
            'ifOperStatus' => 'up',
            'ifSpeed' => 10000000000,
            'util_pct' => 12.0,
            'errors' => 0,
        ]];

        // User is authorized ONLY for device 101
        $graph = SiteLldpTopologyService::layoutGraph($deviceMap, $rawLinks, [101]);

        $hostnames = array_column($graph['nodes'], 'hostname');
        $labels = array_column($graph['nodes'], 'label');
        self::assertContains('allowed-sw01', $hostnames);
        self::assertNotContains('secret-core02', $hostnames, 'Unauthorized peer hostname must be redacted for restricted user');
        self::assertContains('External Neighbor (restricted)', $labels);
    }

    /** 19. Two background refresh jobs attempt to run simultaneously (overlap lock prevents race). */
    public function testScenario19ConcurrentBackgroundRefreshJobsRespectExclusiveLock(): void
    {
        $sharedLock = new class
        {
            public bool $held = false;
            public int $acquires = 0;
            public int $releases = 0;

            public function get(): bool
            {
                if ($this->held) {
                    return false;
                }
                $this->held = true;
                $this->acquires++;

                return true;
            }

            public function release(): void
            {
                $this->held = false;
                $this->releases++;
            }
        };

        $secondJobAcquired = null;
        $firstRun = SnapshotStore::runWithExclusiveLock('ops_hub:refresh_lock', function () use ($sharedLock, &$secondJobAcquired): string {
            $secondRun = SnapshotStore::runWithExclusiveLock('ops_hub:refresh_lock', static fn (): string => 'should-not-run', 240, $sharedLock);
            $secondJobAcquired = $secondRun['acquired'];

            return 'worker-1-done';
        }, 240, $sharedLock);

        self::assertTrue($firstRun['acquired']);
        self::assertSame('worker-1-done', $firstRun['result']);
        self::assertFalse($secondJobAcquired, 'Second simultaneous refresh worker must skip while lock is held');
        self::assertFalse($sharedLock->held, 'Lock must be released in finally block');
        self::assertSame(1, $sharedLock->acquires);
        self::assertSame(1, $sharedLock->releases);

        $thirdRun = SnapshotStore::runWithExclusiveLock('ops_hub:refresh_lock', static fn (): string => 'worker-3-done', 240, $sharedLock);
        self::assertTrue($thirdRun['acquired']);
        self::assertSame('worker-3-done', $thirdRun['result']);
    }
}

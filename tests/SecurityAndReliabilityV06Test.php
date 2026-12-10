<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Tests;

use LibreNMS\Plugins\OpsHub\Services\AccessGuard;
use LibreNMS\Plugins\OpsHub\Services\Adapters\ExternalHttpProber;
use LibreNMS\Plugins\OpsHub\Services\EndpointFinderService;
use LibreNMS\Plugins\OpsHub\Services\IntegrationHealthService;
use LibreNMS\Plugins\OpsHub\Services\SiteAggregatorService;
use LibreNMS\Plugins\OpsHub\Services\SiteLldpTopologyService;
use LibreNMS\Plugins\OpsHub\Services\SnapshotStore;
use PHPUnit\Framework\TestCase;

final class SecurityAndReliabilityV06Test extends TestCase
{
    public function testSnapshotFreshnessPolicyEnforcesFourTiersAndUnknownExpiry(): void
    {
        $now = strtotime('2026-12-08 17:30:00 UTC');

        // 0-5 min -> fresh (Live)
        $fresh = SnapshotStore::evaluateFreshness(gmdate('c', $now - 120), $now);
        self::assertSame('fresh', $fresh['state']);
        self::assertTrue($fresh['is_live']);

        // 5-10 min -> delayed
        $delayed = SnapshotStore::evaluateFreshness(gmdate('c', $now - 420), $now);
        self::assertSame('delayed', $delayed['state']);
        self::assertFalse($delayed['is_live']);

        // 10-20 min -> stale
        $stale = SnapshotStore::evaluateFreshness(gmdate('c', $now - 900), $now);
        self::assertSame('stale', $stale['state']);

        // >20 min -> unknown, preserving last_known_status instead of reporting verified healthy
        $expiredSnap = SnapshotStore::applyFreshnessPolicy([
            'location_id' => 1,
            'status' => 'healthy',
            'health_score' => 100,
            'refreshed_at' => gmdate('c', $now - 1800),
        ], $now);
        self::assertSame('unknown', $expiredSnap['status']);
        self::assertNull($expiredSnap['health_score']);
        self::assertSame('healthy', $expiredSnap['last_known_status']);
        self::assertSame(100, $expiredSnap['last_known_score']);
    }

    public function testAuthenticatedLlmProbeRejectsInvalidApiKeyAndVerifiesModelCatalog(): void
    {
        $target = [
            'is_local' => false,
            'description' => 'External model · gpt-4o-mini',
            'model' => 'gpt-4o-mini',
        ];

        // 401 when auth headers were actually sent MUST fail authentication (never false-green!)
        $badKey = IntegrationHealthService::evaluateLlmProbeResult($target, [
            'http_code' => 401,
            'dns_ok' => true,
            'tls_ok' => true,
            'latency_ms' => 120,
            'body' => '{"error":{"message":"Invalid API key"}}',
        ], true);
        self::assertSame('unavailable', $badKey['status']);
        self::assertSame('fail', $badKey['checks']['authentication']);
        self::assertSame('fail', $badKey['checks']['functional']);

        // 200 with model present in catalog -> operational + auth ok + model_availability ok
        $valid = IntegrationHealthService::evaluateLlmProbeResult($target, [
            'http_code' => 200,
            'dns_ok' => true,
            'tls_ok' => true,
            'tls_days_remaining' => 90,
            'latency_ms' => 140,
            'body' => json_encode(['data' => [['id' => 'gpt-4o-mini'], ['id' => 'gpt-4o']]]),
        ], true);
        self::assertSame('operational', $valid['status']);
        self::assertSame('ok', $valid['checks']['authentication']);
        self::assertSame('ok', $valid['checks']['model_availability']);
        self::assertTrue($valid['model_found']);

        // 200 but configured model missing -> degraded warning
        $missingModel = IntegrationHealthService::evaluateLlmProbeResult($target, [
            'http_code' => 200,
            'dns_ok' => true,
            'tls_ok' => true,
            'latency_ms' => 140,
            'body' => json_encode(['data' => [['id' => 'other-model']]]),
        ], true);
        self::assertSame('degraded', $missingModel['status']);
        self::assertSame('warn', $missingModel['checks']['model_availability']);
        self::assertFalse($missingModel['model_found']);

        // Provider-specific auth headers
        self::assertContains('x-goog-api-key: secret', IntegrationHealthService::buildLlmAuthHeaders('gemini', 'https://generativelanguage.googleapis.com/v1beta', 'secret'));
        self::assertContains('x-api-key: secret', IntegrationHealthService::buildLlmAuthHeaders('anthropic', 'https://api.anthropic.com', 'secret'));
        self::assertContains('Authorization: Bearer secret', IntegrationHealthService::buildLlmAuthHeaders('openai_compatible', 'https://api.openai.com/v1', 'secret'));
    }

    public function testCustomMapDiffPreservesManualNodesManualEdgesAndTemporarilyMissingDevices(): void
    {
        $now = strtotime('2026-12-08 17:00:00 UTC');
        $existingNodes = [
            ['id' => 1, 'device_id' => 10, 'label' => 'core-sw01'],       // managed, active
            ['id' => 2, 'device_id' => 11, 'label' => 'acc-sw02'],        // managed, missing 1 day (<7d) -> mark missing!
            ['id' => 3, 'device_id' => 12, 'label' => 'old-sw03'],        // managed, missing 10 days (>=7d) -> delete!
            ['id' => 99, 'device_id' => null, 'label' => 'WAN Cloud'],    // MANUAL node (not in managed_node_ids) -> NEVER delete!
        ];
        $existingEdges = [
            ['id' => 10, 'node1_id' => 1, 'node2_id' => 2, 'port_id' => 500],   // managed, stale -> delete
            ['id' => 999, 'node1_id' => 1, 'node2_id' => 99, 'port_id' => null], // MANUAL fiber edge -> NEVER delete!
        ];
        $manifest = [
            'managed_node_ids' => [1, 2, 3],
            'managed_edge_ids' => [10],
            'missing_since' => [
                '2' => gmdate('c', $now - 86400),        // 1 day missing
                '3' => gmdate('c', $now - 10 * 86400),   // 10 days missing
            ],
        ];

        $diff = SiteLldpTopologyService::planCustomMapDiff(
            $existingNodes,
            $existingEdges,
            [1],
            ['1:5:600'],
            $manifest,
            7,
            $now,
        );

        self::assertSame([99], $diff['preserved_manual_node_ids']);
        self::assertSame([999], $diff['preserved_manual_edge_ids']);
        self::assertSame([2], $diff['mark_missing_node_ids']);
        self::assertSame([3], $diff['delete_node_ids']);
        self::assertSame([10], $diff['delete_edge_ids']);
    }

    public function testSsrfRedirectValidationBlocksPrivateDestinationsAndRbacRedactsUnauthorizedNeighbors(): void
    {
        // Direct and redirect destinations to RFC1918/loopback must be blocked when allowPrivateIps = false
        self::assertFalse(ExternalHttpProber::validateDestinationUrl('http://127.0.0.1:8080/admin', false)['ok']);
        self::assertFalse(ExternalHttpProber::validateDestinationUrl('http://169.254.169.254/latest/meta-data/', false)['ok']);
        self::assertFalse(ExternalHttpProber::validateDestinationUrl('http://10.0.0.1/', false)['ok']);
        self::assertTrue(ExternalHttpProber::validateDestinationUrl('http://10.0.0.1/', true)['ok']);
        self::assertSame('https://example.com/v2/health', ExternalHttpProber::resolveRedirectUrl('https://example.com/v1', '/v2/health'));

        // Restricted user LLDP external neighbor redaction
        $graph = SiteLldpTopologyService::layoutGraph(
            [10 => ['device_id' => 10, 'hostname' => 'allowed-sw', 'status' => 1, 'alerts' => 0, 'type' => 'network']],
            [[
                'local_device_id' => 10,
                'local_port_id' => 100,
                'local_ifName' => 'Gi1/0/1',
                'remote_device_id' => 999,
                'remote_hostname' => 'secret-core-router',
                'remote_port' => 'Te1/1/1',
                'remote_status' => 1,
                'protocol' => 'LLDP',
            ]],
            [10], // User ONLY authorized for device 10, NOT 999!
        );
        $labels = array_map(static fn (array $n): string => $n['label'], $graph['nodes']);
        self::assertNotContains('secret-core-router', $labels);
        self::assertContains('External Neighbor (restricted)', $labels);

        // Endpoint Finder MAC variants, IPv6 variants, and confidence scoring
        self::assertContains('aa:bb:cc:dd:ee:ff', EndpointFinderService::macVariants('aabbccddeeff'));
        self::assertContains('aabb.ccdd.eeff', EndpointFinderService::macVariants('aabbccddeeff'));
        self::assertContains('2001:db8::1', EndpointFinderService::ipv6Variants('2001:0db8:0000:0000:0000:0000:0000:0001'));
        $edgeConf = EndpointFinderService::computeConfidence(false, true, true, true, true, gmdate('Y-m-d H:i:s'));
        $trunkConf = EndpointFinderService::computeConfidence(true, true, false, true, false, gmdate('Y-m-d H:i:s', time() - 100000));
        self::assertGreaterThan($trunkConf, $edgeConf);

        // Dedicated Ops Hub permission definitions
        self::assertCount(6, AccessGuard::ALL_PERMISSIONS);
    }

    public function testSecurityLifecycleSectionSupportsModernSnmpSecretsAndMissingLegacyColumn(): void
    {
        $devices = [
            ['device_id' => 1, 'hostname' => 'core-sw-01', 'os' => 'aos8', 'version' => '8.9.221.R03'],
            ['device_id' => 2, 'hostname' => 'acc-sw-01', 'os' => 'aos8', 'version' => '8.9.221.R03'],
            ['device_id' => 3, 'hostname' => 'old-ups-01', 'os' => 'apc', 'version' => '6.8.2'],
        ];

        // Modern LibreNMS 2026: devices.snmpver dropped, SNMP versions resolved from device_polling_methods + secrets
        $payload = SiteAggregatorService::buildSecurityLifecyclePayload(
            $devices,
            [1 => 'v3', 2 => 'v2c', 3 => 'v1'],
            true,
            'nautobot',
        );

        self::assertSame('security', $payload['section']);
        self::assertTrue($payload['snmp_telemetry_available']);
        self::assertSame(2, $payload['legacy_snmp_count']);
        self::assertCount(2, $payload['legacy_snmp_devices']);
        self::assertSame('acc-sw-01', $payload['legacy_snmp_devices'][0]['hostname']);
        self::assertSame('v2c', $payload['legacy_snmp_devices'][0]['snmpver']);
        self::assertSame('old-ups-01', $payload['legacy_snmp_devices'][1]['hostname']);
        self::assertSame('v1', $payload['legacy_snmp_devices'][1]['snmpver']);
        self::assertSame(['aos8 8.9.221.R03' => 2, 'apc 6.8.2' => 1], $payload['firmware_matrix']);

        // When SNMP telemetry cannot be read, mark unavailable instead of falsely reporting SNMPv3-only
        $unavailable = SiteAggregatorService::buildSecurityLifecyclePayload($devices, [], false, 'nautobot');
        self::assertFalse($unavailable['snmp_telemetry_available']);
        self::assertSame(0, $unavailable['legacy_snmp_count']);
        self::assertSame(['aos8 8.9.221.R03' => 2, 'apc 6.8.2' => 1], $unavailable['firmware_matrix']);
    }
}

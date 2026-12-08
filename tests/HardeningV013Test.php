<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Tests;

use LibreNMS\Plugins\OpsHub\Services\Adapters\ExternalHttpProber;
use LibreNMS\Plugins\OpsHub\Services\AiInvestigationBridgeService;
use LibreNMS\Plugins\OpsHub\Services\ConfigComplianceService;
use LibreNMS\Plugins\OpsHub\Services\IncidentHandoverService;
use LibreNMS\Plugins\OpsHub\Services\LanPathExplorerService;
use LibreNMS\Plugins\OpsHub\Services\OpsHubAccessScope;
use LibreNMS\Plugins\OpsHub\Services\ProactiveLanHealthService;
use LibreNMS\Plugins\OpsHub\Services\ScaleBenchmarkService;
use LibreNMS\Plugins\OpsHub\Services\SnapshotStore;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * v0.13.0 P0/P1 Hardening Regression Suite (Findings 4.1–4.11 & 5.1).
 */
final class HardeningV013Test extends TestCase
{
    // -------------------------------------------------------------------------
    // 4.1: LAN Path Explorer — Strict 4-Tier Verification & STP-Blocked Exclusion
    // -------------------------------------------------------------------------

    public function testPathExplorerNeverClaimsValidatedL2WhenStpStateIsMissing(): void
    {
        $links = [
            ['local_device_id' => 1, 'local_port_id' => 10, 'remote_device_id' => 2, 'remote_port_id' => 20],
        ];
        // Destination MAC FDB matches port 10, but NO STP state is provided (missing != forwarding!)
        $path = LanPathExplorerService::computeShortestPath(1, 2, $links, [1 => [10]], []);
        $this->assertTrue($path['found']);
        $this->assertTrue($path['fdb_validated']);
        $this->assertFalse($path['stp_validated']);

        $trace = $this->buildSimpleTrace($path, []);
        $this->assertSame('partially_validated', $trace['verification']);
        $this->assertNotSame('validated_l2', $trace['verification']);
    }

    public function testPathExplorerValidatesL2OnlyWhenDestFdbAndStpForwardingBothConfirm(): void
    {
        $links = [
            ['local_device_id' => 1, 'local_port_id' => 10, 'remote_device_id' => 2, 'remote_port_id' => 20],
        ];
        $stp = [10 => 'forwarding'];
        $path = LanPathExplorerService::computeShortestPath(1, 2, $links, [1 => [10]], $stp);
        $this->assertTrue($path['found']);
        $this->assertTrue($path['fdb_validated']);
        $this->assertTrue($path['stp_validated']);

        $trace = $this->buildSimpleTrace($path, $stp);
        $this->assertSame('validated_l2', $trace['verification']);
    }

    public function testPathExplorerExcludesStpBlockedLinkWhenUnblockedAlternateExists(): void
    {
        // Direct link 1->3 is STP-blocking; alternate 1->2->3 is STP-forwarding
        $links = [
            ['local_device_id' => 1, 'local_port_id' => 10, 'remote_device_id' => 3, 'remote_port_id' => 30],
            ['local_device_id' => 1, 'local_port_id' => 11, 'remote_device_id' => 2, 'remote_port_id' => 21],
            ['local_device_id' => 2, 'local_port_id' => 22, 'remote_device_id' => 3, 'remote_port_id' => 31],
        ];
        $stp = [10 => 'blocking', 11 => 'forwarding', 22 => 'forwarding'];
        $fdb = [1 => [11], 2 => [22]];

        $path = LanPathExplorerService::computeShortestPath(1, 3, $links, $fdb, $stp);
        $this->assertTrue($path['found']);
        $this->assertSame([1, 2, 3], $path['device_ids']);
        $this->assertFalse($path['any_stp_blocked']);

        $trace = $this->buildSimpleTrace($path, $stp, 3);
        $this->assertSame('validated_l2', $trace['verification']);
    }

    public function testPathExplorerReportsBlockedInconsistentWhenOnlyStpBlockedPathExists(): void
    {
        $links = [
            ['local_device_id' => 1, 'local_port_id' => 10, 'remote_device_id' => 2, 'remote_port_id' => 20],
        ];
        $stp = [10 => 'blocking'];
        $path = LanPathExplorerService::computeShortestPath(1, 2, $links, [1 => [10]], $stp);
        $this->assertTrue($path['found']);
        $this->assertTrue($path['any_stp_blocked']);
        $this->assertFalse($path['fdb_validated']);

        $trace = $this->buildSimpleTrace($path, $stp);
        $this->assertSame('blocked_inconsistent', $trace['verification']);
    }

    /** @param array<string, mixed> $path @param array<int, string> $stp @return array<string, mixed> */
    private function buildSimpleTrace(array $path, array $stp, int $dstDevId = 2): array
    {
        return LanPathExplorerService::assembleDiagnosticTrace(
            source: ['query' => '10.0.0.1', 'label' => '10.0.0.1', 'ip' => '10.0.0.1', 'mac' => '00:11:22:33:44:01', 'device_id' => 1, 'switch' => 'sw-1', 'port_id' => 100, 'interface' => 'Gi1/0/1', 'vlan' => '100'],
            destination: ['query' => '10.0.0.2', 'label' => '10.0.0.2', 'ip' => '10.0.0.2', 'mac' => '00:11:22:33:44:02', 'device_id' => $dstDevId, 'switch' => 'sw-'.$dstDevId, 'port_id' => 200, 'interface' => 'Gi1/0/2', 'vlan' => '100'],
            pathResult: $path,
            deviceInfo: [1 => ['hostname' => 'sw-1'], 2 => ['hostname' => 'sw-2'], 3 => ['hostname' => 'sw-3']],
            portInfo: [
                10 => ['ifName' => 'Gi1/0/10', 'ifOperStatus' => 'up', 'ifSpeed' => 1e9, 'ifInOctets_rate' => 100, 'ifOutOctets_rate' => 100, 'err_discards' => 0],
                11 => ['ifName' => 'Gi1/0/11', 'ifOperStatus' => 'up', 'ifSpeed' => 1e9, 'ifInOctets_rate' => 100, 'ifOutOctets_rate' => 100, 'err_discards' => 0],
                22 => ['ifName' => 'Gi1/0/22', 'ifOperStatus' => 'up', 'ifSpeed' => 1e9, 'ifInOctets_rate' => 100, 'ifOutOctets_rate' => 100, 'err_discards' => 0],
                100 => ['ifName' => 'Gi1/0/1', 'ifOperStatus' => 'up', 'ifSpeed' => 1e9, 'ifInOctets_rate' => 100, 'ifOutOctets_rate' => 100, 'err_discards' => 0],
                200 => ['ifName' => 'Gi1/0/2', 'ifOperStatus' => 'up', 'ifSpeed' => 1e9, 'ifInOctets_rate' => 100, 'ifOutOctets_rate' => 100, 'err_discards' => 0],
            ],
            lagHealth: [],
            stpByPort: $stp,
            vlansByPort: [10 => [100], 11 => [100], 22 => [100]],
            opticsByDev: [],
            crossVlan: false,
            srcVlan: 100,
            dstVlan: 100,
        );
    }

    // -------------------------------------------------------------------------
    // 4.2: Endpoint Disambiguation for Overlapping OT IPs / VRFs
    // -------------------------------------------------------------------------

    public function testDisambiguationDetectsOverlappingIpAcrossMultipleSites(): void
    {
        $candidates = [
            ['device_id' => 10, 'port_id' => 101, 'site' => 'Plant A', 'vrf' => 'OT-A', 'mac' => '00:11:22:33:44:55', 'vlan' => 100],
            ['device_id' => 20, 'port_id' => 201, 'site' => 'Plant B', 'vrf' => 'OT-B', 'mac' => '66:77:88:99:aa:bb', 'vlan' => 100],
        ];

        $ambiguous = LanPathExplorerService::disambiguateCandidates($candidates);
        $this->assertTrue($ambiguous['ambiguous']);
        $this->assertNull($ambiguous['selected']);
        $this->assertCount(2, $ambiguous['candidates']);

        // Selecting specific device_id resolves cleanly
        $resolved = LanPathExplorerService::disambiguateCandidates($candidates, 20);
        $this->assertFalse($resolved['ambiguous']);
        $this->assertSame(20, $resolved['selected']['device_id']);
    }

    // -------------------------------------------------------------------------
    // 4.3: Centralized OpsHubAccessScope & Device-Level RBAC
    // -------------------------------------------------------------------------

    public function testOpsHubAccessScopeEnforcesStrictDeviceSetAuthorization(): void
    {
        $restricted = new OpsHubAccessScope(
            locationIds: [10],
            deviceIds: [101],
            permissions: [],
            isAdmin: false,
            userId: 7,
            username: 'plant_eng',
        );

        // Allowed for own switch at site 10
        $this->assertTrue($restricted->canAccessDeviceSet([101], 10));
        // Denied if object includes another switch at the SAME site
        $this->assertFalse($restricted->canAccessDeviceSet([101, 102], 10));
        // Denied if object has no device attribution (prevents site-wide leakage)
        $this->assertFalse($restricted->canAccessDeviceSet([], 10));
        // Denied for another site
        $this->assertFalse($restricted->canAccessDeviceSet([101], 11));
        // Cache key suffix isolates restricted user from global cache
        $this->assertStringStartsWith('scoped_', $restricted->cacheKeySuffix());

        $global = new OpsHubAccessScope(null, null, [], true, 1, 'admin');
        $this->assertTrue($global->isGlobal());
        $this->assertSame('global', $global->cacheKeySuffix());
        $this->assertTrue($global->canAccessDeviceSet([101, 102], 10));

        // AI investigation RBAC check
        $invOwn = ['location_id' => 10, 'report' => ['context_device_ids' => [101]]];
        $invOther = ['location_id' => 10, 'report' => ['context_device_ids' => [101, 102]]];
        $this->assertTrue(AiInvestigationBridgeService::canScopeAccessInvestigation($restricted, $invOwn));
        $this->assertFalse(AiInvestigationBridgeService::canScopeAccessInvestigation($restricted, $invOther));
        $this->assertTrue(AiInvestigationBridgeService::canScopeAccessInvestigation($global, $invOther));
    }

    // -------------------------------------------------------------------------
    // 4.4 & 4.5: Incident Recovery Reconciliation & Safety Guards
    // -------------------------------------------------------------------------

    public function testRecoveryReconciliationEntersMonitoringThenAutoResolvesAfterStabilityWindow(): void
    {
        $now = 1_750_000_000;
        $open = [
            [
                'id' => 1,
                'fingerprint' => 'loc:10:availability:core1',
                'category' => 'availability',
                'state' => IncidentHandoverService::STATE_INVESTIGATING,
                'investigation_history' => [],
            ],
            [
                'id' => 2,
                'fingerprint' => 'loc:10:availability:acc2',
                'category' => 'availability',
                'state' => IncidentHandoverService::STATE_MONITORING_RECOVERY,
                'investigation_history' => [
                    ['at' => gmdate('Y-m-d H:i:s', $now - 700), 'to_state' => IncidentHandoverService::STATE_MONITORING_RECOVERY],
                ],
            ],
            [
                'id' => 3,
                'fingerprint' => 'loc:10:availability:acc3',
                'category' => 'availability',
                'state' => IncidentHandoverService::STATE_MONITORING_RECOVERY,
                'investigation_history' => [
                    ['at' => gmdate('Y-m-d H:i:s', $now - 240), 'to_state' => IncidentHandoverService::STATE_MONITORING_RECOVERY],
                ],
            ],
            [
                'id' => 4,
                'fingerprint' => 'loc:10:availability:flapping',
                'category' => 'availability',
                'state' => IncidentHandoverService::STATE_MONITORING_RECOVERY,
                'investigation_history' => [
                    ['at' => gmdate('Y-m-d H:i:s', $now - 300), 'to_state' => IncidentHandoverService::STATE_MONITORING_RECOVERY],
                ],
            ],
        ];

        // Only #4 recurred in active alerts; #1, #2, #3 are clear
        $plan = IncidentHandoverService::reconcileRecoveredIncidents(
            $open,
            ['loc:10:availability:flapping'],
            ['query_failed' => false, 'monitoring_fresh' => true, 'scoped_view' => false, 'storm_truncated' => false],
            $now,
            10
        );

        $this->assertNull($plan['skipped_reason']);
        $byId = [];
        foreach ($plan['transitions'] as $t) {
            $byId[$t['incident_db_id']] = $t;
        }

        // #1 moves to monitoring_recovery first (never jumps straight to resolved)
        $this->assertSame(IncidentHandoverService::STATE_MONITORING_RECOVERY, $byId[1]['to_state']);
        // #2 elapsed 700s >= 600s -> auto-resolved
        $this->assertSame(IncidentHandoverService::STATE_RESOLVED, $byId[2]['to_state']);
        // #3 elapsed 240s < 600s -> stays in monitoring_recovery (no transition)
        $this->assertArrayNotHasKey(3, $byId);
        // #4 recurred -> loops back to investigating
        $this->assertSame(IncidentHandoverService::STATE_INVESTIGATING, $byId[4]['to_state']);
    }

    public function testRecoveryReconciliationAbortsOnEverySafetyGuard(): void
    {
        $open = [[
            'id' => 1,
            'fingerprint' => 'loc:10:availability:core1',
            'category' => 'availability',
            'state' => IncidentHandoverService::STATE_MONITORING_RECOVERY,
            'investigation_history' => [['at' => '2025-01-01 00:00:00', 'to_state' => IncidentHandoverService::STATE_MONITORING_RECOVERY]],
        ]];

        $cases = [
            [['query_failed' => true], 'query_failed'],
            [['monitoring_fresh' => false], 'stale_monitoring'],
            [['scoped_view' => true], 'scoped_view'],
            [['storm_truncated' => true], 'alert_storm_truncated'],
        ];
        foreach ($cases as [$ctx, $expectedReason]) {
            $plan = IncidentHandoverService::reconcileRecoveredIncidents($open, [], $ctx);
            $this->assertSame($expectedReason, $plan['skipped_reason']);
            $this->assertSame([], $plan['transitions']);
        }
    }

    // -------------------------------------------------------------------------
    // 4.6 & 4.7: Durable Rollup Boundary & Verify-Before-Prune Safety
    // -------------------------------------------------------------------------

    public function testHistoryRollupCompletedBoundaryAndVerifyBeforePruneGuard(): void
    {
        $ts = strtotime('2026-06-15 14:37:22 UTC');
        $this->assertSame('2026-06-15 14:00:00', SnapshotStore::completedBucketBoundary('hourly', $ts));
        $this->assertSame('2026-06-15 00:00:00', SnapshotStore::completedBucketBoundary('daily', $ts));

        // Never prune if rollup failed
        $this->assertFalse(SnapshotStore::canSafelyPruneRawHistory(false, 500, 10));
        // Never prune if raw rows exist to prune but zero destination rollups were verified
        $this->assertFalse(SnapshotStore::canSafelyPruneRawHistory(true, 500, 0));
        // Safe to prune when rollup succeeded and destination buckets are verified
        $this->assertTrue(SnapshotStore::canSafelyPruneRawHistory(true, 500, 12));
        // Nothing to prune is also safe
        $this->assertTrue(SnapshotStore::canSafelyPruneRawHistory(true, 0, 0));
    }

    // -------------------------------------------------------------------------
    // 4.8: ExternalHttpProber — Redirect Policy & IPv6/IPv4 SSRF Hardening
    // -------------------------------------------------------------------------

    public function testHttpProberBlocksAuthenticatedCrossOriginAndDowngradeRedirects(): void
    {
        $authHeaders = ['Authorization: Bearer secret-token', 'Accept: application/json'];

        // HTTPS -> HTTP downgrade with credentials MUST be blocked
        $downgrade = ExternalHttpProber::evaluateRedirectPolicy(
            'https://api.example.com/v1/models',
            'http://api.example.com/v1/models',
            $authHeaders
        );
        $this->assertFalse($downgrade['allowed']);
        $this->assertStringContainsString('downgrade', strtolower((string) $downgrade['error']));

        // Cross-origin redirect with credentials MUST be blocked
        $crossOrigin = ExternalHttpProber::evaluateRedirectPolicy(
            'https://api.example.com/v1/models',
            'https://evil.attacker.net/steal',
            $authHeaders
        );
        $this->assertFalse($crossOrigin['allowed']);
        $this->assertStringContainsString('cross-origin', strtolower((string) $crossOrigin['error']));

        // Same-origin HTTPS redirect is allowed and keeps headers
        $sameOrigin = ExternalHttpProber::evaluateRedirectPolicy(
            'https://api.example.com/v1',
            'https://api.example.com/v2',
            $authHeaders
        );
        $this->assertTrue($sameOrigin['allowed']);
        $this->assertCount(2, $sameOrigin['headers']);
    }

    public function testHttpProberBlocksIpv4AndIpv6PrivateAndMappedAddresses(): void
    {
        foreach (['127.0.0.1', '10.0.0.5', '169.254.169.254', '::1', 'fe80::1', 'fc00::1', 'fd12:3456::1', '::ffff:127.0.0.1', '::ffff:10.1.2.3'] as $priv) {
            $this->assertTrue(ExternalHttpProber::isPrivateIp($priv), "Expected {$priv} to be classified private/reserved");
        }
        foreach (['1.1.1.1', '8.8.8.8', '2606:4700:4700::1111'] as $pub) {
            $this->assertFalse(ExternalHttpProber::isPrivateIp($pub), "Expected {$pub} to be classified public");
        }
    }

    // -------------------------------------------------------------------------
    // 4.9: Tool-Layer Read-Only AI Execution Enforcement
    // -------------------------------------------------------------------------

    public function testAiBridgeEnforcesToolLayerReadOnlyProxyAndAgentVerification(): void
    {
        $adminUser = new class {
            public int $user_id = 1;
            public string $username = 'paul';
            public int $level = 10;

            public function isAdmin(): bool
            {
                return true;
            }
        };

        $roProxy = AiInvestigationBridgeService::buildReadOnlyUserProxy($adminUser);
        $this->assertSame(5, $roProxy->level);
        $this->assertFalse($roProxy->isAdmin());
        $this->assertFalse($roProxy->hasGlobalRead());

        // Safe agent with canWrite = false passes assertion
        $safeAgent = new class {
            private bool $canWrite = false;
        };
        AiInvestigationBridgeService::assertAgentIsReadOnly($safeAgent);

        // Mutating agent with canWrite = true MUST throw before ask() is called
        $unsafeAgent = new class {
            private bool $canWrite = true;
        };
        $this->expectException(RuntimeException::class);
        AiInvestigationBridgeService::assertAgentIsReadOnly($unsafeAgent);
    }

    public function testAiBridgeDetectsWriteToolViolations(): void
    {
        $clean = AiInvestigationBridgeService::detectWriteToolCalls([
            ['tool' => 'get_device_health'],
            ['tool' => 'search_graylog_logs'],
        ]);
        $this->assertSame([], $clean);

        $violations = AiInvestigationBridgeService::detectWriteToolCalls([
            ['tool' => 'get_device_health'],
            ['tool' => 'ssh_command'],
            ['tool' => 'deploy_playbook'],
        ]);
        $this->assertSame(['ssh_command', 'deploy_playbook'], $violations);
    }

    // -------------------------------------------------------------------------
    // 4.10: Honest Proactive LAN Sampling Coverage
    // -------------------------------------------------------------------------

    public function testProactiveCoverageAccuratelyDistinguishesSamplingVsComplete(): void
    {
        $sampled = ProactiveLanHealthService::summarizeCoverage([
            'optical_rx' => ['sampled' => 500, 'eligible' => 2000],
            'temperature' => ['sampled' => 400, 'eligible' => 1000],
        ]);
        $this->assertSame('prioritized_sampling', $sampled['strategy']);
        $this->assertSame(900, $sampled['sampled_count']);
        $this->assertSame(3000, $sampled['eligible_total']);
        $this->assertSame(30.0, $sampled['coverage_pct']);

        $complete = ProactiveLanHealthService::summarizeCoverage([
            'optical_rx' => ['sampled' => 120, 'eligible' => 120],
            'temperature' => ['sampled' => 80, 'eligible' => 80],
        ]);
        $this->assertSame('complete', $complete['strategy']);
        $this->assertSame(100.0, $complete['coverage_pct']);
    }

    // -------------------------------------------------------------------------
    // 4.11: Config Compliance 4-State Classifier & Incomplete Flag
    // -------------------------------------------------------------------------

    public function testConfigComplianceFourStateClassifierAndIncompleteFlag(): void
    {
        $this->assertSame(ConfigComplianceService::STATE_COMPLIANT, ConfigComplianceService::classifyComplianceState(['compliance' => true]));
        $this->assertSame(ConfigComplianceService::STATE_NON_COMPLIANT, ConfigComplianceService::classifyComplianceState(['compliance' => false]));
        $this->assertSame(ConfigComplianceService::STATE_NOT_APPLICABLE, ConfigComplianceService::classifyComplianceState(['compliance' => null, 'status' => 'not_applicable']));
        $this->assertSame(ConfigComplianceService::STATE_UNKNOWN, ConfigComplianceService::classifyComplianceState(['compliance' => null]));

        $report = ConfigComplianceService::assembleComplianceReport(
            [['device_id' => 1, 'hostname' => 'sw-core-01', 'sysName' => 'sw-core-01', 'location_id' => 10, 'site' => 'Plant A']],
            [
                'configured' => true,
                'installed' => true,
                'base_url' => 'https://nautobot.local',
                'error' => null,
                'is_incomplete' => true,
                'pages_fetched' => 100,
                'items' => [
                    ['device' => ['name' => 'sw-core-01'], 'rule' => ['feature' => ['name' => 'NTP']], 'compliance' => true],
                    ['device' => ['name' => 'sw-core-01'], 'rule' => ['feature' => ['name' => 'NTP']], 'compliance' => null],
                    ['device' => ['name' => 'sw-core-01'], 'rule' => ['feature' => ['name' => 'NAC']], 'compliance' => null, 'status' => 'not_applicable'],
                ],
            ],
            ['configured' => false, 'nodes' => []]
        );

        $this->assertTrue($report['is_incomplete']);
        $this->assertSame(1, $report['summary']['compliant_rules']);
        $this->assertSame(0, $report['summary']['non_compliant_rules']);
        $this->assertSame(1, $report['summary']['not_applicable_rules']);
        $this->assertSame(1, $report['summary']['unknown_rules']);
    }

    // -------------------------------------------------------------------------
    // 5.1: ScaleBenchmarkService Real Non-Null Scoring
    // -------------------------------------------------------------------------

    public function testScaleBenchmarkExercisesRealNonNullSiteHealthScores(): void
    {
        $res = ScaleBenchmarkService::run(600, 10000, 1200);
        $this->assertTrue($res['all_passed']);
        $this->assertCount(4, $res['stages']);
    }
}

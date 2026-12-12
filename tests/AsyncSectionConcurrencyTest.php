<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Tests;

use LibreNMS\Plugins\OpsHub\Services\SiteAggregatorService;
use PHPUnit\Framework\TestCase;

final class AsyncSectionConcurrencyTest extends TestCase
{
    public function test_25_engineers_concurrent_site_sections_deduplicate_work_and_isolate_rbac_scopes(): void
    {
        $store = [];
        $locks = [];
        $driver = [
            'get' => static function (string $key) use (&$store): mixed {
                return $store[$key] ?? null;
            },
            'put' => static function (string $key, mixed $value, int $ttl) use (&$store): void {
                $store[$key] = $value;
            },
            'lock_acquire' => static function (string $key, int $ttl) use (&$locks): bool {
                if (! empty($locks[$key])) {
                    return false;
                }
                $locks[$key] = true;

                return true;
            },
            'lock_release' => static function (string $key) use (&$locks): void {
                unset($locks[$key]);
            },
            'wait_for_fill' => static function (string $key) use (&$store): mixed {
                return $store[$key] ?? null;
            },
        ];

        $locationId = 42;
        $fullScopeDevices = [101, 102, 103, 104, 105];
        $restrictedScopeDevices = [101, 102];
        $domains = ['wan', 'traffic', 'compliance', 'changes', 'incidents', 'security', 'contacts'];
        $now = 1_780_000_000;

        // 1. Verify deterministic RBAC scope isolation (order-independent, subset-isolated)
        $kFullA = SiteAggregatorService::buildSectionCacheKeys($locationId, 'wan', [105, 101, 103, 102, 104]);
        $kFullB = SiteAggregatorService::buildSectionCacheKeys($locationId, 'wan', $fullScopeDevices);
        $kRestricted = SiteAggregatorService::buildSectionCacheKeys($locationId, 'wan', $restrictedScopeDevices);
        $this->assertSame($kFullA['cache_key'], $kFullB['cache_key'], 'Identical device sets in any order must share one cache key');
        $this->assertNotSame($kFullA['cache_key'], $kRestricted['cache_key'], 'Restricted device scope must NEVER collide with full-access cache');

        // 2. Simulate 25 engineers simultaneously opening all 7 async domains (175 concurrent requests!)
        $backendExecutions = 0;
        $cacheHits = 0;

        foreach ($domains as $sec) {
            $keys = SiteAggregatorService::buildSectionCacheKeys($locationId, $sec, $fullScopeDevices);
            $ttl = SiteAggregatorService::SECTION_FRESH_TTLS[$sec] ?? 60;

            for ($eng = 1; $eng <= 25; $eng++) {
                $res = SiteAggregatorService::resolveCachedSection(
                    $keys['cache_key'],
                    $keys['lock_key'],
                    $ttl,
                    SiteAggregatorService::SECTION_STALE_TTL,
                    static function () use (&$backendExecutions, $sec, $fullScopeDevices): array {
                        $backendExecutions++;

                        return ['section' => $sec, 'device_count' => count($fullScopeDevices)];
                    },
                    false,
                    $driver,
                    $now + ($eng % 5),
                );
                $this->assertSame($sec, $res['section']);
                $this->assertSame(5, $res['device_count']);
                $this->assertFalse($res['_meta']['stale']);
                if (! empty($res['_meta']['cached'])) {
                    $cacheHits++;
                }
            }
        }

        // Across 175 engineer requests across 7 domains: strictly 7 backend loads (1 per domain) and 168 shared hits!
        $this->assertSame(7, $backendExecutions);
        $this->assertSame(168, $cacheHits);

        // 3. Simulate stampede on TTL expiry: worker #1 holds the refresh lock while 24 engineers hit expired cache
        $wanKeys = SiteAggregatorService::buildSectionCacheKeys($locationId, 'wan', $fullScopeDevices);
        $locks[$wanKeys['lock_key']] = true; // Simulate in-flight refresh by worker #1
        $stampedeComputes = 0;
        $staleServed = 0;

        for ($eng = 2; $eng <= 25; $eng++) {
            $res = SiteAggregatorService::resolveCachedSection(
                $wanKeys['cache_key'],
                $wanKeys['lock_key'],
                45,
                SiteAggregatorService::SECTION_STALE_TTL,
                static function () use (&$stampedeComputes): array {
                    $stampedeComputes++;

                    return ['section' => 'wan', 'device_count' => 5];
                },
                false,
                $driver,
                $now + 120, // Past 45s fresh TTL, within 300s stale-while-revalidate window
            );
            $this->assertTrue($res['_meta']['cached']);
            $this->assertTrue($res['_meta']['stale'], 'Contending requests must immediately serve stale snapshot instead of stampeding backend');
            $this->assertTrue($res['_meta']['coalesced']);
            $this->assertSame('stale', $res['_meta']['freshness']);
            $staleServed++;
        }

        $this->assertSame(0, $stampedeComputes, 'Zero contending engineers should trigger duplicate backend queries under lock contention');
        $this->assertSame(24, $staleServed);

        // Release lock -> next request refreshes once cleanly, and forceRefresh bypasses cache
        unset($locks[$wanKeys['lock_key']]);
        $refreshCount = 0;
        $refreshed = SiteAggregatorService::resolveCachedSection(
            $wanKeys['cache_key'],
            $wanKeys['lock_key'],
            45,
            SiteAggregatorService::SECTION_STALE_TTL,
            static function () use (&$refreshCount): array {
                $refreshCount++;

                return ['section' => 'wan', 'device_count' => 5, 'rev' => 2];
            },
            false,
            $driver,
            $now + 121,
        );
        $this->assertSame(1, $refreshCount);
        $this->assertFalse($refreshed['_meta']['cached']);
        $this->assertFalse($refreshed['_meta']['stale']);
        $this->assertSame(2, $refreshed['rev']);

        // 4. Restricted engineer queries the same site+section -> isolated computation, zero leak of 5-device snapshot!
        $restrictedComputes = 0;
        $restrictedRes = SiteAggregatorService::resolveCachedSection(
            $kRestricted['cache_key'],
            $kRestricted['lock_key'],
            45,
            SiteAggregatorService::SECTION_STALE_TTL,
            static function () use (&$restrictedComputes, $restrictedScopeDevices): array {
                $restrictedComputes++;

                return ['section' => 'wan', 'device_count' => count($restrictedScopeDevices)];
            },
            false,
            $driver,
            $now + 122,
        );
        $this->assertSame(1, $restrictedComputes);
        $this->assertSame(2, $restrictedRes['device_count'], 'Restricted engineer must NEVER receive cached data from full-access scope');

        // 5. Explicit ?refresh=1 forces a fresh read even inside the TTL window
        $forced = SiteAggregatorService::resolveCachedSection(
            $wanKeys['cache_key'],
            $wanKeys['lock_key'],
            45,
            SiteAggregatorService::SECTION_STALE_TTL,
            static function () use (&$refreshCount): array {
                $refreshCount++;

                return ['section' => 'wan', 'device_count' => 5, 'rev' => 3];
            },
            true,
            $driver,
            $now + 125,
        );
        $this->assertSame(2, $refreshCount);
        $this->assertFalse($forced['_meta']['cached']);
        $this->assertSame(3, $forced['rev']);
    }
}

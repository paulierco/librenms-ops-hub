<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Tests;

use LibreNMS\Plugins\OpsHub\Services\OxidizedBackupService;
use PHPUnit\Framework\TestCase;

final class OxidizedBackupServiceTest extends TestCase
{
    public function testDistinguishesFreshStaleFailedMissingAndIgnoredDevices(): void
    {
        $now = strtotime('2026-12-08 17:00:00 UTC');

        $devices = [
            ['device_id' => 1, 'location_id' => 10, 'hostname' => 'sw-fresh.corp', 'sysName' => 'sw-fresh', 'ip' => '10.0.0.1', 'os' => 'iosxe', 'type' => 'network', 'site' => 'Site A'],
            ['device_id' => 2, 'location_id' => 10, 'hostname' => 'sw-stale.corp', 'sysName' => 'sw-stale', 'ip' => '10.0.0.2', 'os' => 'aos8', 'type' => 'network', 'site' => 'Site A'],
            ['device_id' => 3, 'location_id' => 10, 'hostname' => 'sw-failed.corp', 'sysName' => 'sw-failed', 'ip' => '10.0.0.3', 'os' => 'ios', 'type' => 'network', 'site' => 'Site A'],
            ['device_id' => 4, 'location_id' => 10, 'hostname' => 'sw-never.corp', 'sysName' => 'sw-never', 'ip' => '10.0.0.4', 'os' => 'fortigate', 'type' => 'firewall', 'site' => 'Site A'],
            // Ignored device type (server) not in Oxidized must NOT produce a false-positive missing backup
            ['device_id' => 5, 'location_id' => 10, 'hostname' => 'linux-srv-01', 'sysName' => 'linux-srv-01', 'ip' => '10.0.0.5', 'os' => 'linux', 'type' => 'server', 'site' => 'Site A'],
        ];

        $oxidizedNodes = [
            ['name' => 'sw-fresh.corp', 'ip' => '10.0.0.1', 'status' => 'success', 'time' => gmdate('Y-m-d H:i:s \U\T\C', $now - 300)], // 5m ago
            ['name' => 'sw-stale.corp', 'ip' => '10.0.0.2', 'status' => 'success', 'time' => gmdate('Y-m-d H:i:s \U\T\C', $now - 30 * 86400)], // 30d ago
            ['name' => 'sw-failed.corp', 'ip' => '10.0.0.3', 'status' => 'no_connection', 'time' => gmdate('Y-m-d H:i:s \U\T\C', $now - 600)],
        ];

        $res = OxidizedBackupService::evaluateDevices($devices, $oxidizedNodes, [1], 48, $now);

        self::assertTrue($res['has_telemetry']);
        self::assertSame(4, $res['total_devices']); // Server excluded
        self::assertSame(1, $res['compliant_count']);
        self::assertSame(1, $res['stale_count']);
        self::assertSame(1, $res['failed_count']);
        self::assertSame(1, $res['missing_count']);
        self::assertSame(1, $res['changed_24h_count']);
        self::assertSame(25.0, $res['compliance_pct']);
        self::assertSame(25.0, $res['by_location'][10]['pct']);

        // Sorted by severity: failed -> missing -> stale
        self::assertCount(3, $res['items']);
        self::assertSame('failed', $res['items'][0]['backup_status']);
        self::assertSame('missing', $res['items'][1]['backup_status']);
        self::assertSame('stale', $res['items'][2]['backup_status']);
    }

    public function testNormalizesOxidizedBaseUrl(): void
    {
        self::assertSame('http://127.0.0.1:8888', OxidizedBackupService::normalizeOxidizedBaseUrl('http://127.0.0.1:8888/nodes.json'));
        self::assertSame('http://127.0.0.1:8888', OxidizedBackupService::normalizeOxidizedBaseUrl('http://127.0.0.1:8888/'));
    }
}

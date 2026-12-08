<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Tests;

use LibreNMS\Plugins\OpsHub\Services\SensorHealthNormalizer;
use PHPUnit\Framework\TestCase;

final class SensorHealthNormalizerTest extends TestCase
{
    public function testHealthySensorsProduceZeroFalsePositives(): void
    {
        $stackRows = [
            ['device_id' => 1, 'hostname' => 'cat9300-01', 'site' => 'Plant A', 'sensor_descr' => 'Switch 1 Stack State', 'sensor_current' => 4, 'state_descr' => 'ready', 'state_generic_value' => 0],
            ['device_id' => 2, 'hostname' => 'os6860-01', 'site' => 'Plant A', 'sensor_descr' => 'VFL Link 1/1', 'sensor_current' => 1, 'state_descr' => 'operational', 'state_generic_value' => 0],
            ['device_id' => 1, 'hostname' => 'cat9300-01', 'site' => 'Plant A', 'sensor_descr' => 'Stack Ring Topology', 'sensor_current' => 1, 'state_descr' => 'full ring', 'state_generic_value' => 0],
        ];

        $psuRows = [
            ['device_id' => 1, 'hostname' => 'cat9300-01', 'site' => 'Plant A', 'sensor_descr' => 'Power Supply 1', 'sensor_current' => 1, 'state_descr' => 'normal', 'state_generic_value' => 0],
            ['device_id' => 1, 'hostname' => 'cat9300-01', 'site' => 'Plant A', 'sensor_descr' => 'Power Supply 2', 'sensor_current' => 1, 'state_descr' => 'normal', 'state_generic_value' => 0],
        ];

        self::assertSame([], SensorHealthNormalizer::evaluateStackSensors($stackRows));
        self::assertSame([], SensorHealthNormalizer::evaluatePowerSensors($psuRows));
    }

    public function testSinglePsuLossOnOperationalSwitchProducesRedundancyLostWarning(): void
    {
        $psuRows = [
            ['device_id' => 10, 'hostname' => 'os6900-core', 'site' => 'Plant B', 'sensor_descr' => 'PSU 1', 'sensor_current' => 1, 'state_descr' => 'up', 'state_generic_value' => 0],
            ['device_id' => 10, 'hostname' => 'os6900-core', 'site' => 'Plant B', 'sensor_descr' => 'PSU 2', 'sensor_current' => 2, 'state_descr' => 'failed', 'state_generic_value' => 2],
        ];

        $findings = SensorHealthNormalizer::evaluatePowerSensors($psuRows);
        self::assertCount(1, $findings);
        self::assertSame('power_redundancy', $findings[0]['component']);
        self::assertSame('redundancy_lost', $findings[0]['normalized_state']);
        self::assertSame('warning', $findings[0]['severity']);
        self::assertStringContainsString('1/2 PSUs online', $findings[0]['message']);
    }

    public function testAllPsusFailedProducesCriticalFinding(): void
    {
        $psuRows = [
            ['device_id' => 11, 'hostname' => 'sw-bad', 'site' => 'Plant B', 'sensor_descr' => 'PSU 1', 'sensor_current' => 2, 'state_descr' => 'failed', 'state_generic_value' => 2],
            ['device_id' => 11, 'hostname' => 'sw-bad', 'site' => 'Plant B', 'sensor_descr' => 'PSU 2', 'sensor_current' => 2, 'state_descr' => 'failed', 'state_generic_value' => 2],
        ];

        $findings = SensorHealthNormalizer::evaluatePowerSensors($psuRows);
        self::assertCount(1, $findings);
        self::assertSame('critical', $findings[0]['severity']);
        self::assertSame('failed', $findings[0]['normalized_state']);
    }

    public function testStackTopologyChainAndMissingMemberNormalized(): void
    {
        $rows = [
            ['device_id' => 20, 'hostname' => 'cat9300-stk', 'site' => 'HQ', 'sensor_descr' => 'Stack Ring Topology', 'sensor_current' => 2, 'state_descr' => 'half ring / chain', 'state_generic_value' => 1],
            ['device_id' => 21, 'hostname' => 'os6860-vc', 'site' => 'HQ', 'sensor_descr' => 'Chassis 2 Stack Member', 'sensor_current' => 3, 'state_descr' => 'notPresent', 'state_generic_value' => 2],
            ['device_id' => 22, 'hostname' => 'os6860-vfl', 'site' => 'HQ', 'sensor_descr' => 'VFL Link 1/0', 'sensor_current' => 2, 'state_descr' => 'down', 'state_generic_value' => 2],
        ];

        $findings = SensorHealthNormalizer::evaluateStackSensors($rows);
        self::assertCount(3, $findings);

        $byHost = [];
        foreach ($findings as $f) {
            $byHost[$f['hostname']] = $f;
        }

        self::assertSame('stack_topology', $byHost['cat9300-stk']['component']);
        self::assertSame('chain', $byHost['cat9300-stk']['normalized_state']);
        self::assertSame('warning', $byHost['cat9300-stk']['severity']);

        self::assertSame('stack_member', $byHost['os6860-vc']['component']);
        self::assertSame('missing', $byHost['os6860-vc']['normalized_state']);
        self::assertSame('critical', $byHost['os6860-vc']['severity']);

        self::assertSame('stack_link', $byHost['os6860-vfl']['component']);
        self::assertSame('failed', $byHost['os6860-vfl']['normalized_state']);
        self::assertSame('critical', $byHost['os6860-vfl']['severity']);
    }
}

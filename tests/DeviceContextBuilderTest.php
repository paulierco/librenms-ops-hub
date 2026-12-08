<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Tests;

use LibreNMS\Plugins\OpsHub\Services\DeviceContextBuilder;
use PHPUnit\Framework\TestCase;

final class DeviceContextBuilderTest extends TestCase
{
    public function testBuildsContextualActionsAndExternalTemplates(): void
    {
        $actions = DeviceContextBuilder::buildDeviceActions(
            ['device_id' => 42, 'hostname' => 'arad-access-sw03', 'ip' => '192.168.10.33', 'site_id' => 5, 'site_name' => 'Arad'],
            ['ai' => ['enabled' => true], 'webssh' => ['enabled' => true], 'graylog' => ['enabled' => false]],
            [['slug' => 'servicenow', 'name' => 'ServiceNow', 'subtitle' => 'Incidents', 'site_url_template' => 'https://snow.corp/inc?host={{hostname}}&site={{site}}']]
        );

        $byKey = [];
        foreach ($actions as $a) {
            $byKey[$a['key']] = $a;
        }

        self::assertTrue($byKey['librenms']['available']);
        self::assertTrue($byKey['ai']['available']);
        self::assertTrue($byKey['webssh']['available']);
        self::assertFalse($byKey['graylog']['available']);
        self::assertSame('https://snow.corp/inc?host=arad-access-sw03&site=Arad', $byKey['ext:servicenow']['url']);
    }
}

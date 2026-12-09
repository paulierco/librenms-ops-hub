<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Tests;

use LibreNMS\Plugins\OpsHub\Services\Adapters\PluginDiscovery;
use PHPUnit\Framework\TestCase;

final class PluginDiscoveryTest extends TestCase
{
    public function testDiscoversArbitraryPluginsDynamicallyWithoutStaticCatalog(): void
    {
        $dbRows = [
            'ops-hub' => ['plugin_active' => 1, 'version' => '0.16.2', 'settings' => []],
            'custom-netbox' => ['plugin_active' => 1, 'version' => null, 'settings' => ['url' => 'https://netbox.local']],
            'legacy-weather' => ['plugin_active' => 1, 'version' => '1.0', 'settings' => []],
            'disabled-plugin' => ['plugin_active' => 0, 'version' => null, 'settings' => []],
        ];
        $composer = [
            ['name' => 'community/librenms-custom-netbox', 'version' => '1.4.2', 'description' => 'Dynamic NetBox sync', 'type' => 'librenms-plugin'],
        ];
        $routes = [
            ['name' => 'custom_netbox.overview', 'uri' => 'plugin/custom-netbox'],
            ['name' => 'custom_netbox.settings', 'uri' => 'plugin/custom-netbox/settings'],
            ['name' => 'custom_netbox.device', 'uri' => 'plugin/custom-netbox/device/{id}'],
        ];

        $discovered = PluginDiscovery::buildDiscoveredPlugins($dbRows, $composer, $routes);

        // Ops Hub excludes itself
        $this->assertArrayNotHasKey('ops-hub', $discovered);

        // Arbitrary v2 plugin discovered with Composer metadata & Laravel routes
        $this->assertArrayHasKey('custom-netbox', $discovered);
        $this->assertTrue($discovered['custom-netbox']['enabled']);
        $this->assertSame('Custom Netbox', $discovered['custom-netbox']['label']);
        $this->assertSame('1.4.2', $discovered['custom-netbox']['version']);
        $this->assertSame('Dynamic NetBox sync', $discovered['custom-netbox']['description']);
        $this->assertSame('/plugin/custom-netbox', $discovered['custom-netbox']['url']);
        $this->assertSame('/plugin/custom-netbox/settings', $discovered['custom-netbox']['settings_url']);

        // Legacy v1 plugin falls back to LibreNMS /plugin/p=... URL
        $this->assertArrayHasKey('legacy-weather', $discovered);
        $this->assertSame('/plugin/p=legacy-weather', $discovered['legacy-weather']['url']);

        // Disabled plugin is discovered as disabled and sorted after enabled plugins
        $this->assertArrayHasKey('disabled-plugin', $discovered);
        $this->assertFalse($discovered['disabled-plugin']['enabled']);
        $keys = array_keys($discovered);
        $this->assertSame('disabled-plugin', end($keys));
    }
}

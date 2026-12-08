<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Tests;

use LibreNMS\Plugins\OpsHub\Services\ToolCatalogStore;
use PHPUnit\Framework\TestCase;

final class ToolCatalogTemplateTest extends TestCase
{
    public function testExpandsSiteTemplatesSafely(): void
    {
        $url = ToolCatalogStore::expandUrlTemplate(
            'https://servicenow.corp/incidents?location={{site}}&code={{site_code}}&id={{location_id}}',
            ['site' => 'Factory A', 'location_id' => 42]
        );

        self::assertSame('https://servicenow.corp/incidents?location=Factory%20A&code=FACTORY-A&id=42', $url);
    }

    public function testRejectsJavascriptAndNonHttpUrls(): void
    {
        self::assertSame('', ToolCatalogStore::sanitizeUrl('javascript:alert(1)'));
        self::assertSame('', ToolCatalogStore::sanitizeUrl('file:///etc/passwd'));
        self::assertSame('https://grafana.example.com/d/1', ToolCatalogStore::sanitizeUrl('https://grafana.example.com/d/1'));
    }

    public function testRejectsSvgWithScriptTags(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'svgtest_');
        self::assertIsString($tmp);
        file_put_contents($tmp, '<svg><script>alert(1)</script></svg>');

        try {
            $store = new ToolCatalogStore();
            $this->expectException(\InvalidArgumentException::class);
            $store->storeUploadedLogo($tmp, 'image/svg+xml', filesize($tmp) ?: 35);
        } finally {
            @unlink($tmp);
        }
    }
}

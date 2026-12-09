<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services;

use App\Models\CustomMap;
use App\Models\CustomMapBackground;
use App\Models\CustomMapNodeImage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Enterprise Custom Maps Design Kit for LibreNMS Ops Hub.
 *
 * Generates:
 *  1. Standardized, neutral corporate SVG network equipment icons (stored natively in LibreNMS
 *     `custom_map_node_images` so zero filesystem writes to `/opt/librenms/html` are needed and
 *     every icon survives LibreNMS updates + editor round-trips).
 *  2. Auto-aligned architectural SVG swimlane blueprint backgrounds (`custom_map_backgrounds`)
 *     featuring a dark navy site header, numbered tier swimlanes, and a standardized bandwidth
 *     utilization legend — locked 1:1 to vis-network world coordinates `(0, 0, width, height)`.
 */
final class CustomMapBlueprintKit
{
    public const BLUEPRINT_FILENAME = 'ops-hub-blueprint.svg';

    /** @var array<string, string> */
    private const ICON_LABELS = [
        'firewall' => 'Ops Hub · Firewall',
        'router' => 'Ops Hub · Router',
        'core' => 'Ops Hub · Core Switch',
        'distribution' => 'Ops Hub · Distribution Switch',
        'access' => 'Ops Hub · Access Switch',
        'industrial' => 'Ops Hub · Industrial Switch',
        'stack' => 'Ops Hub · Switch Stack',
        'wireless' => 'Ops Hub · Access Point',
        'server' => 'Ops Hub · Server',
        'storage' => 'Ops Hub · Storage / NAS',
        'printer' => 'Ops Hub · Printer',
        'power' => 'Ops Hub · UPS / Power',
        'external' => 'Ops Hub · WAN / Cloud',
    ];

    /**
     * Inner SVG markup (96x64 coordinate space) for embedding directly inside parent `<svg>` diagrams.
     */
    public static function iconInnerForRole(string $role): string
    {
        return match ($role) {
            'firewall' => <<<'SVG'
<rect x="10" y="12" width="76" height="40" rx="6" fill="#2c4a66" stroke="#1e354b" stroke-width="2"/>
<rect x="17" y="19" width="16" height="8" rx="1.5" fill="#93b4d4"/>
<rect x="37" y="19" width="16" height="8" rx="1.5" fill="#93b4d4"/>
<rect x="57" y="19" width="16" height="8" rx="1.5" fill="#93b4d4"/>
<rect x="25" y="31" width="16" height="8" rx="1.5" fill="#cbd5e1"/>
<rect x="45" y="31" width="16" height="8" rx="1.5" fill="#cbd5e1"/>
<rect x="65" y="31" width="12" height="8" rx="1.5" fill="#cbd5e1"/>
<circle cx="79" cy="18" r="2.6" fill="#22c55e"/>
SVG,
            'router' => <<<'SVG'
<ellipse cx="48" cy="40" rx="34" ry="14" fill="#27496d" stroke="#1b3550" stroke-width="2"/>
<rect x="14" y="24" width="68" height="16" fill="#27496d"/>
<line x1="14" y1="24" x2="14" y2="40" stroke="#1b3550" stroke-width="2"/>
<line x1="82" y1="24" x2="82" y2="40" stroke="#1b3550" stroke-width="2"/>
<ellipse cx="48" cy="24" rx="34" ry="14" fill="#3d6c99" stroke="#1b3550" stroke-width="2"/>
<path d="M32 24h32M59 20l5 4-5 4M37 20l-5 4 5 4M48 15v18M44 18l4-3 4 3M44 30l4 3 4-3" stroke="#f8fafc" stroke-width="2.2" fill="none" stroke-linecap="round" stroke-linejoin="round"/>
SVG,
            'core' => <<<'SVG'
<rect x="6" y="14" width="84" height="36" rx="6" fill="#1e4976" stroke="#143252" stroke-width="2"/>
<rect x="13" y="21" width="6" height="6" rx="1" fill="#dbeafe"/>
<rect x="23" y="21" width="6" height="6" rx="1" fill="#dbeafe"/>
<rect x="33" y="21" width="6" height="6" rx="1" fill="#dbeafe"/>
<rect x="43" y="21" width="6" height="6" rx="1" fill="#dbeafe"/>
<rect x="53" y="21" width="6" height="6" rx="1" fill="#dbeafe"/>
<rect x="63" y="21" width="6" height="6" rx="1" fill="#dbeafe"/>
<rect x="13" y="33" width="6" height="6" rx="1" fill="#93c5fd"/>
<rect x="23" y="33" width="6" height="6" rx="1" fill="#93c5fd"/>
<rect x="33" y="33" width="6" height="6" rx="1" fill="#93c5fd"/>
<rect x="43" y="33" width="6" height="6" rx="1" fill="#93c5fd"/>
<rect x="53" y="33" width="6" height="6" rx="1" fill="#93c5fd"/>
<rect x="63" y="33" width="6" height="6" rx="1" fill="#93c5fd"/>
<rect x="74" y="24" width="10" height="14" rx="2" fill="#0f2944"/>
<circle cx="79" cy="19" r="2.6" fill="#22c55e"/>
SVG,
            'distribution' => <<<'SVG'
<rect x="6" y="15" width="84" height="34" rx="6" fill="#2d5f8b" stroke="#1e4363" stroke-width="2"/>
<rect x="13" y="22" width="6" height="6" rx="1" fill="#e0f2fe"/>
<rect x="23" y="22" width="6" height="6" rx="1" fill="#e0f2fe"/>
<rect x="33" y="22" width="6" height="6" rx="1" fill="#e0f2fe"/>
<rect x="43" y="22" width="6" height="6" rx="1" fill="#e0f2fe"/>
<rect x="53" y="22" width="6" height="6" rx="1" fill="#e0f2fe"/>
<rect x="63" y="22" width="6" height="6" rx="1" fill="#e0f2fe"/>
<rect x="13" y="34" width="6" height="6" rx="1" fill="#bae6fd"/>
<rect x="23" y="34" width="6" height="6" rx="1" fill="#bae6fd"/>
<rect x="33" y="34" width="6" height="6" rx="1" fill="#bae6fd"/>
<rect x="43" y="34" width="6" height="6" rx="1" fill="#bae6fd"/>
<rect x="53" y="34" width="6" height="6" rx="1" fill="#bae6fd"/>
<rect x="63" y="34" width="6" height="6" rx="1" fill="#bae6fd"/>
<circle cx="81" cy="22" r="2.6" fill="#38bdf8"/>
<circle cx="81" cy="34" r="2.2" fill="#22c55e"/>
SVG,
            'industrial' => <<<'SVG'
<rect x="24" y="6" width="48" height="52" rx="5" fill="#3b6355" stroke="#254238" stroke-width="2"/>
<rect x="32" y="13" width="12" height="9" rx="1.5" fill="#d1fae5"/>
<rect x="52" y="13" width="12" height="9" rx="1.5" fill="#d1fae5"/>
<rect x="32" y="26" width="12" height="9" rx="1.5" fill="#a7f3d0"/>
<rect x="52" y="26" width="12" height="9" rx="1.5" fill="#a7f3d0"/>
<rect x="32" y="39" width="12" height="9" rx="1.5" fill="#6ee7b7"/>
<rect x="52" y="39" width="12" height="9" rx="1.5" fill="#6ee7b7"/>
<circle cx="66" cy="11" r="2.2" fill="#22c55e"/>
SVG,
            'stack' => <<<'SVG'
<rect x="8" y="8" width="80" height="19" rx="4" fill="#2b5783" stroke="#1b3a59" stroke-width="1.8"/>
<rect x="8" y="35" width="80" height="19" rx="4" fill="#2b5783" stroke="#1b3a59" stroke-width="1.8"/>
<path d="M18 27v8M78 27v8" stroke="#64748b" stroke-width="3"/>
<rect x="16" y="14" width="6" height="6" rx="1" fill="#dbeafe"/>
<rect x="26" y="14" width="6" height="6" rx="1" fill="#dbeafe"/>
<rect x="36" y="14" width="6" height="6" rx="1" fill="#dbeafe"/>
<rect x="46" y="14" width="6" height="6" rx="1" fill="#dbeafe"/>
<rect x="56" y="14" width="6" height="6" rx="1" fill="#dbeafe"/>
<rect x="16" y="41" width="6" height="6" rx="1" fill="#dbeafe"/>
<rect x="26" y="41" width="6" height="6" rx="1" fill="#dbeafe"/>
<rect x="36" y="41" width="6" height="6" rx="1" fill="#dbeafe"/>
<rect x="46" y="41" width="6" height="6" rx="1" fill="#dbeafe"/>
<rect x="56" y="41" width="6" height="6" rx="1" fill="#dbeafe"/>
<circle cx="80" cy="17" r="2.3" fill="#22c55e"/>
<circle cx="80" cy="44" r="2.3" fill="#22c55e"/>
SVG,
            'wireless' => <<<'SVG'
<circle cx="48" cy="32" r="26" fill="#f1f5f9" stroke="#475569" stroke-width="2.2"/>
<path d="M31 27a24 24 0 0 1 34 0" fill="none" stroke="#2d5f8b" stroke-width="3" stroke-linecap="round"/>
<path d="M36.5 34a16 16 0 0 1 23 0" fill="none" stroke="#2d5f8b" stroke-width="3" stroke-linecap="round"/>
<path d="M42 40.5a8.5 8.5 0 0 1 12 0" fill="none" stroke="#2d5f8b" stroke-width="3" stroke-linecap="round"/>
<circle cx="48" cy="46.5" r="3" fill="#1e4976"/>
SVG,
            'server' => <<<'SVG'
<rect x="12" y="7" width="72" height="15" rx="3.5" fill="#475b70" stroke="#2c3b4a" stroke-width="1.8"/>
<rect x="12" y="25" width="72" height="15" rx="3.5" fill="#475b70" stroke="#2c3b4a" stroke-width="1.8"/>
<rect x="12" y="43" width="72" height="15" rx="3.5" fill="#475b70" stroke="#2c3b4a" stroke-width="1.8"/>
<rect x="20" y="12" width="24" height="5" rx="1" fill="#cbd5e1"/>
<rect x="20" y="30" width="24" height="5" rx="1" fill="#cbd5e1"/>
<rect x="20" y="48" width="24" height="5" rx="1" fill="#cbd5e1"/>
<circle cx="74" cy="14.5" r="2.2" fill="#22c55e"/>
<circle cx="74" cy="32.5" r="2.2" fill="#22c55e"/>
<circle cx="74" cy="50.5" r="2.2" fill="#38bdf8"/>
SVG,
            'storage' => <<<'SVG'
<ellipse cx="48" cy="16" rx="28" ry="8" fill="#3b6b8c" stroke="#22445c" stroke-width="2"/>
<path d="M20 16v32c0 4.4 12.5 8 28 8s28-3.6 28-8V16" fill="#2e5673" stroke="#22445c" stroke-width="2"/>
<path d="M20 27c0 4.4 12.5 8 28 8s28-3.6 28-8" fill="none" stroke="#93c5fd" stroke-width="1.8"/>
<path d="M20 38c0 4.4 12.5 8 28 8s28-3.6 28-8" fill="none" stroke="#93c5fd" stroke-width="1.8"/>
SVG,
            'printer' => <<<'SVG'
<rect x="26" y="8" width="44" height="14" rx="2" fill="#e2e8f0" stroke="#475569" stroke-width="2"/>
<rect x="14" y="21" width="68" height="24" rx="5" fill="#526578" stroke="#334155" stroke-width="2"/>
<rect x="26" y="37" width="44" height="18" rx="2" fill="#f8fafc" stroke="#475569" stroke-width="2"/>
<line x1="33" y1="44" x2="63" y2="44" stroke="#94a3b8" stroke-width="2"/>
<line x1="33" y1="49" x2="55" y2="49" stroke="#94a3b8" stroke-width="2"/>
<circle cx="72" cy="29" r="2.5" fill="#22c55e"/>
SVG,
            'power' => <<<'SVG'
<rect x="28" y="6" width="40" height="52" rx="6" fill="#475569" stroke="#1e293b" stroke-width="2"/>
<circle cx="48" cy="16" r="2.8" fill="#22c55e"/>
<path d="M51 23L39 36h9l-3 14 13-15h-9l2-12z" fill="#facc15"/>
SVG,
            'external' => <<<'SVG'
<path d="M26 48h44a14 14 0 0 0 2.6-27.7A19 19 0 0 0 36 16a13 13 0 0 0-10 32z" fill="#6482a0" stroke="#3b5670" stroke-width="2"/>
<text x="48" y="38" text-anchor="middle" fill="#ffffff" font-family="Arial,sans-serif" font-size="13" font-weight="700">WAN</text>
SVG,
            default => <<<'SVG'
<rect x="8" y="17" width="80" height="30" rx="5.5" fill="#5b6d80" stroke="#3b4958" stroke-width="2"/>
<rect x="15" y="24" width="6" height="6" rx="1" fill="#e2e8f0"/>
<rect x="25" y="24" width="6" height="6" rx="1" fill="#e2e8f0"/>
<rect x="35" y="24" width="6" height="6" rx="1" fill="#e2e8f0"/>
<rect x="45" y="24" width="6" height="6" rx="1" fill="#e2e8f0"/>
<rect x="55" y="24" width="6" height="6" rx="1" fill="#e2e8f0"/>
<rect x="65" y="24" width="6" height="6" rx="1" fill="#e2e8f0"/>
<rect x="15" y="34" width="6" height="6" rx="1" fill="#cbd5e1"/>
<rect x="25" y="34" width="6" height="6" rx="1" fill="#cbd5e1"/>
<rect x="35" y="34" width="6" height="6" rx="1" fill="#cbd5e1"/>
<rect x="45" y="34" width="6" height="6" rx="1" fill="#cbd5e1"/>
<rect x="55" y="34" width="6" height="6" rx="1" fill="#cbd5e1"/>
<rect x="65" y="34" width="6" height="6" rx="1" fill="#cbd5e1"/>
<circle cx="80" cy="25" r="2.5" fill="#22c55e"/>
SVG,
        };
    }

    /**
     * Standardized neutral enterprise SVG icon (96x64, self-contained, untainted canvas-safe).
     */
    public static function iconSvgForRole(string $role): string
    {
        return '<svg xmlns="http://www.w3.org/2000/svg" width="96" height="64" viewBox="0 0 96 64">'.self::iconInnerForRole($role).'</svg>';
    }

    /**
     * Render inner SVG elements of the architectural swimlane blueprint (for direct embedding in `<svg>`).
     *
     * @param array<string, mixed> $graph
     */
    public static function renderBackgroundInnerSvg(string $siteName, array $graph, string $subtitle = ''): string
    {
        $w = max(900, (int) ($graph['width'] ?? 1280));
        $h = max(600, (int) ($graph['height'] ?? 760));
        $swimlanes = is_array($graph['swimlanes'] ?? null) ? $graph['swimlanes'] : [];

        $titleText = strtoupper(mb_substr(trim($siteName) !== '' ? trim($siteName) : 'SITE', 0, 48)).' / SITE NETWORK';
        $subText = trim($subtitle) !== '' ? trim($subtitle) : 'LibreNMS Ops Hub · Auto-Synced LLDP/CDP Topology';
        $esc = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_XML1, 'UTF-8');

        $out = [];
        $out[] = sprintf('<rect x="0" y="0" width="%d" height="%d" fill="#f8fafc"/>', $w, $h);
        $out[] = sprintf('<rect x="10" y="10" width="%d" height="%d" rx="12" fill="#ffffff" stroke="#e2e8f0" stroke-width="1.5"/>', $w - 20, $h - 20);
        $out[] = sprintf('<path d="M 22 10 H %d Q %d 10 %d 22 V 74 H 10 V 22 Q 10 10 22 10 Z" fill="#13263d"/>', $w - 22, $w - 10, $w - 10);
        $out[] = sprintf('<text x="32" y="40" fill="#ffffff" font-family="Arial,Helvetica,sans-serif" font-size="18" font-weight="700">%s</text>', $esc($titleText));
        $out[] = sprintf('<text x="32" y="60" fill="#94a3b8" font-family="Arial,Helvetica,sans-serif" font-size="11.5" font-weight="500">%s</text>', $esc($subText));
        $out[] = sprintf('<text x="%d" y="48" text-anchor="end" fill="#cbd5e1" font-family="Arial,Helvetica,sans-serif" font-size="12" font-weight="700" letter-spacing="1">LOGICAL TOPOLOGY</text>', $w - 32);

        foreach ($swimlanes as $lane) {
            $lx = (int) ($lane['x'] ?? 28);
            $ly = (int) ($lane['y'] ?? 90);
            $lw = max(200, (int) ($lane['w'] ?? ($w - 56)));
            $lh = max(90, (int) ($lane['h'] ?? 120));
            $fill = (string) ($lane['fill'] ?? '#f1f5f9');
            $stroke = (string) ($lane['stroke'] ?? '#cbd5e1');
            $labelCol = (string) ($lane['label_color'] ?? '#475569');
            $label = (string) ($lane['label'] ?? 'NETWORK TIER');

            $out[] = sprintf(
                '<rect x="%d" y="%d" width="%d" height="%d" rx="10" fill="%s" stroke="%s" stroke-width="1.2"/>',
                $lx,
                $ly,
                $lw,
                $lh,
                $esc($fill),
                $esc($stroke)
            );
            $out[] = sprintf(
                '<text x="%d" y="%d" fill="%s" font-family="Arial,Helvetica,sans-serif" font-size="11" font-weight="700" letter-spacing="0.8">%s</text>',
                $lx + 16,
                $ly + 20,
                $esc($labelCol),
                $esc($label)
            );
        }

        $legY = $h - 32;
        $out[] = sprintf('<line x1="28" y1="%d" x2="%d" y2="%d" stroke="#e2e8f0" stroke-width="1"/>', $h - 52, $w - 28, $h - 52);
        $legendItems = [
            ['#16a34a', '0–49% Normal', '#475569'],
            ['#eab308', '50–74%', '#475569'],
            ['#f97316', '75–89%', '#475569'],
            ['#e11d48', '90–99%', '#475569'],
            ['#9333ea', '100%+', '#475569'],
            ['#dc2626', 'Link Down', '#b91c1c'],
            ['#94a3b8', 'Unknown', '#64748b'],
        ];
        $cursorX = 34;
        foreach ($legendItems as [$col, $lbl, $txtCol]) {
            $out[] = sprintf('<rect x="%d" y="%d" width="20" height="6" rx="3" fill="%s"/>', $cursorX, $legY - 5, $col);
            $out[] = sprintf('<text x="%d" y="%d" fill="%s" font-family="Arial,Helvetica,sans-serif" font-size="11" font-weight="600">%s</text>', $cursorX + 26, $legY + 2, $txtCol, $esc($lbl));
            $cursorX += 26 + (int) round(mb_strlen($lbl) * 6.6) + 20;
        }
        $out[] = sprintf('<text x="%d" y="%d" text-anchor="end" fill="#94a3b8" font-family="Arial,Helvetica,sans-serif" font-size="10.5" font-weight="600">LIBRENMS OPS HUB</text>', $w - 32, $legY + 2);

        return implode("\n", $out);
    }

    /**
     * Render the full architectural SVG swimlane blueprint background for a site map.
     * Coordinates align 1:1 with LibreNMS `ctx.drawImage(bg, 0, 0, mapWidth, mapHeight)`.
     *
     * @param array<string, mixed> $graph Output of SiteLldpTopologyService::layoutGraph()
     */
    public static function renderBackgroundSvg(string $siteName, array $graph, string $subtitle = ''): string
    {
        $w = max(900, (int) ($graph['width'] ?? 1280));
        $h = max(600, (int) ($graph['height'] ?? 760));

        return sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" width="%d" height="%d" viewBox="0 0 %d %d">%s</svg>',
            $w,
            $h,
            $w,
            $h,
            "\n".self::renderBackgroundInnerSvg($siteName, $graph, $subtitle)."\n"
        );
    }

    /**
     * Idempotently seed the standardized Ops Hub SVG icons into LibreNMS `custom_map_node_images`.
     * Returns `[role => custom_map_node_image_id]`.
     *
     * @return array<string, int>
     */
    public static function ensureLibreNmsNodeImages(): array
    {
        if (! class_exists(CustomMapNodeImage::class) || ! Schema::hasTable('custom_map_node_images')) {
            return [];
        }

        $ids = [];
        try {
            $existing = CustomMapNodeImage::query()
                ->whereIn('name', array_values(self::ICON_LABELS))
                ->get()
                ->keyBy('name');

            foreach (self::ICON_LABELS as $role => $name) {
                $svg = self::iconSvgForRole($role);
                $ver = md5($svg);
                /** @var CustomMapNodeImage|null $img */
                $img = $existing->get($name);

                if ($img === null) {
                    $img = new CustomMapNodeImage();
                    $img->name = $name;
                    $img->image = $svg;
                    $img->mime = 'image/svg+xml';
                    $img->version = $ver;
                    $img->save();
                } elseif ((string) $img->version !== $ver || (string) $img->mime !== 'image/svg+xml') {
                    $oldVer = (string) ($img->version ?? '');
                    $img->image = $svg;
                    $img->mime = 'image/svg+xml';
                    $img->version = $ver;
                    $img->save();
                    try {
                        Cache::driver('file')->forget('custommap_nodeimage_'.$img->custom_map_node_image_id.':'.$oldVer);
                    } catch (Throwable) {
                        // Ignore cache driver issues
                    }
                }

                $ids[$role] = (int) $img->custom_map_node_image_id;
            }
        } catch (Throwable) {
            return [];
        }

        return $ids;
    }

    /**
     * Save or update the auto-generated architectural SVG blueprint background on a LibreNMS CustomMap,
     * NEVER overwriting a manually uploaded background/floor plan!
     *
     * @param array<string, mixed> $graph
     */
    public static function syncLibreNmsBackground(CustomMap $map, string $siteName, array $graph, string $subtitle = ''): bool
    {
        if (! class_exists(CustomMapBackground::class) || ! Schema::hasTable('custom_map_backgrounds')) {
            return false;
        }

        // Preserve any user-uploaded floor plan / custom background!
        $bgType = (string) ($map->background_type ?? 'none');
        $bgData = is_array($map->background_data) ? $map->background_data : [];
        $origName = (string) ($bgData['original_filename'] ?? '');
        if ($bgType !== 'none' && $bgType !== '' && ! ($bgType === 'image' && $origName === self::BLUEPRINT_FILENAME)) {
            return false;
        }

        try {
            $svg = self::renderBackgroundSvg($siteName, $graph, $subtitle);
            $newVer = md5($svg);
            $oldVer = (string) ($bgData['version'] ?? '');

            /** @var CustomMapBackground $bg */
            $bg = $map->background()->first() ?? new CustomMapBackground();
            $bg->background_image = $svg;
            $map->background()->save($bg);

            if ($oldVer !== '' && $oldVer !== $newVer) {
                try {
                    Cache::driver('file')->forget('custommap_background_'.$map->custom_map_id.':'.$oldVer);
                } catch (Throwable) {
                    // Ignore cache driver issues
                }
            }

            $map->background_type = 'image';
            $map->background_data = array_merge($bgData, [
                'version' => $newVer,
                'original_filename' => self::BLUEPRINT_FILENAME,
                'mime' => 'image/svg+xml',
            ]);
            $map->save();

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}

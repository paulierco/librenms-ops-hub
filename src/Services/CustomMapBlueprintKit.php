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
        'firewall_ha' => 'Ops Hub · Firewall HA',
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
        'site' => 'Ops Hub · Site / Building',
        'external' => 'Ops Hub · Cloud / External',
    ];

    /**
     * Subtle role-tinted ring stroke color (7-char hex) for modern circular medallion nodes when UP.
     * LibreNMS automatically overrides this to bright red (#ff5555) when DOWN and orange (#ff6644) on WARNING.
     */
    public static function ringColorForRole(string $role): string
    {
        return match ($role) {
            'firewall', 'firewall_ha' => '#818cf8',
            'industrial' => '#5eead4',
            'wireless' => '#7dd3fc',
            'server', 'storage' => '#a5b4fc',
            'power' => '#fcd34d',
            'printer', 'external' => '#cbd5e1',
            default => '#93c5fd',
        };
    }

    /**
     * Pure transparent-background modern geometric vector glyph (64×64 viewBox, safe inner r <= 21)
     * inspired by modern NetBox Topology Views & Affinity Blue circular network icon sets.
     *
     * Transparent background lets LibreNMS native `circularImage` background/border status colors
     * (`#ffffff` UP, `#ffdddd` DOWN, `#ffeecc` WARNING) shine cleanly behind every glyph.
     */
    public static function iconGlyphForRole(string $role): string
    {
        return match ($role) {
            'firewall' => <<<'SVG'
<rect x="15" y="19" width="34" height="26" rx="4" fill="#eff6ff" stroke="#1685fc" stroke-width="2.4" stroke-linejoin="round"/>
<line x1="15" y1="27.5" x2="49" y2="27.5" stroke="#1685fc" stroke-width="2.2"/>
<line x1="15" y1="36.5" x2="49" y2="36.5" stroke="#1685fc" stroke-width="2.2"/>
<line x1="26.5" y1="19" x2="26.5" y2="27.5" stroke="#1685fc" stroke-width="2.2"/>
<line x1="37.5" y1="19" x2="37.5" y2="27.5" stroke="#1685fc" stroke-width="2.2"/>
<line x1="21.5" y1="27.5" x2="21.5" y2="36.5" stroke="#1685fc" stroke-width="2.2"/>
<line x1="32" y1="27.5" x2="32" y2="36.5" stroke="#1685fc" stroke-width="2.2"/>
<line x1="42.5" y1="27.5" x2="42.5" y2="36.5" stroke="#1685fc" stroke-width="2.2"/>
<line x1="26.5" y1="36.5" x2="26.5" y2="45" stroke="#1685fc" stroke-width="2.2"/>
<line x1="37.5" y1="36.5" x2="37.5" y2="45" stroke="#1685fc" stroke-width="2.2"/>
SVG,
            'firewall_ha' => <<<'SVG'
<rect x="14" y="16" width="26" height="19" rx="3.5" fill="#eff6ff" stroke="#1685fc" stroke-width="2.2"/>
<line x1="14" y1="25.5" x2="40" y2="25.5" stroke="#1685fc" stroke-width="2"/>
<line x1="27" y1="16" x2="27" y2="25.5" stroke="#1685fc" stroke-width="2"/>
<line x1="21" y1="25.5" x2="21" y2="35" stroke="#1685fc" stroke-width="2"/>
<line x1="33" y1="25.5" x2="33" y2="35" stroke="#1685fc" stroke-width="2"/>
<rect x="24" y="29" width="26" height="19" rx="3.5" fill="#dbeafe" stroke="#1d4ed8" stroke-width="2.2"/>
<line x1="24" y1="38.5" x2="50" y2="38.5" stroke="#1d4ed8" stroke-width="2"/>
<line x1="37" y1="29" x2="37" y2="38.5" stroke="#1d4ed8" stroke-width="2"/>
<line x1="31" y1="38.5" x2="31" y2="48" stroke="#1d4ed8" stroke-width="2"/>
<line x1="43" y1="38.5" x2="43" y2="48" stroke="#1d4ed8" stroke-width="2"/>
SVG,
            'router' => <<<'SVG'
<circle cx="32" cy="32" r="6.5" fill="#dbeafe" stroke="#1685fc" stroke-width="2.4"/>
<path d="M16 16l9.5 9.5M20 25.5h5.5V20" fill="none" stroke="#1685fc" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/>
<path d="M48 48l-9.5-9.5M44 38.5h-5.5V44" fill="none" stroke="#1685fc" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/>
<path d="M38.5 25.5L48 16M42.5 16H48v5.5" fill="none" stroke="#1685fc" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/>
<path d="M25.5 38.5L16 48M21.5 48H16v-5.5" fill="none" stroke="#1685fc" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/>
SVG,
            'core' => <<<'SVG'
<rect x="23" y="23" width="18" height="18" rx="4" transform="rotate(45 32 32)" fill="#dbeafe" stroke="#1685fc" stroke-width="2.4"/>
<path d="M32 13v8M28.5 16.5L32 13l3.5 3.5" fill="none" stroke="#1685fc" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/>
<path d="M32 51v-8M28.5 47.5L32 51l3.5-3.5" fill="none" stroke="#1685fc" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/>
<path d="M13 32h8M16.5 28.5L13 32l3.5 3.5" fill="none" stroke="#1685fc" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/>
<path d="M51 32h-8M47.5 28.5L51 32l-3.5 3.5" fill="none" stroke="#1685fc" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/>
<circle cx="32" cy="32" r="3" fill="#1685fc"/>
SVG,
            'distribution' => <<<'SVG'
<rect x="17" y="26" width="30" height="12" rx="4" fill="#dbeafe" stroke="#1685fc" stroke-width="2.3"/>
<path d="M32 14v12M28.5 17.5L32 14l3.5 3.5" fill="none" stroke="#1685fc" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/>
<path d="M22 38l-4 10M16 44.5l2 3.5 3.5-1.8" fill="none" stroke="#1685fc" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round"/>
<path d="M32 38v11M28.8 46L32 49l3.2-3" fill="none" stroke="#1685fc" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round"/>
<path d="M42 38l4 10M48 44.5l-2 3.5-3.5-1.8" fill="none" stroke="#1685fc" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round"/>
SVG,
            'industrial' => <<<'SVG'
<rect x="20" y="14" width="24" height="36" rx="4" fill="#ccfbf1" stroke="#0f766e" stroke-width="2.4"/>
<path d="M26 14v-3h12v3M26 50v3h12v-3" fill="none" stroke="#0f766e" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/>
<rect x="25" y="20" width="5.5" height="5.5" rx="1" fill="#0f766e"/>
<rect x="33.5" y="20" width="5.5" height="5.5" rx="1" fill="#0f766e"/>
<rect x="25" y="29" width="5.5" height="5.5" rx="1" fill="#0f766e"/>
<rect x="33.5" y="29" width="5.5" height="5.5" rx="1" fill="#0f766e"/>
<line x1="25" y1="41.5" x2="39" y2="41.5" stroke="#0f766e" stroke-width="2.4" stroke-linecap="round"/>
SVG,
            'stack' => <<<'SVG'
<rect x="15" y="16" width="34" height="12" rx="3.5" fill="#dbeafe" stroke="#1685fc" stroke-width="2.3"/>
<rect x="15" y="36" width="34" height="12" rx="3.5" fill="#dbeafe" stroke="#1685fc" stroke-width="2.3"/>
<path d="M22 28v8M42 28v8" stroke="#1685fc" stroke-width="2.4" stroke-linecap="round"/>
<path d="M23 22h18M37.5 19.5L41 22l-3.5 2.5" fill="none" stroke="#1685fc" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
<path d="M41 42H23M26.5 39.5L23 42l3.5 2.5" fill="none" stroke="#1685fc" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
SVG,
            'wireless' => <<<'SVG'
<path d="M16.5 27.5a22 22 0 0 1 31 0" fill="none" stroke="#1685fc" stroke-width="2.8" stroke-linecap="round"/>
<path d="M21.5 33.5a15 15 0 0 1 21 0" fill="none" stroke="#1685fc" stroke-width="2.8" stroke-linecap="round"/>
<path d="M26.5 39.2a8 8 0 0 1 11 0" fill="none" stroke="#1685fc" stroke-width="2.8" stroke-linecap="round"/>
<circle cx="32" cy="45" r="3.4" fill="#1685fc"/>
SVG,
            'server' => <<<'SVG'
<rect x="16" y="15" width="32" height="9.5" rx="2.5" fill="#e0e7ff" stroke="#2563eb" stroke-width="2.2"/>
<rect x="16" y="27.2" width="32" height="9.5" rx="2.5" fill="#e0e7ff" stroke="#2563eb" stroke-width="2.2"/>
<rect x="16" y="39.5" width="32" height="9.5" rx="2.5" fill="#e0e7ff" stroke="#2563eb" stroke-width="2.2"/>
<line x1="21" y1="19.7" x2="34" y2="19.7" stroke="#2563eb" stroke-width="2.2" stroke-linecap="round"/>
<line x1="21" y1="32" x2="34" y2="32" stroke="#2563eb" stroke-width="2.2" stroke-linecap="round"/>
<line x1="21" y1="44.2" x2="34" y2="44.2" stroke="#2563eb" stroke-width="2.2" stroke-linecap="round"/>
<circle cx="42.5" cy="19.7" r="1.8" fill="#2563eb"/>
<circle cx="42.5" cy="32" r="1.8" fill="#2563eb"/>
<circle cx="42.5" cy="44.2" r="1.8" fill="#2563eb"/>
SVG,
            'storage' => <<<'SVG'
<ellipse cx="32" cy="19.5" rx="15.5" ry="5.5" fill="#dbeafe" stroke="#1685fc" stroke-width="2.3"/>
<path d="M16.5 19.5v25c0 3 6.9 5.5 15.5 5.5s15.5-2.5 15.5-5.5v-25" fill="#eff6ff" stroke="#1685fc" stroke-width="2.3"/>
<path d="M16.5 28c0 3 6.9 5.5 15.5 5.5s15.5-2.5 15.5-5.5" fill="none" stroke="#1685fc" stroke-width="2.2"/>
<path d="M16.5 36.5c0 3 6.9 5.5 15.5 5.5s15.5-2.5 15.5-5.5" fill="none" stroke="#1685fc" stroke-width="2.2"/>
SVG,
            'printer' => <<<'SVG'
<path d="M22 24v-8h20v8" fill="#eff6ff" stroke="#1685fc" stroke-width="2.3" stroke-linejoin="round"/>
<rect x="15" y="24" width="34" height="15" rx="3.5" fill="#dbeafe" stroke="#1685fc" stroke-width="2.3"/>
<rect x="22" y="34" width="20" height="14" rx="2" fill="#ffffff" stroke="#1685fc" stroke-width="2.2"/>
<line x1="26" y1="39.5" x2="38" y2="39.5" stroke="#1685fc" stroke-width="2" stroke-linecap="round"/>
<line x1="26" y1="43.8" x2="35" y2="43.8" stroke="#1685fc" stroke-width="2" stroke-linecap="round"/>
<circle cx="42.5" cy="29" r="1.8" fill="#1685fc"/>
SVG,
            'power' => <<<'SVG'
<rect x="21" y="16" width="22" height="33" rx="4" fill="#fef3c7" stroke="#d97706" stroke-width="2.4"/>
<path d="M28 16v-3h8v3" fill="none" stroke="#d97706" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round"/>
<path d="M33.5 22.5L26 33.5h6l-1.5 9.5L38 31.5h-6l1.5-9z" fill="#d97706"/>
SVG,
            'site' => <<<'SVG'
<path d="M16 46V26l16-11 16 11v20H16z" fill="#eff6ff" stroke="#1685fc" stroke-width="2.4" stroke-linejoin="round"/>
<rect x="22" y="29" width="5.5" height="5.5" rx="1" fill="#1685fc"/>
<rect x="36.5" y="29" width="5.5" height="5.5" rx="1" fill="#1685fc"/>
<rect x="29" y="36" width="6" height="10" rx="1" fill="#dbeafe" stroke="#1685fc" stroke-width="2"/>
SVG,
            'external' => <<<'SVG'
<path d="M21 43h23a9.5 9.5 0 0 0 1.8-18.8A13 13 0 0 0 21.5 21a9 9 0 0 0-.5 22z" fill="#f1f5f9" stroke="#475569" stroke-width="2.5" stroke-linejoin="round"/>
SVG,
            default => <<<'SVG'
<rect x="15" y="18" width="34" height="28" rx="5" fill="#eff6ff" stroke="#1685fc" stroke-width="2.3"/>
<path d="M21 26h22M39 22.8L43 26l-4 3.2" fill="none" stroke="#1685fc" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round"/>
<path d="M43 38H21M25 34.8L21 38l4 3.2" fill="none" stroke="#1685fc" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round"/>
SVG,
        };
    }

    /**
     * Complete 64×64 circular medallion inner markup (white disc + soft sky-blue ring + modern vector glyph)
     * for embedding inside Site 360° inline `<svg>` diagrams.
     */
    public static function iconInnerForRole(string $role): string
    {
        $ring = self::ringColorForRole($role);

        return '<circle cx="32" cy="32" r="29.5" fill="#ffffff" stroke="'.$ring.'" stroke-width="2.5"/>'."\n".self::iconGlyphForRole($role);
    }

    /**
     * Standardized modern vector SVG icon (64×64, transparent background, untainted canvas-safe)
     * stored in LibreNMS `custom_map_node_images` and rendered inside native `circularImage` medallions.
     */
    public static function iconSvgForRole(string $role): string
    {
        return '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64" viewBox="0 0 64 64">'.self::iconGlyphForRole($role).'</svg>';
    }

    /**
     * Format a crisp site subtitle from Nautobot / derived site metadata
     * (e.g. "EMEA · Romania · Manufacturing · IT/OT").
     *
     * @param array<string, mixed>|null $siteMeta
     */
    public static function formatSiteSubtitle(?array $siteMeta): string
    {
        if (! is_array($siteMeta) || $siteMeta === []) {
            return 'LibreNMS Ops Hub · Auto-Synced LLDP/CDP Topology';
        }

        $region = trim((string) ($siteMeta['region'] ?? ''));
        $country = trim((string) ($siteMeta['country'] ?? ''));
        $siteType = trim((string) ($siteMeta['site_type'] ?? ''));
        $zone = trim((string) ($siteMeta['network_zone'] ?? ''));

        $parts = [];
        if ($region !== '' && strcasecmp($region, 'Unassigned') !== 0) {
            $parts[] = $region;
        }
        if ($country !== '' && strcasecmp($country, 'Unassigned') !== 0) {
            $parts[] = $country;
        }
        if ($siteType !== '' && strcasecmp($siteType, 'Site') !== 0) {
            $parts[] = $siteType;
        }
        if ($zone !== '' && ! in_array($zone, $parts, true)) {
            $parts[] = $zone.' Infrastructure';
        }

        return $parts !== []
            ? implode(' · ', $parts)
            : 'LibreNMS Ops Hub · Auto-Synced LLDP/CDP Topology';
    }

    /**
     * Render inner SVG elements of the architectural swimlane blueprint (for direct embedding in `<svg>`).
     * Supports both `light` (engineering/documentation) and `dark` (dedicated NOC wallboards) themes.
     *
     * @param array<string, mixed> $graph
     */
    public static function renderBackgroundInnerSvg(
        string $siteName,
        array $graph,
        string $subtitle = '',
        string $theme = 'light',
    ): string {
        $isDark = strtolower(trim($theme)) === 'dark';
        $w = max(900, (int) ($graph['width'] ?? 1280));
        $h = max(600, (int) ($graph['height'] ?? 760));
        $swimlanes = is_array($graph['swimlanes'] ?? null) ? $graph['swimlanes'] : [];

        $headerSuffix = trim((string) ($graph['header_suffix'] ?? 'SITE NETWORK'));
        $headerRight = (string) ($graph['header_right'] ?? 'LOGICAL TOPOLOGY');
        $titleBase = strtoupper(mb_substr(trim($siteName) !== '' ? trim($siteName) : 'SITE', 0, 48));
        $titleText = ($headerSuffix !== '' && strcasecmp($headerSuffix, $titleBase) !== 0)
            ? ($titleBase.' / '.strtoupper($headerSuffix))
            : $titleBase;
        $subText = trim($subtitle) !== '' ? trim($subtitle) : 'LibreNMS Ops Hub · Auto-Synced LLDP/CDP Topology';
        $esc = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_XML1, 'UTF-8');

        $canvasBg = $isDark ? '#0b1220' : '#f8fafc';
        $frameBg = $isDark ? '#0f172a' : '#ffffff';
        $frameBdr = $isDark ? '#1e293b' : '#e2e8f0';
        $headerBg = $isDark ? '#162a47' : '#13263d';
        $dividerCol = $isDark ? '#1e293b' : '#e2e8f0';

        // Map light pastel swimlane colors cleanly to high-contrast dark NOC equivalents
        $darkLanePalette = [
            '#f1f5f9' => ['#132033', '#273c57', '#cbd5e1'], // WAN & Security
            '#eff6ff' => ['#12233d', '#1e3a5f', '#93c5fd'], // Core / Office IT LAN
            '#ecfeff' => ['#0f2936', '#155e75', '#67e8f9'], // Distribution
            '#f0fdf4' => ['#0f2920', '#166534', '#86efac'], // Access / Production
            '#ecfdf5' => ['#0d261f', '#065f46', '#6ee7b7'], // Edge / Cascade Switches
            '#fff7ed' => ['#2b1d12', '#9a3412', '#fdba74'], // OT / Industrial / DMZ
            '#fefce8' => ['#272210', '#854d0e', '#fde047'], // Wireless Access
            '#faf5ff' => ['#201633', '#581c87', '#d8b4fe'], // Servers & Endpoints
            '#f8fafc' => ['#141d2e', '#334155', '#94a3b8'], // Standalone
        ];

        $out = [];
        $out[] = sprintf('<rect x="0" y="0" width="%d" height="%d" fill="%s"/>', $w, $h, $canvasBg);
        $out[] = sprintf('<rect x="10" y="10" width="%d" height="%d" rx="12" fill="%s" stroke="%s" stroke-width="1.5"/>', $w - 20, $h - 20, $frameBg, $frameBdr);
        $out[] = sprintf('<path d="M 22 10 H %d Q %d 10 %d 22 V 74 H 10 V 22 Q 10 10 22 10 Z" fill="%s"/>', $w - 22, $w - 10, $w - 10, $headerBg);
        $out[] = sprintf('<text x="32" y="40" fill="#ffffff" font-family="Arial,Helvetica,sans-serif" font-size="18" font-weight="700">%s</text>', $esc($titleText));
        $out[] = sprintf('<text x="32" y="60" fill="#94a3b8" font-family="Arial,Helvetica,sans-serif" font-size="11.5" font-weight="500">%s</text>', $esc($subText));
        $out[] = sprintf('<text x="%d" y="48" text-anchor="end" fill="#cbd5e1" font-family="Arial,Helvetica,sans-serif" font-size="12" font-weight="700" letter-spacing="1">%s</text>', $w - 32, $esc($headerRight));

        foreach ($swimlanes as $lane) {
            $lx = (int) ($lane['x'] ?? 28);
            $ly = (int) ($lane['y'] ?? 90);
            $lw = max(180, (int) ($lane['w'] ?? ($w - 56)));
            $lh = max(90, (int) ($lane['h'] ?? 120));
            $rawFill = strtolower((string) ($lane['fill'] ?? '#f1f5f9'));
            if ($isDark && isset($darkLanePalette[$rawFill])) {
                [$fill, $stroke, $labelCol] = $darkLanePalette[$rawFill];
            } elseif ($isDark) {
                [$fill, $stroke, $labelCol] = ['#132033', '#273c57', '#cbd5e1'];
            } else {
                $fill = (string) ($lane['fill'] ?? '#f1f5f9');
                $stroke = (string) ($lane['stroke'] ?? '#cbd5e1');
                $labelCol = (string) ($lane['label_color'] ?? '#475569');
            }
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
        $out[] = sprintf('<line x1="28" y1="%d" x2="%d" y2="%d" stroke="%s" stroke-width="1"/>', $h - 52, $w - 28, $h - 52, $dividerCol);
        $legTxt = $isDark ? '#cbd5e1' : '#475569';
        $downTxt = $isDark ? '#f87171' : '#b91c1c';
        $unkTxt = $isDark ? '#94a3b8' : '#64748b';
        $legendItems = [
            ['#16a34a', '0–49% Normal', $legTxt],
            ['#eab308', '50–74%', $legTxt],
            ['#f97316', '75–89%', $legTxt],
            ['#e11d48', '90–99%', $legTxt],
            ['#9333ea', '100%+', $legTxt],
            ['#dc2626', 'Link Down', $downTxt],
            ['#94a3b8', 'Unknown', $unkTxt],
        ];
        $cursorX = 34;
        foreach ($legendItems as [$col, $lbl, $txtCol]) {
            $out[] = sprintf('<rect x="%d" y="%d" width="20" height="6" rx="3" fill="%s"/>', $cursorX, $legY - 5, $col);
            $out[] = sprintf('<text x="%d" y="%d" fill="%s" font-family="Arial,Helvetica,sans-serif" font-size="11" font-weight="600">%s</text>', $cursorX + 26, $legY + 2, $txtCol, $esc($lbl));
            $cursorX += 26 + (int) round(mb_strlen($lbl) * 6.6) + 20;
        }
        $out[] = sprintf('<text x="%d" y="%d" text-anchor="end" fill="%s" font-family="Arial,Helvetica,sans-serif" font-size="10.5" font-weight="600">LIBRENMS OPS HUB</text>', $w - 32, $legY + 2, $isDark ? '#64748b' : '#94a3b8');

        return implode("\n", $out);
    }

    /**
     * Render the full architectural SVG swimlane blueprint background for a site map.
     * Coordinates align 1:1 with LibreNMS `ctx.drawImage(bg, 0, 0, mapWidth, mapHeight)`.
     *
     * @param array<string, mixed> $graph Output of SiteLldpTopologyService::layoutGraph()
     */
    public static function renderBackgroundSvg(
        string $siteName,
        array $graph,
        string $subtitle = '',
        string $theme = 'light',
    ): string {
        $w = max(900, (int) ($graph['width'] ?? 1280));
        $h = max(600, (int) ($graph['height'] ?? 760));

        return sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" width="%d" height="%d" viewBox="0 0 %d %d">%s</svg>',
            $w,
            $h,
            $w,
            $h,
            "\n".self::renderBackgroundInnerSvg($siteName, $graph, $subtitle, $theme)."\n"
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
    public static function syncLibreNmsBackground(
        CustomMap $map,
        string $siteName,
        array $graph,
        string $subtitle = '',
        string $theme = 'light',
    ): bool {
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
            $svg = self::renderBackgroundSvg($siteName, $graph, $subtitle, $theme);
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

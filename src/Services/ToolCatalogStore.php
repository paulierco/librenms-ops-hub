<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Manages the NOC External Tools & Bookmarks Launchpad:
 *  - Global admin-curated tools (DB table `ops_hub_tools` with JSON file fallback)
 *  - Per-user personal bookmarks & pinned favorites (LibreNMS `users_prefs` with file fallback)
 *  - Safe image/logo uploads stored in `storage/app/librenms-ops-hub/logos/`
 *  - Contextual URL template expansion (`{{site}}`, `{{site_code}}`, `{{hostname}}`, `{{ip}}`)
 */
final class ToolCatalogStore
{
    public const DEFAULT_CATEGORIES = [
        'Core Monitoring',
        'Automation & SoT',
        'Network & Security',
        'Cloud & Virtualization',
        'ITSM & Ticketing',
        'Vendor & ISP Portals',
        'Documentation',
        'Personal',
    ];

    public const ALLOWED_IMAGE_MIMES = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
        'image/svg+xml' => 'svg',
    ];

    /**
     * List all enabled global tools authorized for the user.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listGlobalTools(mixed $user = null, bool $includeDisabled = false): array
    {
        $tools = $this->loadRawGlobalTools();

        $out = [];
        foreach ($tools as $tool) {
            if (! $includeDisabled && empty($tool['enabled'])) {
                continue;
            }
            if ($user !== null && ! AccessGuard::hasRole($user, $tool['required_role'] ?? null)) {
                continue;
            }
            $out[] = $tool;
        }

        usort($out, static fn (array $a, array $b): int => ((int) ($a['sort_order'] ?? 100)) <=> ((int) ($b['sort_order'] ?? 100))
            ?: strcmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? '')));

        return $out;
    }

    /**
     * Create or update a global tool entry.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function saveGlobalTool(array $data): array
    {
        $name = trim((string) ($data['name'] ?? ''));
        $url = self::sanitizeUrl((string) ($data['url'] ?? ''));
        if ($name === '' || $url === '') {
            throw new \InvalidArgumentException('Tool name and valid http(s) URL are required.');
        }

        $slug = trim((string) ($data['slug'] ?? ''));
        if ($slug === '') {
            $slug = self::slugify($name).'-'.substr(bin2hex(random_bytes(3)), 0, 6);
        }

        $record = [
            'slug' => $slug,
            'name' => mb_substr($name, 0, 160),
            'subtitle' => mb_substr(trim((string) ($data['subtitle'] ?? '')), 0, 255),
            'category' => mb_substr(trim((string) ($data['category'] ?? 'Core Monitoring')) ?: 'Core Monitoring', 0, 80),
            'url' => $url,
            'site_url_template' => self::sanitizeUrl((string) ($data['site_url_template'] ?? ''), allowTemplates: true),
            'icon' => mb_substr(trim((string) ($data['icon'] ?? 'fa-external-link')), 0, 80),
            'image_path' => isset($data['image_path']) ? trim((string) $data['image_path']) : null,
            'accent_color' => self::sanitizeColor((string) ($data['accent_color'] ?? '#3b82f6')),
            'open_new_tab' => array_key_exists('open_new_tab', $data) ? (bool) $data['open_new_tab'] : true,
            'probe_enabled' => ! empty($data['probe_enabled']),
            'probe_url' => self::sanitizeUrl((string) ($data['probe_url'] ?? '')),
            'required_role' => trim((string) ($data['required_role'] ?? '')) ?: null,
            'show_on_site' => ! empty($data['show_on_site']),
            'sort_order' => (int) ($data['sort_order'] ?? 100),
            'enabled' => array_key_exists('enabled', $data) ? (bool) $data['enabled'] : true,
        ];

        if ($this->hasDatabaseTable()) {
            $now = gmdate('Y-m-d H:i:s');
            DB::table('ops_hub_tools')->updateOrInsert(
                ['slug' => $slug],
                array_merge($record, ['updated_at' => $now, 'created_at' => $now])
            );

            return $record;
        }

        $tools = $this->loadRawGlobalTools();
        $found = false;
        foreach ($tools as $idx => $existing) {
            if (($existing['slug'] ?? '') === $slug) {
                $tools[$idx] = $record;
                $found = true;
                break;
            }
        }
        if (! $found) {
            $tools[] = $record;
        }

        $this->saveRawGlobalToolsFile($tools);

        return $record;
    }

    public function deleteGlobalTool(string $slug): bool
    {
        $slug = trim($slug);
        if ($slug === '') {
            return false;
        }

        if ($this->hasDatabaseTable()) {
            return DB::table('ops_hub_tools')->where('slug', $slug)->delete() > 0;
        }

        $tools = $this->loadRawGlobalTools();
        $filtered = array_values(array_filter($tools, static fn (array $t): bool => ($t['slug'] ?? '') !== $slug));
        if (count($filtered) === count($tools)) {
            return false;
        }

        $this->saveRawGlobalToolsFile($filtered);

        return true;
    }

    /**
     * Resolve contextual deep-links for a specific site (e.g., Factory A).
     *
     * @param array{site:string, site_code?:string, location_id?:int, hostname?:string, ip?:string} $context
     * @return array<int, array<string, mixed>>
     */
    public function resolveToolsForSite(array $context, mixed $user = null): array
    {
        $tools = $this->listGlobalTools($user);
        $resolved = [];

        foreach ($tools as $tool) {
            $template = trim((string) ($tool['site_url_template'] ?? ''));
            if (empty($tool['show_on_site']) && $template === '') {
                continue;
            }

            $targetUrl = $template !== ''
                ? self::expandUrlTemplate($template, $context)
                : (string) $tool['url'];

            if ($targetUrl === '') {
                continue;
            }

            $tool['resolved_url'] = $targetUrl;
            $resolved[] = $tool;
        }

        return $resolved;
    }

    /**
     * Expand safe URL template placeholders: {{site}}, {{site_code}}, {{location_id}}, {{hostname}}, {{ip}}.
     *
     * @param array<string, mixed> $context
     */
    public static function expandUrlTemplate(string $template, array $context): string
    {
        $template = trim($template);
        if ($template === '') {
            return '';
        }

        $siteName = trim((string) ($context['site'] ?? ''));
        $siteCode = trim((string) ($context['site_code'] ?? ''));
        if ($siteCode === '' && $siteName !== '') {
            $siteCode = strtoupper(preg_replace('/[^A-Za-z0-9_-]+/', '-', $siteName) ?? '');
        }

        $replacements = [
            '{{site}}' => rawurlencode($siteName),
            '{{site_name}}' => rawurlencode($siteName),
            '{{site_code}}' => rawurlencode($siteCode),
            '{{location_id}}' => rawurlencode((string) ($context['location_id'] ?? '')),
            '{{hostname}}' => rawurlencode(trim((string) ($context['hostname'] ?? ''))),
            '{{ip}}' => rawurlencode(trim((string) ($context['ip'] ?? ''))),
        ];

        $expanded = str_replace(array_keys($replacements), array_values($replacements), $template);

        return self::sanitizeUrl($expanded);
    }

    /**
     * Load per-user personal bookmarks & pinned tool slugs.
     *
     * @return array{pinned:array<int, string>, bookmarks:array<int, array<string, mixed>>}
     */
    public function getUserPreferences(int $userId): array
    {
        if ($userId <= 0) {
            return ['pinned' => [], 'bookmarks' => []];
        }

        try {
            if (class_exists(DB::class) && Schema::hasTable('users_prefs')) {
                $row = DB::table('users_prefs')
                    ->where('user_id', $userId)
                    ->where('pref', 'ops_hub_bookmarks')
                    ->first();
                if ($row !== null && is_string($row->value)) {
                    $decoded = json_decode($row->value, true);
                    if (is_array($decoded)) {
                        return [
                            'pinned' => array_values(array_filter((array) ($decoded['pinned'] ?? []), 'is_string')),
                            'bookmarks' => array_values(array_filter((array) ($decoded['bookmarks'] ?? []), 'is_array')),
                        ];
                    }
                }
            }
        } catch (Throwable) {
            // Fallback below
        }

        return ['pinned' => [], 'bookmarks' => []];
    }

    /**
     * @param array{pinned:array<int, string>, bookmarks:array<int, array<string, mixed>>} $prefs
     */
    public function saveUserPreferences(int $userId, array $prefs): void
    {
        if ($userId <= 0) {
            return;
        }

        $json = json_encode([
            'pinned' => array_values(array_unique(array_filter($prefs['pinned'], 'is_string'))),
            'bookmarks' => array_values($prefs['bookmarks']),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';

        if (class_exists(DB::class) && Schema::hasTable('users_prefs')) {
            DB::table('users_prefs')->updateOrInsert(
                ['user_id' => $userId, 'pref' => 'ops_hub_bookmarks'],
                ['value' => $json]
            );
        }
    }

    /**
     * Store an uploaded logo/picture safely (MIME + extension + size check; strips scripts from SVGs).
     */
    public function storeUploadedLogo(string $tmpPath, string $mimeType, int $sizeBytes): string
    {
        $maxBytes = (int) (SettingsStore::all()['max_upload_bytes'] ?? 2097152);
        if ($sizeBytes <= 0 || $sizeBytes > $maxBytes) {
            throw new \InvalidArgumentException('Image size must be between 1 byte and '.round($maxBytes / 1048576, 1).' MB.');
        }

        $ext = self::ALLOWED_IMAGE_MIMES[strtolower($mimeType)] ?? null;
        if ($ext === null) {
            throw new \InvalidArgumentException('Unsupported image type. Allowed: PNG, JPG, WebP, GIF, SVG.');
        }

        $content = @file_get_contents($tmpPath);
        if (! is_string($content) || $content === '') {
            throw new \RuntimeException('Failed to read uploaded image.');
        }

        // Basic SVG XSS defense: reject script tags & javascript: URIs
        if ($ext === 'svg') {
            if (preg_match('/<script\b|javascript:|on\w+\s*=/i', $content)) {
                throw new \InvalidArgumentException('SVG image contains disallowed active script content.');
            }
        }

        $dir = $this->logoDirectory();
        $filename = 'tool_'.bin2hex(random_bytes(8)).'.'.$ext;
        file_put_contents($dir.'/'.$filename, $content);

        return $filename;
    }

    public function resolveLogoFile(string $filename): ?string
    {
        if (! preg_match('/^tool_[a-f0-9]{16}\.(png|jpg|webp|gif|svg)$/', $filename)) {
            return null;
        }

        $path = $this->logoDirectory().'/'.$filename;

        return is_file($path) ? $path : null;
    }

    public static function sanitizeUrl(string $url, bool $allowTemplates = false): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }

        $check = $allowTemplates
            ? preg_replace('/\{\{[a-z_]+\}\}/i', 'placeholder', $url) ?? $url
            : $url;

        $parsed = parse_url($check);
        if (! is_array($parsed)) {
            return '';
        }

        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true)) {
            return '';
        }

        if (empty($parsed['host'])) {
            return '';
        }

        return $url;
    }

    public static function sanitizeColor(string $color): string
    {
        $color = trim($color);

        return preg_match('/^#[0-9a-fA-F]{6}$/', $color) ? $color : '#3b82f6';
    }

    public static function slugify(string $value): string
    {
        $slug = strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '-', $value) ?? '', '-'));

        return $slug !== '' ? mb_substr($slug, 0, 80) : 'tool';
    }

    private function logoDirectory(): string
    {
        $dir = (new SnapshotStore())->storageDirectory().'/logos';
        if (! is_dir($dir)) {
            @mkdir($dir, 0770, true);
        }

        return $dir;
    }

    private function hasDatabaseTable(): bool
    {
        try {
            return class_exists(Schema::class) && Schema::hasTable('ops_hub_tools');
        } catch (Throwable) {
            return false;
        }
    }

    /** @return array<int, array<string, mixed>> */
    private function loadRawGlobalTools(): array
    {
        if ($this->hasDatabaseTable()) {
            try {
                return DB::table('ops_hub_tools')
                    ->orderBy('sort_order')
                    ->orderBy('name')
                    ->get()
                    ->map(static fn ($r): array => (array) $r)
                    ->all();
            } catch (Throwable) {
                // Fallback to file
            }
        }

        $path = (new SnapshotStore())->storageDirectory().'/tools.json';
        if (! is_file($path)) {
            return [];
        }
        $decoded = json_decode((string) @file_get_contents($path), true);

        return is_array($decoded) ? $decoded : [];
    }

    /** @param array<int, array<string, mixed>> $tools */
    private function saveRawGlobalToolsFile(array $tools): void
    {
        $path = (new SnapshotStore())->storageDirectory().'/tools.json';
        file_put_contents($path, json_encode($tools, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[]');
    }
}

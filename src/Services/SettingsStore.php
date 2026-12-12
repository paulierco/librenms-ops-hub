<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services;

use App\Models\Plugin;
use Illuminate\Support\Facades\Crypt;
use LibreNMS\Plugins\OpsHub\OpsHubServiceProvider;
use Throwable;

/**
 * Persists Ops Hub settings in LibreNMS's native `plugins.settings` JSON column
 * with `.env` / `config('ops-hub.*')` fallback and encrypted secret storage.
 */
final class SettingsStore
{
    /** @var array<string, mixed>|null */
    private static ?array $memo = null;

    /** @return array<string, mixed> */
    public static function all(bool $fresh = false): array
    {
        if (! $fresh && self::$memo !== null) {
            return self::$memo;
        }

        $defaults = [
            'storage_driver' => self::cfg('storage_driver', 'auto'),
            'site_snapshot_ttl' => (int) self::cfg('site_snapshot_ttl', 600),
            'health_snapshot_ttl' => (int) self::cfg('health_snapshot_ttl', 360),
            'adapter_timeout_seconds' => (int) self::cfg('adapter_timeout_seconds', 4),
            'circuit_failure_threshold' => (int) self::cfg('circuit_failure_threshold', 3),
            'circuit_cooldown_seconds' => (int) self::cfg('circuit_cooldown_seconds', 60),
            'sot_compliance' => (string) self::cfg('sot_compliance', 'nautobot'),
            'sot_firmware' => (string) self::cfg('sot_firmware', 'nautobot'),
            'sot_topology' => (string) self::cfg('sot_topology', 'nautobot_hybrid'),
            'credential_rotation_days' => (int) self::cfg('credential_rotation_days', 90),
            'credential_warn_days' => (int) self::cfg('credential_warn_days', 14),
            'probe_timeout_seconds' => (int) self::cfg('probe_timeout_seconds', 3),
            'probe_verify_ssl' => (bool) self::cfg('probe_verify_ssl', true),
            'probe_allow_private_ips' => (bool) self::cfg('probe_allow_private_ips', true),
            'schedule_enabled' => (bool) self::cfg('schedule_enabled', true),
            'schedule_interval_minutes' => (int) self::cfg('schedule_interval_minutes', 5),
            'auto_sync_custom_maps' => (bool) self::cfg('auto_sync_custom_maps', false),
            'custom_map_theme' => (string) self::cfg('custom_map_theme', 'light'),
            'custom_map_lacp_mode' => (string) self::cfg('custom_map_lacp_mode', 'physical'),
            'custom_map_template' => (string) self::cfg('custom_map_template', 'auto'),
            'custom_map_fdb_fallback' => (bool) self::cfg('custom_map_fdb_fallback', true),
            'topology_snapshot_retention_days' => (int) self::cfg('topology_snapshot_retention_days', 30),
            'bluecat_url' => (string) self::cfg('bluecat_url', ''),
            'mcp_gateway_url' => (string) self::cfg('mcp_gateway_url', ''),
            'local_llm_url' => (string) self::cfg('local_llm_url', ''),
            'oxidized_url' => (string) self::cfg('oxidized_url', ''),
            'ai_summary_enabled' => (bool) self::cfg('ai_summary_enabled', true),
            'ai_summary_cache_minutes' => (int) self::cfg('ai_summary_cache_minutes', 15),
            'health_weights' => (array) self::cfg('health_weights', SiteHealthScorer::DEFAULT_WEIGHTS),
            'credential_dates' => [],
            'max_upload_bytes' => (int) self::cfg('max_upload_bytes', 2097152),
        ];

        $stored = self::readRawDbSettings();
        if ($stored === []) {
            return self::$memo = $defaults;
        }

        foreach ($defaults as $key => $defaultVal) {
            if (! array_key_exists($key, $stored)) {
                continue;
            }
            if (is_bool($defaultVal)) {
                $defaults[$key] = (bool) $stored[$key];
            } elseif (is_int($defaultVal)) {
                $defaults[$key] = (int) $stored[$key];
            } elseif (is_array($defaultVal)) {
                $defaults[$key] = is_array($stored[$key]) ? $stored[$key] : $defaultVal;
            } else {
                $defaults[$key] = (string) $stored[$key];
            }
        }

        return self::$memo = $defaults;
    }

    /** @param array<string, mixed> $input */
    public static function save(array $input): void
    {
        $current = self::readRawDbSettings();
        $allowedKeys = [
            'storage_driver',
            'site_snapshot_ttl',
            'health_snapshot_ttl',
            'adapter_timeout_seconds',
            'circuit_failure_threshold',
            'circuit_cooldown_seconds',
            'sot_compliance',
            'sot_firmware',
            'sot_topology',
            'credential_rotation_days',
            'credential_warn_days',
            'probe_timeout_seconds',
            'probe_verify_ssl',
            'probe_allow_private_ips',
            'schedule_enabled',
            'schedule_interval_minutes',
            'auto_sync_custom_maps',
            'custom_map_theme',
            'custom_map_lacp_mode',
            'custom_map_template',
            'custom_map_fdb_fallback',
            'topology_snapshot_retention_days',
            'bluecat_url',
            'mcp_gateway_url',
            'local_llm_url',
            'oxidized_url',
            'ai_summary_enabled',
            'ai_summary_cache_minutes',
            'health_weights',
            'credential_dates',
        ];

        foreach ($allowedKeys as $key) {
            if (array_key_exists($key, $input)) {
                $current[$key] = $input[$key];
            }
        }

        if (! empty($input['mcp_gateway_token']) && is_string($input['mcp_gateway_token'])) {
            $current['mcp_gateway_token_encrypted'] = self::encryptSecret($input['mcp_gateway_token']);
            $current['credential_dates']['mcp_gateway'] = gmdate('Y-m-d');
        }

        self::writeRawDbSettings($current);
        self::$memo = null;
    }

    public static function reset(): void
    {
        self::writeRawDbSettings([]);
        self::$memo = null;
    }

    public static function recordCredentialRotated(string $integrationKey, ?string $date = null): void
    {
        $current = self::readRawDbSettings();
        $dates = is_array($current['credential_dates'] ?? null) ? $current['credential_dates'] : [];
        $dates[$integrationKey] = $date ?: gmdate('Y-m-d');
        $current['credential_dates'] = $dates;
        self::writeRawDbSettings($current);
        self::$memo = null;
    }

    private static function cfg(string $key, mixed $default): mixed
    {
        if (function_exists('config')) {
            try {
                return config(OpsHubServiceProvider::NAME.'.'.$key, $default);
            } catch (Throwable) {
                return $default;
            }
        }

        return $default;
    }

    /** @return array<string, mixed> */
    private static function readRawDbSettings(): array
    {
        if (! class_exists(Plugin::class)) {
            return [];
        }

        try {
            $plugin = Plugin::query()->where('plugin_name', OpsHubServiceProvider::NAME)->first();
            if ($plugin === null) {
                return [];
            }
            $raw = $plugin->settings;
            if (is_array($raw)) {
                return $raw;
            }
            if (is_string($raw) && $raw !== '') {
                $decoded = json_decode($raw, true);

                return is_array($decoded) ? $decoded : [];
            }
        } catch (Throwable) {
            return [];
        }

        return [];
    }

    /** @param array<string, mixed> $settings */
    private static function writeRawDbSettings(array $settings): void
    {
        if (! class_exists(Plugin::class)) {
            return;
        }

        $plugin = Plugin::query()->where('plugin_name', OpsHubServiceProvider::NAME)->first();
        if ($plugin === null) {
            return;
        }

        $plugin->settings = $settings;
        $plugin->save();
    }

    private static function encryptSecret(string $plain): string
    {
        if (class_exists(Crypt::class)) {
            try {
                return Crypt::encryptString($plain);
            } catch (Throwable) {
                // Fallback only if Crypt unavailable in non-Laravel test
            }
        }

        return base64_encode($plain);
    }
}

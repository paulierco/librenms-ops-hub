<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Core Plugin Settings (overridable via In-UI Settings in plugins.settings)
    |--------------------------------------------------------------------------
    */
    'enabled' => (bool) env('OPS_HUB_ENABLED', true),

    // Storage driver: 'auto' (uses MySQL tables when migrated, else JSON file), 'database', or 'file'
    'storage_driver' => (string) env('OPS_HUB_STORAGE_DRIVER', 'auto'),

    // Cache TTLs (seconds) — always >= 2x refresh interval (default 5m = 300s) to avoid cache gaps
    'site_snapshot_ttl' => (int) env('OPS_HUB_SITE_SNAPSHOT_TTL', 600),
    'health_snapshot_ttl' => (int) env('OPS_HUB_HEALTH_SNAPSHOT_TTL', 360),
    'adapter_timeout_seconds' => (int) env('OPS_HUB_ADAPTER_TIMEOUT', 4),

    // Circuit breaker: open circuit after N consecutive failures for cooldown seconds
    'circuit_failure_threshold' => (int) env('OPS_HUB_CIRCUIT_THRESHOLD', 3),
    'circuit_cooldown_seconds' => (int) env('OPS_HUB_CIRCUIT_COOLDOWN', 60),

    // Authoritative Source-of-Truth selectors (prevents domain overlap across plugins)
    'sot_compliance' => (string) env('OPS_HUB_SOT_COMPLIANCE', 'nautobot'),      // nautobot | semaphore | oxidized
    'sot_firmware' => (string) env('OPS_HUB_SOT_FIRMWARE', 'nautobot'),          // nautobot | semaphore
    'sot_topology' => (string) env('OPS_HUB_SOT_TOPOLOGY', 'nautobot_hybrid'),   // nautobot_hybrid | librenms_only

    // Credential rotation policy (days before warning / critical)
    'credential_rotation_days' => (int) env('OPS_HUB_CRED_ROTATION_DAYS', 90),
    'credential_warn_days' => (int) env('OPS_HUB_CRED_WARN_DAYS', 14),

    // External HTTP probe defaults (for Launchpad live status dots & external health checks)
    'probe_timeout_seconds' => (int) env('OPS_HUB_PROBE_TIMEOUT', 3),
    'probe_verify_ssl' => (bool) env('OPS_HUB_PROBE_VERIFY_SSL', true),
    'probe_allow_private_ips' => (bool) env('OPS_HUB_PROBE_ALLOW_PRIVATE_IPS', true),

    // Scheduled background refresh (runs inside LibreNMS Laravel scheduler)
    'schedule_enabled' => (bool) env('OPS_HUB_SCHEDULE_ENABLED', true),
    'schedule_interval_minutes' => (int) env('OPS_HUB_SCHEDULE_INTERVAL', 5),
    'auto_sync_custom_maps' => (bool) env('OPS_HUB_AUTO_SYNC_CUSTOM_MAPS', false),

    // Custom Map blueprint defaults (theme: light|dark, lacp_mode: physical|logical, template: auto|ot-purdue)
    'custom_map_theme' => (string) env('OPS_HUB_MAP_THEME', 'light'),
    'custom_map_lacp_mode' => (string) env('OPS_HUB_MAP_LACP_MODE', 'physical'),
    'custom_map_template' => (string) env('OPS_HUB_MAP_TEMPLATE', 'auto'),
    'custom_map_fdb_fallback' => (bool) env('OPS_HUB_MAP_FDB_FALLBACK', true),

    // Topology Time Travel retention & optional BlueCat IPAM deep-link base URL
    'topology_snapshot_retention_days' => (int) env('OPS_HUB_TOPOLOGY_RETENTION_DAYS', 30),
    'bluecat_url' => (string) env('OPS_HUB_BLUECAT_URL', ''),

    // Optional external endpoints monitored on the Integration Health Dashboard
    'mcp_gateway_url' => (string) env('OPS_HUB_MCP_GATEWAY_URL', ''),
    'local_llm_url' => (string) env('OPS_HUB_LOCAL_LLM_URL', ''),
    'oxidized_url' => (string) env('OPS_HUB_OXIDIZED_URL', ''),

    // AI Site Summary (event-driven / on-demand, never blocking page render)
    'ai_summary_enabled' => (bool) env('OPS_HUB_AI_SUMMARY_ENABLED', true),
    'ai_summary_cache_minutes' => (int) env('OPS_HUB_AI_SUMMARY_CACHE_MINUTES', 15),

    // Default health score weights (sum = 100)
    'health_weights' => [
        'core_dist_availability' => 35,
        'access_availability' => 20,
        'alerts' => 20,
        'uplink_health' => 10,
        'resource_health' => 5,
        'backup_compliance' => 5,
        'data_freshness' => 5,
    ],

    // Allowed image upload size (bytes) for Launchpad tool logos/pictures (default 2 MB)
    'max_upload_bytes' => (int) env('OPS_HUB_MAX_UPLOAD_BYTES', 2097152),
];

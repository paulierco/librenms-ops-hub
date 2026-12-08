# Architecture — LibreNMS Ops Hub (10,000+ Devices / 600+ Sites)

## Design Principles

1. **Zero Hard Dependencies:** Discovers sibling plugins (`akvorado-flow`, `semaphore`, `nautobot`, `webssh`, `mtr`, `ai`, `graylog`) at runtime via `PluginDiscovery`. Missing or disabled plugins degrade cleanly.
2. **CQRS-Lite Snapshot Engine:** `php artisan ops-hub:refresh` pre-computes 600-site rollups and integration health probes in the background (protected by a distributed `Cache::lock` for multi-web-node HA) into indexed MySQL tables + Redis hot cache. Web requests never fan out synchronously across upstream APIs.
3. **Progressive Async Site Detail:** `/plugin/ops-hub/sites/{id}` renders immediately from local DB/cached KPIs + logical topology SVG, then loads heavy per-domain tabs (`wan`, `traffic`, `compliance`, `changes`, `incidents`, `security`, `contacts`) via isolated AJAX endpoints.
4. **Single Authoritative Source of Truth:** Explicit settings prevent split-brain between overlapping plugin features (e.g., Nautobot Golden Config vs Semaphore Compliance; Nautobot DLM vs Semaphore Firmware Matrix).
5. **Strict LibreNMS RBAC:** Every site listing, search result, device list, and tool card respects `Device::hasAccess($user)` and Spatie admin roles.
6. **Extensibility Contracts:** Any plugin can optionally implement `LibreNMS\Plugins\OpsHub\Contracts\HealthCheckable` (tagged `ops-hub.health-providers`) or `SiteDataProvider` to self-register telemetry.

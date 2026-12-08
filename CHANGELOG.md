# Changelog

## v0.1.1 (2026-12-08)

- **PHP 8.5 compatibility:** Removed deprecated `curl_close()` call in `ExternalHttpProber` (no-op since PHP 8.0, deprecated in PHP 8.5) and added PHP 8.5 to CI matrix.

## v0.1.0 (2026-12-08)

Initial enterprise release of **LibreNMS Ops Hub** (`community/librenms-ops-hub`):

- **NOC Command Center & Visual Tool Launchpad (`/plugin/ops-hub`):**
  - Team-curated external tool cards with uploaded logos/pictures (PNG/JPG/WebP/GIF/SVG with SVG script sanitization), categories, RBAC visibility, optional live HTTP/TLS status dots, and JSON export/import.
  - Per-user personal bookmarks stored in LibreNMS `users_prefs`.
  - Site-contextual URL template expansion (`{{site}}`, `{{site_code}}`, `{{location_id}}`).
  - Universal `Ctrl+K` quick-jump across sites, devices, plugins, and external tools.
- **Unified Site Operations Dashboard (`/plugin/ops-hub/sites` & `/plugin/ops-hub/sites/{id}`):**
  - 600+ site fleet directory with deterministic 0–100 `SiteHealthScorer` and worst-first sorting.
  - Role-and-area logical topology SVG (`WAN / Internet → Core Switches → Functional Zones`).
  - Event-driven/cached AI site summary with deterministic plain-PHP fallback.
  - Progressive async AJAX domain tabs (WAN & BGP, Traffic, Compliance & Docs, Recent Changes, Active Incidents, Firmware & Security, App Experience & Contacts).
- **Integration Health Center (`/plugin/ops-hub/health`):**
  - Zero-hard-dependency discovery & probing of Akvorado, Semaphore, Nautobot, WebSSH, MTR, AI, Graylog, Local LLM, MCP Gateway, Oxidized, LibreNMS Core, and probed Launchpad tools.
  - Credential rotation tracking, scheduled-job heartbeats, `/api/v1/ops-hub/health` JSON API, `/api/v1/ops-hub/metrics` Prometheus endpoint, and `php artisan ops-hub:check-health --nagios`.
- **Enterprise Scale Foundation:**
  - Dual-mode storage (MySQL/MariaDB migrations + Redis cache, with atomic JSON file fallback).
  - Distributed lock-protected `php artisan ops-hub:refresh` scheduled command.
  - Per-integration `CircuitBreaker` and optional `HealthCheckable` / `SiteDataProvider` contracts.

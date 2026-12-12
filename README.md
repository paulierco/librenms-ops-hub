# LibreNMS Ops Hub (`community/librenms-ops-hub`)

Enterprise **NOC Command Center**, **Visual Tool & Bookmarks Launchpad**, **Unified Site Operations Dashboard** (designed for **600+ sites / 10,000+ devices**), and **Integration Health Center** for LibreNMS 25.x / 26.x.

Zero hard dependencies on other plugins, zero modifications to LibreNMS core, zero external CDN dependencies (air-gap friendly), and automatic dark/light LibreNMS theming.

---

## What It Brings Into One Place

### 1. NOC Command Center & Visual Tool Launchpad (`/plugin/ops-hub`)
- **Replace Browser Bookmarks:** Add external tools (FortiManager, ServiceNow, Grafana, vCenter, Proxmox, ISP Portals, Jira, Confluence, Aruba Central, etc.) as visual cards with **uploaded pictures/logos** (PNG/JPG/WebP/GIF/SVG) or icons + accent colors.
- **Live Status Dots:** Optional background HTTP/HTTPS + TLS certificate expiry probing right on each Launchpad card.
- **Team-Curated + Personal Bookmarks:** Admins manage shared team tools with LibreNMS role-based visibility (`All users` vs `Admins only`), while every engineer can save personal bookmarks synced to their LibreNMS account (`users_prefs`).
- **Site-Contextual Deep Links:** Define URL templates (`https://tool.corp/site/{{site}}`, `{{site_code}}`, `{{location_id}}`) so external tools automatically appear pre-filtered on each Site's dashboard.
- **Universal Quick-Jump (`Ctrl+K`):** Instant search across **600+ sites**, **10,000+ devices**, **installed LibreNMS plugins**, and **external tools**.
- **LibreNMS Ecosystem Strip:** Auto-discovers installed sibling plugins (`librenms-akvorado`, `librenms-semaphore`, `librenms-nautobot`, `librenms-webssh`, `librenms-mtr`, `librenms-ai`, `librenms-graylog`).

### 2. Unified Site Operations Dashboard (`/plugin/ops-hub/sites` & `/plugin/ops-hub/sites/{id}`)
- **600-Site Fleet Directory:** Instant searchable/filterable table sorted worst-first by deterministic **0–100 Site Health Score**.
- **Site Overview:** Hero KPI strip (Network devices, Active alerts, WAN circuits, Documentation %, Golden Config Compliance %, Recent changes 24h) + **Logical Role & Area Topology SVG** (`WAN / Internet → Core Switches → Office / Production / Warehouse`) + **AI Site Summary**.
- **Progressive Async Site 360° Tabs:** WAN & BGP, Traffic Utilization, Compliance & Docs, Recent Changes, Active Incidents, Firmware & Security, Application Experience & Local Contacts — backed by RBAC-scoped shared caching, single-flight stampede locking (`Cache::lock`), stale-while-revalidate fallback, and bounded browser concurrency (`max 2` concurrent section requests with in-flight deduplication) so 25+ simultaneous engineers never overload PHP-FPM or upstream APIs.
- **Auto-Synced LibreNMS Custom Maps & FDB/ARP Fallback:** Generates clean Light/Dark NOC blueprint Custom Maps with regional menu groups, nested Global → Region → Site hierarchy, and confidence-scored FDB/ARP fallback linking for non-LLDP devices (with explicit ambiguity withholding, freshness weighting, and historical sighting preservation).

### 3. Planning, Governance & Operational Reports (`/plugin/ops-hub/readiness`, `/change-calendar`, `/workload`)
- **Monthly Site Readiness & Resilience Report:** Generates a monthly 8-category operational scorecard (0–100) per site (**Availability**, **Redundancy**, **Capacity**, **Configuration compliance**, **Documentation**, **Backup coverage**, **Monitoring coverage**, **Lifecycle**) with transparent telemetry availability, CSV export, and printable PDF reports.
- **Global Change Calendar:** Aggregates **Semaphore deployments**, **ServiceNow changes**, **Nautobot maintenance**, **LibreNMS maintenance schedules**, **Planned site shutdowns**, and **Firmware campaigns** into one view, automatically flagging overlapping windows affecting common devices, sites, or shared infrastructure tags.
- **Network Engineering Workload Dashboard:** Team-level operational measurements for process improvement and capacity planning (**Open incidents**, **Unassigned incidents**, **Median acknowledgement time**, **Median investigation time**, **Repeated incidents**, **Sites with recurring issues**, **Automation success**, **Documentation backlog**, and **Unresolved monitoring gaps**).

### 4. Integration Health Center (`/plugin/ops-hub/health`)
- Centralized status of all 7 LibreNMS plugins, **Local LLM**, **MCP Gateway**, **Oxidized**, **LibreNMS Core DB/Pollers**, and probed Launchpad tools.
- Tracks **probe latency**, **errors**, **TLS certificate expiry**, **plugin versions**, **credential rotation countdown**, and **scheduled-job heartbeats**.
- Built-in automation & monitoring exports:
  - Authenticated JSON API: `GET /api/v1/ops-hub/health`
  - Prometheus metrics: `GET /api/v1/ops-hub/metrics`
  - Nagios/Icinga CLI: `php artisan ops-hub:check-health --nagios`

---

## Quick Installation

> For the complete step-by-step Linux installation guide (including SELinux, HA/Redis tuning, cron/systemd, and troubleshooting), see **[docs/INSTALL.md](docs/INSTALL.md)**.

Run **as the `librenms` user** (never `root` / `sudo`) from `/opt/librenms`:

```bash
cd /opt/librenms

# 1. Register the GitHub VCS repository globally for Composer
composer config --global repositories.librenms-ops-hub '{"type":"vcs","url":"https://github.com/paulierco/librenms-ops-hub.git","no-api":true}'

# 2. Install the plugin via LibreNMS
./lnms plugin:add community/librenms-ops-hub 0.25.2

# 3. Enable the plugin
./lnms plugin:enable ops-hub

# 4. (Recommended for 600+ sites / HA clusters) Create MySQL snapshot & tool tables
php artisan migrate --force

# 5. Clear Laravel caches
php artisan config:clear && php artisan view:clear && php artisan route:clear

# 6. Run initial snapshot & integration health refresh
php artisan ops-hub:refresh
```

Then open LibreNMS and go to **Overview → Plugins → Ops Hub — Command Center** (or visit `/plugin/ops-hub`).

---

## Upgrading

```bash
cd /opt/librenms
./lnms plugin:add community/librenms-ops-hub <new-version>
php artisan migrate --force
php artisan config:clear && php artisan view:clear && php artisan route:clear
```

---

## Configuration

All settings can be configured directly in the web UI at **Ops Hub → Settings & Tools** (`/plugin/ops-hub/settings`) or via `/opt/librenms/.env`:

| Variable | Default | Purpose |
| --- | --- | --- |
| `OPS_HUB_STORAGE_DRIVER` | `auto` | `auto` (MySQL when migrated, else file), `database`, or `file` |
| `OPS_HUB_SITE_SNAPSHOT_TTL` | `600` | Cache TTL (seconds) for site snapshots |
| `OPS_HUB_HEALTH_SNAPSHOT_TTL` | `360` | Cache TTL (seconds) for integration health |
| `OPS_HUB_MAP_THEME` | `light` | Custom Map blueprint theme (`light` or `dark`) |
| `OPS_HUB_MAP_LACP_MODE` | `physical` | Custom Map LACP rendering (`physical` parallel cables or `logical` LAG) |
| `OPS_HUB_MAP_TEMPLATE` | `auto` | Custom Map tier template (`auto` or `ot-purdue`) |
| `OPS_HUB_MAP_FDB_FALLBACK` | `true` | Enable confidence-scored Switch MAC (FDB) & ARP fallback for non-LLDP devices |
| `OPS_HUB_TOPOLOGY_RETENTION_DAYS` | `30` | Retention window (days) for Topology Time Travel snapshots |
| `OPS_HUB_BLUECAT_URL` | Empty | Optional BlueCat IPAM URL for Universal Endpoint Investigation deep links |
| `OPS_HUB_SCHEDULE_ENABLED` | `true` | Auto-refresh snapshots inside LibreNMS Laravel scheduler |
| `OPS_HUB_SCHEDULE_INTERVAL` | `5` | Background refresh interval in minutes (`1`–`60`) |
| `OPS_HUB_SOT_COMPLIANCE` | `nautobot` | Authoritative compliance source (`nautobot`, `semaphore`, `oxidized`) |
| `OPS_HUB_SOT_FIRMWARE` | `nautobot` | Authoritative firmware lifecycle source (`nautobot`, `semaphore`) |
| `OPS_HUB_CRED_ROTATION_DAYS` | `90` | Credential rotation policy window (days) |
| `OPS_HUB_PROBE_TIMEOUT` | `3` | HTTP/TLS probe timeout in seconds (`1`–`15`) |
| `OPS_HUB_PROBE_VERIFY_SSL` | `true` | Verify TLS certificates when probing internal tools |
| `OPS_HUB_LOCAL_LLM_URL` | Empty | Optional override URL for Local LLM health probe |
| `OPS_HUB_MCP_GATEWAY_URL` | Empty | Optional override URL for MCP Gateway health probe |
| `OPS_HUB_OXIDIZED_URL` | Empty | Optional Oxidized API URL (`http://127.0.0.1:8888/nodes.json`) |

---

## License

MIT

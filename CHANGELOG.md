# Changelog

## v0.25.2 (2026-12-12)

- **Fix Blade Compilation Parse Error in Site 360° (`resources/views/sites/show.blade.php`):**
  - Fixed missing space before `@endif` (`snapshots@endif` → `snapshots @endif`) on line 188, which caused Laravel's Blade compiler to leave an unclosed `if(...):` block (`unexpected end of file, expecting "elseif" or "else" or "endif"`).
  - Verified all 17 Blade templates compile and pass `php -l` via Laravel's `BladeCompiler`, and added a permanent glued-directive guard to `CrossServiceMethodIntegrityTest`.

## v0.25.1 (2026-12-12)

- **Fix Undefined Cross-Service Method Calls & Add Permanent Static Integrity Guard:**
  - Fixed `SiteAggregatorService::getAllSites()` → `SiteAggregatorService::listSites()` in `SiteReadinessReportService` and `EngineeringWorkloadService` (resolving HTTP 500 on `/plugin/ops-hub/readiness` and fixing site gap aggregation in `/plugin/ops-hub/workload`).
  - Implemented `OxidizedBackupService::loadIndex()` (hostname-keyed freshness index used by `ConfigComplianceService`, `ChangeIntelligenceService`, and `SiteReadinessReportService`).
  - Added `SiteTopologyBuilder::classifyRole()` delegating to `SiteLldpTopologyService::classifyRole()` (used by `RedundancyResilienceService`).
  - Added `CrossServiceMethodIntegrityTest` to PHPUnit so every static, property, local-instance, and Blade cross-service method call across `src/` and `resources/views/` is verified automatically before every release.

## v0.25.0 (2026-12-12)

- **Monthly Site Readiness & Resilience Report (`SiteReadinessReportService`, `GovernanceController::readiness`, `governance/readiness.blade.php`):**
  - Generates a monthly operational report for every authorized site scoring all 8 governance categories (**Availability**, **Redundancy**, **Capacity**, **Configuration compliance**, **Documentation**, **Backup coverage**, **Monitoring coverage**, **Lifecycle**) from 0–100 with weighted grades (`A`–`F`), fleet averages, weakest-category callout, expandable per-site remediation priorities, RFC 4180 formula-safe CSV export, and printable PDF export.
  - Explicitly tracks `telemetry_available` per category so unconfigured integrations (e.g. Oxidized or Nautobot Golden Config) stay `N/A` rather than distorting scores.
- **Global Change Calendar (`GlobalChangeCalendarService`, `ops_hub_change_calendar` migration, `GovernanceController::calendar`, `governance/calendar.blade.php`):**
  - Aggregates planned and active changes from all 6 sources (**Semaphore deployments**, **ServiceNow changes**, **Nautobot maintenance**, **LibreNMS maintenance schedules**, **Planned site shutdowns**, and **Firmware campaigns**) with RBAC scoping, 6-source filters, and an authorized scheduling form (DB table with JSON file fallback).
  - Automatically detects and highlights **overlapping changes affecting common infrastructure** (shared device IDs, same site, shared infrastructure tags, or regional/global maintenance overlaps) with exact overlap duration and severity (`critical` vs `warning`).
- **Network Engineering Workload Dashboard (`EngineeringWorkloadService`, `GovernanceController::workload`, `governance/workload.blade.php`):**
  - Provides team-level operational measurements designed for process improvement and capacity planning across all 9 metrics: **Open incidents**, **Unassigned incidents**, **Median acknowledgement time**, **Median investigation time**, **Repeated incidents**, **Sites with recurring issues**, **Automation success** (Semaphore), **Documentation backlog**, and **Unresolved monitoring gaps**, paired with automated process-improvement recommendations.
- **Navigation & Integration:** Added a single clean **Planning & Reports** tab to the Ops Hub top bar, quick cards in the **Engineering Workspace**, and direct site-scoped **Readiness Report** and **Changes** shortcuts in the Site 360° header.

## v0.24.0 (2026-12-12)

- **Topology Evidence Layers (`TopologyEvidenceLayerService`, `SiteController`, `sites/show.blade.php`):**
  - Added 8 selectable, combinable topology layers (**Physical**, **Discovered**, **Inferred**, **Logical**, **Operational**, **Resilience**, **Incident**, **Change**) with a consistent visual language: solid line (confirmed discovery), dashed line (inferred FDB/ARP), dotted line (documented without live discovery), red (confirmed operational problem), orange (degraded / Tarjan SPOF cut-edge bridge), grey (unknown), and blue (selected path / recent change).
- **Topology Time Travel (`TopologyTimeTravelService`, `ops_hub_topology_snapshots` migration, `PruneAndRollupHistoryCommand`, `sites/show.blade.php`):**
  - Captures deduplicated periodic and event-tagged site topology snapshots (MySQL with automatic JSON file fallback and configurable `topology_snapshot_retention_days`, default 30d).
  - Supports instant preset comparisons (**Current topology**, **Before an incident**, **During an incident**, **After remediation**, **Before a planned change**) plus any historical snapshot, highlighting disappeared connections, new connections, changed neighbors, LAG membership changes, newly unreachable devices, and moved endpoint attachments.
- **Failure Impact Simulation (`FailureImpactSimulatorService`, `SiteController::simulateFailure`, `sites/show.blade.php`):**
  - Allows engineers (and Semaphore deployment planning) to simulate failing any device, uplink, or LAG member and preview isolated switches, reduced LAG capacity (`%`), and potentially affected endpoints from switch FDB MAC counts.
  - Reports explicit topology completeness (`%`), confirmed vs inferred link ratios, ambiguous device caveats, and Semaphore maintenance-window precheck guidance.
- **Universal 9-Source Endpoint Investigation (`UniversalEndpointInvestigationService`, `OperationsController::investigateEndpointApi`, `sites/show.blade.php`):**
  - Accepts **IPv4/IPv6**, **MAC**, **Hostname**, **Username** (RBAC-authorized), **Device inventory / serial ID**, or **Interface description** (`ifAlias`/`ifDescr`) and returns a unified 9-source dossier: Connected switch & port (**LibreNMS FDB**), Authentication (**NAC**), Assigned VLAN (**LibreNMS**), Address assignment (**BlueCat integration**), Traffic profile (**Akvorado**), Physical location (**Nautobot**), Port history (**LibreNMS / Graylog**), Connectivity evidence (**MTR**), and **AI Investigation Summary**.

## v0.23.0 (2026-12-12)

- **Site Operational Cockpit (`SiteAggregatorService::buildSiteCockpit`, `SiteController`, `IncidentHandoverService::getMaintenanceWindowsForSite`, `sites/show.blade.php`):**
  - Reorganized every location's first screen around the three operational questions — **(1) Is the site operational?**, **(2) What is currently wrong?**, and **(3) Where to investigate?** — surfacing all 12 core signals above the fold: Operational status, Active incidents, Critical alerts, Network topology, Uplink utilization (`wan_max_util_pct`), Redundancy condition, Monitoring freshness, Authentication/NAC issues, Recent configuration changes (24h), Planned maintenance (`alert_schedule` + `alert_schedulables`), Local IT contact (`sysContact` / Nautobot), and Current investigation (latest AI analysis or assigned incident).
  - Wired every cockpit indicator to one-click event-delegated drill-down tabs (Devices, LAN Health, Redundancy, Endpoints, Path Explorer, Investigation, WAN & BGP, Traffic, Incidents, Changes, Compliance, Firmware & Security, Apps & Contacts), while tucking the health score breakdown & 24h trend inside a clean collapsible disclosure so Network Topology stays immediately visible.
- **Global NOC Operations Dashboard — 3 Primary Views (`SiteAggregatorService::buildNocDashboardModel`, `HubController`, `AiInvestigationBridgeService::listRecent`, `hub/index.blade.php`):**
  - Separated Command Center (`/plugin/ops-hub`) into three focused views (`?view=noc|engineering|tools`, instant tab switch with URL sync):
    - **NOC Operations (default):** Prioritizes active operational problems with a 5-KPI strip (`Critical sites`, `Degraded sites`, `Active incidents`, `Monitoring gaps`, `Healthy sites`) and 2-column layout — Main area (`Active correlated incidents`, `Most affected locations`, `Infrastructure problems`, `Assigned investigations`) and Secondary area (`Regional health`, `Recent changes`, `Integration health`, `Shift handover`).
    - **Engineering Workspace:** Dedicated view for active/recent investigations, recent configuration & network changes, shift handover notes, and quick launchers to Endpoint Finder, LAN Path Explorer, Redundancy & Config Compliance.
    - **Tools:** Dedicated Visual Application Launchpad (custom tool cards with logos & live status dots, search filter, personal bookmarks) and LibreNMS Ecosystem plugin cards.

## v0.22.0 (2026-12-12)

- **Confidence-Scored FDB/ARP Topology Inference — No Arbitrary `port_id` Tie-Breakers, Explicit Freshness & 3-State Port Status (`SiteLldpTopologyService`, `sites/show.blade.php`):**
  - **Ambiguity Detection Instead of Arbitrary Tie-Breaking (`analyzeFdbArpFallback`):** Removed the legacy `$cand['port_id'] < $prev['port_id']` tie-breaker. Competing switch ports with equal or near-tied scores (`Δ < 5`, matching MAC count and freshness tier within the same polling cycle) are no longer turned into guessed physical cables; instead they are withheld from drawn edges and returned in `ambiguous_attachments` (with `best`, `second_best`, `score_delta`, `freshness`, `confidence`, and `selection_reason`) and displayed in a dedicated warning table under Site 360° → Discovered LLDP/CDP.
  - **Age-Based Freshness Weighting & Historical Preservation (`classifyObservationFreshness`):** FDB/ARP observation age now actively drives confidence (`current` `<= 1.25×` poll interval `+15`, `reduced` `<= 3×` poll `0`, `stale` `<= 60m` `-25`, `expired` `> 60m` excluded from active topology and preserved in `historical_fdb_observations` for incident troubleshooting; schemas lacking `updated_at` remain `unknown` with `0` adjustment).
  - **Explicit 3-State Port Status (`classifyPortOperState`):** Stopped defaulting missing/null `ifOperStatus` to `'up'`. Port state is explicitly scored as `'up'` (`+20`), `'down'` (`-30`), or `'unknown'` (`0`), and direct physical ARP fallback now requires confirmed `'up'` status.
  - **Zero Pill-vs-Node Overlap on Multi-Tier Skip Links:** Skip-edge midpoint pills now slide cleanly along their quadratic Bezier curve to avoid overlapping intermediate switch cards.
- **Enterprise Scalability for Async Site 360° Domain Loading (`SiteAggregatorService`, `SiteController`, `sites/show.blade.php`):**
  - **RBAC-Scoped Shared Section Cache & Stampede Protection (`buildSectionCacheKeys`, `resolveCachedSection`):** Site 360° async sections (`wan`, `traffic`, `compliance`, `changes`, `incidents`, `security`, `contacts`) now share short-TTL snapshots (`45s`–`90s` fresh, `300s` stale-while-revalidate) keyed by `(location_id, section, sha1(sorted_authorized_device_ids))` — preserving strict per-device RBAC isolation while preventing 25+ concurrent engineers from stampeding MySQL / Oxidized / Nautobot / Graylog. Single-flight `Cache::lock` deduplication immediately serves stale snapshots to contending workers without stalling PHP-FPM, with `X-OpsHub-Cache` / `X-OpsHub-Freshness` headers and `?refresh=1` force-refresh support.
  - **Bounded Browser Concurrency & Freshness Indicator:** Site 360° caps concurrent async tab fetches to `max 2`, deduplicates overlapping in-flight requests per section, and displays a compact cache freshness bar (`Live` / `Shared cache` / `Stale snapshot`) with an on-demand `Refresh` button.
- **Automated Release Consistency Verification & Docs Sync (`scripts/verify-release.php`, `.github/workflows/release-check.yml`, `README.md`, `docs/INSTALL.md`):**
  - Synced `README.md` and `docs/INSTALL.md` install versions (`0.22.0`) and current configuration defaults (`600`/`360` TTLs, Custom Map theme/LACP/template/FDB fallback options).
  - Added automated `verify-release.php` + `release-check.yml` workflow verifying `OpsHubServiceProvider::VERSION`, `composer.json` metadata, `CHANGELOG.md`, `README.md`, `docs/INSTALL.md`, git tags, and Laravel cache-clear instructions on every push, PR, and release tag.

## v0.21.0 (2026-12-12)

- **Integration Dependency Impact Visualization & 4-Monitor NOC Wallboard Mode (`IntegrationHealthService`, `HubController`, `HealthController`, `hub/wallboard.blade.php`, `health/index.blade.php`):**
  - Added integration dependency impact graph visualization on the Integration Health Center.
  - Added full-screen 4-monitor NOC Wallboard mode with reload-free polling.

## v0.20.0 (2026-12-10)

- **Automatic Switch MAC Table (FDB) & ARP Fallback Linking for Non-LLDP Devices (`SiteLldpTopologyService`, `SyncCustomMapsCommand`, `SiteController`, `SettingsStore`, `sites/show.blade.php`):**
  - **Zero-LLDP Device Attachment (`queryFdbArpFallbackLinks`, `inferFdbArpFallbackLinks`):** Monitored devices without LLDP/CDP (e.g. macOS/Linux servers, printers, UPSes, industrial PLCs, firewalls, or APs with LLDP disabled) are now automatically matched to their real physical switch/router port instead of sitting isolated in `STANDALONE / UNLINKED`:
    1. Harvests valid unicast NIC MACs from `ports.ifPhysAddress` (filtering out loopbacks, bridges, VRRP/HSRP/GLBP, and multicast MACs).
    2. Resolves management and interface IPs via `ipv4_mac` ARP (strictly site-scoped first to isolate overlapping RFC1918 subnets across plants).
    3. Ranks matching switch ports in `ports_fdb` (index-friendly MAC variant lookup) — **strictly excluding known LLDP/CDP inter-switch trunk ports, LAG uplink siblings, and virtual/SVI/bridge interfaces**, preferring `mac_count = 1` edge access ports (`FDB` / `ARP+FDB`).
    4. Priority-2 direct physical router/firewall `ARP` fallback (strictly non-SVI physical ports with `<= 4` ARP entries) for routers/firewalls without FDB tables.
  - **Clear Visual Distinction:** Inferred links bind natively to the switch's real `port_id` in LibreNMS Custom Maps (preserving live bandwidth % and link-down red alerts), display `1G · FDB` / `1G · ARP` labels, render with subtle dashed lines (`stroke-dasharray="4,3"`) on Site 360° inline SVGs, and show `FDB` / `ARP+FDB` / `ARP` badges in the `Discovered Links & Ports` table.
  - **Configurable Toggle:** Enabled by default (`custom_map_fdb_fallback = true` in **Ops Hub → Settings → Advanced settings**, env `OPS_HUB_MAP_FDB_FALLBACK`), with `--no-fdb-fallback` CLI opt-out on `ops-hub:sync-custom-maps`.

## v0.19.3 (2026-12-10)

- **Fix Site 360° "Firmware & Security" Tab `Server Error` on LibreNMS 2026+ (`SiteAggregatorService`, `ConfigComplianceService`, `sites/show.blade.php`):**
  - LibreNMS 2026 migrated SNMP credentials out of `devices.snmpver` into `device_polling_methods` + encrypted `secrets` (`App\Models\Secret`) and dropped the legacy `devices.snmpver` column, causing `Unknown column 'snmpver'` HTTP 500 errors on the Site 360° **Firmware & Security** tab (and failing SNMP compliance queries in `ConfigComplianceService`).
  - Added cached schema check `SiteAggregatorService::hasDevicesSnmpVerColumn()` and dual-schema `SiteAggregatorService::resolveSnmpVersions()` that reads SNMP versions (`v1`/`v2c`/`v3`, never exposing secrets) from `device_polling_methods` + `App\Models\Secret` on modern LibreNMS and falls back seamlessly to `devices.snmpver` on older installations.
  - Updated `sites/show.blade.php` to display a clear notice when SNMP version telemetry is unavailable instead of falsely reporting SNMPv3-only, and added defensive `try/catch` guards across all Site 360° async section loaders.

## v0.19.2 (2026-12-10)

- **Large-Site Ghost Node Cleanup, Zombie Duplicate Edge Fix & Dense Parallel Bus Separation (`SiteLldpTopologyService`, `CustomMapBlueprintKit`):**
  - **Automatic Ghost Node Pruning (`planCustomMapDiff`, `syncLibreNmsCustomMap`):** Auto-managed unmonitored leaf nodes (`device_id === null`, e.g. legacy CDP-flooded endpoints suppressed since `v0.18.4`) are now cleanly removed instead of lingering for 7 days as orange-bordered `Missing` boxes floating over the diagram; explicit `--reset-layout` / **Re-Layout Map** also prunes stale missing managed nodes and any attached edges while **100% preserving manually created user nodes and manual edges**.
  - **Single-Port Fan-Out Deduplication & Zero Zombie Edges:** Multiple LLDP/CDP sightings sharing a single local `port_id` on the same device pair (e.g. a VM firewall `port1` seeing two switch-stack ports `1/1/24` & `2/1/24`, or a router trunk carrying both `vlan` + `vxlan`) now condense into 1 clean link (`port1` ↔ `1/1/24,2/1/24`) with unique signatures. `syncLibreNmsCustomMap()` now matches existing DB edges via per-signature FIFO pools and passes exact `$activeManagedEdgeIds` into `planCustomMapDiff()`, eliminating leftover duplicate-signature zombie wires shooting outside the canvas.
  - **Zero-Overlap Parallel Diagonal Buses & Outer Gutter Labels:** Freed the lower band of mixed-gap tiers (`$botBase = $y2Edge - 72`) so 2-member parallel diagonal LACP cables (`core -> switch`) always render on distinct staggered horizontal buses (`+19px` label separation), and added collision avoidance between adjacent outer-gutter skip-link midpoint labels (`>= 34px` vertical separation).
  - **Cleaner Large-Site Server Trunks & Tier Labels:** Mixed-speed condensed server bundles (e.g. 2× 10G + 2× 2.5G) display aggregate capacity (`4x (25G)`) instead of averaged speed (`4x 6.3G`), long predictable Linux NIC lists compact cleanly (`enp2s0f0np0 +3`), and cascaded access tiers distinguish `03 ACCESS & SWITCHING` → `04 EDGE / CASCADE SWITCHES` (with dark emerald palette support).

## v0.19.1 (2026-12-10)

- **Topology Layout Polish, Live `showpct` Clearance, Brighter Dark-Mode Port Tags & Clean PDF Page Breaks (`SiteLldpTopologyService`, `sites/show.blade.php`, `sites/topology_fullscreen.blade.php`):**
  - **Unified `WIRELESS ACCESS` Band (`assignTopologicalTiers`):** Consolidates all Wireless APs below switches/routers into strictly ONE unified `WIRELESS ACCESS` swimlane — even when a bridged AP hears LLDP from both an upstream router and a downstream switch on the same interface (eliminating split `02 WIRELESS ACCESS` / `04 WIRELESS ACCESS` bands sandwiching switches).
  - **Zero Collisions With LibreNMS Live `showpct` `%` Labels:** Expands adjacent-tier & skip-link vertical clearance below `circularImage` hostnames (`$topClear = $y1Edge + 84`, `$y1Clear = $s['y'] + $s['h'] + 86`, `$rowGapY = 235`), increases non-Tier-0 swimlane top padding (`56px`) and sorts leftmost skip-link entries into slot 0 so `%` labels never graze swimlane titles, and registers every LibreNMS `showpct` segment midpoint as a fixed obstacle box inside `resolvePortLabelCollisions()` so port tags never touch live traffic percentages.
  - **Crisper Dark-Mode Port Tags:** Brightens Dark NOC Custom Map port-tag text from `#94a3b8` to `#cbd5e1` (also updated automatically on existing port-tag nodes during sync) and Site 360° dark inline SVG port tags to `#e2e8f0`.
  - **Clean PDF Table Pagination:** Forces `Discovered Links & Ports` to start cleanly at the top of Page 2 (`page-break-before: always; break-before: page;` with `tr { break-inside: avoid; }`) in Site 360° and Fullscreen PDF exports instead of orphaning 1–2 rows at the bottom of Page 1.

## v0.19.0 (2026-12-09)

- **Nautobot Header Subtitles, Light & Dark NOC Themes, Regional Folders & Nested 600-Site Hierarchy Maps (`CustomMapBlueprintKit`, `SiteLldpTopologyService`, `SyncCustomMapsCommand`, `SiteController`, `SettingsStore`):**
  - **Real Nautobot Metadata Subtitles (`formatSiteSubtitle`):** Custom Map blueprint banners, Site 360° inline SVGs, and the Fullscreen Topology Viewer now automatically populate real `Region · Country · Site Type · Zone Infrastructure` subtitles from `NautobotSiteMetadataService` (with clean fallback when metadata is unassigned).
  - **Light & Dark NOC Blueprint Themes (`--theme=light|dark` & `Settings -> Advanced -> Map Theme`):** Full dark-canvas NOC blueprint mode (`#0b1220` canvas, `#0f172a` frame, `#162a47` header, remapped dark swimlanes, slate `#1e293b` node medallions with crisp `#f1f5f9` labels, light edge/port tags, and theme-aware PNG/PDF auto-crop export) alongside the clean Light engineering theme.
  - **Regional Menu Group Organization (`resolveMenuGroupForSite`):** Automatically organizes synced Custom Maps into sorted regional LibreNMS menu folders (`01 - EMEA`, `02 - Americas`, `03 - APAC`, `04 - LATAM`, `05 - MEA`, or `Ops Hub · <Region>`) so 600+ site deployments never flood a single flat menu.
  - **Nested Global → Region → Site Linked Navigation Maps (`--build-hierarchy`):** Optional CLI flag generates a **Global LAN Overview** (`00 - Global Overview`) and per-region **Site Directory** maps grouped by country using native LibreNMS `linked_custom_map_id` and the `Site / Building` circular medallion icon — enabling one-click drill-down and automatic red status rollup when any child device goes offline.
  - **Side-by-Side IT / OT Zone Columns & OT Purdue Model Template (`--template=auto|ot-purdue`):** Mixed IT + OT switch tiers automatically split into side-by-side **`OFFICE / IT LAN`** (left) and **`OT / INDUSTRIAL NETWORK`** (right) columns; explicit `ot-purdue` mode renders dedicated Purdue Model layers (`IT NETWORK` → `INDUSTRIAL DMZ` → `OT CORE / DISTRIBUTION` → `OT / PRODUCTION NETWORK` + `OT SECURITY TOPOLOGY` header).
  - **Logical vs Physical LACP Representation (`--lacp-mode=physical|logical`):** Preserves per-fiber parallel physical cables by default (`physical`) and adds optional `logical` mode that condenses LACP bundles into 1 clean `Po1 · 20G · 34%` edge bound directly to the parent Port-channel/LAG `port_id` from `ports_stack` (with orange `1/2 UP` degraded and red `DOWN` indicators).
  - **Firewall HA Auto-Detection (`firewall_ha`):** Automatically assigns the dual-chassis `Firewall HA` medallion icon to HA firewall clusters (`-ha`, `cluster`, `FortiGate ... HA`, etc.).

## v0.18.5 (2026-12-09)

- **Modern Circular Vector Icon Kit (NetBox Topology Views / Affinity Blue Aesthetic) (`CustomMapBlueprintKit`, `SiteLldpTopologyService`, `sites/show.blade.php`):**
  - Redesigned all **15 standardized MIT-licensed `64×64` vector SVG icons** (`Firewall`, `Firewall HA`, `Router`, `Core Switch`, `Distribution Switch`, `Access Switch`, `Industrial Switch`, `Switch Stack`, `Access Point`, `Server`, `Storage / NAS`, `Printer`, `UPS / Power`, `Site / Building`, `Cloud / External`) with crisp modern geometric line-art glyphs (`#1685fc` duotone) and transparent backgrounds — eliminating chunky dark rectangles and clunky `"WAN"` cloud text.
  - Switched LibreNMS Custom Map synced nodes to native **`circularImage`** (`size = 24`, `border_width = 2`, white `#ffffff` disc + subtle role-tinted sky-blue circular ring when UP) so LibreNMS natively renders **DOWN** devices in an unmistakable red circular medallion (`#ffdddd` fill / `#ff5555` crimson ring) and **WARNING/rebooted** devices in amber (`#ffeecc` / `#ff6644`) with zero square box artifacts.
  - Updated Site 360° inline SVG topology cards (`sites/show.blade.php`) to display the exact same `64×64` circular medallion icons.

## v0.18.4 (2026-12-09)

- **Zero-Overlap Dense Topology Layout Engine, L2 CDP Flood Filtering & Down-Device Visual Highlight (`SiteLldpTopologyService`, `CustomMapBlueprintKit`):**
  - **L2 Broadcast-Domain CDP Flood Filtering (`detectFloodedMultiNeighborLinks`):** Detects single physical interfaces receiving ≥ 3 transitive neighbors via CDP/LLDP flooded through non-CDP switches (e.g. one router/AP `Gi0/0/2` hearing 15–20 APs across a VLAN) and suppresses the fake transitive spaghetti cables from the diagram (preserving all rows in `Discovered LLDP/CDP Adjacencies` and keeping 1 clean infrastructure anchor link when a device has no direct LLDP port).
  - **Virtual Interface Deduplication & Smart Host Trunking:** Strips MikroTik `bridge-xxx/` wrapper prefixes (`bridge-vxlan-1000/ether2` → `ether2`), drops redundant `vrrp`/`vxlan`/`vlan` virtual duplicates when real physical links exist on the same pair, and condenses multi-NIC healthy servers (`4x` NICs) into 1 clean trunk while keeping infrastructure LACP trunks expanded as parallel physical cables.
  - **Unified Bottom `WIRELESS ACCESS` Swimlane & Cisco AP Patterns:** Consolidates pure leaf Wireless APs into one unified bottom `WIRELESS ACCESS` swimlane (never split across tiers) and adds Cisco Aironet/Catalyst AP patterns (`AIR-CAP`, `AIR-LAP`, `AIR-SAP`, `C91xx`).
  - **Non-Overlapping Orthogonal Routing (`minHorizBusDy >= 24px`) & Header Clearance:** Dynamically reserves Row-0 peer U-bridge headroom strictly below the dark navy header (`y >= 112`), grows busy row gaps dynamically (`28–30px` per bus lane), allocates separate non-overlapping horizontal bands for skip-link exits/entries vs adjacent diagonal buses, indents swimlanes inside outer skip gutters so zero vertical or horizontal wires cross swimlane titles, and staggers outer-gutter midpoint pills vertically by `34px`.
  - **Global 2D Port-Label Collision Resolver (`resolvePortLabelCollisions`):** Checks every near-device port tag against all device icon/hostname boxes, swimlane titles, midpoint speed/DOWN pills, and previously placed port tags — eliminating overlapping text labels even on dense 20+ device topologies.
  - **Down-Device Red Alert Cards & Neutral LEDs (P0):** Enables `options.nodes.shapeProperties.useBorderWithImage = true` with clean hairline white/slate UP cards (`#ffffff`/`#e2e8f0`) so LibreNMS automatically highlights DOWN devices in red (`#ffdddd`/`#ff5555`) and rebooted/WARNING devices in amber (`#ffeecc`/`#ff6644`), and replaces static green SVG LEDs with neutral slate (`#cbd5e1`).

## v0.18.3 (2026-12-09)

- **Fix External / Cross-Site Access Points & Switches Showing as WAN Clouds (`SiteLldpTopologyService`):**
  - `querySiteLinks()` now selects `rd.type`, `rd.os`, and `rd.hardware` for monitored LLDP neighbors located in another/unassigned LibreNMS location instead of hardcoding `type = 'upstream'`.
  - `classifyRole()` now inspects real equipment metadata (`type`, `os`, `hardware`, `remote_platform`, and hostname — including OmniAccess Stellar / OAW, UniFi / Ubiquiti, Cisco AIR-AP / C91xx, Aruba AP, Meraki MR, Ruckus, Omada EAP, Plume, and core/access switches) **before** falling back to `'external'` WAN cloud — so cross-site or unmonitored APs render with the **Wi-Fi Access Point** icon and cross-site switches render with **Switch** icons instead of grey `WAN` clouds.
  - `assignTopologicalTiers()` no longer hoists cross-site Wireless APs, Servers, or Printers into Tier 0 `01 WAN & SECURITY` — APs now flow naturally into the bottom `WIRELESS ACCESS` swimlane while genuine upstream Firewalls, Routers, Core switches, and WAN/ISP peers stay at the top.

## v0.18.2 (2026-12-09)

- **Red Failed LACP Cables That Persist Across LLDP Discovery (`SiteLldpTopologyService`, `CustomMapBlueprintKit`, `sites/show.blade.php`):**
  - **Automatic Down LACP Sibling Detection (`ports_stack`):** When one fiber in a 2–4 member LACP/LAG trunk goes down and LibreNMS LLDP discovery removes that dead neighbor from `links`, Ops Hub now cross-checks `ports_stack` (schema-guarded for both modern `high_ifIndex`/`low_ifIndex` and legacy `port_id_high`/`port_id_low` columns) and synthesizes the missing operationally-DOWN (admin-UP) sibling bound to its real LibreNMS `port_id` — pairing both switches 1-to-1 so zero duplicate cables are created and MC-LAG splits are guarded.
  - **Non-Destructive Down-Edge Preservation (`planCustomMapDiff` + `syncLibreNmsCustomMap`):** Managed Custom Map edges whose bound port is confirmed operationally DOWN (`ifAdminStatus = up`, `ifOperStatus != up`) are never pruned by scheduled syncs when LLDP drops the neighbor; their cable stays **bright RED (`#dc2626`)** via LibreNMS `legend_colours['-2']`, their near-device port tags remain intact, `showpct` is hidden while down (avoiding misleading `0%`), and their midpoint label switches cleanly to `<speed> · DOWN` (e.g. `10G · DOWN` / `1G · DOWN`) in bold red until recovery.
  - **Accurate 7-Item Blueprint Legend & Clean Parallel Pill Spacing:** Updated the architectural SVG legend to separate **Link Down (`#dc2626`)** from **Unknown (`#94a3b8`)** matching real LibreNMS `CustomMapDataController` behavior, widened parallel 2-member vertical LACP tracks to `104px` (`±52px`) with centered Bezier curves so side-by-side `10G · 68%` and `10G · DOWN` pills never overlap, and added red-tinted `DOWN` pills on the Site 360° inline SVG.

## v0.18.1 (2026-12-09)

- **Per-Member Parallel LACP Physical Cables (`SiteLldpTopologyService`):**
  - Renders 2–4 member LACP/LAG bundles as **separate parallel physical cables** (each bound to its own real LibreNMS `port_id`) with clean parallel VIA tracks (`±28px` vertical, stacked U-bridges for peer links, staggered bus elbows for diagonal links) and independent near-device port labels — so a single failed fiber turns red immediately instead of hiding behind a healthy aggregate.
- **Ops Hub Fullscreen Topology Viewer with PNG & PDF Export (`SiteController`, `routes/web.php`, `sites/topology_fullscreen.blade.php`):**
  - Clicking **Fullscreen** now opens a dedicated full-viewport Ops Hub viewer with a slim top bar containing **PNG**, **PDF**, map switcher, **Re-Layout**, **Edit in LibreNMS**, and **Back to Site 360°**.
  - **Auto-cropped PNG/PDF exports:** Automatically trims empty wide canvas side margins around the architectural blueprint and eliminates the redundant duplicate top title bar.
- **Unmonitored Leaf Endpoint Filtering & Compact Standalone Swimlane:**
  - Stops hoisting unmonitored LLDP leaf endpoints (IP phones, workstations, Pods) into Tier 0 `WAN & SECURITY` as fake WAN clouds and filters non-infrastructure unmonitored leaf endpoints out of the visual diagram (while keeping every neighbor in the searchable `Discovered LLDP/CDP Adjacencies` table).
  - Tightens wrapped rows inside the `STANDALONE / UNLINKED` swimlane (`92px` vertical gap instead of `215px`).

## v0.18.0 (2026-12-09)

- **Enterprise Custom Maps Blueprint Design Kit, Standardized Icons, Near-Device Port Labels & PNG/PDF Export (`CustomMapBlueprintKit`, `SiteLldpTopologyService`, `SyncCustomMapsCommand`, `sites/show.blade.php`):**
  - **Auto-generated architectural swimlane blueprint backgrounds (`custom_map_backgrounds`):** Automatically renders a crisp vector SVG background locked 1:1 to vis-network world coordinates `(0, 0, width, height)` with a dark navy site header (`<SITE> / SITE NETWORK`), numbered tier swimlane panels (`01 WAN & SECURITY`, `02 CORE NETWORK`, `03 ACCESS & SWITCHING`, `04 OT / INDUSTRIAL NETWORK`, `05 WIRELESS ACCESS`, `06 SERVERS & ENDPOINTS`), and a standardized bottom bandwidth legend — while strictly preserving any manually uploaded custom floor plans.
  - **Standardized neutral enterprise SVG icon kit (`custom_map_node_images`):** Idempotently seeds 13 corporate flat SVG equipment icons (`Firewall`, `Router`, `Core Switch`, `Distribution Switch`, `Access Switch`, `Industrial Switch`, `Switch Stack`, `Access Point`, `Server`, `Storage / NAS`, `Printer`, `UPS / Power`, `WAN / Cloud`) directly into LibreNMS's database icon library (zero filesystem writes, survives `./daily.sh`, round-trips cleanly in the editor) and classifies devices from LibreNMS `type`, `os`, `hardware`, and hostname.
  - **Standardized NOC bandwidth utilization palette:** `0–49%` Green, `50–74%` Yellow, `75–89%` Orange, `90–99%` Red, `100%+` Purple, `-1` Slate, `-2` Dark Red.
  - **Port numbers placed close to each device + zero-crossing bus lanes:** Moves source/target port numbers (`ether4`, `eth0`, `1/1/49`) out of cable midpoints to tracked `style = 'text'` nodes beside each device on Custom Maps (never touching manual user nodes) and compact pills on the inline SVG, with widest-span-first bus lanes so outer links never cross inner drops.
  - **1-Click PNG & PDF Topology Export:** Adds **PNG** and **PDF** export buttons to the Site 360° Topology toolbar supporting both live LibreNMS Custom Map canvases and inline Logical / Discovered LLDP SVG views (including printable landscape PDF with the Discovered Links & Ports summary table).

## v0.17.3 (2026-12-09)

- **Integration Health UI Cleanup (`resources/views/health/index.blade.php`):**
  - Removed the **Health JSON** and **Prometheus Metrics** browser links from the Integration Health details drawer (which pointed to Sanctum token-authenticated API endpoints and returned `Unauthenticated` when opened directly in a browser), simplifying the drawer to **Background Job Status**.

## v0.17.2 (2026-12-09)

- **Port Numbers Directly on Custom Maps & Site 360° Topology Diagrams (`SiteLldpTopologyService`, `sites/show.blade.php`):**
  - Displays clean, orientation-aware endpoint port numbers on every link in **both** native LibreNMS Custom Maps (`custom_map_edges.label`, 2-line `↑ <upper-port> · ↓ <lower-port>\n<speed>` or `<left-port> ↔ <right-port>\n<speed>`) and the inline Site 360° SVG topology diagram (crisp 2-line rounded pill).
  - Joins `links.remote_port_id` to `ports.ifName` / `ifDescr` so remote endpoints resolve to real port names instead of raw MAC addresses or numeric ifIndexes whenever LibreNMS has matched the remote port.
  - Automatically shortens verbose vendor interface names (`GigabitEthernet1/0/49` → `Gi1/0/49`, `TenGigabitEthernet1/1/1` → `Te1/1/1`, `Alcatel-Lucent OS6860E 1/1/49` → `1/1/49`), suppresses raw MAC placeholders, and compresses multi-link LAG port groups (`1/1/49,50`, `1/1/1-4`).
  - Merges asymmetric bidirectional LLDP records (when one side reports a MAC and the other reports the real port name) so physical links are never double-counted.
  - Slightly increases vertical row spacing (`185px` gap) and staggered bus-lane step (`16–30px`) so 2-line port + speed labels have clean breathing room with zero overlaps.

## v0.17.1 (2026-12-09)

- **Native Support for LibreNMS PR #19973 (`waypoints` + `angled` VIA links & per-edge `arrow_type`/`arrow_scale`):**
  - Automatically detects the new `custom_map_edges.waypoints`, `arrow_type`, and `arrow_scale` columns (gracefully falling back to valid LibreNMS `continuous`/`curvedCW` styles on older LibreNMS installs).
  - Generates **staggered 90° orthogonal bus-elbow VIA waypoints** (`style = 'angled'`) for adjacent-tier links so parallel uplinks get dedicated horizontal tracks with zero overlapping lines or colliding speed labels.
  - Generates **orthogonal U-bridge waypoints** for same-row peer links (Core-1 ↔ Core-2) and **2-waypoint outer-corridor detours** for multi-tier skip links so no line ever slices through intermediate switches.
  - Sets sleek per-edge `arrow_type = 'vee'` (`arrow_scale = 0.4`) on port links and `arrow_type = 'none'` on unlinked edges instead of chunky default arrowheads.
  - Fixes pre-PR-#19973 edge style fallback from invalid `'straight'` to valid LibreNMS `'continuous'` so the Custom Map Editor dropdown always matches cleanly.

## v0.17.0 (2026-12-09)

- **Major Custom Maps & Site Topology Overhaul (`SiteLldpTopologyService`, `SiteController`, `sites/show.blade.php`):**
  - **True BFS Topological Layering:** Replaces flat regex/degree guessing with real BFS shortest-hop depth from Firewall/WAN/Upstream -> Core -> Distribution -> Access -> Wireless/Leaf, placing isolated (unlinked) devices cleanly in a dedicated bottom row.
  - **Sugiyama Barycenter Crossing Minimization:** Runs 4 alternating top-down / bottom-up sweeps so access switches align directly beneath their parent Core/Distribution switches instead of crisscrossing alphabetically.
  - **Mathematically Centered Canvas & Spacious Geometry:** Aligns the node bounding box dead-center inside LibreNMS's logical canvas `(width/2, height/2)` with generous `258px` horizontal stride and `215px` vertical tier spacing so labels never collide.
  - **Smart Edge Routing & Modern Link Palette:** Arches same-row peer links (e.g. Core-1 <-> Core-2) cleanly above boxes (`curvedCW`), curves multi-tier skip links around intermediate rows, populates clean speed/LAG midpoint labels & widths, and replaces LibreNMS's pitch-black/neon-green default link colors with a calm modern `legend_colours` palette.
  - **Role-Distinct High-Contrast Node Cards:** Distinct light-surface cards with colored borders (`FW/WAN` indigo, `CORE` blue, `DIST` cyan, `SW` green, `AP` amber, `SRV` purple, `EXT` slate) that remain crisp on both light/dark LibreNMS canvases and stay 100% readable when LibreNMS applies `darkred`/`darkorange` down/warning text overrides.
  - **Full-Bleed Embedded Custom Map (`?bare=yes`) + One-Click `Re-Layout Map`:** Eliminates the duplicate LibreNMS top navbar inside the Site 360° iframe, matches the active theme background, and adds **`Sync LLDP`**, **`Re-Layout Map`** (`reset_layout=1`), **`Edit`**, and **`Fullscreen`** controls plus upgraded smooth Bezier curves in the in-page LLDP SVG viewer.

## v0.16.4 (2026-12-09)

- **Restored Clean Vertical-Bar Global Site Health Heatmap (`sites/index.blade.php`):**
  - Restored the compact vertical status-bar tiles (`.oh-heat-tile`) grouped cleanly with the 3-button toggle (`Group by region/prefix`, `Group by status`, `Flat grid`) so both 18-site and 600-site fleets render crisply in one glance.
  - Restored the clean `Site Operations Directory` columns (`Site / Location`, `Status`, `Health`, `Primary Issue`, `Monitored Devices`, `Disabled / Ignored`, `Active Alerts`, `Since`) with 25-per-page pagination for 200–600+ site scale.

## v0.16.3 (2026-12-09)

- **Fix On-Demand Stale Snapshot Auto-Refresh (`SiteAggregatorService::listSites`):** Fixed the freshness check to read `freshness['age_seconds']` and `freshness['state']` (matching `SnapshotStore::applyFreshnessPolicy()`), so stale snapshots (>10m old) reliably auto-refresh live on demand instead of staying grey `Unknown`.
- **600-Site Pagination on Sites Table (`sites/index.blade.php`):** Added clean 25-per-page client-side pagination with instant search/filter across all 200–600+ sites (automatically hidden when `<= 25` sites).

## v0.16.2 (2026-12-09)

- **100% Dynamic LibreNMS Plugin Discovery (Zero Static Hardcoding):**
  - Removed the static `KNOWN_PLUGINS` catalog from `PluginDiscovery` — Ops Hub now dynamically discovers every installed LibreNMS plugin (v1 or v2) directly from LibreNMS's `plugins` table, Composer `installed.json` metadata (version & description), and Laravel's live registered GET routes (entry URL & settings URL).
  - Updated `IntegrationHealthService::probePlugin()` to probe any dynamically discovered plugin's configured endpoint URL (`url`, `base_url`, `api_url`, `endpoint`, `proxy_internal_url`, or `vantages`) automatically with zero hardcoded plugin switch statements.

## v0.16.1 (2026-12-09)

- **Consistent Option A Visual Polish Across All Tabs:**
  - **Sites (`/sites`):** Auto-hides multi-region grouping buttons below 30 sites and simplifies status filters (`All` / `Needs Attention` / `Healthy`).
  - **Integration Health (`/health`):** Polished 4 left-accent KPI cards + compact 2-column integration card grid, with API exports and job heartbeats tucked into a clean collapsible drawer.
  - **Settings & Tools (`/settings`):** Keeps the 3 primary toggles visible and tucks rarely-touched advanced TTL/URL override fields into a collapsed `Advanced settings` drawer.
  - **Site Detail (`/sites/{id}`):** Matches Command Center's subtle colored left-accent KPI strip.

## v0.16.0 (2026-12-09)

- **Refined Classic Command Center UI (Option A):**
  - Lighter, theme-adaptive top navigation bar (`Command Center`, `Sites`, `Integration Health`, `Settings & Tools`) and cleaner `Ctrl+K` search pill matching both light and dark LibreNMS themes.
  - 4 polished KPI cards with subtle colored status left-accents (`Monitored Sites`, `Network Devices`, `Active Alerts`, `Integrations`).
  - Compact 2-column **LibreNMS Ecosystem** visual grid (`Ready` / `Degraded` / `Disabled` status dots) paired with **Sites Needing Attention** so the entire Command Center fits comfortably above the fold.

## v0.15.0 (2026-12-08)

- **Restored the Clean Classic Command Center Layout (with Modern Accurate Backend):**
  - Restored the crisp pill navigation bar (`Command Center`, `Sites`, `Integration Health`, `Settings & Tools`) + `Jump to site, device, or tool… Ctrl+K` search pill.
  - Restored the clean `NOC Command Center` hero card (4 KPI cards: `Monitored Sites`, `Network Devices`, `Active Alerts`, `Launchpad Tools` + top-right Integrations pill), full-width `Tools & Bookmarks Launchpad`, and clean 2-column bottom layout (`LibreNMS Ecosystem` on the left, `Sites Needing Attention` table on the right).
  - Keeps all backend correctness, RBAC, auto-refresh on demand, and security hardening underneath.

## v0.14.0 (2026-12-08)

- **Lean, Calm & Focused UI Overhaul:**
  - **Simplified Top Navigation:** Reduced from 5 tabs to 3 clean sections (**Overview**, **Sites**, **Integrations**), permanently removing the cluttered 8-sub-tab Operations page and Shift Handover from the main navigation.
  - **Streamlined Overview (`hub/index.blade.php`):** Replaced noisy 6-KPI layout and dense LAN/Oxidized panels with 4 crisp status cards (**Sites**, **Devices**, **Active Alerts & Incidents**, **Integrations**), promoted **Tools & Bookmarks** front-and-center, added a simple **Active Incidents** list (`Acknowledge` / `Resolve`), and a clean **Site Health** strip.
  - **Simplified Incidents & Site 360°:** Removed Shift Handover (EMEA/Americas/APAC), 7-state ceremony, and inline AI Investigation widgets (keeping AI cleanly in `librenms-ai`).
  - **Auto-Refresh Sites On Demand (`SiteAggregatorService::listSites`):** Automatically refreshes stale snapshots (>10m old) on demand so sites always reflect real live health instead of turning grey `N/A · Unknown` when cron isn't running.

## v0.13.2 (2026-12-08)

- **Compact AI Investigation Summary Card + Full-Width Tabbed Report Modal (`partials/ai_investigation_card.blade.php`):**
  - Replaces the sprawling inline 9-section wall inside incident cards with a crisp ~100px executive summary (top probable root cause, recommended next step, section counts, and Engineer Review / Semaphore bar) so the Incidents queue stays compact and scannable.
  - Clicking **View Full Report (9 Sections)** opens a wide (`1060px`), cleanly tabbed modal reader (**Diagnosis & Resolution**, **Evidence & Gaps**, **Diagnostic Commands & History**).
  - Updated `AiInvestigationBridgeService::buildReadOnlyPrompt()` with a conciseness constraint (3–5 high-signal bullets per section, max 5 commands) for faster, cleaner LLM reports.

## v0.13.1 (2026-12-08)

- **Async Background AI Investigations (Fixes Cloudflare / nginx 504 Gateway Timeouts):**
  - `IncidentsController::runAiInvestigation()` now queues a `running` investigation row immediately (<100 ms HTTP response) and spawns a detached background CLI runner (`php artisan ops-hub:ai-investigate {id}`) so long-running local LLM + MCP investigations never hit Cloudflare's 100s or PHP-FPM/nginx's 60s HTTP timeout.
  - Added RBAC-protected status polling endpoint `GET /plugin/ops-hub/incidents/ai-investigations/{id}/status` and live auto-refreshing "Running in Background (Read-Only)..." card in `partials/ai_investigation_card.blade.php` (works on both Incidents and Site 360°).

## v0.13.0 (2026-12-08)

- **P0/P1 Correctness, Security & Architecture Hardening (Production Stabilization):**
  - **Strict 4-Tier LAN Path Explorer Verification & STP Exclusion (`LanPathExplorerService`):** Enforces destination-only MAC FDB egress isolation, never treats missing STP state as `forwarding`, strictly excludes STP-blocked links from usable forwarding paths (2-pass Dijkstra), and classifies paths cleanly into `validated_l2`, `partially_validated`, `inferred_lldp`, `blocked_inconsistent`, or `cross_vlan_l3`.
  - **Endpoint Disambiguation for Overlapping OT IPs/VRFs (`LanPathExplorerService` + Operations UI):** Stops silently selecting the first matching candidate when an IP/MAC matches across multiple sites or VRFs, returning an interactive candidate picker instead.
  - **Centralized Device-Level RBAC (`OpsHubAccessScope` + `AccessGuard::scopeFor`):** Closes remaining device-level authorization gaps across `LanOperationsService` (including scoped cache keys and Oxidized backup filtering), `OperationsController`, `SiteController`, `HubController`, `IncidentHandoverService::canUserAccessIncident()`, `IncidentsController::reviewAiInvestigation()`, and `AiInvestigationBridgeService::getLatestForSite()`.
  - **Background Canonical Incident Sync & Safe Automatic Recovery (`IncidentHandoverService` + `RefreshSnapshotsCommand`):** Moves canonical incident upserts out of HTTP `GET` into `ops-hub:refresh --sites` (making `getCorrelatedIncidents()` strictly read-only) and adds deterministic `monitoring_recovery -> resolved` reconciliation with stability windows, recurrence detection, and hard safety guards (never auto-resolving on failed queries, stale monitoring, scoped views, or alert-storm truncation).
  - **Durable SQL-Based History Rollups (`SnapshotStore::rollupAndPruneHistory`):** Replaces in-memory PHP rollup loading with native SQL `GROUP BY` aggregation over completed buckets only using durable watermarks, and enforces verify-before-prune so raw history is never deleted if rollup fails or destination buckets are missing.
  - **Hardened HTTP Prober (`ExternalHttpProber`):** Blocks HTTPS-to-HTTP downgrades and cross-origin redirects on authenticated probes, validates both IPv4 (`DNS_A`) and IPv6 (`DNS_AAAA`) including IPv4-mapped IPv6 addresses, pins resolved IPs via `CURLOPT_RESOLVE`, enforces hard response byte caps via `CURLOPT_WRITEFUNCTION`, and supports optional per-integration `proxy` / `no_proxy`.
  - **Tool-Layer Read-Only AI Execution (`AiInvestigationBridgeService`):** Enforces real tool-layer read-only execution when delegating to `librenms-ai` via a non-admin read-only user proxy, runtime reflection assertion (`canWrite === false` before `ask()`), and post-run write-tool audit.
  - **Honest Proactive LAN Coverage (`ProactiveLanHealthService` + Operations UI):** Reports real `sampled_count`, `eligible_total`, `coverage_pct`, and `strategy` (`complete` vs `prioritized_sampling`).
  - **Full Nautobot Pagination & 4-State Compliance (`ConfigComplianceService` + `NautobotSiteMetadataService`):** Paginates `/api/dcim/locations/` and Golden Config compliance across all pages (with explicit `is_incomplete` flag) and classifies compliance into 4 explicit states (`compliant`, `non_compliant`, `not_applicable`, `unknown`).
  - **Real Scale Benchmark Scoring (`ScaleBenchmarkService`):** Fixes `SiteHealthScorer::evaluate()` input keys (`devices_monitored`, `alerts_active`, `alerts_critical`) and asserts every benchmarked site produces a real non-null score.
  - **Regression Suite (`tests/HardeningV013Test.php`):** Added dedicated PHPUnit tests covering every v0.13.0 security, correctness, and scalability invariant.

## v0.12.0 (2026-12-08)

- **10. Complete 19-Scenario Integration & Regression Test Suite (`ProductionScenariosIntegrationTest`) + Bugs Caught by Tests:**
  - Added dedicated executable PHPUnit tests covering all 19 critical production scenarios: zero monitored devices, core switch failure, Global vs Site 360° canonical parity, all-stale monitoring data, temporary DB outage + Circuit Breaker, healthy PSU with alerting enabled (zero false positives), genuine redundant PSU loss, >500 simultaneous active alerts, two unrelated incidents at the same site, resolved incident followed by new outage (no state bleed), overlapping IP across multiple sites, NAC-only endpoint discovery, expired LLM API key (HTTP 401), SSRF HTTP probe redirect to restricted destination, Custom Map manual element preservation, temporary empty LLDP discovery retention, site rename immutable map binding, single-device user RBAC redaction, and simultaneous background refresh lock contention.
  - **Bug fix caught by Scenario 18:** Hardened `SiteLldpTopologyService::layoutGraph()` to filter `$deviceMap` directly against `$authorizedDeviceIds` so unauthorized devices at a location are never exposed in graph nodes and always redacted as `External Neighbor (restricted)`.
  - **Bug fix caught by Scenarios 6–7:** Updated `RedundancyResilienceService` Stack, PSU, and Firewall HA checks to invoke `SensorHealthNormalizer::evaluateStackSensors()` / `evaluatePowerSensors()` directly (eliminating silent exception fallback).

## v0.11.0 (2026-12-08)

- **8. Enterprise Scalability at 600 Sites & 10,000 Devices:**
  - **Batched Snapshot & History Writes (`SnapshotStore::putSiteSnapshotsBatch`, `appendSiteHealthHistoryBatch`):** Replaces 1,200+ single-row queries during 600-site refresh with chunked 200-row SQL `upsert` and `insert` batches (~6 queries total) and consistent UTC timestamps everywhere.
  - **Hourly & Daily Historical Rollups + Deterministic Cleanup (`ops_hub_site_history_rollups` + `ops-hub:prune-history`):** Eliminates probabilistic pruning on hot write paths; deterministically rolls up raw 5-minute history into hourly (30d) and daily (365d) buckets and prunes raw history past 48h in bounded chunks (cutting 30-day storage from 5.18M raw rows to <1M rolled-up rows).
  - **Keyset Event Pagination (`LanOperationsService::getTimeline`):** Uses indexed `event_id < before_id` cursor pagination instead of slow `OFFSET` queries on large `eventlog` tables.
  - **Cached LAN Health + Background Pre-Warming:** Caches `LanOperationsService::getLanHealth()` (180s TTL) and pre-warms it inside `ops-hub:refresh --sites`, eliminating request-time full-network scans.
  - **Bounded Concurrent HTTP Probing (`ExternalHttpProber::probeConcurrent`):** Uses bounded `curl_multi` concurrency (max 6) with SSRF validation during `IntegrationHealthService::refreshAll()`.
  - **Query Duration SLO Telemetry & Scheduler Self-Monitoring (`PerformanceMonitorService`, `ops_hub_query_metrics`, Operations → `Monitoring Infra`, `/api/v1/ops-hub/metrics`):** Records p50/p95 durations against production SLO targets (`<= 500ms` Overview, `<= 1s` Directory/Site 360°, `<= 2s` Endpoint/Topology, `<= 60s` Full Refresh) and monitors Ops Hub's own scheduler jobs (`ok` / `delayed` / `missed`).
  - **Reload-Free NOC Wallboard (`/plugin/ops-hub/wallboard/data`):** Polls lightweight JSON every 30s in Wallboard mode to update KPIs smoothly without full page reloads.
  - **Synthetic Production-Scale Benchmark (`php artisan ops-hub:benchmark`):** Simulates 600 sites, 10,000 devices, 1,200 simultaneous active alerts, and hourly/daily rollup aggregation against SLO targets.

## v0.10.0 (2026-12-08)

- **6. AI Integration Bridge (`AiInvestigationBridgeService` + `ops_hub_ai_investigations` + Incidents & Site 360°):**
  - Delegates structured incident and site investigations directly to **`librenms-ai`** (`AiAgentService` + MCP Gateway / LibreNMS / Nautobot / Graylog / Akvorado / Oxidized / MTR) without duplicating an independent LLM engine inside Ops Hub.
  - Enforces **strict read-only AI execution by default**, sanitizing out any config-mutating CLI commands and persisting an auditable 9-section structured investigation report:
    1. **Confirmed facts**
    2. **Possible root causes**
    3. **Supporting evidence**
    4. **Contradictory evidence**
    5. **Missing information**
    6. **Recommended diagnostic commands** (read-only)
    7. **Suggested resolution**
    8. **Confidence level & rationale**
    9. **Previous similar incidents** (backed by real `ops_hub_incidents` history)
  - Adds an explicit **Engineer Review Gate** (`Approve for Semaphore Execution` / `Reviewed — No Config Change` / `Dismiss`) with audit trail entries and a direct handoff link to **Semaphore** so configuration changes are always engineer-approved and audited.

## v0.9.0 (2026-12-08)

- **5.2 Network Change Intelligence (`ChangeIntelligenceService` + Incidents & Site 360° Changes):**
  - Correlates recent network changes across **Semaphore** (`semaphore_runs`), **Oxidized** (24h config diffs), **Graylog / Syslog** (STP topology changes, config commits, LACP/RADIUS/reload messages), and **LibreNMS** alerts into a chronological **Incident Change Correlation** timeline.
  - Synthesizes a **LibreNMS AI** insight node explicitly distinguishing potential correlation from confirmed causation (*"Investigation recommended; causation not yet confirmed"*) with 1-click AI investigation launch.
- **5.3 Network Redundancy & Resilience Dashboard (`RedundancyResilienceService` + Operations → `Redundancy` & Site 360° → `Redundancy`):**
  - Answers *"Can the network survive the next failure?"* across 8 checks: **Core redundancy**, **LACP redundancy**, **Stack redundancy**, **PSU redundancy**, **Firewall HA**, **STP root redundancy**, **RADIUS redundancy**, and **Access Uplink redundancy**, computing an overall Resilience Readiness score and filterable SPOF table.
- **5.4 Authoritative Configuration Compliance (`ConfigComplianceService` + Operations → `Compliance` & Site 360° → `Compliance & Docs`):**
  - Integrates **Nautobot Golden Config** (`/api/plugins/golden-config/config-compliance/`) as the authoritative compliance source enriched with **Oxidized** backup freshness (NTP, RADIUS, SNMPv3, Legacy SNMP, SSH/Telnet, Management VLAN, STP, NAC, Syslog, Firmware, Switch hardening) with direct Nautobot UI deep links, plus an honestly labeled LibreNMS + Oxidized baseline view when Golden Config is not installed.
- **5.5 Proactive LAN Health & Early-Warning Trends (`ProactiveLanHealthService` + `ops_hub_proactive_samples` + Operations → `Proactive LAN`):**
  - Adds lightweight daily metric baseline capture (auto-populated by `ops-hub:refresh`, 35-day retention) and detects developing degradation across 10 metrics: **Optical RX** (7d/30d trend slope + offline inline SVG chart vs transceiver warning threshold), **CRC errors**, **Interface utilization**, **PoE budget headroom**, **Temperature**, **CPU baseline**, **MAC movement**, **STP TCNs**, **NAC auth failures**, and **Recurring switch reboots**.

## v0.8.0 (2026-12-08)

- **5.1 LAN Path Explorer (`LanPathExplorerService`, Operations → `LAN Path Explorer`, Site 360° → `Path Explorer`, `/operations/lan-path`):**
  - Reconstructs the Layer 2 forwarding / LLDP-CDP topology path between any two endpoints (IPv4, IPv6, MAC, 802.1X username, or LibreNMS hostname) with optional Site and VRF filters and 1-click Source `⇄` Destination swap.
  - Combines **FDB**, **ARP / IPv6 ND**, **LLDP/CDP** (`links`), **VLAN membership** (`ports_vlans`), **STP forwarding state** (`ports_stp`), **LACP / LAG bundle member health** (`ports_stack`), **interface utilization & errors/discards** (`ports` + `ports_statistics`), **optical RX dBm** (`sensors`), **802.1X NAC**, and optional **MTR** launch.
  - Honestly distinguishes `Validated L2 forwarding path` (FDB + LLDP + STP) from `Inferred LLDP/CDP topology path` and `Cross-VLAN L3 boundary`, surfacing actionable **Potential Bottleneck** callout banners for degraded LAGs, STP blocks, errors/discards, high utilization, low optical RX, missing trunk VLANs, and NAC failures.

## v0.7.0 (2026-12-08)

- **4.1 Global Overview Operational Workflow Refinement (`hub/index.blade.php`):**
  - Answers all 4 NOC questions above the fold: 6 compact KPIs (`Affected sites`, `Device availability`, `Active incidents` with unassigned/overdue counts, `Monitoring coverage`, `LAN findings`, `Integrations`), **Priority Incident Queue** highlighting `Unassigned` and `Overdue` (>24h) incidents with 1-click **Claim & Investigate**, compact **Global site health** tile bar, and active **LAN operational health** top findings list — keeping tools and bookmarks secondary.
- **4.2 Collapsible Adaptive-Density 600-Site Heatmap + Nautobot Metadata (`NautobotSiteMetadataService` + `sites/index.blade.php`):**
  - Enriches LibreNMS locations with real Nautobot metadata (`/api/dcim/locations/`, cached 15m): **Region**, **Country**, **Business Unit**, **Site Type** (Production plant / Office / Warehouse / Datacenter), **Criticality**, and **Network Zone** (`IT` / `OT` / `IT / OT`), with graceful derived fallback.
  - Collapsible group bands supporting `By region`, `By country`, `By site type`, `By business unit`, `By criticality`, `IT / OT`, `By status`, and `Flat grid`, automatically switching between compact named tiles (small groups) and dense 12×12 tiles (600-site scale).
- **4.3 Site 360° Primary Troubleshooting Workspace (`sites/show.blade.php` + `SiteLldpTopologyService::computeTopologyDrift`):**
  - Added Nautobot metadata breadcrumb (`Region / Country / Site Type · IT/OT · Criticality`), compact 3-KPI strip, and 2×3 **Contextual Troubleshooting Actions** (`SSH`, `Syslog`, `Traffic flows`, `Config backup`, `Path test`, `AI investigation`).
  - Added **Logical Map vs Discovered LLDP Compliance Drift Check** comparing the site's curated Custom Map against live LLDP/CDP discovery (`In sync` vs undocumented/missing devices).
  - Added in-page **LAN Health** tab and in-page **Site-Locked Endpoint Finder** tab so engineers can troubleshoot without leaving Site 360°.

## v0.6.0 (2026-12-08)

- **P0 — Hardened Device-Level RBAC, Dedicated Permissions & SSRF Redirect Validation (3.12):**
  - Added 6 dedicated Ops Hub permissions (`ops_hub.view`, `ops_hub.incidents.manage`, `ops_hub.handover.manage`, `ops_hub.topology.manage`, `ops_hub.diagnostics.execute`, `ops_hub.settings.manage`) complementing LibreNMS per-device authorization (`AccessGuard::authorizedDeviceIds`).
  - Restricted users no longer read global all-device site snapshots; site summaries, incidents, ARP/IPv6 ND/FDB/NAC lookups, and handover notes are strictly scoped to authorized devices/locations, and unauthorized external LLDP neighbors are redacted.
  - Enforced explicit `['api', 'auth:sanctum']` + `ops_hub.view` authorization on `/api/v1/ops-hub/health` and `/api/v1/ops-hub/metrics`.
  - Replaced blind cURL redirect following in `ExternalHttpProber` with hop-by-hop redirect validation against private/loopback IP ranges and DNS resolution.
- **P0 — Explicit Snapshot Freshness Policy & Real `Live` Header Indicator (3.8):**
  - Implemented 4-tier freshness policy (`0–5m Fresh`, `5–10m Delayed`, `10–20m Stale`, `>20m Unknown`) preserving `last_known_status` / `last_known_score` so expired snapshots never masquerade as verified healthy sites.
  - Topbar `Live` pill dynamically reflects actual snapshot freshness (`Live` / `Delayed` / `Stale` / `Stale · Unknown`).
- **P0 — Non-Destructive Custom Map Sync & Immutable Location-ID Linking (3.10):**
  - Identifies synced maps by immutable `location_id -> custom_map_id` (site renames update the existing map instead of duplicating it).
  - Never modifies or deletes manually added nodes (WAN clouds, unmanaged switches, OT segments) or manually drawn edges; temporarily missing managed devices are marked with an amber border and only pruned after 7-day retention.
- **P1 — Alert Storm Scalability (3.7):**
  - Computes real uncapped raw alert totals separately, prioritizes newest critical alerts first (batch cap 2,000), and paginates correlated incidents so large alert storms never hide new critical incidents.
- **P1 — Authenticated LLM Health Verification & Local LLM Telemetry (3.9):**
  - Sends real provider auth headers (`Authorization: Bearer`, `x-api-key`, `x-goog-api-key`) to `/models`, verifying DNS, connectivity, TLS, actual credential acceptance (401/403 = Auth `FAIL`, never false-green), and configured model existence in the provider catalog, plus Ollama `/api/ps` active model telemetry for local LLMs.
- **P1 — Enterprise Endpoint Finder v2 (3.11):**
  - Added IPv6 (`ipv6_nd`), 802.1X username search, independent ARP/ND/FDB/NAC queries (finds NAC-only & ARP-only endpoints), index-friendly MAC variant matching, Site/VLAN/VRF (`context_name`) selectors for overlapping industrial IPs, scoped switch-only LLDP trunk detection, local LibreNMS `vendor_ouis` lookup, last-seen timestamps, movement count, and 0–100 confidence score.

## v0.5.0 (2026-12-08)

- **P1 — Uncapped LAN Findings Totals & Drill-Down Pagination (`LanOperationsService` + `/operations/lan-module/{module}`):**
  - Every LAN Health module now returns `{total, returned, has_more, page, per_page, items}` so KPI cards and Overview counters always report the **real uncapped total** (e.g., 350 flapping interfaces instead of capping at 40), with server-backed Prev/Next drill-down pagination.
- **P1 — Multi-Signal Topology-Aware Incident Correlation (`IncidentCorrelator`):**
  - Replaced naïve `loc:ID` site-level alert grouping with Union-Find multi-signal correlation using **time proximity**, **alert category** (`availability`, `optical_physical`, `power_hardware`, `security_nac`, `routing_wan`, `performance`), **device dependencies** (`device_relationships`), **LLDP/CDP adjacency** (`links`), **common stack/chassis prefix**, and **shared-infrastructure bursts**.
  - Simultaneous unrelated events at the same site (e.g. access switch power loss + optical RX degradation + RADIUS/NAC failures) now stay cleanly separated into distinct incidents with explainable `correlation_reasons`.
- **P0 — Independent Incident Identity & Full 7-State Lifecycle (`ops_hub_incidents` migration):**
  - New `ops_hub_incidents` table stores independent auto-increment incident IDs (`INC-000001`), `fingerprint`, `location_id`, `first_occurrence_at`, `last_occurrence_at`, `acknowledged_by`, `assigned_engineer`, `servicenow_ticket`, `related_alert_ids`, append-only `investigation_history`, `resolved_at`, `archived_at`, and `reopened_count` / `reopened_at`.
  - Full 7-state lifecycle: `New` → `Acknowledged` → `Investigating` → `Mitigated` → `Monitoring recovery` (can loop back to `Investigating`) → `Resolved` → `Archived` (plus explicit `Reopen`).
  - Closed (`resolved` / `archived`) incidents NEVER bleed state or ownership into unrelated future outages at the same site, and updates never overwrite `created_at` or `first_occurrence_at`.

## v0.4.0 (2026-12-08)

- **P0 — Unified Canonical Site Health Scoring across ALL Views (`SiteAggregatorService::evaluateCanonicalSite`):**
  - Global Overview, Site Directory, Site 360°, Global Heatmap, Wallboard, Historical Health, and AI Investigations now execute the **exact same canonical site-health evaluation** (including core/distribution vs access role classification, active/critical alerts, WAN & uplink health, CPU/memory >=90% resource issues, Oxidized backup compliance, and polling freshness) using fast batch SQL queries (zero N+1 at 600+ sites / 10,000+ devices).
  - Eliminates severity discrepancies where a Core switch outage could show `Degraded` on Overview and `Critical` on Site 360°.
- **P0 — Normalized Cisco & Alcatel-Lucent Switch Stack & PSU Redundancy Evaluation (`SensorHealthNormalizer`):**
  - Replaced misleading `sensors.sensor_alert = 1` queries (which only check whether alerting is enabled!) with proper LibreNMS `sensors_to_state_indexes` + `state_translations` (`state_generic_value` + `state_descr`) joins.
  - Normalizes stack members (`online`/`missing`/`failed`/`unknown`), stack links & VFL (`operational`/`degraded`/`failed`), stack topology (`ring`/`chain`/`disconnected`), power supplies (`present`/`absent`/`failed`), and per-device power redundancy (`redundant`/`redundancy_lost`/`unavailable`).
  - An operational switch that loses 1 of 2 PSUs generates a `redundancy_lost` **warning** (never a device-down critical alarm), and healthy sensors produce zero false positives.
  - Scoped all LAN telemetry availability (`has_telemetry`) checks strictly to the selected/permitted locations.
- **P0 — Split Real Oxidized Configuration Backups from Inventory Completeness (`OxidizedBackupService`):**
  - **Configuration Backups** (`Source: Oxidized`) fetches `/nodes.json` (auto-discovered from LibreNMS `oxidized.url` or Ops Hub Settings, cached 5m) and accurately distinguishes fresh backups, stale backups (>48h), failed backups, never-backed-up/missing devices, and 24h config changes — returning `N/A` when Oxidized is unconfigured or unreachable instead of substituting serial numbers.
  - **Inventory Completeness** (`Source: LibreNMS / Nautobot`) is now a separate, independent module tracking missing serial numbers, missing hardware/asset info, and missing device roles/types.

## v0.3.5 (2026-12-08)

- **Fixed WebSSH proxy health probe always returning HTTP 404 (`Degraded`):**
  - `librenms-webssh-proxy` exposes `/healthz` (not `/health`), and configures its base URL via `WEBSSH_PROXY_INTERNAL_URL` / `config('webssh.proxy_internal_url')`. Ops Hub now resolves the internal proxy URL and probes `/healthz`.
- **Fixed misleading "Local LLM — HTTP 404" probe when using an external cloud LLM API:**
  - Ops Hub now classifies LibreNMS AI's configured `llm_base_url` honestly: self-hosted/localhost/private/Ollama endpoints show as **Local LLM**, while cloud APIs show as **LLM API (Gemini / OpenAI / Anthropic / OpenRouter / Groq / etc.)** with the active model name.
  - Probes the provider's valid `/models` (or `/v1/models`) endpoint instead of the bare base URL (which returns HTTP 404 on cloud LLM APIs), and checks whether an API key is configured.

## v0.3.4 (2026-12-08)

- **Fixed HTTP 500 SQL errors in Site 360° `WAN & BGP` and `Traffic` tabs (plus Uplinks & LLDP queries):**
  - `ifInDiscards_delta` and `ifOutDiscards_delta` live in LibreNMS's `ports_statistics` table, not `ports`. Added `LEFT JOIN ports_statistics` across all 5 affected queries (`SiteAggregatorService`, `LanOperationsService`, `SiteLldpTopologyService`).
- **Replaced raw JSON dumps in all 7 Site 360° async tabs with rich structured UI tables & widgets:**
  - `WAN & BGP`: WAN/Uplink interfaces table with speed, In/Out rates, utilization progress bars & errors + BGP Sessions table.
  - `Traffic`: Top 25 interfaces by utilization with formatted bps/Mbps/Gbps, utilization bars, and clickable port graph links.
  - `Compliance & Docs`: Completeness KPI strip with progress bar + Devices Missing Serial table.
  - `Changes`, `Incidents`, `Firmware & Security` (OS matrix + Legacy SNMPv1/v2c exposure), and `Apps & Contacts`: clean structured tables with clickable Device Action drawers.

## v0.3.3 (2026-12-08)

- **Fixed LibreNMS Dark / Night Mode theming:**
  - Switched theme detection to match LibreNMS 25.x/26.x's actual `html.dark` class + `window.siteStyle === 'dark'` + live luminance fallback with `MutationObserver` (previously `body:not(.dark-mode)` forced white cards in dark mode!).
  - Explicitly themed all Bootstrap tables, hover rows, inputs, selects, buttons, tabs, code pills, links, and modals inside Ops Hub for crisp dark and light mode parity.

## v0.3.2 (2026-12-08)

- **Daily Automated LibreNMS Custom Map Sync (`php artisan ops-hub:sync-custom-maps`):**
  - Idempotently creates or updates native LibreNMS Custom Maps (`menu_group = 'Ops Hub Sites'`, `"{Site} — Auto LLDP"`) for every location with active LLDP/CDP topology.
  - **Preserves manual node `(x_pos, y_pos)` positions** by default whenever an engineer adjusts a map in LibreNMS's Custom Map editor (`--reset-layout` recalculates all positions; `--dry-run` previews without writing).
  - Scheduled automatically **daily at 03:15** when **Auto-build & sync LibreNMS Custom Maps daily** is enabled in Ops Hub Settings (or `OPS_HUB_AUTO_SYNC_CUSTOM_MAPS=true`).
  - Fixes LibreNMS Custom Map `width`/`height` pixel suffix (`1200px` / `700px`) and adds a 1-click **Auto-Generate Custom Map from LLDP** button directly inside the Site 360° Custom Map tab.

## v0.3.1 (2026-12-08)

- **Site-Scoped Interactive Hierarchical LLDP/CDP Topology (replaces global LibreNMS `/map/` hairball):**
  - Renders a clean, readable top-down SVG graph strictly scoped to the site's devices + direct upstream peers (`Upstream / Firewall → Core → Access → Edge`), deduplicating bidirectional LLDP/CDP links and aggregating parallel LAG/multi-cable links (`2x 20G · 22%`), with zoom controls and click-to-open Device Actions.
  - Adds a searchable **LLDP/CDP Adjacency Table** right below the diagram (`Local Switch:Port ⇄ Remote Switch:Port`, protocol, speed/util, status/errors).
  - Adds **1-Click Admin "Auto-Generate Custom Map"** to materialize the site's clean hierarchical LLDP/CDP layout as a native LibreNMS Custom Map (`custom_maps` / `custom_map_nodes` / `custom_map_edges`) so engineers can fine-tune positions directly in LibreNMS Custom Maps.
  - Replaces the generic Device Dependencies link with an inline site-scoped Parent → Child dependency table from `device_relationships`.

## v0.3.0 (2026-12-08)

P0 data correctness hardening, 4-subtab Operations redesign, Event Deduplication, Historical Site Health & Unified Endpoint Finder:

- **P0 Data Correctness ("Missing data is never healthy"):**
  - Sites with `0` monitored devices (e.g., all disabled/ignored) now return status `Unmonitored` and score `N/A` (never `100/100 Healthy`).
  - LAN Health modules distinguish missing telemetry (`N/A — No telemetry`) from zero findings (`0`).
  - Default `site_snapshot_ttl` increased to `600s` (2× the 5-minute refresh interval) and Settings validates `TTL >= interval * 60 + 60` to prevent cache gaps.
  - Incidents default to `New` (with persisted `Start Investigation` lifecycle button in `ops_hub_incident_states`), display explicit `escalation_reason`, and separate `Confirmed symptom` from `Probable root cause` (unknown for single-device outages).
  - MySQL latency now displays 2-decimal precision (e.g., `0.42 ms` instead of `0 ms`) and Queue monitoring explicitly reports the active queue driver (`sync`/`database`/`redis`) rather than fake `0/0`.
- **Overview KPI Refinement & Contrast Polish:**
  - 6 operationally separated KPIs: **Registered sites** (`healthy / affected / unmonitored`), **Availability**, **Monitoring coverage** (`%` + disabled/ignored count), **Active incidents**, **LAN health findings** (excluding backups), and **Backup / Inventory findings**.
  - Shows actual snapshot data age and improved contrast for secondary labels and inactive tabs.
- **Operations 4-Subtab Redesign (`/plugin/ops-hub/operations`):**
  - **LAN Health:** Clean 3-column card grid covering Uplinks, NAC, Flapping ports, PoE, Optical RX, STP, **LACP**, **Switch stacks**, **PSU redundancy**, and Backups — with click-to-inspect detection criteria & recommended actions.
  - **Event & Change Timeline:** Deduplicated & grouped by default (preserving all raw events inside expandable groups + `Raw events` toggle + category/site/time filters).
  - **Monitoring Infrastructure:** Dedicated full-width distributed poller, MySQL, queue, cache, disk & heartbeat view.
  - **Unified Endpoint Finder:** Single-search IP/MAC locator across LibreNMS ARP, switch FDB (deprioritizing LLDP/CDP trunks), VLANs, and 802.1X NAC.
- **Historical Site Health (`ops_hub_site_health_history`):**
  - Records periodic site health snapshots during `ops-hub:refresh` (30-day retention) and renders a zero-CDN 24h SVG trend chart on Site 360°.

## v0.2.0 (2026-12-08)

Major **NOC Command Center 2.0** redesign & live data accuracy fixes:

- **Reconciled Device Counts & Role-Weighted Site Health Scoring 2.0:**
  - Explicitly separates `monitored` (`online + down`), `disabled`, and `ignored` devices so counts reconcile 100% and disabled devices never distort site availability.
  - Role-weighted scoring (`Core/Dist 35%`, `Access 20%`, `Alerts 20%`, `Uplinks 10%`, `Resources 5%`, `Backup/Config 5%`, `Data Freshness 5%`) with hard operational overrides (`Core switch down → Critical`, `Active critical alert → at least Degraded`, `Stale monitoring → Unknown`, `Maintenance → Maintenance`) and explainable SVG donut + per-factor bar breakdown.
- **Full-Width Problems-First NOC Command Center:**
  - Clean 5-tab navigation (`Overview | Sites | Incidents | Operations | Integrations`), fluid full-width container, Compact Mode & NOC Wallboard toggles, 6 clickable KPI cards, affected-only `Sites requiring attention` (with Primary Issue, Since, and `Show healthy sites` toggle), AI Investigation Center, LAN Operational Health summary, and compact 3-column Network Operations Tools grid.
- **Site 360° + LibreNMS Custom Maps Integration:**
  - Auto-discovers LibreNMS Custom Maps (`custom_map_nodes.device_id`) per site + admin manual map linking (`ops_hub_site_maps`), with 4 Topology modes (**Custom Map**, **Logical view**, **Discovered LLDP/CDP**, **Device dependencies**) and `"Edit in Custom Maps ↗"`.
  - 2×3 contextual quick actions + reusable **10-Action Cross-Integration Device Drawer** everywhere in Ops Hub.
- **Global Site Heatmap (Air-Gap Friendly):**
  - Dense green/amber/red/gray clickable site tiles grouped by Region/Prefix, Status, or Flat grid on `/plugin/ops-hub/sites`.
- **Incidents & Global Shift Handover (`/plugin/ops-hub/incidents`):**
  - Site-correlated incidents preserving raw alerts + follow-the-sun shift handover notes (`EMEA → Americas`, `Americas → APAC`, `APAC → EMEA`), active maintenance windows, and Markdown brief export.
- **LAN Operations, Change Timeline & Monitoring-the-Monitoring (`/plugin/ops-hub/operations`):**
  - Proportional LAN Health bars (Uplinks, NAC, Flapping, PoE, Low Optical RX, STP, Outdated backups) with inline drill-down, unified filterable Change Timeline, and LibreNMS Infrastructure Health (distributed pollers, MySQL latency, Redis/cache, overdue devices, queue/failed jobs, disk space).
- **Integration Health 2.0 & Contextual `Ctrl+K` Command Palette:**
  - Separate Connectivity, Authentication, and Functional check badges; 5 states (`Operational`, `Degraded`, `Unavailable`, `Disabled`, `Unknown`) with disabled excluded from scoring; contextual `Action` rows inside `Ctrl+K`.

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

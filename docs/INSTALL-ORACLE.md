# Oracle Server Installation Manual — LibreNMS Ops Hub

This guide covers installing `community/librenms-ops-hub` on your **Oracle Cloud / Oracle Linux (8/9)** or **Ubuntu** LibreNMS server where you have SSH access.

---

## Prerequisites

- **LibreNMS 25.x / 26.x** installed in `/opt/librenms`
- **PHP 8.2+** with `curl`, `mbstring`, `json`, `pdo_mysql` (already required by LibreNMS)
- Outbound HTTPS access from the server to `https://github.com` (for Composer VCS fetch)

Check your environment first as the `librenms` user:

```bash
sudo -iu librenms
cd /opt/librenms
php -v
./lnms --version
```

---

## Step 1: Install the Plugin

Run **as the `librenms` user** (never run `./lnms` or `composer` as `root`):

```bash
cd /opt/librenms

# Point Composer at the GitHub repo (no-api avoids GitHub's 60/hr unauthenticated rate limit)
composer config --global repositories.librenms-ops-hub '{"type":"vcs","url":"https://github.com/paulierco/librenms-ops-hub.git","no-api":true}'

# Install v0.1.0
./lnms plugin:add community/librenms-ops-hub 0.1.0

# Enable the plugin
./lnms plugin:enable ops-hub
```

---

## Step 2: Run Database Migrations (Recommended for 600+ Sites / HA)

Ops Hub works immediately with JSON file storage, **and** ships 3 indexed MySQL/MariaDB tables (`ops_hub_tools`, `ops_hub_site_snapshots`, `ops_hub_integration_health`) for fast multi-node / 10,000-device scale:

```bash
cd /opt/librenms
php artisan migrate --force
```

---

## Step 3: Clear Laravel Caches & Verify Storage Permissions

```bash
cd /opt/librenms
php artisan config:clear
php artisan view:clear
php artisan route:clear

# Ensure upload/snapshot directory exists and is writable by librenms/web user
mkdir -p /opt/librenms/storage/app/librenms-ops-hub/logos
chmod 775 /opt/librenms/storage/app/librenms-ops-hub /opt/librenms/storage/app/librenms-ops-hub/logos
```

### Oracle Linux (SELinux Enforcing) Note
If SELinux is enforcing on Oracle Linux 8/9 and you upload Launchpad tool logos, ensure the storage directory has the standard LibreNMS web-writable context:

```bash
sudo semanage fcontext -a -t httpd_sys_rw_content_t "/opt/librenms/storage/app/librenms-ops-hub(/.*)?"
sudo restorecon -Rv /opt/librenms/storage/app/librenms-ops-hub
```

---

## Step 4: Run the Initial Refresh

Populate your site snapshots and run the first integration health probe:

```bash
cd /opt/librenms
php artisan ops-hub:refresh
```

Verify the health CLI output:

```bash
php artisan ops-hub:check-health
```

---

## Step 5: Verify Background Scheduler (Automatic 5-Minute Refreshes)

Ops Hub automatically registers `ops-hub:refresh` inside LibreNMS's built-in Laravel scheduler (every 5 minutes by default, protected by a distributed cache lock for multi-node clusters).

Confirm LibreNMS's scheduler cron is running on your server (usually `/etc/cron.d/librenms` or `librenms-scheduler.timer`):

```bash
php artisan schedule:list | grep ops-hub
```

If you prefer an explicit standalone cron entry on a dedicated poller/web node:

```cron
*/5 * * * * librenms /usr/bin/php /opt/librenms/artisan ops-hub:refresh >/dev/null 2>&1
```

---

## Step 6: Configure Your Launchpad & Integrations in the UI

1. Open LibreNMS in your browser.
2. Go to **Overview → Plugins → Ops Hub — Command Center** (or `/plugin/ops-hub`).
3. Click **Settings & Tools** (`/plugin/ops-hub/settings`):
   - Add your external tools (FortiManager, ServiceNow, Grafana, vCenter, ISP Portals, etc.) with **uploaded logos/pictures**, categories, optional **Site Deep-Link Templates** (e.g. `https://servicenow.corp/incidents?location={{site}}`), and optional **Live status dots**.
   - Select your authoritative Sources of Truth (e.g., **Nautobot Golden Config** for compliance, **Nautobot DLM** for firmware lifecycle).
   - Optionally add URLs for **Local LLM**, **MCP Gateway**, and **Oxidized** so they appear on the Integration Health Dashboard.
4. Click **Integration Health** → **Probe All Now** to verify every plugin and external tool.

---

## Optional: Scaling for 10,000 Devices / 600 Sites (HA Cluster)

1. **Use Redis for Cache & Locks** in `/opt/librenms/.env`:
   ```dotenv
   CACHE_DRIVER=redis
   OPS_HUB_STORAGE_DRIVER=database
   OPS_HUB_SITE_SNAPSHOT_TTL=180
   OPS_HUB_SCHEDULE_INTERVAL=5
   ```
2. **Sync Nautobot Locations into LibreNMS** (if you use `librenms-nautobot`):
   ```bash
   php artisan nautobot:sync-locations
   ```
3. **Hook Into External Monitoring (Nagios / Prometheus):**
   - Nagios/Icinga command:
     ```bash
     sudo -u librenms php /opt/librenms/artisan ops-hub:check-health --nagios
     ```
   - Prometheus scrape endpoint (with a LibreNMS API Sanctum bearer token):
     `GET https://your-librenms.example.com/api/v1/ops-hub/metrics`

---

## Troubleshooting

- **Plugin doesn't appear under Overview → Plugins:**
  Run `./lnms plugin:enable ops-hub` and `php artisan config:clear && php artisan view:clear && php artisan route:clear`.
- **Upgrading fails with Composer cache mismatch:**
  ```bash
  composer clear-cache
  ./lnms plugin:add community/librenms-ops-hub <version>
  php artisan config:clear && php artisan view:clear && php artisan route:clear
  ```
- **Self-signed TLS certificates on internal tools show "Down" on probes:**
  In **Settings & Tools**, uncheck **Verify TLS certificates on probes** (or set `OPS_HUB_PROBE_VERIFY_SSL=false` in `.env`).

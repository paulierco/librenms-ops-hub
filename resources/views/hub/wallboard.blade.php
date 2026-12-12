<!DOCTYPE html>
<html lang="en" class="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>NOC Wallboard — LibreNMS Ops Hub</title>
    <style>
        :root {
            --wb-bg: #080c14;
            --wb-surface: #111827;
            --wb-surface-2: #161f30;
            --wb-border: #253046;
            --wb-text: #f8fafc;
            --wb-muted: #94a3b8;
            --wb-ok: #10b981;
            --wb-warn: #f59e0b;
            --wb-crit: #ef4444;
            --wb-info: #3b82f6;
        }
        * { box-sizing: border-box; }
        html, body {
            margin: 0;
            padding: 0;
            min-height: 100vh;
            background: var(--wb-bg);
            color: var(--wb-text);
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            font-size: 16px;
            line-height: 1.45;
            -webkit-font-smoothing: antialiased;
        }
        /* Reduced animations by default for 24/7 NOC displays */
        *, *::before, *::after {
            animation-duration: 0.01ms !important;
            animation-iteration-count: 1 !important;
            transition-duration: 120ms !important;
        }
        .wb-shell {
            display: flex;
            flex-direction: column;
            min-height: 100vh;
            padding: 16px 22px 20px;
            gap: 14px;
        }
        .wb-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
            padding: 12px 18px;
            background: var(--wb-surface);
            border: 1px solid var(--wb-border);
            border-radius: 12px;
        }
        .wb-brand {
            display: flex;
            align-items: center;
            gap: 12px;
        }
        .wb-title {
            font-size: 22px;
            font-weight: 800;
            letter-spacing: -0.01em;
        }
        .wb-subtitle {
            font-size: 13px;
            color: var(--wb-muted);
        }
        .wb-controls {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 8px;
        }
        .wb-btn, .wb-select {
            background: var(--wb-surface-2);
            color: var(--wb-text);
            border: 1px solid var(--wb-border);
            border-radius: 8px;
            padding: 7px 12px;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .wb-btn:hover, .wb-select:hover { border-color: var(--wb-info); }
        .wb-btn.active {
            background: #1d4ed8;
            border-color: #3b82f6;
            color: #ffffff;
        }
        .wb-clocks {
            display: flex;
            align-items: center;
            gap: 14px;
            font-variant-numeric: tabular-nums;
        }
        .wb-clock-box {
            text-align: right;
            line-height: 1.2;
        }
        .wb-clock-val {
            font-size: 20px;
            font-weight: 800;
            letter-spacing: 0.02em;
        }
        .wb-clock-lbl {
            font-size: 11px;
            color: var(--wb-muted);
            text-transform: uppercase;
            letter-spacing: 0.06em;
        }
        .wb-status-bar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
            padding: 9px 16px;
            border-radius: 10px;
            background: var(--wb-surface);
            border: 1px solid var(--wb-border);
            font-size: 13.5px;
        }
        .wb-status-bar.stale {
            border-color: rgba(245, 158, 11, 0.55);
            background: rgba(120, 53, 15, 0.28);
        }
        .wb-status-bar.disconnected {
            border-color: rgba(239, 68, 68, 0.65);
            background: rgba(127, 29, 29, 0.35);
        }
        .wb-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 3px 10px;
            border-radius: 999px;
            font-size: 12.5px;
            font-weight: 700;
            white-space: nowrap;
        }
        .wb-b-ok { background: rgba(16, 185, 129, 0.16); color: #34d399; border: 1px solid rgba(16, 185, 129, 0.4); }
        .wb-b-warn { background: rgba(245, 158, 11, 0.16); color: #fbbf24; border: 1px solid rgba(245, 158, 11, 0.4); }
        .wb-b-crit { background: rgba(239, 68, 68, 0.18); color: #f87171; border: 1px solid rgba(239, 68, 68, 0.45); }
        .wb-b-info { background: rgba(59, 130, 246, 0.18); color: #60a5fa; border: 1px solid rgba(59, 130, 246, 0.45); }
        .wb-b-muted { background: rgba(148, 163, 184, 0.14); color: #cbd5e1; border: 1px solid var(--wb-border); }
        .wb-dot { width: 9px; height: 9px; border-radius: 50%; display: inline-block; }
        .wb-dot-ok { background: var(--wb-ok); }
        .wb-dot-warn { background: var(--wb-warn); }
        .wb-dot-crit { background: var(--wb-crit); }

        .wb-kpi-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
            gap: 14px;
        }
        .wb-kpi {
            background: var(--wb-surface);
            border: 1px solid var(--wb-border);
            border-radius: 12px;
            padding: 16px 20px;
            border-left-width: 5px;
        }
        .wb-kpi-lbl {
            font-size: 13px;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            color: var(--wb-muted);
            font-weight: 700;
        }
        .wb-kpi-val {
            font-size: 42px;
            font-weight: 800;
            line-height: 1.1;
            margin: 6px 0 4px;
            font-variant-numeric: tabular-nums;
        }
        .wb-kpi-sub {
            font-size: 13.5px;
            color: var(--wb-muted);
        }

        .wb-grid-2 {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 16px;
            flex: 1;
        }
        @media (max-width: 1080px) {
            .wb-grid-2 { grid-template-columns: 1fr; }
        }
        .wb-card {
            background: var(--wb-surface);
            border: 1px solid var(--wb-border);
            border-radius: 12px;
            padding: 18px 20px;
            display: flex;
            flex-direction: column;
            gap: 12px;
        }
        .wb-card-hdr {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
            padding-bottom: 10px;
            border-bottom: 1px solid var(--wb-border);
        }
        .wb-card-title {
            font-size: 19px;
            font-weight: 800;
            margin: 0;
        }
        .wb-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 15px;
        }
        .wb-table th {
            text-align: left;
            color: var(--wb-muted);
            font-size: 12px;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            padding: 8px 10px;
            border-bottom: 1px solid var(--wb-border);
        }
        .wb-table td {
            padding: 10px;
            border-bottom: 1px solid rgba(37, 48, 70, 0.7);
            vertical-align: middle;
        }
        .wb-row-list {
            display: flex;
            flex-direction: column;
            gap: 10px;
        }
        .wb-item {
            background: var(--wb-surface-2);
            border: 1px solid var(--wb-border);
            border-radius: 10px;
            padding: 12px 14px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
        }
        .wb-item-title {
            font-size: 16px;
            font-weight: 700;
        }
        .wb-item-meta {
            font-size: 13px;
            color: var(--wb-muted);
            margin-top: 2px;
        }
        .wb-empty {
            padding: 28px 16px;
            text-align: center;
            color: var(--wb-muted);
            font-size: 15px;
            border: 1px dashed var(--wb-border);
            border-radius: 10px;
        }
        .wb-monitor-panel { display: none; flex-direction: column; gap: 14px; flex: 1; }
        .wb-monitor-panel.active { display: flex; }
        .wb-metric-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(160px, 1fr));
            gap: 10px;
        }
        .wb-metric-tile {
            background: var(--wb-surface-2);
            border: 1px solid var(--wb-border);
            border-radius: 10px;
            padding: 14px 16px;
        }
        .wb-metric-tile-val {
            font-size: 32px;
            font-weight: 800;
            font-variant-numeric: tabular-nums;
            margin: 4px 0;
        }
    </style>
</head>
<body>
<div class="wb-shell" id="wbShell">
    {{-- Top NOC Bar --}}
    <header class="wb-header">
        <div class="wb-brand">
            <div>
                <div class="wb-title">LibreNMS NOC Wallboard</div>
                <div class="wb-subtitle" id="wbMonitorSubtitle">Monitor {{ $initialMonitor }} — Global Site Health &amp; Critical Incidents</div>
            </div>
        </div>

        <div class="wb-controls">
            <button type="button" class="wb-btn wb-mon-btn {{ $initialMonitor === 1 ? 'active' : '' }}" data-monitor="1">M1: Site Health</button>
            <button type="button" class="wb-btn wb-mon-btn {{ $initialMonitor === 2 ? 'active' : '' }}" data-monitor="2">M2: Investigations</button>
            <button type="button" class="wb-btn wb-mon-btn {{ $initialMonitor === 3 ? 'active' : '' }}" data-monitor="3">M3: Capacity &amp; Perf</button>
            <button type="button" class="wb-btn wb-mon-btn {{ $initialMonitor === 4 ? 'active' : '' }}" data-monitor="4">M4: Changes &amp; Health</button>

            <select id="wbRegionSelect" class="wb-select" aria-label="Regional filter">
                <option value="">All Regions</option>
                @foreach($payload['regions'] ?? [] as $reg)
                    <option value="{{ $reg }}" {{ strcasecmp($initialRegion, (string) $reg) === 0 ? 'selected' : '' }}>{{ $reg }}</option>
                @endforeach
            </select>

            <select id="wbRotateSelect" class="wb-select" aria-label="Auto-rotation interval">
                <option value="0" {{ $initialRotate === 0 ? 'selected' : '' }}>Rotate: Off</option>
                <option value="15" {{ $initialRotate === 15 ? 'selected' : '' }}>Rotate: 15s</option>
                <option value="30" {{ $initialRotate === 30 ? 'selected' : '' }}>Rotate: 30s</option>
                <option value="60" {{ $initialRotate === 60 ? 'selected' : '' }}>Rotate: 60s</option>
            </select>

            <button type="button" class="wb-btn" id="wbFullscreenBtn" title="Toggle Fullscreen (F)">Fullscreen</button>
            <a href="{{ $hubUrl }}" class="wb-btn" title="Exit Wallboard">Exit</a>
        </div>

        <div class="wb-clocks">
            <div class="wb-clock-box">
                <div class="wb-clock-val" id="wbClockUtc">--:--:--</div>
                <div class="wb-clock-lbl">UTC Time</div>
            </div>
            <div class="wb-clock-box">
                <div class="wb-clock-val" id="wbClockLocal">--:--:--</div>
                <div class="wb-clock-lbl">Local Time</div>
            </div>
        </div>
    </header>

    {{-- Visible Data Freshness & Connection Status Bar --}}
    <div class="wb-status-bar {{ !empty($payload['data_freshness']['stale']) ? 'stale' : '' }}" id="wbStatusBar">
        <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap">
            <span class="wb-badge wb-b-ok" id="wbConnBadge"><span class="wb-dot wb-dot-ok"></span> Live</span>
            <span id="wbFreshnessText">
                Data age: <strong>{{ $payload['data_freshness']['age_human'] ?? 'just now' }}</strong>
                &middot; Last sync: <strong>{{ $payload['updated_at'] ?? '—' }}</strong>
            </span>
        </div>
        <div style="display:flex;align-items:center;gap:12px;color:var(--wb-muted);font-size:13px">
            <span id="wbRegionLabel">Scope: <strong>{{ $initialRegion !== '' ? $initialRegion : 'All Regions' }}</strong></span>
            <span id="wbRotateStatus">{{ $initialRotate > 0 ? 'Auto-rotate every '.$initialRotate.'s' : 'Pinned view' }}</span>
        </div>
    </div>

    {{-- Monitor 1: Global Site Health & Critical Incidents --}}
    <section class="wb-monitor-panel {{ $initialMonitor === 1 ? 'active' : '' }}" data-panel="1" id="wbPanel1">
        <div class="wb-kpi-grid" id="wbM1Kpis"></div>
        <div class="wb-grid-2">
            <div class="wb-card">
                <div class="wb-card-hdr">
                    <h2 class="wb-card-title">Affected Sites</h2>
                    <span class="wb-badge wb-b-warn" id="wbM1SitesBadge">0 affected</span>
                </div>
                <div id="wbM1SitesBody"></div>
            </div>
            <div class="wb-card">
                <div class="wb-card-hdr">
                    <h2 class="wb-card-title">Critical &amp; Priority Incidents</h2>
                    <span class="wb-badge wb-b-crit" id="wbM1IncBadge">0 active</span>
                </div>
                <div id="wbM1IncBody" class="wb-row-list"></div>
            </div>
        </div>
    </section>

    {{-- Monitor 2: Active Investigations & Affected Topology --}}
    <section class="wb-monitor-panel {{ $initialMonitor === 2 ? 'active' : '' }}" data-panel="2" id="wbPanel2">
        <div class="wb-grid-2">
            <div class="wb-card">
                <div class="wb-card-hdr">
                    <h2 class="wb-card-title">Active Incident Investigations</h2>
                    <span class="wb-badge wb-b-info" id="wbM2InvBadge">0 open</span>
                </div>
                <div id="wbM2InvBody" class="wb-row-list"></div>
            </div>
            <div class="wb-card">
                <div class="wb-card-hdr">
                    <h2 class="wb-card-title">Affected Topology &amp; LAN Blast Radius</h2>
                    <span class="wb-badge wb-b-warn" id="wbM2TopoBadge">0 sites</span>
                </div>
                <div class="wb-metric-grid" id="wbM2TopoMetrics"></div>
                <div id="wbM2TopoSites" class="wb-row-list"></div>
            </div>
        </div>
    </section>

    {{-- Monitor 3: Traffic, Capacity & Infrastructure Performance --}}
    <section class="wb-monitor-panel {{ $initialMonitor === 3 ? 'active' : '' }}" data-panel="3" id="wbPanel3">
        <div class="wb-kpi-grid" id="wbM3Kpis"></div>
        <div class="wb-grid-2">
            <div class="wb-card">
                <div class="wb-card-hdr">
                    <h2 class="wb-card-title">LAN &amp; Switching Operational Breakdown</h2>
                    <span class="wb-badge wb-b-info" id="wbM3LanBadge">0 findings</span>
                </div>
                <div class="wb-metric-grid" id="wbM3LanGrid"></div>
            </div>
            <div class="wb-card">
                <div class="wb-card-hdr">
                    <h2 class="wb-card-title">Infrastructure &amp; Platform SLO Performance (24h)</h2>
                    <span class="wb-badge wb-b-ok">P95 Latency</span>
                </div>
                <div id="wbM3PerfBody"></div>
            </div>
        </div>
    </section>

    {{-- Monitor 4: Upcoming Changes & Integration Health --}}
    <section class="wb-monitor-panel {{ $initialMonitor === 4 ? 'active' : '' }}" data-panel="4" id="wbPanel4">
        <div class="wb-kpi-grid" id="wbM4Kpis"></div>
        <div class="wb-grid-2">
            <div class="wb-card">
                <div class="wb-card-hdr">
                    <h2 class="wb-card-title">Integration Health &amp; Evidence Coverage</h2>
                    <span class="wb-badge wb-b-ok" id="wbM4ImpactBadge">100% coverage</span>
                </div>
                <div id="wbM4ImpactBanner"></div>
                <div id="wbM4IntBody" class="wb-row-list"></div>
            </div>
            <div class="wb-card">
                <div class="wb-card-hdr">
                    <h2 class="wb-card-title">Maintenance Windows &amp; Shift Handover</h2>
                    <span class="wb-badge wb-b-info" id="wbM4ChgBadge">0 active</span>
                </div>
                <div id="wbM4MaintBody" class="wb-row-list"></div>
                <div id="wbM4NotesBody" class="wb-row-list"></div>
            </div>
        </div>
    </section>
</div>

<script>
(function() {
    const DATA_URL = @json($dataUrl);
    const MONITOR_TITLES = {
        1: 'Monitor 1 — Global Site Health & Critical Incidents',
        2: 'Monitor 2 — Active Investigations & Affected Topology',
        3: 'Monitor 3 — Traffic, Capacity & Infrastructure Performance',
        4: 'Monitor 4 — Upcoming Changes & Integration Health'
    };

    let currentMonitor = {{ (int) $initialMonitor }};
    let rotateSeconds = {{ (int) $initialRotate }};
    let currentRegion = @json($initialRegion);
    let latestData = @json($payload);
    let rotateTimer = null;
    let pollTimer = null;
    let retryDelayMs = 15000;

    function esc(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function updateClocks() {
        const now = new Date();
        const pad = (n) => String(n).padStart(2, '0');
        document.getElementById('wbClockUtc').textContent =
            pad(now.getUTCHours()) + ':' + pad(now.getUTCMinutes()) + ':' + pad(now.getUTCSeconds());
        document.getElementById('wbClockLocal').textContent =
            pad(now.getHours()) + ':' + pad(now.getMinutes()) + ':' + pad(now.getSeconds());
    }
    updateClocks();
    setInterval(updateClocks, 1000);

    function statusBadgeClass(st) {
        const v = String(st || '').toLowerCase();
        if (v === 'critical' || v === 'unavailable' || v === 'down') return 'wb-b-crit';
        if (v === 'degraded' || v === 'warning' || v === 'partially_operational') return 'wb-b-warn';
        if (v === 'healthy' || v === 'operational' || v === 'ok') return 'wb-b-ok';
        return 'wb-b-muted';
    }

    function setMonitor(num, syncUrl) {
        currentMonitor = Math.min(4, Math.max(1, Number(num) || 1));
        document.querySelectorAll('.wb-monitor-panel').forEach((p) => {
            p.classList.toggle('active', Number(p.dataset.panel) === currentMonitor);
        });
        document.querySelectorAll('.wb-mon-btn').forEach((b) => {
            b.classList.toggle('active', Number(b.dataset.monitor) === currentMonitor);
        });
        document.getElementById('wbMonitorSubtitle').textContent = MONITOR_TITLES[currentMonitor] || '';
        if (syncUrl !== false) updateUrlParams();
    }

    function updateUrlParams() {
        try {
            const url = new URL(window.location.href);
            url.searchParams.set('monitor', String(currentMonitor));
            if (rotateSeconds > 0) url.searchParams.set('rotate', String(rotateSeconds));
            else url.searchParams.delete('rotate');
            if (currentRegion) url.searchParams.set('region', currentRegion);
            else url.searchParams.delete('region');
            window.history.replaceState({}, '', url.toString());
        } catch (e) {}
    }

    function resetRotationTimer() {
        if (rotateTimer) {
            clearInterval(rotateTimer);
            rotateTimer = null;
        }
        const lbl = document.getElementById('wbRotateStatus');
        if (rotateSeconds > 0) {
            lbl.textContent = 'Auto-rotate every ' + rotateSeconds + 's';
            rotateTimer = setInterval(() => {
                setMonitor((currentMonitor % 4) + 1, true);
            }, rotateSeconds * 1000);
        } else {
            lbl.textContent = 'Pinned view';
        }
    }

    function renderAll(d) {
        if (!d) return;

        // Freshness & Region
        const bar = document.getElementById('wbStatusBar');
        const fresh = d.data_freshness || {};
        bar.classList.toggle('stale', Boolean(fresh.stale));
        document.getElementById('wbFreshnessText').innerHTML =
            'Data age: <strong>' + esc(fresh.age_human || 'just now') + '</strong>' +
            (fresh.stale ? ' <span class="wb-badge wb-b-warn" style="margin-left:6px">STALE DATA</span>' : '') +
            ' &middot; Last sync: <strong>' + esc(d.updated_at || '—') + '</strong>';
        document.getElementById('wbRegionLabel').innerHTML =
            'Scope: <strong>' + esc(currentRegion || 'All Regions') + '</strong>';

        // Monitor 1
        const m1 = d.monitor_1 || {};
        document.getElementById('wbM1Kpis').innerHTML =
            kpiCard('Sites Healthy', (d.sites_healthy || 0) + ' / ' + (d.sites_total || 0), (d.sites_affected || 0) + ' affected · ' + (d.sites_critical || 0) + ' critical', (d.sites_critical || 0) > 0 ? '#ef4444' : ((d.sites_affected || 0) > 0 ? '#f59e0b' : '#10b981')) +
            kpiCard('Device Availability', (d.online_pct ?? 100) + '%', (d.devices_online || 0) + ' online · ' + (d.devices_down || 0) + ' down', (d.devices_down || 0) > 0 ? '#ef4444' : '#10b981') +
            kpiCard('Active Incidents', String(d.incidents_total || 0), (d.incidents_critical || 0) + ' critical', (d.incidents_critical || 0) > 0 ? '#ef4444' : '#3b82f6') +
            kpiCard('Integrations', (d.integrations_operational || 0) + ' / ' + (d.integrations_active || 0), (d.integrations_degraded || 0) + ' degraded · ' + (d.integrations_down || 0) + ' down', (d.integrations_down || 0) > 0 ? '#ef4444' : ((d.integrations_degraded || 0) > 0 ? '#f59e0b' : '#10b981'));

        const affSites = m1.affected_sites || [];
        document.getElementById('wbM1SitesBadge').textContent = affSites.length + ' affected';
        document.getElementById('wbM1SitesBody').innerHTML = affSites.length === 0
            ? '<div class="wb-empty">All monitored sites are healthy.</div>'
            : '<table class="wb-table"><thead><tr><th>Site</th><th>Status</th><th>Score</th><th>Down</th><th>Alerts</th></tr></thead><tbody>' +
              affSites.map((s) =>
                  '<tr><td><strong>' + esc(s.location_name) + '</strong></td>' +
                  '<td><span class="wb-badge ' + statusBadgeClass(s.status) + '">' + esc(String(s.status || '').toUpperCase()) + '</span></td>' +
                  '<td>' + (s.health_score != null ? esc(s.health_score) + '/100' : 'N/A') + '</td>' +
                  '<td style="color:' + (s.devices_down > 0 ? '#f87171' : '#94a3b8') + ';font-weight:700">' + esc(s.devices_down) + '</td>' +
                  '<td>' + esc(s.alerts_active) + '</td></tr>'
              ).join('') + '</tbody></table>';

        const critInc = m1.critical_incidents || [];
        document.getElementById('wbM1IncBadge').textContent = critInc.length + ' active';
        document.getElementById('wbM1IncBody').innerHTML = critInc.length === 0
            ? '<div class="wb-empty">No active critical incidents.</div>'
            : critInc.map((i) =>
                '<div class="wb-item"><div><div class="wb-item-title">' + esc(i.title) + '</div>' +
                '<div class="wb-item-meta">' + esc(i.site_name) + ' &middot; ' + esc(i.category) + ' &middot; Owner: ' + esc(i.owner) + ' &middot; ' + esc(i.duration_human) + '</div></div>' +
                '<span class="wb-badge ' + statusBadgeClass(i.severity) + '">' + esc(String(i.severity || '').toUpperCase()) + '</span></div>'
            ).join('');

        // Monitor 2
        const m2 = d.monitor_2 || {};
        const invs = m2.investigations || [];
        document.getElementById('wbM2InvBadge').textContent = invs.length + ' open';
        document.getElementById('wbM2InvBody').innerHTML = invs.length === 0
            ? '<div class="wb-empty">No active incident investigations.</div>'
            : invs.map((i) =>
                '<div class="wb-item"><div><div class="wb-item-title">' + esc(i.title) + '</div>' +
                '<div class="wb-item-meta">' + esc(i.site_name) + ' &middot; ' + esc(i.affected_devices) + ' device(s) &middot; ' + esc(i.alert_count) + ' alert(s) &middot; State: ' + esc(i.state) + '</div></div>' +
                '<span class="wb-badge ' + statusBadgeClass(i.severity) + '">' + esc(i.owner) + '</span></div>'
            ).join('');

        const topo = m2.affected_topology || {};
        document.getElementById('wbM2TopoBadge').textContent = (topo.affected_sites_count || 0) + ' affected sites';
        document.getElementById('wbM2TopoMetrics').innerHTML =
            metricTile('Uplink Issues', topo.uplinks || 0, (topo.uplinks || 0) > 0 ? '#f59e0b' : '#10b981') +
            metricTile('LACP Degraded', topo.lacp || 0, (topo.lacp || 0) > 0 ? '#ef4444' : '#10b981') +
            metricTile('STP Events', topo.stp || 0, (topo.stp || 0) > 0 ? '#f59e0b' : '#10b981') +
            metricTile('Flapping Ports', topo.flapping || 0, (topo.flapping || 0) > 0 ? '#f59e0b' : '#10b981');

        const m2Sites = m2.affected_sites || [];
        document.getElementById('wbM2TopoSites').innerHTML = m2Sites.length === 0
            ? '<div class="wb-empty">No topology-impacted sites.</div>'
            : m2Sites.map((s) =>
                '<div class="wb-item"><div><div class="wb-item-title">' + esc(s.location_name) + '</div>' +
                '<div class="wb-item-meta">' + esc(s.devices_online) + ' online · ' + esc(s.devices_down) + ' down · ' + esc(s.alerts_active) + ' alerts</div></div>' +
                '<span class="wb-badge ' + statusBadgeClass(s.status) + '">' + esc(String(s.status || '').toUpperCase()) + '</span></div>'
            ).join('');

        // Monitor 3
        const m3 = d.monitor_3 || {};
        const lb = m3.lan_breakdown || {};
        document.getElementById('wbM3Kpis').innerHTML =
            kpiCard('Monitoring Coverage', (d.coverage_pct ?? 100) + '%', (d.devices_monitored || 0) + ' of ' + (d.devices_total || 0) + ' devices', '#3b82f6') +
            kpiCard('LAN Operational Findings', String(m3.lan_findings_total || 0), 'Uplinks, LACP, STP, Flapping & Stacks', (m3.lan_findings_total || 0) > 0 ? '#f59e0b' : '#10b981') +
            kpiCard('Config Backup Coverage', lb.backup_coverage_pct != null ? (lb.backup_coverage_pct + '%') : 'N/A', 'Oxidized backup status', '#10b981');

        document.getElementById('wbM3LanBadge').textContent = (m3.lan_findings_total || 0) + ' findings';
        document.getElementById('wbM3LanGrid').innerHTML =
            metricTile('Uplinks', lb.uplinks || 0, '#60a5fa') +
            metricTile('LACP', lb.lacp || 0, '#f59e0b') +
            metricTile('STP', lb.stp || 0, '#f59e0b') +
            metricTile('Flapping Ports', lb.flapping || 0, '#ef4444') +
            metricTile('Switch Stacks', lb.stacks || 0, '#a78bfa');

        const slos = m3.performance_slos || [];
        document.getElementById('wbM3PerfBody').innerHTML = slos.length === 0
            ? '<div class="wb-empty">No 24h SLO latency samples recorded yet.</div>'
            : '<table class="wb-table"><thead><tr><th>Operation</th><th>P95</th><th>Target</th><th>Status</th></tr></thead><tbody>' +
              slos.map((s) => {
                  const ok = s.p95_ms == null || s.p95_ms <= (s.target_ms || 1000);
                  return '<tr><td><strong>' + esc(s.label || s.key) + '</strong></td>' +
                      '<td>' + (s.p95_ms != null ? esc(s.p95_ms) + ' ms' : '—') + '</td>' +
                      '<td class="wb-item-meta">' + esc(s.target_ms || '—') + ' ms</td>' +
                      '<td><span class="wb-badge ' + (ok ? 'wb-b-ok' : 'wb-b-warn') + '">' + (ok ? 'WITHIN SLO' : 'SLOW') + '</span></td></tr>';
              }).join('') + '</tbody></table>';

        // Monitor 4
        const m4 = d.monitor_4 || {};
        const imp = m4.dependency_impact || {};
        const covPct = imp.coverage_pct != null ? imp.coverage_pct : 100;
        document.getElementById('wbM4Kpis').innerHTML =
            kpiCard('Ops Hub State', imp.ops_hub_status === 'operational' ? 'Operational' : (imp.ops_hub_status === 'degraded' ? 'Degraded' : 'Partial'), imp.ops_hub_label || '', imp.ops_hub_status === 'operational' ? '#10b981' : (imp.ops_hub_status === 'degraded' ? '#ef4444' : '#f59e0b')) +
            kpiCard('AI Evidence Coverage', covPct + '%', imp.ai_coverage_label || '', covPct === 100 ? '#10b981' : '#f59e0b') +
            kpiCard('Active Maintenance', String((m4.maintenance_windows || []).length), (m4.handover_notes || []).length + ' open handover note(s)', '#3b82f6');

        const impBadge = document.getElementById('wbM4ImpactBadge');
        impBadge.textContent = covPct + '% coverage';
        impBadge.className = 'wb-badge ' + (covPct === 100 ? 'wb-b-ok' : 'wb-b-warn');

        const affInt = imp.affected_integrations || [];
        document.getElementById('wbM4ImpactBanner').innerHTML = affInt.length === 0
            ? '<div class="wb-item" style="border-color:rgba(16,185,129,.4)"><div><div class="wb-item-title" style="color:#34d399">All active integrations operational</div><div class="wb-item-meta">Ops Hub and AI investigations have full evidence coverage.</div></div><span class="wb-badge wb-b-ok">100%</span></div>'
            : affInt.map((a) =>
                '<div class="wb-item" style="border-color:rgba(239,68,68,.45)"><div><div class="wb-item-title" style="color:#f87171">' + esc(a.name) + ' (' + esc(a.status) + ')</div><div class="wb-item-meta">' + esc((a.consequences || []).join(' · ')) + '</div></div><span class="wb-badge ' + statusBadgeClass(a.status) + '">IMPACT</span></div>'
            ).join('');

        const ints = m4.integrations || [];
        document.getElementById('wbM4IntBody').innerHTML = ints.length === 0
            ? '<div class="wb-empty">No active integrations reported.</div>'
            : ints.map((it) =>
                '<div class="wb-item"><div><div class="wb-item-title">' + esc(it.name) + '</div><div class="wb-item-meta">' + esc(it.summary) + '</div></div>' +
                '<div style="display:flex;align-items:center;gap:8px">' +
                (it.latency_ms != null ? '<span class="wb-item-meta">' + esc(it.latency_ms) + ' ms</span>' : '') +
                '<span class="wb-badge ' + statusBadgeClass(it.status) + '">' + esc(String(it.status || '').toUpperCase()) + '</span></div></div>'
            ).join('');

        const maints = m4.maintenance_windows || [];
        const notes = m4.handover_notes || [];
        document.getElementById('wbM4ChgBadge').textContent = (maints.length + notes.length) + ' items';
        document.getElementById('wbM4MaintBody').innerHTML = maints.length === 0
            ? '<div class="wb-empty">No active maintenance windows.</div>'
            : maints.map((m) =>
                '<div class="wb-item"><div><div class="wb-item-title">' + esc(m.title || m.behavior || 'Maintenance Window') + '</div><div class="wb-item-meta">' + esc(m.notes || m.start || '') + '</div></div><span class="wb-badge wb-b-info">MAINT</span></div>'
            ).join('');
        document.getElementById('wbM4NotesBody').innerHTML = notes.length === 0
            ? ''
            : notes.map((n) =>
                '<div class="wb-item"><div><div class="wb-item-title">' + esc(n.title || n.category || 'Shift Handover Note') + '</div><div class="wb-item-meta">' + esc(n.body || n.note || '') + '</div></div><span class="wb-badge wb-b-warn">HANDOVER</span></div>'
            ).join('');
    }

    function kpiCard(label, val, sub, color) {
        return '<div class="wb-kpi" style="border-left-color:' + color + '">' +
            '<div class="wb-kpi-lbl">' + esc(label) + '</div>' +
            '<div class="wb-kpi-val" style="color:' + color + '">' + esc(val) + '</div>' +
            '<div class="wb-kpi-sub">' + esc(sub) + '</div></div>';
    }

    function metricTile(label, val, color) {
        return '<div class="wb-metric-tile">' +
            '<div class="wb-kpi-lbl">' + esc(label) + '</div>' +
            '<div class="wb-metric-tile-val" style="color:' + color + '">' + esc(val) + '</div></div>';
    }

    function setConnectionState(connected, errMsg) {
        const badge = document.getElementById('wbConnBadge');
        const bar = document.getElementById('wbStatusBar');
        if (connected) {
            badge.className = 'wb-badge wb-b-ok';
            badge.innerHTML = '<span class="wb-dot wb-dot-ok"></span> Live';
            bar.classList.remove('disconnected');
        } else {
            badge.className = 'wb-badge wb-b-crit';
            badge.innerHTML = '<span class="wb-dot wb-dot-crit"></span> Reconnecting' + (errMsg ? ' (' + esc(errMsg) + ')' : '…');
            bar.classList.add('disconnected');
        }
    }

    function scheduleNextPoll(delayMs) {
        if (pollTimer) clearTimeout(pollTimer);
        pollTimer = setTimeout(fetchWallboardData, delayMs);
    }

    function fetchWallboardData() {
        const url = new URL(DATA_URL, window.location.origin);
        if (currentRegion) url.searchParams.set('region', currentRegion);
        fetch(url.toString(), { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
            .then((r) => {
                if (!r.ok) throw new Error('HTTP ' + r.status);
                return r.json();
            })
            .then((data) => {
                latestData = data;
                retryDelayMs = 15000;
                setConnectionState(true);
                renderAll(latestData);
                scheduleNextPoll(15000);
            })
            .catch((err) => {
                setConnectionState(false, err && err.message ? err.message : 'offline');
                retryDelayMs = Math.min(30000, Math.max(5000, Math.round(retryDelayMs * 1.5)));
                scheduleNextPoll(retryDelayMs);
            });
    }

    // Event bindings
    document.querySelectorAll('.wb-mon-btn').forEach((btn) => {
        btn.addEventListener('click', () => setMonitor(Number(btn.dataset.monitor), true));
    });
    document.getElementById('wbRegionSelect').addEventListener('change', (e) => {
        currentRegion = e.target.value || '';
        updateUrlParams();
        fetchWallboardData();
    });
    document.getElementById('wbRotateSelect').addEventListener('change', (e) => {
        rotateSeconds = Math.max(0, Number(e.target.value) || 0);
        updateUrlParams();
        resetRotationTimer();
    });
    document.getElementById('wbFullscreenBtn').addEventListener('click', () => {
        if (!document.fullscreenElement) {
            document.documentElement.requestFullscreen?.().catch(() => {});
        } else {
            document.exitFullscreen?.().catch(() => {});
        }
    });
    document.addEventListener('keydown', (e) => {
        if (e.target && ['INPUT', 'SELECT', 'TEXTAREA'].includes(e.target.tagName)) return;
        if (['1', '2', '3', '4'].includes(e.key)) setMonitor(Number(e.key), true);
        if (e.key === 'f' || e.key === 'F') document.getElementById('wbFullscreenBtn').click();
    });

    // Initial render
    setMonitor(currentMonitor, false);
    renderAll(latestData);
    resetRotationTimer();
    scheduleNextPoll(15000);
})();
</script>
</body>
</html>

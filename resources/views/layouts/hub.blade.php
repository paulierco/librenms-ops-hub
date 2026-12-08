@extends('layouts.librenmsv1')

@section('content')
<style>
/* Light Mode defaults */
.oh-wrap, .oh-modal-bg {
    --oh-card: #ffffff;
    --oh-sub: #f8fafc;
    --oh-border: #e2e8f0;
    --oh-text: #0f172a;
    --oh-muted: #475569;
    --oh-hover: #f1f5f9;
    --oh-input-bg: #ffffff;
    --oh-input-border: #cbd5e1;
    --oh-btn-bg: #f8fafc;
    --oh-btn-border: #cbd5e1;
    --oh-btn-text: #1e293b;
    --oh-code-bg: rgba(15, 23, 42, .06);
    --oh-code-text: #0f172a;
    --oh-link: #2563eb;
}

/* LibreNMS Night Mode (html.dark / window.siteStyle === 'dark' / .oh-dark) */
html.dark .oh-wrap, html.dark .oh-modal-bg,
.dark .oh-wrap, .dark .oh-modal-bg,
body.dark-mode .oh-wrap, body.dark-mode .oh-modal-bg,
[data-theme="dark"] .oh-wrap, [data-theme="dark"] .oh-modal-bg,
.oh-wrap.oh-dark, .oh-modal-bg.oh-dark {
    --oh-card: #1c2026;
    --oh-sub: #14181d;
    --oh-border: #2e3440;
    --oh-text: #f1f5f9;
    --oh-muted: #a6b4c8;
    --oh-hover: rgba(255, 255, 255, .05);
    --oh-input-bg: #111418;
    --oh-input-border: #363e4d;
    --oh-btn-bg: #242932;
    --oh-btn-border: #384050;
    --oh-btn-text: #e2e8f0;
    --oh-code-bg: rgba(148, 163, 184, .14);
    --oh-code-text: #93c5fd;
    --oh-link: #60a5fa;
}

.oh-wrap { width: 100%; max-width: 100%; margin: 0; padding: 12px 20px 28px; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; color: var(--oh-text); }
.oh-wrap.oh-compact { padding: 8px 12px 18px; font-size: 12.5px; }
.oh-wrap.oh-compact .oh-card { padding: 12px 14px; margin-bottom: 10px; }
.oh-wrap.oh-compact .oh-kpi-val { font-size: 22px; }
.oh-wrap.oh-wallboard .oh-hide-wallboard { display: none !important; }
.oh-card { background: var(--oh-card); border: 1px solid var(--oh-border); border-radius: 10px; padding: 16px 18px; margin-bottom: 14px; color: var(--oh-text); }
.oh-sub { background: var(--oh-sub); border: 1px solid var(--oh-border); border-radius: 8px; padding: 12px 14px; color: var(--oh-text); }
.oh-muted { color: var(--oh-muted) !important; }
.oh-wrap a:not(.btn):not(.oh-tab):not(.oh-badge):not(.oh-kpi-card):not(.oh-tool-card):not(.oh-cmd-row):not(.oh-heat-tile):not(.oh-icon-btn) { color: var(--oh-link); }
.oh-wrap code, .oh-modal code { background: var(--oh-code-bg); color: var(--oh-code-text); padding: 1px 5px; border-radius: 4px; }
.oh-wrap kbd, .oh-modal kbd { background: var(--oh-sub); color: var(--oh-muted); border: 1px solid var(--oh-border); box-shadow: none; }

/* Theme-consistent Bootstrap overrides inside Ops Hub */
.oh-wrap .table { color: var(--oh-text); background: transparent !important; }
.oh-wrap .table > thead > tr > th,
.oh-wrap .table > tbody > tr > td { border-color: var(--oh-border) !important; background: transparent !important; color: var(--oh-text); vertical-align: middle; }
.oh-wrap .table-hover > tbody > tr:hover > td { background: var(--oh-hover) !important; }
.oh-wrap .form-control, .oh-modal .form-control { background: var(--oh-input-bg) !important; border-color: var(--oh-input-border) !important; color: var(--oh-text) !important; }
.oh-wrap .form-control::placeholder, .oh-modal .form-control::placeholder { color: var(--oh-muted); opacity: .75; }
.oh-wrap .btn-default, .oh-modal .btn-default { background: var(--oh-btn-bg) !important; border-color: var(--oh-btn-border) !important; color: var(--oh-btn-text) !important; }
.oh-wrap .btn-default:hover, .oh-modal .btn-default:hover { background: var(--oh-hover) !important; border-color: #3b82f6 !important; color: var(--oh-text) !important; }
.oh-wrap .nav-tabs { border-bottom-color: var(--oh-border); }
.oh-wrap .nav-tabs > li > a { color: var(--oh-muted); border: 1px solid transparent; }
.oh-wrap .nav-tabs > li > a:hover { background: var(--oh-hover); border-color: transparent; color: var(--oh-text); }
.oh-wrap .nav-tabs > li.active > a,
.oh-wrap .nav-tabs > li.active > a:focus,
.oh-wrap .nav-tabs > li.active > a:hover { background: var(--oh-sub) !important; color: var(--oh-text) !important; border-color: var(--oh-border) var(--oh-border) transparent !important; }
.oh-wrap hr { border-top-color: var(--oh-border); }

.oh-topbar { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; padding-bottom: 12px; margin-bottom: 14px; border-bottom: 1px solid var(--oh-border); }
.oh-brand { display: flex; align-items: center; gap: 10px; }
.oh-brand h2 { margin: 0; font-size: 20px; font-weight: 700; color: var(--oh-text); }
.oh-tabs { display: flex; gap: 4px; flex-wrap: wrap; align-items: center; }
.oh-tab { display: inline-flex; align-items: center; gap: 6px; padding: 6px 12px; border-radius: 7px; text-decoration: none !important; font-weight: 600; font-size: 13px; color: var(--oh-muted); background: transparent; border: 1px solid transparent; transition: all .12s; }
.oh-tab:hover { color: var(--oh-text); background: var(--oh-hover); }
.oh-tab.active { color: #60a5fa; background: rgba(59,130,246,.14); border-color: rgba(59,130,246,.35); }
.oh-badge { display: inline-flex; align-items: center; gap: 5px; padding: 2px 9px; border-radius: 999px; font-size: 11.5px; font-weight: 600; white-space: nowrap; }
.oh-b-ok { background: rgba(16,185,129,.15); color: #10b981; border: 1px solid rgba(16,185,129,.35); }
.oh-b-warn { background: rgba(245,158,11,.15); color: #f59e0b; border: 1px solid rgba(245,158,11,.35); }
.oh-b-crit { background: rgba(239,68,68,.15); color: #ef4444; border: 1px solid rgba(239,68,68,.35); }
.oh-b-info { background: rgba(59,130,246,.15); color: #60a5fa; border: 1px solid rgba(59,130,246,.35); }
.oh-b-purple { background: rgba(168,85,247,.16); color: #c084fc; border: 1px solid rgba(168,85,247,.35); }
.oh-b-muted { background: rgba(148,163,184,.14); color: var(--oh-muted); border: 1px solid var(--oh-border); }
.oh-kpi-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(195px, 1fr)); gap: 12px; margin-bottom: 14px; }
.oh-kpi-card { display: block; background: var(--oh-card); border: 1px solid var(--oh-border); border-radius: 10px; padding: 14px 16px; text-decoration: none !important; color: var(--oh-text) !important; transition: border-color .15s, transform .1s; }
.oh-kpi-card:hover { border-color: #3b82f6; transform: translateY(-1px); }
.oh-kpi-val { font-size: 28px; font-weight: 700; line-height: 1.15; margin: 4px 0; font-variant-numeric: tabular-nums; }
.oh-bar-track { height: 6px; background: rgba(148,163,184,.2); border-radius: 99px; overflow: hidden; margin: 6px 0; }
.oh-bar-fill { height: 100%; border-radius: 99px; }
.oh-tool-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(210px, 1fr)); gap: 10px; }
.oh-tool-card { display: flex; align-items: center; gap: 10px; padding: 10px 12px; border-radius: 9px; background: var(--oh-sub); border: 1px solid var(--oh-border); text-decoration: none !important; color: var(--oh-text); transition: border-color .15s; }
.oh-tool-card:hover { border-color: #3b82f6; color: var(--oh-text); }
.oh-tool-img { width: 34px; height: 34px; border-radius: 8px; object-fit: contain; background: rgba(255,255,255,.06); padding: 3px; flex-shrink: 0; }
.oh-tool-icon { width: 34px; height: 34px; border-radius: 8px; display: flex; align-items: center; justify-content: center; color: #fff; font-size: 15px; flex-shrink: 0; }
.oh-dot { width: 8px; height: 8px; border-radius: 50%; display: inline-block; flex-shrink: 0; }
.oh-dot-ok { background: #10b981; }
.oh-dot-warn { background: #f59e0b; }
.oh-dot-crit { background: #ef4444; }
.oh-dot-muted { background: #64748b; }
.oh-icon-btn { display: inline-flex; align-items: center; gap: 6px; padding: 6px 10px; border-radius: 7px; border: 1px solid var(--oh-border); background: transparent; color: var(--oh-muted); cursor: pointer; font-size: 12.5px; text-decoration: none !important; }
.oh-icon-btn:hover { color: var(--oh-text); border-color: #3b82f6; }
.oh-modal-bg { position: fixed; inset: 0; background: rgba(0,0,0,.62); z-index: 9999; display: none; align-items: flex-start; justify-content: center; padding: 70px 16px 24px; }
.oh-modal-bg.open { display: flex; }
.oh-modal { width: 100%; max-width: 660px; border-radius: 12px; background: var(--oh-card); border: 1px solid var(--oh-border); padding: 14px; color: var(--oh-text); box-shadow: 0 24px 60px rgba(0,0,0,.5); }
.oh-cmd-row { display: flex; justify-content: space-between; align-items: center; padding: 8px 10px; border-radius: 7px; text-decoration: none !important; color: var(--oh-text); margin-bottom: 2px; }
.oh-cmd-row:hover, .oh-cmd-row.selected { background: rgba(59,130,246,.16); color: var(--oh-text); }
.oh-heat-tile { width: 14px; height: 26px; border-radius: 3px; display: inline-block; text-decoration: none; transition: transform .1s; }
.oh-heat-tile:hover { transform: scale(1.25); }
.oh-skel { height: 14px; border-radius: 4px; background: linear-gradient(90deg, rgba(148,163,184,.12) 25%, rgba(148,163,184,.24) 50%, rgba(148,163,184,.12) 75%); background-size: 200% 100%; animation: oh-pulse 1.2s infinite; margin-bottom: 8px; }
@keyframes oh-pulse { 0% { background-position: 200% 0; } 100% { background-position: -200% 0; } }
</style>

<div class="oh-wrap" id="ohRoot">
    <div class="oh-topbar">
        <div style="display:flex;align-items:center;gap:18px;flex-wrap:wrap">
            <div class="oh-brand">
                <i class="fa fa-th-large" style="color:#3b82f6;font-size:19px"></i>
                <h2>NOC Command Center</h2>
                @php
                    $ohFresh = $headerFreshness ?? null;
                    if ($ohFresh === null) {
                        $ohHb = (new \LibreNMS\Plugins\OpsHub\Services\SnapshotStore())->getJobHeartbeats();
                        $ohTs = $ohHb['ops-hub:refresh-sites']['ran_at'] ?? null;
                        $ohFresh = $ohTs !== null
                            ? \LibreNMS\Plugins\OpsHub\Services\SnapshotStore::evaluateFreshness((string) $ohTs)
                            : ['state' => 'fresh', 'label' => 'Live', 'age_human' => 'live', 'is_live' => true];
                    }
                    $ohPill = match($ohFresh['state'] ?? 'fresh') {
                        'fresh' => ['oh-b-ok', 'oh-dot-ok', 'Live'],
                        'delayed' => ['oh-b-warn', 'oh-dot-warn', 'Delayed ('.($ohFresh['age_human'] ?? '').')'],
                        'stale' => ['oh-b-warn', 'oh-dot-warn', 'Stale ('.($ohFresh['age_human'] ?? '').')'],
                        default => ['oh-b-crit', 'oh-dot-crit', 'Stale · Unknown'],
                    };
                @endphp
                <span class="oh-badge {{ $ohPill[0] }}" title="Snapshot freshness: {{ $ohFresh['age_human'] ?? 'live' }}">
                    <span class="oh-dot {{ $ohPill[1] }}"></span> {{ $ohPill[2] }}
                </span>
            </div>
            <div class="oh-tabs">
                <a href="{{ route('ops_hub.index') }}" class="oh-tab {{ ($activeTab ?? '') === 'hub' ? 'active' : '' }}">Overview</a>
                <a href="{{ route('ops_hub.sites.index') }}" class="oh-tab {{ ($activeTab ?? '') === 'sites' ? 'active' : '' }}">Sites</a>
                <a href="{{ route('ops_hub.incidents.index') }}" class="oh-tab {{ ($activeTab ?? '') === 'incidents' ? 'active' : '' }}">Incidents</a>
                <a href="{{ route('ops_hub.operations.index') }}" class="oh-tab {{ ($activeTab ?? '') === 'operations' ? 'active' : '' }}">Operations</a>
                <a href="{{ route('ops_hub.health.index') }}" class="oh-tab {{ ($activeTab ?? '') === 'health' ? 'active' : '' }}">Integrations</a>
            </div>
        </div>

        <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap">
            <button type="button" class="oh-icon-btn" id="ohOpenSearch" title="Global Command Palette (Ctrl+K)">
                <i class="fa fa-search"></i> <span>Search…</span> <kbd>Ctrl+K</kbd>
            </button>
            <button type="button" class="oh-icon-btn" id="ohToggleCompact" title="Toggle Compact Mode">
                <i class="fa fa-compress"></i>
            </button>
            <button type="button" class="oh-icon-btn" id="ohToggleWallboard" title="Toggle NOC Wallboard Mode">
                <i class="fa fa-television"></i>
            </button>
            @if(!empty($isAdmin))
                <a href="{{ route('ops_hub.settings') }}" class="oh-icon-btn {{ ($activeTab ?? '') === 'settings' ? 'active' : '' }}" title="Ops Hub Settings & Tools">
                    <i class="fa fa-cog"></i>
                </a>
            @endif
        </div>
    </div>

    @if(session('ops_hub_ok'))
        <div class="alert alert-success" style="padding:8px 14px;margin-bottom:12px">{{ session('ops_hub_ok') }}</div>
    @endif
    @if(session('ops_hub_error'))
        <div class="alert alert-danger" style="padding:8px 14px;margin-bottom:12px">{{ session('ops_hub_error') }}</div>
    @endif

    @yield('ops_hub_content')
</div>

{{-- Contextual Ctrl+K Command Palette --}}
<div class="oh-modal-bg" id="ohSearchModal">
    <div class="oh-modal">
        <div style="display:flex;gap:8px;align-items:center;margin-bottom:10px">
            <i class="fa fa-search oh-muted"></i>
            <input type="text" id="ohSearchInput" class="form-control" placeholder="Search sites, hostnames, IPs, serials, tools, or actions..." autocomplete="off">
            <button type="button" class="btn btn-default btn-sm" id="ohCloseSearch">Esc</button>
        </div>
        <div id="ohSearchResults" style="max-height:380px;overflow-y:auto;font-size:13px">
            <div class="oh-muted" style="padding:8px">Search across sites, devices, serials, installed plugins, bookmarks, and instant contextual actions (SSH, Graylog, Akvorado, MTR, AI)...</div>
        </div>
    </div>
</div>

{{-- Reusable 10-Action Cross-Integration Device Drawer Modal --}}
<div class="oh-modal-bg" id="ohDeviceModal">
    <div class="oh-modal" style="max-width:520px">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px">
            <div>
                <div style="display:flex;align-items:center;gap:8px">
                    <i class="fa fa-sitemap" style="color:#60a5fa"></i>
                    <strong id="ohDevTitle" style="font-size:16px">Device</strong>
                    <span id="ohDevBadge" class="oh-badge oh-b-muted">...</span>
                </div>
                <div id="ohDevMeta" class="oh-muted" style="font-size:12px;margin-top:2px"></div>
            </div>
            <button type="button" class="btn btn-default btn-xs" id="ohCloseDevModal">&times;</button>
        </div>
        <div id="ohDevActionsList">
            <div class="oh-skel"></div><div class="oh-skel"></div><div class="oh-skel"></div>
        </div>
    </div>
</div>

<script>
(function() {
    const root = document.getElementById('ohRoot');
    function syncTheme() {
        const htmlDark = document.documentElement.classList.contains('dark');
        const styleDark = (window.siteStyle || '') === 'dark';
        const bodyBg = window.getComputedStyle(document.body).backgroundColor || '';
        const rgb = bodyBg.match(/\d+/g);
        const bgIsDark = rgb && rgb.length >= 3 && ((+rgb[0] * 299 + +rgb[1] * 587 + +rgb[2] * 114) / 1000) < 128;
        const isDark = htmlDark || styleDark || bgIsDark;
        root.classList.toggle('oh-dark', isDark);
        document.querySelectorAll('.oh-modal-bg').forEach(m => m.classList.toggle('oh-dark', isDark));
    }
    syncTheme();
    new MutationObserver(syncTheme).observe(document.documentElement, { attributes: true, attributeFilter: ['class', 'data-theme'] });

    if (localStorage.getItem('oh_compact') === '1') root.classList.add('oh-compact');
    if (localStorage.getItem('oh_wallboard') === '1') root.classList.add('oh-wallboard');

    document.getElementById('ohToggleCompact')?.addEventListener('click', function() {
        root.classList.toggle('oh-compact');
        localStorage.setItem('oh_compact', root.classList.contains('oh-compact') ? '1' : '0');
    });
    document.getElementById('ohToggleWallboard')?.addEventListener('click', function() {
        root.classList.toggle('oh-wallboard');
        localStorage.setItem('oh_wallboard', root.classList.contains('oh-wallboard') ? '1' : '0');
    });

    function esc(s) { const d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }

    // Ctrl+K Command Palette
    const modal = document.getElementById('ohSearchModal');
    const input = document.getElementById('ohSearchInput');
    const results = document.getElementById('ohSearchResults');
    let timer = null;

    function openSearch() { modal.classList.add('open'); input.value = ''; input.focus(); }
    function closeSearch() { modal.classList.remove('open'); }
    document.getElementById('ohOpenSearch')?.addEventListener('click', openSearch);
    document.getElementById('ohCloseSearch')?.addEventListener('click', closeSearch);
    modal?.addEventListener('click', e => { if (e.target === modal) closeSearch(); });

    document.addEventListener('keydown', function(e) {
        if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') { e.preventDefault(); openSearch(); }
        if (e.key === 'Escape') { closeSearch(); closeDevModal(); }
    });

    input?.addEventListener('input', function() {
        clearTimeout(timer);
        const q = input.value.trim();
        if (!q) { results.innerHTML = '<div class="oh-muted" style="padding:8px">Type to search...</div>'; return; }
        timer = setTimeout(function() {
            fetch('{{ route('ops_hub.search') }}?q=' + encodeURIComponent(q), { headers: { 'Accept': 'application/json' } })
                .then(r => r.json())
                .then(data => {
                    let html = '';
                    (data.sites || []).forEach(s => {
                        html += `<a href="${esc(s.url)}" class="oh-cmd-row"><div><i class="fa fa-building-o oh-muted"></i> <strong>${esc(s.name)}</strong><div class="oh-muted" style="font-size:11px">Open Site 360° · Score ${s.score}/100</div></div><span class="oh-badge oh-b-info">Site &rarr;</span></a>`;
                    });
                    (data.devices || []).forEach(d => {
                        html += `<a href="${esc(d.url)}" class="oh-cmd-row"><div><i class="fa fa-server oh-muted"></i> <strong>${esc(d.hostname)}</strong><div class="oh-muted" style="font-size:11px">${d.disabled ? 'Disabled' : (d.status ? 'Online' : 'Down')}</div></div><span class="oh-badge oh-b-muted">Device &rarr;</span></a>`;
                    });
                    (data.actions || []).forEach(a => {
                        html += `<a href="${esc(a.url)}" class="oh-cmd-row"><div><i class="fa ${esc(a.icon)} oh-muted"></i> <strong>${esc(a.label)}</strong><div class="oh-muted" style="font-size:11px">${esc(a.subtitle)}</div></div><span class="oh-badge oh-b-purple">Action &rarr;</span></a>`;
                    });
                    (data.plugins || []).forEach(p => {
                        html += `<a href="${esc(p.url)}" class="oh-cmd-row"><div><i class="fa fa-plug oh-muted"></i> <strong>${esc(p.name)}</strong><div class="oh-muted" style="font-size:11px">${esc(p.description)}</div></div><span class="oh-badge oh-b-ok">Integration &rarr;</span></a>`;
                    });
                    (data.tools || []).forEach(t => {
                        html += `<a href="${esc(t.url)}" target="_blank" rel="noopener" class="oh-cmd-row"><div><i class="fa fa-external-link oh-muted"></i> <strong>${esc(t.name)}</strong><div class="oh-muted" style="font-size:11px">${esc(t.category)}</div></div><span class="oh-badge oh-b-muted">Tool &nearr;</span></a>`;
                    });
                    results.innerHTML = html || '<div class="oh-muted" style="padding:8px">No matches found.</div>';
                });
        }, 160);
    });

    // Global Reusable 10-Action Device Drawer
    const devModal = document.getElementById('ohDeviceModal');
    function closeDevModal() { devModal?.classList.remove('open'); }
    document.getElementById('ohCloseDevModal')?.addEventListener('click', closeDevModal);
    devModal?.addEventListener('click', e => { if (e.target === devModal) closeDevModal(); });

    window.openOpsHubDeviceActions = function(deviceId) {
        devModal.classList.add('open');
        document.getElementById('ohDevTitle').textContent = 'Loading...';
        document.getElementById('ohDevMeta').textContent = '';
        document.getElementById('ohDevActionsList').innerHTML = '<div class="oh-skel"></div><div class="oh-skel"></div><div class="oh-skel"></div>';

        fetch('{{ url('/plugin/ops-hub/device') }}/' + encodeURIComponent(deviceId) + '/actions', { headers: { 'Accept': 'application/json' } })
            .then(r => r.json())
            .then(data => {
                const d = data.device || {};
                document.getElementById('ohDevTitle').textContent = d.hostname || ('Device #' + deviceId);
                document.getElementById('ohDevMeta').textContent = [d.ip, d.hardware || d.os, d.site_name].filter(Boolean).join(' · ');
                const badge = document.getElementById('ohDevBadge');
                if (d.disabled) { badge.className = 'oh-badge oh-b-muted'; badge.textContent = 'Disabled'; }
                else if (d.status) { badge.className = 'oh-badge oh-b-ok'; badge.textContent = 'Online'; }
                else { badge.className = 'oh-badge oh-b-crit'; badge.textContent = 'Down'; }

                let html = '';
                (data.actions || []).forEach(a => {
                    if (!a.available) {
                        html += `<div class="oh-cmd-row" style="opacity:.45;cursor:not-allowed"><div><i class="fa ${esc(a.icon)}"></i> ${esc(a.label)}</div><span class="oh-muted" style="font-size:11px">Not enabled</span></div>`;
                    } else {
                        const tgt = a.external ? ' target="_blank" rel="noopener"' : '';
                        html += `<a href="${esc(a.url)}"${tgt} class="oh-cmd-row"><div><i class="fa ${esc(a.icon)}" style="width:18px;color:#60a5fa"></i> <strong>${esc(a.label)}</strong><div class="oh-muted" style="font-size:11px;margin-left:22px">${esc(a.subtitle)}</div></div><span class="oh-muted">&rsaquo;</span></a>`;
                    }
                });
                document.getElementById('ohDevActionsList').innerHTML = html;
            })
            .catch(() => {
                document.getElementById('ohDevActionsList').innerHTML = '<div class="text-danger">Failed to load device actions.</div>';
            });
    };
})();
</script>
@endsection

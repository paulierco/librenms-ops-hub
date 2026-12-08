@extends('layouts.librenmsv1')

@section('content')
<style>
.oh-wrap { max-width: 1380px; margin: 16px auto; padding: 0 14px; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; }
.oh-card { background: var(--oh-card, #1e2024); border: 1px solid var(--oh-border, #2e3239); border-radius: 12px; padding: 18px 20px; margin-bottom: 16px; color: var(--oh-text, #f1f5f9); }
body:not(.dark-mode):not([data-theme="dark"]) .oh-card { --oh-card: #ffffff; --oh-border: #e2e8f0; --oh-text: #0f172a; --oh-muted: #64748b; --oh-sub: #f8fafc; }
.oh-sub { background: var(--oh-sub, #16181c); border: 1px solid var(--oh-border, #2e3239); border-radius: 10px; padding: 14px; }
.oh-muted { color: var(--oh-muted, #94a3b8); }
.oh-nav { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; margin-bottom: 16px; }
.oh-tabs { display: flex; gap: 6px; flex-wrap: wrap; }
.oh-tab { display: inline-flex; align-items: center; gap: 6px; padding: 8px 14px; border-radius: 8px; text-decoration: none !important; font-weight: 600; font-size: 13px; color: var(--oh-muted, #94a3b8); background: var(--oh-card, #1e2024); border: 1px solid var(--oh-border, #2e3239); }
.oh-tab.active, .oh-tab:hover { color: #ffffff; background: #2563eb; border-color: #2563eb; }
.oh-badge { display: inline-flex; align-items: center; gap: 5px; padding: 3px 10px; border-radius: 999px; font-size: 12px; font-weight: 600; }
.oh-b-ok { background: rgba(16,185,129,.16); color: #10b981; border: 1px solid rgba(16,185,129,.35); }
.oh-b-warn { background: rgba(245,158,11,.16); color: #f59e0b; border: 1px solid rgba(245,158,11,.35); }
.oh-b-crit { background: rgba(239,68,68,.16); color: #ef4444; border: 1px solid rgba(239,68,68,.35); }
.oh-b-muted { background: rgba(148,163,184,.14); color: #94a3b8; border: 1px solid rgba(148,163,184,.3); }
.oh-kpi-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 12px; }
.oh-kpi-val { font-size: 28px; font-weight: 700; line-height: 1.15; margin: 4px 0; font-variant-numeric: tabular-nums; }
.oh-tool-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(230px, 1fr)); gap: 12px; }
.oh-tool-card { display: flex; align-items: center; gap: 12px; padding: 12px 14px; border-radius: 10px; background: var(--oh-sub, #16181c); border: 1px solid var(--oh-border, #2e3239); text-decoration: none !important; color: inherit; transition: border-color .15s, transform .12s; position: relative; }
.oh-tool-card:hover { border-color: #3b82f6; transform: translateY(-1px); color: inherit; }
.oh-tool-img { width: 42px; height: 42px; border-radius: 9px; object-fit: contain; background: rgba(255,255,255,.06); padding: 4px; flex-shrink: 0; }
.oh-tool-icon { width: 42px; height: 42px; border-radius: 9px; display: flex; align-items: center; justify-content: center; color: #fff; font-size: 18px; flex-shrink: 0; }
.oh-dot { width: 9px; height: 9px; border-radius: 50%; display: inline-block; flex-shrink: 0; }
.oh-dot-ok { background: #10b981; }
.oh-dot-warn { background: #f59e0b; }
.oh-dot-crit { background: #ef4444; }
.oh-search-btn { display: inline-flex; align-items: center; gap: 8px; padding: 7px 12px; border-radius: 8px; border: 1px solid var(--oh-border, #2e3239); background: var(--oh-card, #1e2024); color: var(--oh-muted, #94a3b8); cursor: pointer; font-size: 13px; }
.oh-modal-bg { position: fixed; inset: 0; background: rgba(0,0,0,.6); z-index: 9999; display: none; align-items: flex-start; justify-content: center; padding-top: 90px; }
.oh-modal-bg.open { display: flex; }
.oh-modal { width: 100%; max-width: 620px; border-radius: 12px; background: var(--oh-card, #1e2024); border: 1px solid var(--oh-border, #2e3239); padding: 16px; color: var(--oh-text, #f1f5f9); box-shadow: 0 20px 50px rgba(0,0,0,.45); }
</style>

<div class="oh-wrap">
    <div class="oh-nav">
        <div class="oh-tabs">
            <a href="{{ route('ops_hub.index') }}" class="oh-tab {{ ($activeTab ?? '') === 'hub' ? 'active' : '' }}">
                <i class="fa fa-th-large"></i> Command Center
            </a>
            <a href="{{ route('ops_hub.sites.index') }}" class="oh-tab {{ ($activeTab ?? '') === 'sites' ? 'active' : '' }}">
                <i class="fa fa-building-o"></i> Sites
            </a>
            <a href="{{ route('ops_hub.health.index') }}" class="oh-tab {{ ($activeTab ?? '') === 'health' ? 'active' : '' }}">
                <i class="fa fa-heartbeat"></i> Integration Health
            </a>
            @if(!empty($isAdmin))
                <a href="{{ route('ops_hub.settings') }}" class="oh-tab {{ ($activeTab ?? '') === 'settings' ? 'active' : '' }}">
                    <i class="fa fa-cog"></i> Settings &amp; Tools
                </a>
            @endif
        </div>
        <button type="button" class="oh-search-btn" id="ohOpenSearch">
            <i class="fa fa-search"></i> Jump to site, device, or tool… <kbd>Ctrl+K</kbd>
        </button>
    </div>

    @if(session('ops_hub_ok'))
        <div class="alert alert-success">{{ session('ops_hub_ok') }}</div>
    @endif
    @if(session('ops_hub_error'))
        <div class="alert alert-danger">{{ session('ops_hub_error') }}</div>
    @endif

    @yield('ops_hub_content')
</div>

{{-- Universal Ctrl+K Quick Jump Modal --}}
<div class="oh-modal-bg" id="ohSearchModal">
    <div class="oh-modal">
        <div style="display:flex;gap:8px;align-items:center;margin-bottom:10px">
            <i class="fa fa-search oh-muted"></i>
            <input type="text" id="ohSearchInput" class="form-control" placeholder="Search 600+ sites, devices, plugins, or bookmarks..." autocomplete="off">
            <button type="button" class="btn btn-default btn-sm" id="ohCloseSearch">Esc</button>
        </div>
        <div id="ohSearchResults" style="max-height:360px;overflow-y:auto;font-size:13px">
            <div class="oh-muted" style="padding:8px">Type to search sites, devices, installed plugins, or external tools...</div>
        </div>
    </div>
</div>

<script>
(function() {
    const modal = document.getElementById('ohSearchModal');
    const input = document.getElementById('ohSearchInput');
    const results = document.getElementById('ohSearchResults');
    const openBtn = document.getElementById('ohOpenSearch');
    const closeBtn = document.getElementById('ohCloseSearch');
    let timer = null;

    function openModal() { modal.classList.add('open'); input.value = ''; input.focus(); }
    function closeModal() { modal.classList.remove('open'); }
    openBtn && openBtn.addEventListener('click', openModal);
    closeBtn && closeBtn.addEventListener('click', closeModal);
    modal && modal.addEventListener('click', function(e) { if (e.target === modal) closeModal(); });
    document.addEventListener('keydown', function(e) {
        if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') { e.preventDefault(); openModal(); }
        if (e.key === 'Escape' && modal.classList.contains('open')) closeModal();
    });

    function esc(s) { const d = document.createElement('div'); d.textContent = s || ''; return d.innerHTML; }

    input && input.addEventListener('input', function() {
        clearTimeout(timer);
        const q = input.value.trim();
        if (!q) { results.innerHTML = '<div class="oh-muted" style="padding:8px">Type to search...</div>'; return; }
        timer = setTimeout(function() {
            fetch('{{ route('ops_hub.search') }}?q=' + encodeURIComponent(q), { headers: { 'Accept': 'application/json' } })
                .then(r => r.json())
                .then(data => {
                    let html = '';
                    const sections = [
                        ['Sites', data.sites || [], item => `<a href="${esc(item.url)}" style="display:flex;justify-content:space-between;padding:6px 8px;border-radius:6px;text-decoration:none;color:inherit"><span><i class="fa fa-building-o"></i> ${esc(item.name)}</span><span class="oh-muted">Score ${item.score}</span></a>`],
                        ['Tools & Bookmarks', data.tools || [], item => `<a href="${esc(item.url)}" target="_blank" rel="noopener" style="display:flex;justify-content:space-between;padding:6px 8px;border-radius:6px;text-decoration:none;color:inherit"><span><i class="fa fa-external-link"></i> ${esc(item.name)}</span><span class="oh-muted">${esc(item.category)}</span></a>`],
                        ['Plugins', data.plugins || [], item => `<a href="${esc(item.url)}" style="display:flex;justify-content:space-between;padding:6px 8px;border-radius:6px;text-decoration:none;color:inherit"><span><i class="fa fa-plug"></i> ${esc(item.name)}</span><span class="oh-muted">${esc(item.description)}</span></a>`],
                        ['Devices', data.devices || [], item => `<a href="${esc(item.url)}" style="display:flex;justify-content:space-between;padding:6px 8px;border-radius:6px;text-decoration:none;color:inherit"><span><i class="fa fa-server"></i> ${esc(item.hostname)}</span><span class="${item.status ? 'text-success' : 'text-danger'}">${item.status ? 'Online' : 'Down'}</span></a>`]
                    ];
                    sections.forEach(([title, list, render]) => {
                        if (list.length) {
                            html += `<div class="oh-muted" style="font-size:11px;text-transform:uppercase;margin:8px 4px 4px">${title}</div>`;
                            html += list.map(render).join('');
                        }
                    });
                    results.innerHTML = html || '<div class="oh-muted" style="padding:8px">No matches found.</div>';
                });
        }, 180);
    });
})();
</script>
@endsection

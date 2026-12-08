@extends('ops-hub::layouts.hub')

@section('ops_hub_content')
{{-- Global Fleet KPI Strip --}}
<div class="oh-card">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:14px">
        <div>
            <h3 style="margin:0;font-weight:700">NOC Command Center</h3>
            <div class="oh-muted" style="font-size:13px">Unified launchpad, multi-site operations, and integration health</div>
        </div>
        @php $hs = $health['summary'] ?? []; @endphp
        <a href="{{ route('ops_hub.health.index') }}" class="oh-badge {{ ($hs['down'] ?? 0) > 0 ? 'oh-b-crit' : (($hs['degraded'] ?? 0) > 0 ? 'oh-b-warn' : 'oh-b-ok') }}" style="text-decoration:none">
            <i class="fa fa-heartbeat"></i>
            Integrations: {{ (int) ($hs['connected'] ?? 0) }} OK
            @if(($hs['degraded'] ?? 0) > 0) · {{ (int) $hs['degraded'] }} Degraded @endif
            @if(($hs['down'] ?? 0) > 0) · {{ (int) $hs['down'] }} Down @endif
        </a>
    </div>

    <div class="oh-kpi-grid">
        <div class="oh-sub">
            <div class="oh-muted" style="font-size:12px">Monitored Sites</div>
            <div class="oh-kpi-val">{{ number_format($fleet['sites_total']) }}</div>
            <div style="font-size:12px">
                <span class="text-success">{{ $fleet['sites_healthy'] }} healthy</span> ·
                <span class="text-warning">{{ $fleet['sites_degraded'] }} degraded</span> ·
                <span class="text-danger">{{ $fleet['sites_critical'] }} critical</span>
            </div>
        </div>
        <div class="oh-sub">
            <div class="oh-muted" style="font-size:12px">Network Devices</div>
            <div class="oh-kpi-val">{{ number_format($fleet['devices_total']) }}</div>
            <div style="font-size:12px">
                <span class="text-success">{{ number_format($fleet['devices_online']) }} online</span>
                @if($fleet['devices_down'] > 0)
                    · <span class="text-danger">{{ number_format($fleet['devices_down']) }} down</span>
                @endif
            </div>
        </div>
        <div class="oh-sub">
            <div class="oh-muted" style="font-size:12px">Active Alerts</div>
            <div class="oh-kpi-val" style="color:{{ $fleet['alerts_critical'] > 0 ? '#ef4444' : ($fleet['alerts_active'] > 0 ? '#f59e0b' : '#10b981') }}">
                {{ number_format($fleet['alerts_active']) }}
            </div>
            <div class="oh-muted" style="font-size:12px">{{ number_format($fleet['alerts_critical']) }} critical</div>
        </div>
        <div class="oh-sub">
            <div class="oh-muted" style="font-size:12px">Launchpad Tools</div>
            <div class="oh-kpi-val">{{ count($globalTools) + count($userPrefs['bookmarks']) }}</div>
            <div class="oh-muted" style="font-size:12px">{{ count($globalTools) }} team · {{ count($userPrefs['bookmarks']) }} personal</div>
        </div>
    </div>
</div>

{{-- Visual External Tools & Bookmarks Launchpad --}}
<div class="oh-card">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:14px">
        <div>
            <h4 style="margin:0;font-weight:700"><i class="fa fa-rocket"></i> Tools &amp; Bookmarks Launchpad</h4>
            <div class="oh-muted" style="font-size:12px">Team-curated external consoles + your personal bookmarks (synced to your LibreNMS account)</div>
        </div>
        <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
            <input type="text" id="ohToolFilter" class="form-control input-sm" placeholder="Filter tools..." style="width:180px">
            <button type="button" class="btn btn-default btn-sm" onclick="document.getElementById('ohAddBmForm').style.display = document.getElementById('ohAddBmForm').style.display === 'none' ? 'block' : 'none'">
                <i class="fa fa-plus"></i> Personal Bookmark
            </button>
            @if($isAdmin)
                <a href="{{ route('ops_hub.settings') }}#tools" class="btn btn-primary btn-sm"><i class="fa fa-plus-circle"></i> Manage Team Tools</a>
            @endif
        </div>
    </div>

    {{-- Inline Personal Bookmark Creator --}}
    <form id="ohAddBmForm" method="POST" action="{{ route('ops_hub.bookmarks.store') }}" class="oh-sub" style="display:none;margin-bottom:14px">
        @csrf
        <div class="row">
            <div class="col-sm-3"><input type="text" name="name" class="form-control input-sm" placeholder="Tool Name (e.g. ISP Portal)" required></div>
            <div class="col-sm-4"><input type="url" name="url" class="form-control input-sm" placeholder="https://..." required></div>
            <div class="col-sm-3"><input type="text" name="subtitle" class="form-control input-sm" placeholder="Short description"></div>
            <div class="col-sm-2"><button type="submit" class="btn btn-success btn-sm btn-block">Save Bookmark</button></div>
        </div>
    </form>

    {{-- Category Filter Pills --}}
    @if(count($categories) > 1)
        <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:12px" id="ohCatPills">
            <button type="button" class="btn btn-xs btn-primary oh-cat-btn" data-cat="all">All</button>
            @foreach($categories as $cat)
                <button type="button" class="btn btn-xs btn-default oh-cat-btn" data-cat="{{ strtolower($cat) }}">{{ $cat }}</button>
            @endforeach
        </div>
    @endif

    @if(count($globalTools) === 0 && count($userPrefs['bookmarks']) === 0)
        <div class="oh-sub oh-muted" style="text-align:center;padding:24px">
            No external tools added yet.
            @if($isAdmin)
                Click <strong>Manage Team Tools</strong> to add links with custom logos/pictures (FortiManager, ServiceNow, Grafana, vCenter, ISP portals, etc.), or add a Personal Bookmark above.
            @else
                Click <strong>+ Personal Bookmark</strong> above to add your own quick links.
            @endif
        </div>
    @else
        <div class="oh-tool-grid" id="ohToolGrid">
            @foreach($globalTools as $tool)
                @php
                    $probe = $toolProbeStatus[$tool['slug']] ?? null;
                    $dotClass = $probe ? ($probe['status'] === 'connected' ? 'oh-dot-ok' : ($probe['status'] === 'degraded' ? 'oh-dot-warn' : 'oh-dot-crit')) : null;
                @endphp
                <a href="{{ $tool['url'] }}"
                   @if(!empty($tool['open_new_tab'])) target="_blank" rel="noopener noreferrer" @endif
                   class="oh-tool-card"
                   data-cat="{{ strtolower((string) ($tool['category'] ?? 'general')) }}"
                   data-search="{{ strtolower((string) $tool['name'].' '.($tool['subtitle'] ?? '').' '.($tool['category'] ?? '')) }}">
                    @if(!empty($tool['image_path']))
                        <img src="{{ route('ops_hub.tools.logo', ['filename' => $tool['image_path']]) }}" alt="{{ $tool['name'] }}" class="oh-tool-img">
                    @else
                        <div class="oh-tool-icon" style="background:{{ $tool['accent_color'] ?? '#3b82f6' }}">
                            <i class="fa {{ $tool['icon'] ?? 'fa-external-link' }}"></i>
                        </div>
                    @endif
                    <div style="min-width:0;flex:1">
                        <div style="display:flex;align-items:center;gap:6px">
                            <strong style="white-space:nowrap;overflow:hidden;text-overflow:ellipsis">{{ $tool['name'] }}</strong>
                            @if($dotClass)
                                <span class="oh-dot {{ $dotClass }}" title="{{ $probe['summary'] ?? '' }}"></span>
                            @endif
                        </div>
                        <div class="oh-muted" style="font-size:12px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">{{ $tool['subtitle'] ?: $tool['category'] }}</div>
                    </div>
                </a>
            @endforeach

            @foreach($userPrefs['bookmarks'] as $bm)
                <div class="oh-tool-card" data-cat="personal" data-search="{{ strtolower((string) ($bm['name'] ?? '').' '.($bm['subtitle'] ?? '').' personal') }}">
                    <div class="oh-tool-icon" style="background:{{ $bm['accent_color'] ?? '#10b981' }}">
                        <i class="fa fa-bookmark"></i>
                    </div>
                    <a href="{{ $bm['url'] }}" target="_blank" rel="noopener noreferrer" style="min-width:0;flex:1;color:inherit;text-decoration:none">
                        <strong style="display:block;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">{{ $bm['name'] }}</strong>
                        <span class="oh-muted" style="font-size:12px;display:block;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">{{ $bm['subtitle'] ?: 'Personal bookmark' }}</span>
                    </a>
                    <form method="POST" action="{{ route('ops_hub.bookmarks.destroy', ['bookmarkId' => $bm['id']]) }}" style="margin:0">
                        @csrf @method('DELETE')
                        <button type="submit" class="btn btn-xs btn-link text-danger" title="Remove">&times;</button>
                    </form>
                </div>
            @endforeach
        </div>
    @endif
</div>

{{-- Installed LibreNMS Plugins Strip + Sites Needing Attention --}}
<div class="row">
    <div class="col-md-5">
        <div class="oh-card">
            <h4 style="margin:0 0 12px;font-weight:700"><i class="fa fa-plug"></i> LibreNMS Ecosystem</h4>
            <div style="display:flex;flex-direction:column;gap:8px">
                @foreach($plugins as $p)
                    <div class="oh-sub" style="display:flex;justify-content:space-between;align-items:center;padding:10px 12px">
                        <div style="display:flex;align-items:center;gap:10px">
                            <span class="oh-tool-icon" style="width:32px;height:32px;font-size:14px;background:{{ $p['accent'] }}">
                                <i class="fa {{ $p['icon'] }}"></i>
                            </span>
                            <div>
                                <strong>{{ $p['label'] }}</strong>
                                <div class="oh-muted" style="font-size:11px">{{ $p['description'] }}</div>
                            </div>
                        </div>
                        @if(!empty($p['enabled']) && !empty($p['url']))
                            <a href="{{ $p['url'] }}" class="btn btn-xs btn-default">Open &rarr;</a>
                        @elseif(!empty($p['installed']))
                            <span class="oh-badge oh-b-warn">Disabled</span>
                        @else
                            <span class="oh-badge oh-b-muted">Not Installed</span>
                        @endif
                    </div>
                @endforeach
            </div>
        </div>
    </div>

    <div class="col-md-7">
        <div class="oh-card">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px">
                <h4 style="margin:0;font-weight:700"><i class="fa fa-exclamation-triangle text-warning"></i> Sites Needing Attention</h4>
                <a href="{{ route('ops_hub.sites.index') }}" class="btn btn-xs btn-default">View All {{ number_format($fleet['sites_total']) }} Sites &rarr;</a>
            </div>
            @if(count($worstSites) === 0)
                <div class="oh-sub oh-muted">No sites found. Assign locations to devices in LibreNMS (or run <code>php artisan nautobot:sync-locations</code>).</div>
            @else
                <table class="table table-condensed" style="margin:0">
                    <thead>
                        <tr class="oh-muted">
                            <th>Site</th>
                            <th>Status</th>
                            <th>Score</th>
                            <th>Devices</th>
                            <th>Alerts</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($worstSites as $s)
                            @php
                                $st = (string) ($s['status'] ?? 'healthy');
                                $bClass = $st === 'critical' ? 'oh-b-crit' : ($st === 'degraded' ? 'oh-b-warn' : 'oh-b-ok');
                            @endphp
                            <tr>
                                <td><a href="{{ route('ops_hub.sites.show', ['locationId' => (int) $s['location_id']]) }}"><strong>{{ $s['location_name'] }}</strong></a></td>
                                <td><span class="oh-badge {{ $bClass }}">{{ ucfirst($st) }}</span></td>
                                <td><strong>{{ (int) ($s['health_score'] ?? 100) }}</strong>/100</td>
                                <td>{{ (int) ($s['devices_online'] ?? 0) }}/{{ (int) ($s['devices_total'] ?? 0) }} @if(($s['devices_down'] ?? 0) > 0)<span class="text-danger">({{ (int) $s['devices_down'] }} down)</span>@endif</td>
                                <td>{{ (int) ($s['alerts_active'] ?? 0) }} @if(($s['alerts_critical'] ?? 0) > 0)<span class="text-danger">({{ (int) $s['alerts_critical'] }} crit)</span>@endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </div>
    </div>
</div>

<script>
(function() {
    const filter = document.getElementById('ohToolFilter');
    const pills = document.querySelectorAll('.oh-cat-btn');
    let activeCat = 'all';
    function applyFilter() {
        const q = (filter ? filter.value : '').trim().toLowerCase();
        document.querySelectorAll('#ohToolGrid .oh-tool-card').forEach(el => {
            const catOk = activeCat === 'all' || el.dataset.cat === activeCat;
            const qOk = !q || (el.dataset.search || '').includes(q);
            el.style.display = (catOk && qOk) ? '' : 'none';
        });
    }
    filter && filter.addEventListener('input', applyFilter);
    pills.forEach(btn => btn.addEventListener('click', function() {
        activeCat = this.dataset.cat;
        pills.forEach(b => { b.classList.remove('btn-primary'); b.classList.add('btn-default'); });
        this.classList.remove('btn-default'); this.classList.add('btn-primary');
        applyFilter();
    }));
})();
</script>
@endsection

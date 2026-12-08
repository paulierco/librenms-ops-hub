@extends('ops-hub::layouts.hub')

@section('ops_hub_content')
@php
    $hs = $health['summary'] ?? [];
    $incList = (array) ($incidents['incidents'] ?? []);
@endphp

{{-- 4 Clean KPI Cards --}}
<div class="oh-kpi-grid">
    <a href="{{ route('ops_hub.sites.index') }}" class="oh-kpi-card">
        <div class="oh-muted" style="font-size:12px">Sites</div>
        <div class="oh-kpi-val" id="ohKpiAffected" style="color:{{ $fleet['sites_critical'] > 0 ? '#ef4444' : ($fleet['sites_affected'] > 0 ? '#f59e0b' : '#10b981') }}">
            {{ number_format($fleet['sites_healthy']) }} <span class="oh-muted" style="font-size:16px;font-weight:500">/ {{ number_format($fleet['sites_total']) }} healthy</span>
        </div>
        <div style="font-size:12px" class="oh-muted">
            @if($fleet['sites_affected'] > 0)
                <span class="text-warning">{{ number_format($fleet['sites_affected']) }} need attention</span>
            @else
                <span class="text-success">All sites nominal</span>
            @endif
        </div>
    </a>

    <a href="{{ route('ops_hub.sites.index') }}" class="oh-kpi-card">
        <div class="oh-muted" style="font-size:12px">Devices</div>
        <div class="oh-kpi-val" id="ohKpiAvail" style="color:{{ $fleet['devices_down'] > 0 ? ($fleet['online_pct'] < 95 ? '#ef4444' : '#f59e0b') : '#10b981' }}">
            {{ $fleet['devices_monitored'] > 0 ? number_format($fleet['online_pct'], 1).'%' : 'N/A' }}
        </div>
        <div style="font-size:12px">
            <span class="text-success">{{ number_format($fleet['devices_online']) }} online</span>
            @if($fleet['devices_down'] > 0) · <span class="text-danger">{{ number_format($fleet['devices_down']) }} down</span> @endif
        </div>
    </a>

    <a href="{{ route('ops_hub.incidents.index') }}" class="oh-kpi-card">
        <div class="oh-muted" style="font-size:12px">Active alerts &amp; incidents</div>
        <div class="oh-kpi-val" id="ohKpiIncidents" style="color:{{ ($incidents['critical_count'] ?? 0) > 0 ? '#ef4444' : (($incidents['correlated_count'] ?? 0) > 0 ? '#f59e0b' : '#10b981') }}">
            {{ (int) ($incidents['correlated_count'] ?? 0) }}
        </div>
        <div style="font-size:12px" class="oh-muted">
            @if(($incidents['critical_count'] ?? 0) > 0)
                <span class="text-danger">{{ (int) $incidents['critical_count'] }} critical</span>
            @elseif(($incidents['correlated_count'] ?? 0) > 0)
                Active warning(s)
            @else
                <span class="text-success">All clear</span>
            @endif
        </div>
    </a>

    <a href="{{ route('ops_hub.health.index') }}" class="oh-kpi-card">
        <div class="oh-muted" style="font-size:12px">Integrations</div>
        <div class="oh-kpi-val" style="color:{{ ($hs['unavailable'] ?? 0) > 0 ? '#ef4444' : (($hs['degraded'] ?? 0) > 0 ? '#f59e0b' : '#10b981') }}">
            {{ (int) ($hs['operational'] ?? 0) }} <span class="oh-muted" style="font-size:16px;font-weight:500">/ {{ (int) ($hs['active_total'] ?? 0) }}</span>
        </div>
        <div class="oh-muted" style="font-size:12px">
            @if(($hs['unavailable'] ?? 0) > 0) <span class="text-danger">{{ (int) $hs['unavailable'] }} down</span>
            @elseif(($hs['degraded'] ?? 0) > 0) <span class="text-warning">{{ (int) $hs['degraded'] }} degraded</span>
            @else <span class="text-success">All operational</span> @endif
        </div>
    </a>
</div>

{{-- VISUAL TOOL & BOOKMARKS LAUNCHPAD (Primary Workspace) --}}
<div class="oh-card oh-hide-wallboard">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:12px">
        <div style="display:flex;align-items:center;gap:10px">
            <h4 style="margin:0;font-weight:700">Tools &amp; Bookmarks</h4>
            <input type="text" id="ohToolFilter" class="form-control input-sm" placeholder="Filter tools..." style="width:170px">
        </div>
        <div style="display:flex;gap:8px;align-items:center">
            <button type="button" class="btn btn-default btn-xs" onclick="document.getElementById('ohAddBmForm').style.display = document.getElementById('ohAddBmForm').style.display === 'none' ? 'block' : 'none'">
                <i class="fa fa-plus"></i> Add bookmark
            </button>
            @if($isAdmin)
                <a href="{{ route('ops_hub.settings') }}#tools" style="font-size:12.5px">Manage tools &rarr;</a>
            @endif
        </div>
    </div>

    <form id="ohAddBmForm" method="POST" action="{{ route('ops_hub.bookmarks.store') }}" class="oh-sub" style="display:none;margin-bottom:12px">
        @csrf
        <div class="row">
            <div class="col-sm-3"><input type="text" name="name" class="form-control input-sm" placeholder="Bookmark Name" required></div>
            <div class="col-sm-4"><input type="url" name="url" class="form-control input-sm" placeholder="https://..." required></div>
            <div class="col-sm-3"><input type="text" name="subtitle" class="form-control input-sm" placeholder="Short description"></div>
            <div class="col-sm-2"><button type="submit" class="btn btn-primary btn-sm btn-block">Save</button></div>
        </div>
    </form>

    <div class="oh-tool-grid" id="ohToolGrid">
        @foreach($plugins as $pKey => $p)
            @php
                $ph = $pluginHealthStatus[$pKey] ?? null;
                $st = $ph ? (string) ($ph['status'] ?? 'disabled') : (!empty($p['enabled']) ? 'operational' : 'disabled');
                $dot = match($st) { 'operational' => 'oh-dot-ok', 'degraded' => 'oh-dot-warn', 'unavailable' => 'oh-dot-crit', default => 'oh-dot-muted' };
                $stLabel = match($st) { 'operational' => 'Operational', 'degraded' => 'Degraded', 'unavailable' => 'Unavailable', default => 'Disabled' };
                $href = !empty($p['enabled']) && !empty($p['url']) ? $p['url'] : route('ops_hub.health.index');
            @endphp
            <a href="{{ $href }}" class="oh-tool-card" data-search="{{ strtolower($p['label'].' '.$p['description']) }}" style="{{ $st === 'disabled' ? 'opacity:.6' : '' }}">
                <div class="oh-tool-icon" style="background:{{ $p['accent'] }}"><i class="fa {{ $p['icon'] }}"></i></div>
                <div style="min-width:0;flex:1">
                    <strong style="display:block;font-size:13px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">{{ $p['label'] }}</strong>
                    <div style="display:flex;align-items:center;gap:5px;font-size:11.5px" class="oh-muted">
                        <span class="oh-dot {{ $dot }}"></span> {{ $stLabel }}
                    </div>
                </div>
            </a>
        @endforeach

        @foreach($globalTools as $tool)
            @php
                $probe = $toolProbeStatus[$tool['slug']] ?? null;
                $pSt = $probe ? (string) ($probe['status'] ?? 'operational') : null;
                $dot = $pSt ? match($pSt) { 'operational' => 'oh-dot-ok', 'degraded' => 'oh-dot-warn', default => 'oh-dot-crit' } : null;
            @endphp
            <a href="{{ $tool['url'] }}" @if(!empty($tool['open_new_tab'])) target="_blank" rel="noopener noreferrer" @endif
               class="oh-tool-card" data-search="{{ strtolower($tool['name'].' '.($tool['subtitle'] ?? '').' '.($tool['category'] ?? '')) }}">
                @if(!empty($tool['image_path']))
                    <img src="{{ route('ops_hub.tools.logo', ['filename' => $tool['image_path']]) }}" alt="{{ $tool['name'] }}" class="oh-tool-img">
                @else
                    <div class="oh-tool-icon" style="background:{{ $tool['accent_color'] ?? '#3b82f6' }}"><i class="fa {{ $tool['icon'] ?? 'fa-external-link' }}"></i></div>
                @endif
                <div style="min-width:0;flex:1">
                    <strong style="display:block;font-size:13px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">{{ $tool['name'] }}</strong>
                    <div style="display:flex;align-items:center;gap:5px;font-size:11.5px" class="oh-muted">
                        @if($dot)<span class="oh-dot {{ $dot }}"></span>@endif
                        <span style="white-space:nowrap;overflow:hidden;text-overflow:ellipsis">{{ $tool['subtitle'] ?: $tool['category'] }}</span>
                    </div>
                </div>
            </a>
        @endforeach

        @foreach($userPrefs['bookmarks'] as $bm)
            <div class="oh-tool-card" data-search="{{ strtolower(($bm['name'] ?? '').' '.($bm['subtitle'] ?? '').' personal') }}">
                <div class="oh-tool-icon" style="background:{{ $bm['accent_color'] ?? '#10b981' }}"><i class="fa fa-bookmark"></i></div>
                <a href="{{ $bm['url'] }}" target="_blank" rel="noopener noreferrer" style="min-width:0;flex:1;color:inherit;text-decoration:none">
                    <strong style="display:block;font-size:13px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">{{ $bm['name'] }}</strong>
                    <span class="oh-muted" style="font-size:11.5px;display:block;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">{{ $bm['subtitle'] ?: 'Personal' }}</span>
                </a>
                <form method="POST" action="{{ route('ops_hub.bookmarks.destroy', ['bookmarkId' => $bm['id']]) }}" style="margin:0">
                    @csrf @method('DELETE')
                    <button type="submit" class="btn btn-xs btn-link text-danger" title="Remove">&times;</button>
                </form>
            </div>
        @endforeach
    </div>
</div>

{{-- SIMPLE ACTIVE INCIDENTS LIST (New / Ack / Resolve) --}}
<div class="oh-card">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:10px">
        <div style="display:flex;align-items:center;gap:8px">
            <h4 style="margin:0;font-weight:700">Active Incidents</h4>
            @if(($incidents['critical_count'] ?? 0) > 0)
                <span class="oh-badge oh-b-crit">{{ (int) $incidents['critical_count'] }} critical</span>
            @endif
        </div>
        @if(!empty($incList))
            <a href="{{ route('ops_hub.incidents.index') }}" style="font-size:12.5px">View all &rarr;</a>
        @endif
    </div>

    @if(empty($incList))
        <div class="oh-sub" style="display:flex;align-items:center;gap:10px">
            <i class="fa fa-check-circle text-success" style="font-size:17px"></i>
            <div><strong>No active incidents.</strong> <span class="oh-muted">All monitored sites and devices are operating normally.</span></div>
        </div>
    @else
        @foreach(array_slice($incList, 0, 5) as $inc)
            @php
                $st = (string) ($inc['status'] ?? 'new');
                $isAck = $st !== 'new';
            @endphp
            <div class="oh-sub" style="margin-bottom:8px;border-left:3px solid {{ $inc['severity'] === 'critical' ? '#ef4444' : '#f59e0b' }}">
                <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
                    <div>
                        <span class="oh-badge {{ $inc['severity'] === 'critical' ? 'oh-b-crit' : 'oh-b-warn' }}">{{ ucfirst($inc['severity']) }}</span>
                        <strong style="margin-left:6px">{{ $inc['title'] }}</strong>
                        <span class="oh-muted" style="font-size:12px;margin-left:6px">{{ $inc['site_name'] }} · {{ $inc['duration_human'] }}</span>
                    </div>
                    <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap">
                        @if(($inc['location_id'] ?? 0) > 0)
                            <a href="{{ route('ops_hub.sites.show', ['locationId' => (int) $inc['location_id']]) }}" class="btn btn-xs btn-default">Open Site</a>
                        @endif
                        @if(! $isAck)
                            <form method="POST" action="{{ route('ops_hub.incidents.state') }}" style="margin:0;display:inline">
                                @csrf
                                @if(!empty($inc['id']))<input type="hidden" name="incident_db_id" value="{{ (int) $inc['id'] }}">@endif
                                <input type="hidden" name="incident_key" value="{{ $inc['incident_key'] }}">
                                <input type="hidden" name="state" value="acknowledged">
                                <button type="submit" class="btn btn-xs btn-warning">Acknowledge</button>
                            </form>
                        @else
                            <span class="oh-badge oh-b-info">Acknowledged</span>
                        @endif
                        <form method="POST" action="{{ route('ops_hub.incidents.state') }}" style="margin:0;display:inline">
                            @csrf
                            @if(!empty($inc['id']))<input type="hidden" name="incident_db_id" value="{{ (int) $inc['id'] }}">@endif
                            <input type="hidden" name="incident_key" value="{{ $inc['incident_key'] }}">
                            <input type="hidden" name="state" value="resolved">
                            <button type="submit" class="btn btn-xs btn-success">Resolve</button>
                        </form>
                    </div>
                </div>
                @if(!empty($inc['confirmed_symptom']))
                    <div class="oh-muted" style="font-size:12px;margin-top:4px">{{ $inc['confirmed_symptom'] }}</div>
                @endif
            </div>
        @endforeach
    @endif
</div>

{{-- COMPACT SITE HEALTH STRIP --}}
<div class="oh-card">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px">
        <h4 style="margin:0;font-weight:700">Site Health</h4>
        <a href="{{ route('ops_hub.sites.index') }}" style="font-size:12.5px">All sites &rarr;</a>
    </div>
    <div style="display:flex;flex-wrap:wrap;gap:6px;margin-bottom:8px">
        @foreach(array_slice($allSites ?? [], 0, 120) as $hsItem)
            @php
                $st = (string) ($hsItem['status'] ?? 'healthy');
                $bg = match($st) {
                    'critical' => '#ef4444',
                    'degraded' => '#f59e0b',
                    'unknown' => '#64748b',
                    'unmonitored' => '#475569',
                    'maintenance' => '#3b82f6',
                    default => '#22c55e',
                };
            @endphp
            <a href="{{ route('ops_hub.sites.show', ['locationId' => (int) $hsItem['location_id']]) }}"
               style="display:inline-flex;align-items:center;gap:5px;padding:3px 8px;border-radius:6px;border:1px solid var(--oh-border, rgba(148,163,184,.25));text-decoration:none;color:inherit;font-size:12px"
               title="{{ $hsItem['location_name'] }} · {{ ucfirst($st) }}">
                <span style="width:8px;height:8px;border-radius:50%;background:{{ $bg }};display:inline-block"></span>
                <span>{{ $hsItem['location_name'] }}</span>
            </a>
        @endforeach
    </div>
    <div class="oh-muted" style="font-size:11.5px">
        Updated <span id="ohRenderedAt">{{ $updatedAt }}</span>
    </div>
</div>

<script>
document.getElementById('ohToolFilter')?.addEventListener('input', function() {
    const q = this.value.trim().toLowerCase();
    document.querySelectorAll('#ohToolGrid .oh-tool-card').forEach(el => {
        el.style.display = (!q || (el.dataset.search || '').includes(q)) ? '' : 'none';
    });
});
</script>
@endsection

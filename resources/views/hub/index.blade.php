@extends('ops-hub::layouts.hub')

@section('ops_hub_content')
@php
    $hs = $health['summary'] ?? [];
    $okInt = (int) ($hs['operational'] ?? 0);
    $totalInt = (int) ($hs['active_total'] ?? 0);
    $degInt = (int) ($hs['degraded'] ?? 0);
    $downInt = (int) ($hs['unavailable'] ?? 0);
    $teamToolsCount = count($globalTools ?? []);
    $personalBmCount = count($userPrefs['bookmarks'] ?? []);
    $totalToolsCount = $teamToolsCount + $personalBmCount;
    $sitesList = array_slice($allSites ?? [], 0, 8);

    $siteAccent = $fleet['sites_critical'] > 0 ? '#ef4444' : ($fleet['sites_degraded'] > 0 ? '#f59e0b' : '#10b981');
    $alertAccent = ($incidents['critical_count'] ?? 0) > 0 ? '#ef4444' : (($incidents['raw_alert_count'] ?? 0) > 0 ? '#f59e0b' : '#10b981');
    $intAccent = $downInt > 0 ? '#ef4444' : ($degInt > 0 ? '#f59e0b' : '#10b981');
@endphp

{{-- 4 Polished KPI Cards with Subtle Status Left-Accents (Option A · Refined Classic) --}}
<div class="oh-kpi-grid">
    <a href="{{ route('ops_hub.sites.index') }}" class="oh-kpi-card" style="border-left:4px solid {{ $siteAccent }}">
        <div class="oh-muted" style="font-size:12px">Monitored Sites</div>
        <div class="oh-kpi-val">
            {{ number_format($fleet['sites_healthy']) }}
            <span class="oh-muted" style="font-size:15px;font-weight:500">/ {{ number_format($fleet['sites_total']) }} healthy</span>
        </div>
        <div style="font-size:12px" class="oh-muted">
            <span class="{{ $fleet['sites_degraded'] > 0 ? 'text-warning' : '' }}">{{ number_format($fleet['sites_degraded']) }} degraded</span> ·
            <span class="{{ $fleet['sites_critical'] > 0 ? 'text-danger' : '' }}">{{ number_format($fleet['sites_critical']) }} critical</span>
        </div>
    </a>

    <a href="{{ route('ops_hub.sites.index') }}" class="oh-kpi-card" style="border-left:4px solid #3b82f6">
        <div class="oh-muted" style="font-size:12px">Network Devices</div>
        <div class="oh-kpi-val">
            {{ $fleet['devices_monitored'] > 0 ? number_format($fleet['online_pct'], 1).'%' : number_format($fleet['devices_total']) }}
        </div>
        <div style="font-size:12px" class="oh-muted">
            <span class="text-success">{{ number_format($fleet['devices_online']) }} online</span>
            @if($fleet['devices_down'] > 0) · <span class="text-danger">{{ number_format($fleet['devices_down']) }} down</span> @endif
        </div>
    </a>

    <a href="{{ route('ops_hub.incidents.index') }}" class="oh-kpi-card" style="border-left:4px solid {{ $alertAccent }}">
        <div class="oh-muted" style="font-size:12px">Active Alerts</div>
        <div class="oh-kpi-val" style="color:{{ $alertAccent }}">
            {{ number_format((int) ($incidents['raw_alert_count'] ?? 0)) }}
        </div>
        <div style="font-size:12px" class="oh-muted">
            <span class="{{ ($incidents['critical_count'] ?? 0) > 0 ? 'text-danger' : '' }}">{{ (int) ($incidents['critical_count'] ?? 0) }} critical</span>
            @if(($incidents['correlated_count'] ?? 0) > 0) · {{ (int) $incidents['correlated_count'] }} incident(s) @endif
        </div>
    </a>

    <a href="{{ route('ops_hub.health.index') }}" class="oh-kpi-card" style="border-left:4px solid {{ $intAccent }}">
        <div class="oh-muted" style="font-size:12px">Integrations</div>
        <div class="oh-kpi-val">
            {{ $okInt }}
            <span class="oh-muted" style="font-size:15px;font-weight:500">/ {{ $totalInt }} OK</span>
        </div>
        <div style="font-size:12px" class="oh-muted">
            @if($downInt > 0) <span class="text-danger">{{ $downInt }} down</span>
            @elseif($degInt > 0) <span class="text-warning">{{ $degInt }} degraded</span>
            @else <span class="text-success">All operational</span> @endif
        </div>
    </a>
</div>

{{-- COMPACT TOOLS & BOOKMARKS LAUNCHPAD --}}
<div class="oh-card" id="ohLaunchpadCard">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:12px">
        <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
            <h4 style="margin:0;font-weight:700"><i class="fa fa-rocket" style="color:#3b82f6"></i> Tools &amp; Bookmarks</h4>
            @if($totalToolsCount > 0)
                <input type="text" id="ohToolFilter" class="form-control input-sm" placeholder="Filter tools..." style="width:170px">
            @endif
        </div>
        <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
            <button type="button" class="btn btn-default btn-xs" onclick="document.getElementById('ohAddBmForm').style.display = document.getElementById('ohAddBmForm').style.display === 'none' ? 'block' : 'none'">
                <i class="fa fa-plus"></i> Bookmark
            </button>
            @if($isAdmin)
                <a href="{{ route('ops_hub.settings') }}#tools" class="btn btn-primary btn-xs">
                    <i class="fa fa-cog"></i> Manage Tools
                </a>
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

    @if($totalToolsCount === 0)
        <div class="oh-sub oh-muted" style="text-align:center;padding:16px;font-size:12.5px">
            No external tools added yet. Click <strong>Manage Tools</strong> to add team consoles with custom logos (FortiManager, ServiceNow, Grafana, vCenter, etc.), or add a personal <strong>Bookmark</strong> above.
        </div>
    @else
        <div class="oh-tool-grid" id="ohToolGrid">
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
                        <span class="oh-muted" style="font-size:11.5px;display:block;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">{{ $tool['subtitle'] ?: $tool['category'] }}</span>
                    </div>
                    @if($dot)<span class="oh-dot {{ $dot }}"></span>@endif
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
    @endif
</div>

{{-- 2-COLUMN BOTTOM: Compact 2-Col LibreNMS Ecosystem Grid (Left) + Sites Needing Attention (Right) --}}
<div class="row">
    <div class="col-md-5">
        <div class="oh-card">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px">
                <h4 style="margin:0;font-weight:700"><i class="fa fa-plug" style="color:#64748b"></i> LibreNMS Ecosystem</h4>
                <a href="{{ route('ops_hub.health.index') }}" style="font-size:12px">Health &rarr;</a>
            </div>
            <div class="oh-eco-grid">
                @foreach($plugins as $pKey => $p)
                    @php
                        $enabled = !empty($p['enabled']) && !empty($p['url']);
                        $ph = $pluginHealthStatus[$pKey] ?? null;
                        $st = $ph ? (string) ($ph['status'] ?? ($enabled ? 'operational' : 'disabled')) : ($enabled ? 'operational' : 'disabled');
                        $dot = match($st) { 'operational' => 'oh-dot-ok', 'degraded' => 'oh-dot-warn', 'unavailable' => 'oh-dot-crit', default => 'oh-dot-muted' };
                        $stLabel = match($st) { 'operational' => 'Ready', 'degraded' => 'Degraded', 'unavailable' => 'Down', default => 'Disabled' };
                        $href = $enabled ? $p['url'] : route('ops_hub.health.index');
                    @endphp
                    <a href="{{ $href }}" class="oh-eco-card" style="{{ $enabled ? '' : 'opacity:.62' }}" title="{{ $p['description'] }}">
                        <div class="oh-tool-icon" style="background:{{ $p['accent'] }};width:32px;height:32px;font-size:14px"><i class="fa {{ $p['icon'] }}"></i></div>
                        <div style="min-width:0;flex:1">
                            <strong style="display:block;font-size:12.5px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">{{ $p['label'] }}</strong>
                            <div style="display:flex;align-items:center;gap:5px;font-size:11px" class="oh-muted">
                                <span class="oh-dot {{ $dot }}"></span> {{ $stLabel }}
                            </div>
                        </div>
                    </a>
                @endforeach
            </div>
        </div>
    </div>

    <div class="col-md-7">
        <div class="oh-card">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px">
                <h4 style="margin:0;font-weight:700"><i class="fa fa-exclamation-triangle" style="color:#f59e0b"></i> Sites Needing Attention</h4>
                <a href="{{ route('ops_hub.sites.index') }}" style="font-size:12.5px">View All {{ number_format($fleet['sites_total']) }} Sites &rarr;</a>
            </div>
            <div class="table-responsive">
                <table class="table table-condensed table-hover" style="margin:0">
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
                        @forelse($sitesList as $s)
                            @php
                                $st = (string) ($s['status'] ?? 'healthy');
                                $bClass = match($st) {
                                    'critical' => 'oh-b-crit',
                                    'degraded' => 'oh-b-warn',
                                    'unknown' => 'oh-b-muted',
                                    'unmonitored' => 'oh-b-muted',
                                    default => 'oh-b-ok',
                                };
                                $mon = (int) ($s['devices_monitored'] ?? ((int) ($s['devices_online'] ?? 0) + (int) ($s['devices_down'] ?? 0)));
                                $scoreTxt = isset($s['health_score']) && is_numeric($s['health_score']) ? ((int) $s['health_score'].'/100') : 'N/A';
                            @endphp
                            <tr>
                                <td><a href="{{ route('ops_hub.sites.show', ['locationId' => (int) $s['location_id']]) }}"><strong>{{ $s['location_name'] }}</strong></a></td>
                                <td><span class="oh-badge {{ $bClass }}">{{ ucfirst($st) }}</span></td>
                                <td><strong>{{ $scoreTxt }}</strong></td>
                                <td>
                                    {{ (int) ($s['devices_online'] ?? 0) }}/{{ $mon }}
                                    @if(($s['devices_down'] ?? 0) > 0)<span class="text-danger">({{ (int) $s['devices_down'] }} down)</span>@endif
                                </td>
                                <td>
                                    {{ (int) ($s['alerts_active'] ?? 0) }}
                                    @if(($s['alerts_critical'] ?? 0) > 0)<span class="text-danger">({{ (int) $s['alerts_critical'] }} crit)</span>@endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="oh-muted" style="text-align:center;padding:16px">No sites found.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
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

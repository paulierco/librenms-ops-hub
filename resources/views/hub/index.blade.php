@extends('ops-hub::layouts.hub')

@section('ops_hub_content')
@php
    $hs = $health['summary'] ?? [];
    $okInt = (int) ($hs['operational'] ?? 0);
    $degInt = (int) ($hs['degraded'] ?? 0);
    $downInt = (int) ($hs['unavailable'] ?? 0);
    $teamToolsCount = count($globalTools ?? []);
    $personalBmCount = count($userPrefs['bookmarks'] ?? []);
    $totalToolsCount = $teamToolsCount + $personalBmCount;
    $sitesList = array_slice($allSites ?? [], 0, 8);
@endphp

{{-- HERO CARD: NOC Command Center + 4 Clean KPI Cards --}}
<div class="oh-card">
    <div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:10px;margin-bottom:14px">
        <div>
            <h3 style="margin:0 0 2px;font-weight:700;font-size:20px">NOC Command Center</h3>
            <div class="oh-muted" style="font-size:12.5px">Unified launchpad, multi-site operations, and integration health</div>
        </div>
        <a href="{{ route('ops_hub.health.index') }}" class="oh-badge {{ $downInt > 0 ? 'oh-b-crit' : ($degInt > 0 ? 'oh-b-warn' : 'oh-b-ok') }}" style="text-decoration:none;padding:5px 12px;font-size:12px">
            <i class="fa fa-plug"></i>
            Integrations: {{ $okInt }} OK
            @if($degInt > 0) · {{ $degInt }} Degraded @endif
            @if($downInt > 0) · {{ $downInt }} Down @endif
        </a>
    </div>

    <div class="oh-kpi-grid" style="margin-bottom:0">
        <a href="{{ route('ops_hub.sites.index') }}" class="oh-kpi-card" style="background:var(--oh-sub)">
            <div class="oh-muted" style="font-size:12px">Monitored Sites</div>
            <div class="oh-kpi-val">{{ number_format($fleet['sites_total']) }}</div>
            <div style="font-size:12px" class="oh-muted">
                <span class="text-success">{{ number_format($fleet['sites_healthy']) }} healthy</span> ·
                <span class="{{ $fleet['sites_degraded'] > 0 ? 'text-warning' : '' }}">{{ number_format($fleet['sites_degraded']) }} degraded</span> ·
                <span class="{{ $fleet['sites_critical'] > 0 ? 'text-danger' : '' }}">{{ number_format($fleet['sites_critical']) }} critical</span>
            </div>
        </a>

        <a href="{{ route('ops_hub.sites.index') }}" class="oh-kpi-card" style="background:var(--oh-sub)">
            <div class="oh-muted" style="font-size:12px">Network Devices</div>
            <div class="oh-kpi-val">{{ number_format($fleet['devices_total']) }}</div>
            <div style="font-size:12px" class="oh-muted">
                <span class="text-success">{{ number_format($fleet['devices_online']) }} online</span>
                @if($fleet['devices_down'] > 0) · <span class="text-danger">{{ number_format($fleet['devices_down']) }} down</span> @endif
            </div>
        </a>

        <a href="{{ route('ops_hub.incidents.index') }}" class="oh-kpi-card" style="background:var(--oh-sub)">
            <div class="oh-muted" style="font-size:12px">Active Alerts</div>
            <div class="oh-kpi-val" style="color:{{ ($incidents['critical_count'] ?? 0) > 0 ? '#ef4444' : (($incidents['raw_alert_count'] ?? 0) > 0 ? '#f59e0b' : '#10b981') }}">
                {{ number_format((int) ($incidents['raw_alert_count'] ?? 0)) }}
            </div>
            <div style="font-size:12px" class="oh-muted">
                <span class="{{ ($incidents['critical_count'] ?? 0) > 0 ? 'text-danger' : '' }}">{{ (int) ($incidents['critical_count'] ?? 0) }} critical</span>
            </div>
        </a>

        <a href="{{ $isAdmin ? route('ops_hub.settings').'#tools' : '#ohLaunchpadCard' }}" class="oh-kpi-card" style="background:var(--oh-sub)">
            <div class="oh-muted" style="font-size:12px">Launchpad Tools</div>
            <div class="oh-kpi-val">{{ $totalToolsCount }}</div>
            <div style="font-size:12px" class="oh-muted">
                {{ $teamToolsCount }} team · {{ $personalBmCount }} personal
            </div>
        </a>
    </div>
</div>

{{-- TOOLS & BOOKMARKS LAUNCHPAD --}}
<div class="oh-card" id="ohLaunchpadCard">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:12px">
        <div>
            <h4 style="margin:0 0 2px;font-weight:700"><i class="fa fa-rocket" style="color:#3b82f6"></i> Tools &amp; Bookmarks Launchpad</h4>
            <div class="oh-muted" style="font-size:12px">Team-curated external consoles + your personal bookmarks (synced to your LibreNMS account)</div>
        </div>
        <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
            <input type="text" id="ohToolFilter" class="form-control input-sm" placeholder="Filter tools..." style="width:170px">
            <button type="button" class="btn btn-default btn-sm" onclick="document.getElementById('ohAddBmForm').style.display = document.getElementById('ohAddBmForm').style.display === 'none' ? 'block' : 'none'">
                <i class="fa fa-plus"></i> Personal Bookmark
            </button>
            @if($isAdmin)
                <a href="{{ route('ops_hub.settings') }}#tools" class="btn btn-primary btn-sm">
                    <i class="fa fa-cog"></i> Manage Team Tools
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
        <div class="oh-sub oh-muted" style="text-align:center;padding:18px;font-size:13px">
            No external tools added yet. Click <strong>Manage Team Tools</strong> to add links with custom logos/pictures (FortiManager, ServiceNow, Grafana, vCenter, ISP portals, etc.), or add a <strong>Personal Bookmark</strong> above.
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
    @endif
</div>

{{-- 2-COLUMN BOTTOM: LibreNMS Ecosystem (Left) + Sites Needing Attention (Right) --}}
<div class="row">
    <div class="col-md-5">
        <div class="oh-card">
            <h4 style="margin:0 0 12px;font-weight:700"><i class="fa fa-plug" style="color:#64748b"></i> LibreNMS Ecosystem</h4>
            <div style="display:flex;flex-direction:column;gap:8px">
                @foreach($plugins as $pKey => $p)
                    @php
                        $enabled = !empty($p['enabled']) && !empty($p['url']);
                    @endphp
                    <div class="oh-sub" style="display:flex;align-items:center;justify-content:space-between;gap:10px;padding:10px 12px">
                        <div style="display:flex;align-items:center;gap:10px;min-width:0">
                            <div class="oh-tool-icon" style="background:{{ $p['accent'] }}"><i class="fa {{ $p['icon'] }}"></i></div>
                            <div style="min-width:0">
                                <strong style="display:block;font-size:13.5px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">{{ $p['label'] }}</strong>
                                <div class="oh-muted" style="font-size:11.5px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">{{ $p['description'] }}</div>
                            </div>
                        </div>
                        @if($enabled)
                            <a href="{{ $p['url'] }}" class="btn btn-xs btn-default" style="flex-shrink:0">Open &rarr;</a>
                        @else
                            <span class="oh-badge oh-b-warn" style="flex-shrink:0">Disabled</span>
                        @endif
                    </div>
                @endforeach
            </div>
        </div>
    </div>

    <div class="col-md-7">
        <div class="oh-card">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px">
                <h4 style="margin:0;font-weight:700"><i class="fa fa-exclamation-triangle" style="color:#f59e0b"></i> Sites Needing Attention</h4>
                <a href="{{ route('ops_hub.sites.index') }}" class="btn btn-xs btn-default">View All {{ number_format($fleet['sites_total']) }} Sites &rarr;</a>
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

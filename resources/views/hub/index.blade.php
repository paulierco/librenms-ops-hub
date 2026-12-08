@extends('ops-hub::layouts.hub')

@section('ops_hub_content')
@php
    $hs = $health['summary'] ?? [];
    $monitoredSites = max(1, $fleet['sites_total'] - $fleet['sites_unmonitored']);
    $healthyPct = round(($fleet['sites_healthy'] / $monitoredSites) * 100, 1);
    $lanOpTotal = (int) ($lanHealth['operational_total'] ?? 0);
    $backupTotal = $lanHealth['backup_total'] ?? null;
    $backupPct = $lanHealth['backup_compliance_pct'] ?? null;
    $backupSource = (string) ($lanHealth['backup_source'] ?? 'Oxidized');
    $inventoryTotal = (int) ($lanHealth['inventory_total'] ?? 0);
    $covColor = $fleet['coverage_pct'] >= 90 ? '#10b981' : ($fleet['coverage_pct'] >= 70 ? '#f59e0b' : '#f97316');
@endphp

{{-- Context Bar with Actual Snapshot Age & Integrations Pill --}}
<div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:12px;font-size:12.5px">
    <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
        <strong>Global network</strong>
        <a href="{{ route('ops_hub.sites.index') }}" class="oh-badge oh-b-muted" style="text-decoration:none">{{ number_format($fleet['sites_total']) }} sites</a>
        <a href="{{ route('ops_hub.health.index') }}" class="oh-badge {{ ($hs['unavailable'] ?? 0) > 0 ? 'oh-b-crit' : (($hs['degraded'] ?? 0) > 0 ? 'oh-b-warn' : 'oh-b-ok') }}" style="text-decoration:none">
            Integrations: {{ (int) ($hs['operational'] ?? 0) }}/{{ (int) ($hs['active_total'] ?? 0) }} active
            @if(($hs['degraded'] ?? 0) > 0) · {{ (int) $hs['degraded'] }} degraded @endif
        </a>
        <a href="{{ route('ops_hub.operations.index', ['tab' => 'endpoint']) }}" class="oh-badge oh-b-info" style="text-decoration:none">
            <i class="fa fa-crosshairs"></i> Endpoint Finder
        </a>
    </div>
    <div class="oh-muted">Data age: <strong>{{ $dataAgeHuman }}</strong> · Rendered {{ $updatedAt }}</div>
</div>

{{-- 6 Refined KPI Cards (Operational Health separated from Monitoring Coverage & Backups) --}}
<div class="oh-kpi-grid">
    <a href="{{ route('ops_hub.sites.index') }}" class="oh-kpi-card">
        <div class="oh-muted" style="font-size:12px">Registered sites</div>
        <div class="oh-kpi-val">{{ number_format($fleet['sites_total']) }}</div>
        <div class="oh-bar-track"><div class="oh-bar-fill" style="width:{{ $healthyPct }}%;background:{{ $fleet['sites_critical'] > 0 ? '#ef4444' : ($fleet['sites_degraded'] > 0 ? '#f59e0b' : '#10b981') }}"></div></div>
        <div style="font-size:11.5px" class="oh-muted">
            <span class="text-success">{{ $fleet['sites_healthy'] }} healthy</span>
            @if($fleet['sites_affected'] > 0) · <span class="text-warning">{{ $fleet['sites_affected'] }} affected</span> @endif
            @if($fleet['sites_unmonitored'] > 0) · <span>{{ $fleet['sites_unmonitored'] }} unmonitored</span> @endif
        </div>
    </a>

    <a href="{{ route('ops_hub.sites.index') }}" class="oh-kpi-card">
        <div class="oh-muted" style="font-size:12px">Availability</div>
        <div class="oh-kpi-val" style="color:{{ $fleet['devices_down'] > 0 ? ($fleet['online_pct'] < 95 ? '#ef4444' : '#f59e0b') : '#10b981' }}">
            {{ $fleet['devices_monitored'] > 0 ? number_format($fleet['online_pct'], 1).'%' : 'N/A' }}
        </div>
        <div style="font-size:12px">
            <span class="text-success">{{ number_format($fleet['devices_online']) }} online</span>
            @if($fleet['devices_down'] > 0) · <span class="text-danger">{{ number_format($fleet['devices_down']) }} down</span> @endif
        </div>
    </a>

    <a href="{{ route('ops_hub.sites.index') }}" class="oh-kpi-card">
        <div class="oh-muted" style="font-size:12px">Monitoring coverage</div>
        <div class="oh-kpi-val" style="color:{{ $covColor }}">{{ number_format($fleet['coverage_pct'], 1) }}%</div>
        <div class="oh-muted" style="font-size:12px">
            {{ number_format($fleet['devices_disabled'] + $fleet['devices_ignored']) }} disabled/ignored
            <span style="opacity:.8">({{ number_format($fleet['devices_monitored']) }}/{{ number_format($fleet['devices_total']) }})</span>
        </div>
    </a>

    <a href="{{ route('ops_hub.incidents.index') }}" class="oh-kpi-card">
        <div class="oh-muted" style="font-size:12px">Active incidents</div>
        <div class="oh-kpi-val" style="color:{{ ($incidents['critical_count'] ?? 0) > 0 ? '#ef4444' : (($incidents['correlated_count'] ?? 0) > 0 ? '#f59e0b' : '#10b981') }}">
            {{ (int) ($incidents['correlated_count'] ?? 0) }}
        </div>
        <div style="font-size:12px" class="oh-muted">
            <span class="{{ ($incidents['critical_count'] ?? 0) > 0 ? 'text-danger' : '' }}">{{ (int) ($incidents['critical_count'] ?? 0) }} critical</span> ·
            {{ (int) ($incidents['new_count'] ?? 0) }} new
        </div>
    </a>

    <a href="{{ route('ops_hub.operations.index', ['tab' => 'lan']) }}" class="oh-kpi-card">
        <div class="oh-muted" style="font-size:12px">LAN health findings</div>
        <div class="oh-kpi-val" style="color:{{ $lanOpTotal > 0 ? '#f59e0b' : '#10b981' }}">{{ number_format($lanOpTotal) }}</div>
        <div class="oh-muted" style="font-size:12px">Excluding backup findings</div>
    </a>

    <a href="{{ route('ops_hub.operations.index', ['tab' => 'lan']) }}" class="oh-kpi-card">
        <div class="oh-muted" style="font-size:12px">Configuration backups</div>
        @if($backupPct !== null)
            <div class="oh-kpi-val" style="color:{{ $backupPct >= 95 ? '#10b981' : ($backupPct >= 80 ? '#f59e0b' : '#ef4444') }}">{{ number_format((float) $backupPct, 1) }}%</div>
            <div class="oh-muted" style="font-size:12px">
                {{ number_format((int) $backupTotal) }} failed/stale/missing · {{ number_format($inventoryTotal) }} inventory gaps
            </div>
        @else
            <div class="oh-kpi-val oh-muted">N/A</div>
            <div class="oh-muted" style="font-size:12px">{{ $backupSource }} · {{ number_format($inventoryTotal) }} inventory gaps</div>
        @endif
    </a>
</div>

{{-- PROBLEMS FIRST: Sites Requiring Attention --}}
<div class="oh-card">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:10px">
        <div style="display:flex;align-items:center;gap:8px">
            <i class="fa fa-exclamation-triangle text-warning"></i>
            <h4 style="margin:0;font-weight:700">Sites requiring attention</h4>
            <span class="oh-badge {{ count($affectedSites) > 0 ? 'oh-b-warn' : 'oh-b-ok' }}">{{ count($affectedSites) }} affected</span>
        </div>
        <div style="display:flex;gap:10px;align-items:center">
            <label style="margin:0;font-size:12px;font-weight:400;cursor:pointer" class="oh-muted">
                <input type="checkbox" id="ohShowHealthyToggle"> Show healthy sites
            </label>
            <a href="{{ route('ops_hub.sites.index') }}" style="font-size:12.5px">View all &rarr;</a>
        </div>
    </div>

    @if(count($affectedSites) === 0)
        <div class="oh-sub" style="display:flex;align-items:center;gap:10px">
            <i class="fa fa-check-circle text-success" style="font-size:18px"></i>
            <div><strong>All {{ number_format($fleet['sites_healthy']) }} monitored sites are healthy.</strong> <span class="oh-muted">No unreachable monitored devices or active critical alerts.</span></div>
        </div>
    @else
        <div class="table-responsive">
            <table class="table table-condensed table-hover" style="margin:0">
                <thead>
                    <tr class="oh-muted">
                        <th>Site</th>
                        <th>Health</th>
                        <th>Issue</th>
                        <th>Monitored devices</th>
                        <th>Alerts</th>
                        <th>Duration</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($affectedSites as $s)
                        @php
                            $st = (string) ($s['status'] ?? 'degraded');
                            $bClass = match($st) { 'critical' => 'oh-b-crit', 'degraded' => 'oh-b-warn', 'unknown' => 'oh-b-muted', default => 'oh-b-info' };
                            $mon = (int) ($s['devices_monitored'] ?? ((int) ($s['devices_online'] ?? 0) + (int) ($s['devices_down'] ?? 0)));
                            $dis = (int) ($s['devices_disabled'] ?? 0);
                            $scoreTxt = isset($s['health_score']) && is_numeric($s['health_score']) ? ((int) $s['health_score'].'/100') : 'N/A';
                        @endphp
                        <tr>
                            <td><a href="{{ route('ops_hub.sites.show', ['locationId' => (int) $s['location_id']]) }}"><strong>{{ $s['location_name'] }}</strong></a></td>
                            <td><span class="oh-badge {{ $bClass }}">{{ $scoreTxt }} · {{ ucfirst($st) }}</span></td>
                            <td>{{ $s['primary_issue'] ?: 'Attention needed' }}</td>
                            <td>
                                {{ (int) ($s['devices_online'] ?? 0) }}/{{ $mon }}
                                @if(($s['devices_down'] ?? 0) > 0)<span class="text-danger">({{ (int) $s['devices_down'] }} down)</span>@endif
                                @if($dis > 0)<span class="oh-muted" style="font-size:11px">+{{ $dis }} dis</span>@endif
                            </td>
                            <td>{{ (int) ($s['alerts_active'] ?? 0) }} @if(($s['alerts_critical'] ?? 0) > 0)<span class="text-danger">({{ (int) $s['alerts_critical'] }} crit)</span>@endif</td>
                            <td class="oh-muted">{{ $s['since_human'] ?: '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    <div id="ohHealthyPreview" style="display:none;margin-top:12px">
        <div class="oh-muted" style="font-size:11.5px;margin-bottom:6px;text-transform:uppercase">Healthy Sites (Sample)</div>
        <div style="display:flex;gap:8px;flex-wrap:wrap">
            @foreach($healthySitesPreview as $hsItem)
                @php $monH = (int) ($hsItem['devices_monitored'] ?? ((int) ($hsItem['devices_online'] ?? 0) + (int) ($hsItem['devices_down'] ?? 0))); @endphp
                <a href="{{ route('ops_hub.sites.show', ['locationId' => (int) $hsItem['location_id']]) }}" class="oh-badge oh-b-ok" style="text-decoration:none">
                    {{ $hsItem['location_name'] }} · {{ (int) ($hsItem['devices_online'] ?? 0) }}/{{ $monH }}
                </a>
            @endforeach
        </div>
    </div>
</div>

{{-- Second Row: Incident Center + LAN Health Preview --}}
<div class="row">
    <div class="col-md-6">
        <div class="oh-card" style="height:calc(100% - 14px)">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px">
                <div style="display:flex;align-items:center;gap:8px">
                    <i class="fa fa-magic" style="color:#c084fc"></i>
                    <h4 style="margin:0;font-weight:700">Incident &amp; Investigation Center</h4>
                </div>
                <span class="oh-badge oh-b-purple">{{ (int) ($incidents['correlated_count'] ?? 0) }} active</span>
            </div>

            @if(empty($incidents['incidents']))
                <div class="oh-sub oh-muted">No correlated site outages detected.</div>
            @else
                @foreach(array_slice($incidents['incidents'], 0, 2) as $inc)
                    <div class="oh-sub" style="margin-bottom:8px;border-left:3px solid {{ $inc['severity'] === 'critical' ? '#ef4444' : '#f59e0b' }}">
                        <div style="display:flex;justify-content:space-between;align-items:center;gap:8px">
                            <strong>{{ $inc['title'] }}</strong>
                            <span class="oh-badge {{ $inc['status'] === 'new' ? 'oh-b-warn' : 'oh-b-info' }}">{{ ucfirst($inc['status']) }} · {{ $inc['duration_human'] }}</span>
                        </div>
                        <div class="oh-muted" style="font-size:12px;margin:4px 0 6px">{{ $inc['confirmed_symptom'] }}</div>
                        <div style="display:flex;gap:12px;font-size:12px">
                            <a href="{{ route('ops_hub.incidents.index') }}">Open investigation &rarr;</a>
                            @if(($inc['location_id'] ?? 0) > 0)
                                <a href="{{ route('ops_hub.sites.show', ['locationId' => (int) $inc['location_id']]) }}">Site 360° &rarr;</a>
                            @endif
                        </div>
                    </div>
                @endforeach
            @endif
        </div>
    </div>

    <div class="col-md-6">
        <div class="oh-card" style="height:calc(100% - 14px)">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px">
                <h4 style="margin:0;font-weight:700"><i class="fa fa-sliders" style="color:#60a5fa"></i> LAN operational health</h4>
                <a href="{{ route('ops_hub.operations.index', ['tab' => 'lan']) }}" style="font-size:12.5px">Details &rarr;</a>
            </div>
            <div style="display:grid;grid-template-columns:repeat(3, 1fr);gap:8px">
                @foreach(array_slice($lanHealth['summary'] ?? [], 0, 9) as $row)
                    @php
                        $hasTel = !empty($row['has_telemetry']);
                        $col = !$hasTel ? '#64748b' : ($row['severity'] === 'critical' ? '#ef4444' : ($row['severity'] === 'warning' ? '#f59e0b' : '#10b981'));
                    @endphp
                    <a href="{{ route('ops_hub.operations.index', ['tab' => 'lan']) }}#lan-{{ $row['key'] }}" class="oh-sub" style="padding:8px 10px;text-decoration:none;color:inherit">
                        <div style="display:flex;justify-content:space-between;align-items:center">
                            <i class="fa {{ $row['icon'] }}" style="color:{{ $col }}"></i>
                            <strong style="font-size:16px;color:{{ $col }}">{{ $hasTel ? (int) $row['count'] : 'N/A' }}</strong>
                        </div>
                        <div class="oh-muted" style="font-size:11.5px;margin-top:3px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">{{ $row['label'] }}</div>
                    </a>
                @endforeach
            </div>
        </div>
    </div>
</div>

{{-- TOOLS SECOND: Compact Network Operations Tools & Bookmarks --}}
<div class="oh-card oh-hide-wallboard">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:12px">
        <div style="display:flex;align-items:center;gap:10px">
            <h4 style="margin:0;font-weight:700">Network operations tools</h4>
            <input type="text" id="ohToolFilter" class="form-control input-sm" placeholder="Filter tools..." style="width:170px">
        </div>
        <div style="display:flex;gap:8px;align-items:center">
            <button type="button" class="btn btn-default btn-xs" onclick="document.getElementById('ohAddBmForm').style.display = document.getElementById('ohAddBmForm').style.display === 'none' ? 'block' : 'none'">
                <i class="fa fa-plus"></i> Personal bookmark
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

<script>
document.getElementById('ohShowHealthyToggle')?.addEventListener('change', function() {
    document.getElementById('ohHealthyPreview').style.display = this.checked ? 'block' : 'none';
});
document.getElementById('ohToolFilter')?.addEventListener('input', function() {
    const q = this.value.trim().toLowerCase();
    document.querySelectorAll('#ohToolGrid .oh-tool-card').forEach(el => {
        el.style.display = (!q || (el.dataset.search || '').includes(q)) ? '' : 'none';
    });
});
</script>
@endsection

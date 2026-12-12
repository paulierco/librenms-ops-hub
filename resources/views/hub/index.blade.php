@extends('ops-hub::layouts.hub')

@section('ops_hub_content')
@php
    $view = in_array($activeView ?? 'noc', ['noc', 'engineering', 'tools'], true) ? (string) $activeView : 'noc';
    $nm = is_array($nocModel ?? null)
        ? $nocModel
        : \LibreNMS\Plugins\OpsHub\Services\SiteAggregatorService::buildNocDashboardModel(
            $view,
            $fleet ?? [],
            $allSites ?? [],
            $incidents ?? [],
            $lanHealth ?? [],
            $recentInvestigations ?? [],
        );
    $kpis = $nm['kpis'] ?? ['critical_sites' => 0, 'degraded_sites' => 0, 'active_incidents' => 0, 'monitoring_gaps' => 0, 'healthy_sites' => 0];
    $regions = $nm['regions'] ?? [];
    $infraProblems = $nm['infra_problems'] ?? [];
    $assignedInvs = $nm['assigned_investigations'] ?? [];

    $hs = $health['summary'] ?? [];
    $okInt = (int) ($hs['operational'] ?? 0);
    $totalInt = (int) ($hs['active_total'] ?? 0);
    $degInt = (int) ($hs['degraded'] ?? 0);
    $downInt = (int) ($hs['unavailable'] ?? 0);
    $nonOkIntegrations = array_values(array_filter(
        (array) ($health['items'] ?? []),
        static fn (array $it): bool => in_array((string) ($it['status'] ?? ''), ['unavailable', 'degraded'], true)
    ));

    $teamToolsCount = count($globalTools ?? []);
    $personalBmCount = count($userPrefs['bookmarks'] ?? []);
    $totalToolsCount = $teamToolsCount + $personalBmCount;

    $activeIncidentsList = array_slice((array) ($incidents['incidents'] ?? []), 0, 8);
    $affectedList = ! empty($affectedSites) ? array_slice($affectedSites, 0, 8) : array_slice($allSites ?? [], 0, 6);
    $handoverList = array_slice((array) ($handoverNotes ?? []), 0, 6);
    $changesList = array_slice((array) ($recentChanges ?? []), 0, 8);
    $maintList = array_slice((array) ($activeMaintenance ?? []), 0, 4);
@endphp

{{-- Primary 3-View Switcher: NOC Operations (default) | Engineering Workspace | Tools --}}
<div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:14px">
    <div id="ohHubViews" style="display:inline-flex;gap:6px;padding:4px;border-radius:10px;background:var(--oh-card);border:1px solid var(--oh-border);flex-wrap:wrap">
        <a href="{{ route('ops_hub.index', ['view' => 'noc']) }}" data-oh-view="noc" class="oh-tab {{ $view === 'noc' ? 'active' : '' }}">
            <i class="fa fa-tachometer"></i> NOC Operations
            @if(($kpis['critical_sites'] + $kpis['active_incidents']) > 0)
                <span class="oh-badge {{ $kpis['critical_sites'] > 0 ? 'oh-b-crit' : 'oh-b-warn' }}" style="font-size:10px;padding:1px 6px">{{ (int) ($kpis['critical_sites'] + $kpis['active_incidents']) }}</span>
            @endif
        </a>
        <a href="{{ route('ops_hub.index', ['view' => 'engineering']) }}" data-oh-view="engineering" class="oh-tab {{ $view === 'engineering' ? 'active' : '' }}">
            <i class="fa fa-wrench"></i> Engineering Workspace
            @if(count($assignedInvs) > 0)
                <span class="oh-badge oh-b-info" style="font-size:10px;padding:1px 6px">{{ count($assignedInvs) }}</span>
            @endif
        </a>
        <a href="{{ route('ops_hub.index', ['view' => 'tools']) }}" data-oh-view="tools" class="oh-tab {{ $view === 'tools' ? 'active' : '' }}">
            <i class="fa fa-rocket"></i> Tools
            <span class="oh-badge oh-b-muted" style="font-size:10px;padding:1px 6px">{{ $totalToolsCount + count($plugins ?? []) }}</span>
        </a>
    </div>

    <div class="oh-muted" style="font-size:12px;display:flex;align-items:center;gap:10px;flex-wrap:wrap">
        @if(!empty($maintList))
            <span class="oh-badge oh-b-info"><i class="fa fa-calendar"></i> {{ count($maintList) }} active maintenance</span>
        @endif
        <span><i class="fa fa-clock-o"></i> Data age: {{ $dataAgeHuman ?? 'just now' }}</span>
        <span>{{ number_format((int) ($fleet['devices_online'] ?? 0)) }}/{{ number_format((int) ($fleet['devices_monitored'] ?? 0)) }} devices online</span>
    </div>
</div>

{{-- ===================================================================== --}}
{{-- VIEW 1: NOC OPERATIONS (Default — Active Operational Problems)        --}}
{{-- ===================================================================== --}}
<div id="ohView-noc" style="{{ $view === 'noc' ? '' : 'display:none' }}">
    {{-- 5-KPI Strip: Critical sites | Degraded sites | Active incidents | Monitoring gaps | Healthy sites --}}
    <div class="oh-kpi-grid" style="grid-template-columns:repeat(auto-fit, minmax(175px, 1fr))">
        <a href="{{ route('ops_hub.sites.index', ['status' => 'critical']) }}" class="oh-kpi-card" style="border-left:4px solid #ef4444">
            <div style="display:flex;align-items:center;gap:6px;font-size:12px" class="oh-muted">
                <span class="oh-dot oh-dot-crit"></span> Critical sites
            </div>
            <div class="oh-kpi-val" style="color:{{ $kpis['critical_sites'] > 0 ? '#ef4444' : 'inherit' }}">{{ number_format($kpis['critical_sites']) }}</div>
            <div class="oh-muted" style="font-size:11.5px">
                @if(($fleet['devices_down'] ?? 0) > 0)<span class="text-danger">{{ number_format((int) $fleet['devices_down']) }} devices down</span>@else No outages @endif
            </div>
        </a>

        <a href="{{ route('ops_hub.sites.index', ['status' => 'degraded']) }}" class="oh-kpi-card" style="border-left:4px solid #f59e0b">
            <div style="display:flex;align-items:center;gap:6px;font-size:12px" class="oh-muted">
                <span class="oh-dot oh-dot-warn"></span> Degraded sites
            </div>
            <div class="oh-kpi-val" style="color:{{ $kpis['degraded_sites'] > 0 ? '#f59e0b' : 'inherit' }}">{{ number_format($kpis['degraded_sites']) }}</div>
            <div class="oh-muted" style="font-size:11.5px">Partial impairment / warnings</div>
        </a>

        <a href="{{ route('ops_hub.incidents.index') }}" class="oh-kpi-card" style="border-left:4px solid #3b82f6">
            <div style="display:flex;align-items:center;gap:6px;font-size:12px" class="oh-muted">
                <span class="oh-dot" style="background:#3b82f6"></span> Active incidents
            </div>
            <div class="oh-kpi-val" style="color:{{ $kpis['active_incidents'] > 0 ? '#60a5fa' : 'inherit' }}">{{ number_format($kpis['active_incidents']) }}</div>
            <div class="oh-muted" style="font-size:11.5px">
                {{ number_format((int) ($incidents['raw_alert_count'] ?? 0)) }} raw alerts
                @if(($incidents['critical_count'] ?? 0) > 0) · <span class="text-danger">{{ (int) $incidents['critical_count'] }} crit</span>@endif
            </div>
        </a>

        <a href="{{ route('ops_hub.sites.index', ['status' => 'unknown']) }}" class="oh-kpi-card" style="border-left:4px solid #eab308">
            <div style="display:flex;align-items:center;gap:6px;font-size:12px" class="oh-muted">
                <span class="oh-dot" style="background:#eab308"></span> Monitoring gaps
            </div>
            <div class="oh-kpi-val" style="color:{{ $kpis['monitoring_gaps'] > 0 ? '#eab308' : 'inherit' }}">{{ number_format($kpis['monitoring_gaps']) }}</div>
            <div class="oh-muted" style="font-size:11.5px">
                {{ (int) ($fleet['sites_unknown'] ?? 0) }} stale · {{ (int) ($fleet['sites_unmonitored'] ?? 0) }} unmonitored
            </div>
        </a>

        <a href="{{ route('ops_hub.sites.index', ['status' => 'healthy']) }}" class="oh-kpi-card" style="border-left:4px solid #10b981">
            <div style="display:flex;align-items:center;gap:6px;font-size:12px" class="oh-muted">
                <span class="oh-dot oh-dot-ok"></span> Healthy sites
            </div>
            <div class="oh-kpi-val" style="color:#10b981">{{ number_format($kpis['healthy_sites']) }}</div>
            <div class="oh-muted" style="font-size:11.5px">of {{ number_format((int) ($fleet['sites_total'] ?? 0)) }} total sites</div>
        </a>
    </div>

    {{-- 2-Column Prioritized Operations Grid: Main Area (Left) + Secondary Area (Right) --}}
    <div class="row">
        {{-- MAIN AREA (Left) --}}
        <div class="col-md-8">
            {{-- 1. Active correlated incidents --}}
            <div class="oh-card">
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px">
                    <h4 style="margin:0;font-weight:700"><i class="fa fa-bolt" style="color:#3b82f6"></i> Active Correlated Incidents</h4>
                    <a href="{{ route('ops_hub.incidents.index') }}" style="font-size:12px">Incident Center &rarr;</a>
                </div>
                @if(empty($activeIncidentsList))
                    <div class="oh-sub" style="color:#10b981;font-size:12.5px">
                        <i class="fa fa-check-circle"></i> No active correlated incidents across monitored sites.
                    </div>
                @else
                    <div class="table-responsive">
                        <table class="table table-condensed table-hover" style="margin:0;font-size:12.5px">
                            <thead><tr class="oh-muted"><th>Incident</th><th>Location</th><th>Issue</th><th>Owner</th><th>State</th><th>Alerts</th></tr></thead>
                            <tbody>
                                @foreach($activeIncidentsList as $inc)
                                    @php
                                        $iSev = (string) ($inc['severity'] ?? 'warning');
                                        $iState = (string) ($inc['state'] ?? 'new');
                                        $iOwner = trim((string) ($inc['owner'] ?? ''));
                                        $iLocId = (int) ($inc['location_id'] ?? 0);
                                    @endphp
                                    <tr>
                                        <td><span class="oh-badge {{ $iSev === 'critical' ? 'oh-b-crit' : 'oh-b-warn' }}" style="font-size:10.5px">{{ $inc['incident_code'] ?? 'INC' }}</span></td>
                                        <td>
                                            @if($iLocId > 0)
                                                <a href="{{ route('ops_hub.sites.show', ['locationId' => $iLocId]) }}"><strong>{{ $inc['site'] ?? $inc['location_name'] ?? 'Site' }}</strong></a>
                                            @else
                                                <strong>{{ $inc['site'] ?? 'Global' }}</strong>
                                            @endif
                                        </td>
                                        <td>{{ \Illuminate\Support\Str::limit((string) ($inc['title'] ?? $inc['category_label'] ?? 'Alert cluster'), 48) }}</td>
                                        <td>
                                            @if($iOwner !== '')
                                                <span class="oh-badge oh-b-info" style="font-size:10.5px">{{ $iOwner }}</span>
                                            @else
                                                <span class="oh-badge oh-b-warn" style="font-size:10.5px">Unassigned</span>
                                            @endif
                                        </td>
                                        <td class="oh-muted">{{ ucfirst(str_replace('_', ' ', $iState)) }}</td>
                                        <td><strong>{{ (int) ($inc['alert_count'] ?? 1) }}</strong></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>

            {{-- 2. Most affected locations --}}
            <div class="oh-card">
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px">
                    <h4 style="margin:0;font-weight:700"><i class="fa fa-exclamation-triangle" style="color:#f59e0b"></i> Most Affected Locations</h4>
                    <a href="{{ route('ops_hub.sites.index') }}" style="font-size:12px">All {{ number_format((int) ($fleet['sites_total'] ?? 0)) }} Sites &rarr;</a>
                </div>
                <div class="table-responsive">
                    <table class="table table-condensed table-hover" style="margin:0;font-size:12.5px">
                        <thead><tr class="oh-muted"><th>Location</th><th>Status</th><th>Score</th><th>Devices</th><th>Alerts</th><th>Primary Issue</th></tr></thead>
                        <tbody>
                            @forelse($affectedList as $s)
                                @php
                                    $st = (string) ($s['status'] ?? 'healthy');
                                    $bClass = match($st) {
                                        'critical' => 'oh-b-crit',
                                        'degraded' => 'oh-b-warn',
                                        'unknown', 'unmonitored' => 'oh-b-muted',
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
                                    <td class="oh-muted">{{ \Illuminate\Support\Str::limit((string) ($s['primary_issue'] ?? ($st === 'healthy' ? 'Operational' : 'Check cockpit')), 42) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="6" class="oh-muted" style="text-align:center;padding:14px">No sites found.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            {{-- 3. Infrastructure problems --}}
            <div class="oh-card">
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px">
                    <h4 style="margin:0;font-weight:700"><i class="fa fa-sitemap" style="color:#f59e0b"></i> Infrastructure Problems</h4>
                    <a href="{{ route('ops_hub.operations.index') }}" style="font-size:12px">LAN Operations &rarr;</a>
                </div>
                <div style="display:grid;grid-template-columns:repeat(auto-fill, minmax(150px, 1fr));gap:8px">
                    @foreach($infraProblems as $ip)
                        @php
                            $hasT = ! empty($ip['has_telemetry']);
                            $cnt = $ip['count'];
                            $col = ! $hasT ? '#64748b' : ($ip['severity'] === 'critical' ? '#ef4444' : ($cnt > 0 ? '#f59e0b' : '#10b981'));
                        @endphp
                        <a href="{{ route('ops_hub.operations.index') }}#lan-{{ $ip['key'] }}" class="oh-sub" style="text-decoration:none;border-left:3px solid {{ $col }};padding:8px 10px">
                            <div style="display:flex;justify-content:space-between;align-items:center">
                                <i class="fa {{ $ip['icon'] }}" style="color:{{ $col }}"></i>
                                <strong style="font-size:17px;color:{{ $col }}">{{ $hasT ? number_format((int) $cnt) : 'N/A' }}</strong>
                            </div>
                            <div style="font-size:11.5px;font-weight:600;margin-top:3px">{{ $ip['label'] }}</div>
                        </a>
                    @endforeach
                </div>
            </div>

            {{-- 4. Assigned investigations --}}
            <div class="oh-card">
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px">
                    <h4 style="margin:0;font-weight:700"><i class="fa fa-search" style="color:#c084fc"></i> Assigned Investigations</h4>
                    <a href="{{ route('ops_hub.index', ['view' => 'engineering']) }}" data-oh-view-jump="engineering" style="font-size:12px">Engineering Workspace &rarr;</a>
                </div>
                @if(empty($assignedInvs))
                    <div class="oh-sub oh-muted" style="font-size:12.5px">No assigned incident investigations or recent AI analyses yet.</div>
                @else
                    <div class="table-responsive">
                        <table class="table table-condensed table-hover" style="margin:0;font-size:12px">
                            <thead><tr class="oh-muted"><th>ID</th><th>Location</th><th>Summary</th><th>Owner</th><th>Status</th></tr></thead>
                            <tbody>
                                @foreach(array_slice($assignedInvs, 0, 5) as $ai)
                                    <tr>
                                        <td><span class="oh-badge {{ $ai['kind'] === 'ai' ? 'oh-b-purple' : 'oh-b-info' }}" style="font-size:10px">{{ $ai['id'] }}</span></td>
                                        <td>
                                            @if($ai['location_id'] > 0)
                                                <a href="{{ route('ops_hub.sites.show', ['locationId' => (int) $ai['location_id']]) }}"><strong>{{ $ai['site'] }}</strong></a>
                                            @else
                                                <strong>{{ $ai['site'] }}</strong>
                                            @endif
                                        </td>
                                        <td>{{ \Illuminate\Support\Str::limit((string) $ai['title'], 50) }}</td>
                                        <td class="oh-muted">{{ $ai['owner'] }}</td>
                                        <td><span class="oh-badge oh-b-muted" style="font-size:10px">{{ ucfirst(str_replace('_', ' ', (string) $ai['status'])) }}</span></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        </div>

        {{-- SECONDARY AREA (Right) --}}
        <div class="col-md-4">
            {{-- 1. Regional health --}}
            <div class="oh-card">
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px">
                    <h4 style="margin:0;font-weight:700"><i class="fa fa-globe" style="color:#10b981"></i> Regional Health</h4>
                    <a href="{{ route('ops_hub.sites.index', ['group' => 'region']) }}" style="font-size:12px">Heatmap &rarr;</a>
                </div>
                @forelse($regions as $rg)
                    @php
                        $rTot = max(1, (int) $rg['total']);
                        $pctOk = round(((int) $rg['healthy'] / $rTot) * 100, 1);
                        $pctDeg = round(((int) $rg['degraded'] / $rTot) * 100, 1);
                        $pctCrit = round(((int) $rg['critical'] / $rTot) * 100, 1);
                    @endphp
                    <div style="margin-bottom:9px">
                        <div style="display:flex;justify-content:space-between;font-size:12px">
                            <strong>{{ $rg['name'] }}</strong>
                            <span class="oh-muted">
                                {{ $rg['healthy'] }}/{{ $rg['total'] }} OK
                                @if($rg['critical'] > 0) · <span class="text-danger">{{ $rg['critical'] }} crit</span>@endif
                                @if($rg['degraded'] > 0) · <span class="text-warning">{{ $rg['degraded'] }} deg</span>@endif
                            </span>
                        </div>
                        <div class="oh-bar-track" style="height:6px;margin:3px 0;display:flex">
                            @if($pctOk > 0)<div style="width:{{ $pctOk }}%;height:100%;background:#10b981"></div>@endif
                            @if($pctDeg > 0)<div style="width:{{ $pctDeg }}%;height:100%;background:#f59e0b"></div>@endif
                            @if($pctCrit > 0)<div style="width:{{ $pctCrit }}%;height:100%;background:#ef4444"></div>@endif
                        </div>
                    </div>
                @empty
                    <div class="oh-sub oh-muted" style="font-size:12px">No site locations discovered yet.</div>
                @endforelse
            </div>

            {{-- 2. Recent changes --}}
            <div class="oh-card">
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px">
                    <h4 style="margin:0;font-weight:700"><i class="fa fa-code-fork" style="color:#60a5fa"></i> Recent Changes</h4>
                    <a href="{{ route('ops_hub.index', ['view' => 'engineering']) }}" data-oh-view-jump="engineering" style="font-size:12px">All &rarr;</a>
                </div>
                @forelse(array_slice($changesList, 0, 5) as $ch)
                    <div style="padding:6px 0;border-bottom:1px solid var(--oh-border);font-size:12px">
                        <div style="display:flex;justify-content:space-between;gap:6px">
                            <strong>{{ $ch['hostname'] }}</strong>
                            <span class="oh-badge oh-b-muted" style="font-size:10px">{{ $ch['type'] }}</span>
                        </div>
                        <div class="oh-muted" style="font-size:11.5px;margin-top:2px">{{ \Illuminate\Support\Str::limit($ch['message'], 75) }}</div>
                    </div>
                @empty
                    <div class="oh-sub oh-muted" style="font-size:12px">No configuration or system changes recorded in the last 7 days.</div>
                @endforelse
            </div>

            {{-- 3. Integration health --}}
            <div class="oh-card">
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px">
                    <h4 style="margin:0;font-weight:700"><i class="fa fa-heartbeat" style="color:{{ $downInt > 0 ? '#ef4444' : ($degInt > 0 ? '#f59e0b' : '#10b981') }}"></i> Integration Health</h4>
                    <a href="{{ route('ops_hub.health.index') }}" style="font-size:12px">Details &rarr;</a>
                </div>
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;font-size:12.5px">
                    <strong>{{ $okInt }}/{{ $totalInt }} operational</strong>
                    @if($downInt > 0)
                        <span class="oh-badge oh-b-crit">{{ $downInt }} down</span>
                    @elseif($degInt > 0)
                        <span class="oh-badge oh-b-warn">{{ $degInt }} degraded</span>
                    @else
                        <span class="oh-badge oh-b-ok">All healthy</span>
                    @endif
                </div>
                @foreach(array_slice($nonOkIntegrations, 0, 4) as $ni)
                    <div style="display:flex;justify-content:space-between;align-items:center;font-size:12px;padding:4px 0;border-top:1px solid var(--oh-border)">
                        <span>{{ $ni['label'] ?? $ni['key'] }}</span>
                        <span class="oh-badge {{ ($ni['status'] ?? '') === 'unavailable' ? 'oh-b-crit' : 'oh-b-warn' }}" style="font-size:10px">{{ ucfirst((string) ($ni['status'] ?? 'issue')) }}</span>
                    </div>
                @endforeach
            </div>

            {{-- 4. Shift handover --}}
            <div class="oh-card">
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px">
                    <h4 style="margin:0;font-weight:700"><i class="fa fa-exchange" style="color:#a78bfa"></i> Shift Handover</h4>
                    <a href="{{ route('ops_hub.incidents.index') }}#handover" style="font-size:12px">Manage &rarr;</a>
                </div>
                @forelse(array_slice($handoverList, 0, 4) as $hn)
                    <div style="padding:6px 0;border-bottom:1px solid var(--oh-border);font-size:12px">
                        <div style="display:flex;justify-content:space-between;gap:6px">
                            <strong>{{ $hn['site_name'] ?? $hn['title'] ?? 'Handover note' }}</strong>
                            <span class="oh-muted" style="font-size:10.5px">{{ $hn['author'] ?? '' }}</span>
                        </div>
                        <div class="oh-muted" style="font-size:11.5px;margin-top:2px">{{ \Illuminate\Support\Str::limit((string) ($hn['note'] ?? $hn['summary'] ?? ''), 90) }}</div>
                    </div>
                @empty
                    <div class="oh-sub oh-muted" style="font-size:12px">No open shift handover notes.</div>
                @endforelse
            </div>
        </div>
    </div>
</div>

{{-- ===================================================================== --}}
{{-- VIEW 2: ENGINEERING WORKSPACE (Investigations and Changes)            --}}
{{-- ===================================================================== --}}
<div id="ohView-engineering" style="{{ $view === 'engineering' ? '' : 'display:none' }}">
    <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(200px, 1fr));gap:10px;margin-bottom:14px">
        <a href="{{ route('ops_hub.operations.index') }}#endpoint-finder" class="oh-kpi-card" style="border-left:4px solid #3b82f6">
            <strong style="font-size:13.5px"><i class="fa fa-crosshairs" style="color:#3b82f6"></i> Endpoint Finder</strong>
            <div class="oh-muted" style="font-size:12px;margin-top:4px">Locate IP, MAC, VLAN, VRF &amp; 802.1X port</div>
        </a>
        <a href="{{ route('ops_hub.operations.index') }}#lan-path" class="oh-kpi-card" style="border-left:4px solid #10b981">
            <strong style="font-size:13.5px"><i class="fa fa-random" style="color:#10b981"></i> LAN Path Explorer</strong>
            <div class="oh-muted" style="font-size:12px;margin-top:4px">Trace L2 forwarding, STP, LACP &amp; optics</div>
        </a>
        <a href="{{ route('ops_hub.operations.index') }}#redundancy" class="oh-kpi-card" style="border-left:4px solid #f59e0b">
            <strong style="font-size:13.5px"><i class="fa fa-shield" style="color:#f59e0b"></i> Redundancy &amp; SPOFs</strong>
            <div class="oh-muted" style="font-size:12px;margin-top:4px">Core, LACP, Stack, PSU, Firewall HA &amp; STP</div>
        </a>
        <a href="{{ route('ops_hub.operations.index') }}#compliance" class="oh-kpi-card" style="border-left:4px solid #a855f7">
            <strong style="font-size:13.5px"><i class="fa fa-check-square-o" style="color:#a855f7"></i> Config Compliance</strong>
            <div class="oh-muted" style="font-size:12px;margin-top:4px">Nautobot Golden Config &amp; Oxidized backups</div>
        </a>
        <a href="{{ route('ops_hub.readiness.index') }}" class="oh-kpi-card" style="border-left:4px solid #06b6d4">
            <strong style="font-size:13.5px"><i class="fa fa-bar-chart" style="color:#06b6d4"></i> Site Readiness</strong>
            <div class="oh-muted" style="font-size:12px;margin-top:4px">Monthly 8-category operational reports</div>
        </a>
        <a href="{{ route('ops_hub.calendar.index') }}" class="oh-kpi-card" style="border-left:4px solid #ec4899">
            <strong style="font-size:13.5px"><i class="fa fa-calendar" style="color:#ec4899"></i> Change Calendar</strong>
            <div class="oh-muted" style="font-size:12px;margin-top:4px">6 sources &amp; overlap conflict detection</div>
        </a>
        <a href="{{ route('ops_hub.workload.index') }}" class="oh-kpi-card" style="border-left:4px solid #eab308">
            <strong style="font-size:13.5px"><i class="fa fa-users" style="color:#eab308"></i> Team Workload</strong>
            <div class="oh-muted" style="font-size:12px;margin-top:4px">MTTR, recurring sites &amp; capacity planning</div>
        </a>
    </div>

    <div class="row">
        <div class="col-md-7">
            <div class="oh-card">
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px">
                    <h4 style="margin:0;font-weight:700"><i class="fa fa-magic" style="color:#c084fc"></i> Active &amp; Recent Investigations</h4>
                    <a href="{{ route('ops_hub.incidents.index') }}" style="font-size:12px">Incident Center &rarr;</a>
                </div>
                @if(empty($assignedInvs))
                    <div class="oh-sub oh-muted" style="font-size:12.5px">No active investigations. Open any Site Operational Cockpit or Incident to launch a read-only AI investigation.</div>
                @else
                    <div class="table-responsive">
                        <table class="table table-condensed table-hover" style="margin:0;font-size:12.5px">
                            <thead><tr class="oh-muted"><th>ID</th><th>Location</th><th>Investigation</th><th>Owner</th><th>Status</th></tr></thead>
                            <tbody>
                                @foreach($assignedInvs as $inv)
                                    <tr>
                                        <td><span class="oh-badge {{ $inv['kind'] === 'ai' ? 'oh-b-purple' : 'oh-b-info' }}" style="font-size:10.5px">{{ $inv['id'] }}</span></td>
                                        <td>
                                            @if($inv['location_id'] > 0)
                                                <a href="{{ route('ops_hub.sites.show', ['locationId' => (int) $inv['location_id']]) }}"><strong>{{ $inv['site'] }}</strong></a>
                                            @else
                                                <strong>{{ $inv['site'] }}</strong>
                                            @endif
                                        </td>
                                        <td>{{ \Illuminate\Support\Str::limit((string) $inv['title'], 62) }}</td>
                                        <td class="oh-muted">{{ $inv['owner'] }}</td>
                                        <td><span class="oh-badge oh-b-muted">{{ ucfirst(str_replace('_', ' ', (string) $inv['status'])) }}</span></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>

            <div class="oh-card">
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px">
                    <h4 style="margin:0;font-weight:700"><i class="fa fa-code-fork" style="color:#60a5fa"></i> Recent Configuration &amp; Network Changes</h4>
                    <a href="{{ route('ops_hub.operations.index') }}" style="font-size:12px">Change Timeline &rarr;</a>
                </div>
                @if(empty($changesList))
                    <div class="oh-sub oh-muted" style="font-size:12.5px">No recorded configuration or system change events in the last 7 days.</div>
                @else
                    <div class="table-responsive">
                        <table class="table table-condensed table-hover" style="margin:0;font-size:12px">
                            <thead><tr class="oh-muted"><th>Time</th><th>Type</th><th>Device / Site</th><th>Message</th></tr></thead>
                            <tbody>
                                @foreach($changesList as $ch)
                                    <tr>
                                        <td class="oh-muted" style="white-space:nowrap">{{ $ch['datetime'] }}</td>
                                        <td><span class="oh-badge oh-b-muted" style="font-size:10px">{{ $ch['type'] }}</span></td>
                                        <td>
                                            <strong>{{ $ch['hostname'] }}</strong>
                                            @if(!empty($ch['location_id']) && !empty($ch['site_name']))
                                                <div class="oh-muted" style="font-size:11px"><a href="{{ route('ops_hub.sites.show', ['locationId' => (int) $ch['location_id']]) }}">{{ $ch['site_name'] }}</a></div>
                                            @endif
                                        </td>
                                        <td class="oh-muted">{{ $ch['message'] }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        </div>

        <div class="col-md-5">
            <div class="oh-card">
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px">
                    <h4 style="margin:0;font-weight:700"><i class="fa fa-exchange" style="color:#a78bfa"></i> Shift Handover Notes</h4>
                    <a href="{{ route('ops_hub.incidents.index') }}#handover" style="font-size:12px">Add / Resolve &rarr;</a>
                </div>
                @forelse($handoverList as $hn)
                    <div class="oh-sub" style="margin-bottom:8px;padding:9px 11px;font-size:12.5px">
                        <div style="display:flex;justify-content:space-between;gap:6px;margin-bottom:4px">
                            <strong>{{ $hn['site_name'] ?? $hn['title'] ?? 'Handover' }}</strong>
                            <span class="oh-muted" style="font-size:11px">{{ $hn['author'] ?? '' }}</span>
                        </div>
                        <div class="oh-muted">{{ $hn['note'] ?? $hn['summary'] ?? '' }}</div>
                    </div>
                @empty
                    <div class="oh-sub oh-muted" style="font-size:12.5px">No open shift handover notes right now.</div>
                @endforelse
            </div>
        </div>
    </div>
</div>

{{-- ===================================================================== --}}
{{-- VIEW 3: TOOLS (Visual Application Launchpad & Integrations)           --}}
{{-- ===================================================================== --}}
<div id="ohView-tools" style="{{ $view === 'tools' ? '' : 'display:none' }}">
    <div class="oh-card" id="ohLaunchpadCard">
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:12px">
            <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
                <h4 style="margin:0;font-weight:700"><i class="fa fa-rocket" style="color:#3b82f6"></i> Visual Application Launchpad &amp; Bookmarks</h4>
                @if($totalToolsCount > 0)
                    <input type="text" id="ohToolFilter" class="form-control input-sm" placeholder="Filter tools..." style="width:190px">
                @endif
            </div>
            <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
                <button type="button" class="btn btn-default btn-xs" id="ohToggleBmBtn">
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
            <div class="oh-sub oh-muted" style="text-align:center;padding:18px;font-size:12.5px">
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

    <div class="oh-card">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px">
            <h4 style="margin:0;font-weight:700"><i class="fa fa-plug" style="color:#64748b"></i> LibreNMS Ecosystem Plugins</h4>
            <a href="{{ route('ops_hub.health.index') }}" style="font-size:12px">Integration Health &rarr;</a>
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

<script>
(function() {
    const viewKeys = ['noc', 'engineering', 'tools'];
    function switchView(v, pushUrl) {
        if (!viewKeys.includes(v)) return;
        viewKeys.forEach(k => {
            const pane = document.getElementById('ohView-' + k);
            if (pane) pane.style.display = (k === v) ? '' : 'none';
        });
        document.querySelectorAll('#ohHubViews [data-oh-view]').forEach(el => {
            el.classList.toggle('active', el.dataset.ohView === v);
        });
        if (pushUrl && window.history && window.history.replaceState) {
            const url = new URL(window.location.href);
            url.searchParams.set('view', v);
            window.history.replaceState({}, '', url.toString());
        }
    }

    document.getElementById('ohHubViews')?.addEventListener('click', function(e) {
        const link = e.target.closest('[data-oh-view]');
        if (!link) return;
        e.preventDefault();
        switchView(link.dataset.ohView, true);
    });

    document.getElementById('ohRoot')?.addEventListener('click', function(e) {
        const jump = e.target.closest('[data-oh-view-jump]');
        if (!jump) return;
        e.preventDefault();
        switchView(jump.dataset.ohViewJump, true);
        window.scrollTo({ top: 0, behavior: 'smooth' });
    });

    document.getElementById('ohToggleBmBtn')?.addEventListener('click', function() {
        const f = document.getElementById('ohAddBmForm');
        if (f) f.style.display = (f.style.display === 'none' || !f.style.display) ? 'block' : 'none';
    });

    document.getElementById('ohToolFilter')?.addEventListener('input', function() {
        const q = this.value.trim().toLowerCase();
        document.querySelectorAll('#ohToolGrid .oh-tool-card').forEach(el => {
            el.style.display = (!q || (el.dataset.search || '').includes(q)) ? '' : 'none';
        });
    });
})();
</script>
@endsection

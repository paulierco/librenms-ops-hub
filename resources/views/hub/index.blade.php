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
    <div class="oh-muted">Data age: <strong>{{ $dataAgeHuman }}</strong> · Rendered <span id="ohRenderedAt">{{ $updatedAt }}</span></div>
</div>

{{-- 6 Compact Above-the-Fold KPI Cards (4.1) --}}
<div class="oh-kpi-grid">
    <a href="{{ route('ops_hub.sites.index') }}" class="oh-kpi-card">
        <div class="oh-muted" style="font-size:12px">Affected sites</div>
        <div class="oh-kpi-val" id="ohKpiAffected" style="color:{{ $fleet['sites_critical'] > 0 ? '#ef4444' : ($fleet['sites_affected'] > 0 ? '#f59e0b' : '#10b981') }}">
            {{ number_format($fleet['sites_affected']) }} <span class="oh-muted" style="font-size:16px;font-weight:500">/ {{ number_format($fleet['sites_total']) }}</span>
        </div>
        <div style="font-size:12px" class="oh-muted">
            <span class="text-success">{{ number_format($fleet['sites_healthy']) }} healthy</span>
            @if($fleet['sites_unmonitored'] > 0) · {{ number_format($fleet['sites_unmonitored']) }} unmonitored @endif
        </div>
    </a>

    <a href="{{ route('ops_hub.sites.index') }}" class="oh-kpi-card">
        <div class="oh-muted" style="font-size:12px">Device availability</div>
        <div class="oh-kpi-val" id="ohKpiAvail" style="color:{{ $fleet['devices_down'] > 0 ? ($fleet['online_pct'] < 95 ? '#ef4444' : '#f59e0b') : '#10b981' }}">
            {{ $fleet['devices_monitored'] > 0 ? number_format($fleet['online_pct'], 1).'%' : 'N/A' }}
        </div>
        <div style="font-size:12px">
            <span class="text-success">{{ number_format($fleet['devices_online']) }} online</span>
            @if($fleet['devices_down'] > 0) · <span class="text-danger">{{ number_format($fleet['devices_down']) }} down</span> @endif
        </div>
    </a>

    @php
        $incList = (array) ($incidents['incidents'] ?? []);
        $unassignedCount = count(array_filter($incList, static fn (array $i): bool => empty($i['assigned_engineer'])));
        $overdueCount = count(array_filter($incList, static fn (array $i): bool => (int) ($i['duration_minutes'] ?? 0) >= 1440));
    @endphp
    <a href="{{ route('ops_hub.incidents.index') }}" class="oh-kpi-card">
        <div class="oh-muted" style="font-size:12px">Active incidents</div>
        <div class="oh-kpi-val" id="ohKpiIncidents" style="color:{{ ($incidents['critical_count'] ?? 0) > 0 ? '#ef4444' : (($incidents['correlated_count'] ?? 0) > 0 ? '#f59e0b' : '#10b981') }}">
            {{ (int) ($incidents['correlated_count'] ?? 0) }}
        </div>
        <div style="font-size:12px" class="oh-muted">
            <span class="{{ ($incidents['critical_count'] ?? 0) > 0 ? 'text-danger' : '' }}">{{ (int) ($incidents['critical_count'] ?? 0) }} critical</span>
            @if($unassignedCount > 0) · <span class="text-warning">{{ $unassignedCount }} unassigned</span> @endif
            @if($overdueCount > 0) · <span class="text-danger">{{ $overdueCount }} overdue</span> @endif
        </div>
    </a>

    <a href="{{ route('ops_hub.sites.index') }}" class="oh-kpi-card">
        <div class="oh-muted" style="font-size:12px">Monitoring coverage</div>
        <div class="oh-kpi-val" style="color:{{ $covColor }}">{{ number_format($fleet['coverage_pct'], 1) }}%</div>
        <div class="oh-muted" style="font-size:12px">
            {{ number_format($fleet['devices_monitored']) }} of {{ number_format($fleet['devices_total']) }} monitored
        </div>
    </a>

    <a href="{{ route('ops_hub.operations.index', ['tab' => 'lan']) }}" class="oh-kpi-card">
        <div class="oh-muted" style="font-size:12px">LAN findings</div>
        <div class="oh-kpi-val" id="ohKpiLan" style="color:{{ $lanOpTotal > 0 ? '#f59e0b' : '#10b981' }}">{{ number_format($lanOpTotal) }}</div>
        <div class="oh-muted" style="font-size:12px">
            {{ $lanOpTotal > 0 ? 'Requires inspection' : 'All modules nominal' }}
            @if($backupPct !== null) · Backups {{ number_format((float) $backupPct, 0) }}% @endif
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
            @else All operational @endif
        </div>
    </a>
</div>

{{-- ABOVE THE FOLD #1: PRIORITY INCIDENT QUEUE (Ownership, Unassigned & Overdue highlighted) --}}
@php
    $priorityQueue = $incList;
    usort($priorityQueue, static function (array $a, array $b): int {
        $unA = empty($a['assigned_engineer']) ? 1 : 0;
        $unB = empty($b['assigned_engineer']) ? 1 : 0;
        $crA = ($a['severity'] ?? '') === 'critical' ? 1 : 0;
        $crB = ($b['severity'] ?? '') === 'critical' ? 1 : 0;
        $ovA = ((int) ($a['duration_minutes'] ?? 0)) >= 1440 ? 1 : 0;
        $ovB = ((int) ($b['duration_minutes'] ?? 0)) >= 1440 ? 1 : 0;
        return $crB <=> $crA ?: $unB <=> $unA ?: $ovB <=> $ovA ?: ((int) ($b['duration_minutes'] ?? 0)) <=> ((int) ($a['duration_minutes'] ?? 0));
    });
@endphp
<div class="oh-card">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:10px">
        <div style="display:flex;align-items:center;gap:8px">
            <h4 style="margin:0;font-weight:700">Priority incident queue</h4>
            @if(($incidents['critical_count'] ?? 0) > 0)
                <span class="oh-badge oh-b-crit">{{ (int) $incidents['critical_count'] }} critical</span>
            @endif
            @if($unassignedCount > 0)
                <span class="oh-badge oh-b-warn">{{ $unassignedCount }} unassigned</span>
            @endif
        </div>
        <a href="{{ route('ops_hub.incidents.index') }}" style="font-size:12.5px">All incidents &amp; shift handover &rarr;</a>
    </div>

    @if(empty($priorityQueue))
        <div class="oh-sub" style="display:flex;align-items:center;gap:10px">
            <i class="fa fa-check-circle text-success" style="font-size:17px"></i>
            <div><strong>No active incidents.</strong> <span class="oh-muted">All monitored sites and devices are operating normally.</span></div>
        </div>
    @else
        @foreach(array_slice($priorityQueue, 0, 5) as $inc)
            @php
                $isOverdue = ((int) ($inc['duration_minutes'] ?? 0)) >= 1440;
                $isUnassigned = empty($inc['assigned_engineer']);
                $stLabel = \LibreNMS\Plugins\OpsHub\Services\IncidentHandoverService::stateLabel((string) ($inc['status'] ?? 'new'));
            @endphp
            <div class="oh-sub" style="margin-bottom:8px;border-left:3px solid {{ $inc['severity'] === 'critical' ? '#ef4444' : '#f59e0b' }}">
                <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:4px">
                    <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                        <span class="oh-badge {{ $inc['severity'] === 'critical' ? 'oh-b-crit' : 'oh-b-warn' }}">{{ ucfirst($inc['severity']) }}</span>
                        <strong>{{ $inc['site_name'] }}</strong>
                        <span class="oh-muted" style="font-size:12px">· {{ $inc['duration_human'] }}</span>
                        @if(!empty($inc['category_label']))<span class="oh-badge oh-b-muted">{{ $inc['category_label'] }}</span>@endif
                    </div>
                    <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap">
                        @if($isOverdue)
                            <span class="oh-badge oh-b-crit">Overdue</span>
                        @endif
                        @if($isUnassigned)
                            <span class="oh-badge oh-b-warn">Unassigned</span>
                        @else
                            <span class="oh-badge oh-b-info"><i class="fa fa-user"></i> {{ $inc['assigned_engineer'] }}</span>
                        @endif
                        <span class="oh-badge oh-b-muted">{{ $stLabel }}</span>
                    </div>
                </div>
                <div style="font-weight:700;font-size:14px;margin-bottom:2px">{{ $inc['title'] }}</div>
                <div class="oh-muted" style="font-size:12.5px;margin-bottom:6px">
                    {{ $inc['probable_root_cause'] ?: ($inc['confirmed_symptom'] ?: 'Root cause not yet established') }}
                </div>
                <div style="display:flex;gap:14px;align-items:center;flex-wrap:wrap;font-size:12.5px">
                    <a href="{{ route('ops_hub.incidents.index') }}">Open investigation &rarr;</a>
                    @if(($inc['location_id'] ?? 0) > 0)
                        <a href="{{ route('ops_hub.sites.show', ['locationId' => (int) $inc['location_id']]) }}">Open Site 360° &rarr;</a>
                    @endif
                    @if($isUnassigned)
                        <form method="POST" action="{{ route('ops_hub.incidents.state') }}" style="margin:0;display:inline">
                            @csrf
                            @if(!empty($inc['id']))<input type="hidden" name="incident_db_id" value="{{ (int) $inc['id'] }}">@endif
                            <input type="hidden" name="incident_key" value="{{ $inc['incident_key'] }}">
                            <input type="hidden" name="state" value="investigating">
                            <button type="submit" class="btn btn-xs btn-primary">Claim &amp; Investigate</button>
                        </form>
                    @endif
                </div>
            </div>
        @endforeach
    @endif
</div>

{{-- ABOVE THE FOLD #2: Compact Global Site Health Strip + Active LAN Operational Health --}}
<div class="row">
    <div class="col-md-6">
        <div class="oh-card" style="height:calc(100% - 14px)">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px">
                <h4 style="margin:0;font-weight:700">Global site health</h4>
                <a href="{{ route('ops_hub.sites.index') }}" style="font-size:12.5px">600-site heatmap &rarr;</a>
            </div>
            <div style="display:flex;flex-wrap:wrap;gap:4px;margin-bottom:10px">
                @foreach(array_slice($allSites ?? [], 0, 120) as $hs)
                    @php
                        $st = (string) ($hs['status'] ?? 'healthy');
                        $bg = match($st) {
                            'critical' => '#ef4444',
                            'degraded' => '#f59e0b',
                            'unknown' => '#64748b',
                            'unmonitored' => '#475569',
                            'maintenance' => '#3b82f6',
                            default => '#22c55e',
                        };
                        $scoreDisp = isset($hs['health_score']) && is_numeric($hs['health_score']) ? ((int) $hs['health_score'].'/100') : 'N/A';
                    @endphp
                    <a href="{{ route('ops_hub.sites.show', ['locationId' => (int) $hs['location_id']]) }}"
                       style="width:16px;height:16px;border-radius:3px;display:inline-block;background:{{ $bg }}"
                       title="{{ $hs['location_name'] }} · {{ ucfirst($st) }} ({{ $scoreDisp }}){{ !empty($hs['primary_issue']) ? ' · '.$hs['primary_issue'] : '' }}">
                    </a>
                @endforeach
            </div>
            <div class="oh-muted" style="font-size:12px">
                <span class="text-success"><strong>{{ number_format($fleet['sites_healthy']) }}</strong> healthy</span> ·
                <span class="{{ $fleet['sites_affected'] > 0 ? 'text-warning' : '' }}"><strong>{{ number_format($fleet['sites_affected']) }}</strong> affected</span>
                @if($fleet['sites_unmonitored'] > 0) · {{ number_format($fleet['sites_unmonitored']) }} unmonitored @endif
                @if(count($allSites ?? []) > 120) · showing top 120 @endif
            </div>
        </div>
    </div>

    <div class="col-md-6">
        <div class="oh-card" style="height:calc(100% - 14px)">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px">
                <h4 style="margin:0;font-weight:700">LAN operational health</h4>
                <a href="{{ route('ops_hub.operations.index', ['tab' => 'lan']) }}" style="font-size:12.5px">Details &rarr;</a>
            </div>
            @php
                $activeLanRows = array_values(array_filter($lanHealth['summary'] ?? [], static fn (array $r): bool => empty($r['is_compliance']) && !empty($r['has_telemetry']) && (int) ($r['count'] ?? 0) > 0));
                usort($activeLanRows, static fn (array $a, array $b): int => ((int) $b['count']) <=> ((int) $a['count']));
            @endphp
            @if(empty($activeLanRows))
                <div class="oh-sub text-success" style="font-size:13px"><i class="fa fa-check-circle"></i> Zero active LAN operational anomalies detected.</div>
            @else
                @foreach(array_slice($activeLanRows, 0, 5) as $row)
                    @php $col = $row['severity'] === 'critical' ? '#ef4444' : '#f59e0b'; @endphp
                    <a href="{{ route('ops_hub.operations.index', ['tab' => 'lan']) }}#lan-{{ $row['key'] }}"
                       style="display:flex;justify-content:space-between;align-items:center;padding:6px 2px;border-bottom:1px solid var(--oh-border, #2c313a);text-decoration:none;color:inherit;font-size:13px">
                        <span><i class="fa {{ $row['icon'] }}" style="color:{{ $col }};width:18px"></i> {{ $row['label'] }}</span>
                        <strong style="color:{{ $col }}">{{ number_format((int) $row['count']) }}</strong>
                    </a>
                @endforeach
            @endif
            <div class="oh-muted" style="font-size:11.5px;margin-top:8px">
                Backups ({{ $backupSource }}): <strong>{{ $backupPct !== null ? number_format((float) $backupPct, 1).'%' : 'N/A' }}</strong> ·
                Inventory gaps: <strong>{{ number_format($inventoryTotal) }}</strong>
            </div>
        </div>
    </div>
</div>

{{-- SECONDARY: Sites Requiring Attention Table (compact) --}}
@if(count($affectedSites) > 0)
<div class="oh-card">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:10px">
        <div style="display:flex;align-items:center;gap:8px">
            <i class="fa fa-exclamation-triangle text-warning"></i>
            <h4 style="margin:0;font-weight:700">Affected sites breakdown</h4>
            <span class="oh-badge oh-b-warn">{{ count($affectedSites) }} affected</span>
        </div>
        <div style="display:flex;gap:10px;align-items:center">
            <label style="margin:0;font-size:12px;font-weight:400;cursor:pointer" class="oh-muted">
                <input type="checkbox" id="ohShowHealthyToggle"> Show healthy sites
            </label>
            <a href="{{ route('ops_hub.sites.index') }}" style="font-size:12.5px">View all &rarr;</a>
        </div>
    </div>
    <div class="table-responsive">
        <table class="table table-condensed table-hover" style="margin:0">
            <thead>
                <tr class="oh-muted">
                    <th>Site</th><th>Health</th><th>Issue</th><th>Monitored devices</th><th>Alerts</th><th>Duration</th>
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
@endif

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
// Reload-free NOC Wallboard auto-refresh (polls lightweight JSON every 30s without full page reload)
setInterval(function() {
    const root = document.getElementById('ohRoot');
    if (!root || !root.classList.contains('oh-wallboard') || document.hidden) return;
    fetch('{{ route('ops_hub.wallboard.data') }}', { headers: { 'Accept': 'application/json' } })
        .then(r => r.ok ? r.json() : null)
        .then(d => {
            if (!d) return;
            const elA = document.getElementById('ohKpiAffected');
            if (elA) elA.innerHTML = Number(d.sites_affected).toLocaleString() + ' <span class="oh-muted" style="font-size:16px;font-weight:500">/ ' + Number(d.sites_total).toLocaleString() + '</span>';
            const elV = document.getElementById('ohKpiAvail');
            if (elV) elV.textContent = d.devices_monitored > 0 ? Number(d.online_pct).toFixed(1) + '%' : 'N/A';
            const elI = document.getElementById('ohKpiIncidents');
            if (elI) elI.textContent = String(d.incidents_total);
            const elL = document.getElementById('ohKpiLan');
            if (elL) elL.textContent = Number(d.lan_findings).toLocaleString();
            const elT = document.getElementById('ohRenderedAt');
            if (elT) elT.textContent = d.updated_at + ' (live)';
        })
        .catch(() => {});
}, 30000);
</script>
@endsection

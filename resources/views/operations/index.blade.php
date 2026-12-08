@extends('ops-hub::layouts.hub')

@section('ops_hub_content')
{{-- 1. LAN Operational Health --}}
<div class="oh-card">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px">
        <div>
            <h4 style="margin:0;font-weight:700"><i class="fa fa-sliders" style="color:#60a5fa"></i> LAN operational health</h4>
            <div class="oh-muted" style="font-size:12px">Click any module row to inspect affected sites, devices, and interfaces</div>
        </div>
    </div>

    @php $maxLan = max(1, ...array_map(static fn ($x): int => (int) $x['count'], $lanHealth['summary'] ?: [['count' => 1]])); @endphp
    @foreach($lanHealth['summary'] ?? [] as $row)
        @php
            $pct = $row['count'] > 0 ? max(6, (int) round(($row['count'] / $maxLan) * 100)) : 0;
            $barColor = $row['severity'] === 'critical' ? '#ef4444' : ($row['severity'] === 'warning' ? '#f59e0b' : '#10b981');
            $items = $lanHealth['details'][$row['key']] ?? [];
        @endphp
        <div id="lan-{{ $row['key'] }}" style="border-bottom:1px solid var(--oh-border, #2c313a);padding:8px 0">
            <div style="display:grid;grid-template-columns:240px 1fr 56px;align-items:center;gap:12px;cursor:pointer"
                 onclick="const el=document.getElementById('lan-det-{{ $row['key'] }}'); el.style.display=el.style.display==='none'?'block':'none';">
                <span><i class="fa {{ $row['icon'] }} oh-muted" style="width:18px"></i> <strong>{{ $row['label'] }}</strong></span>
                <div class="oh-bar-track" style="height:8px;margin:0"><div class="oh-bar-fill" style="width:{{ $pct }}%;background:{{ $barColor }}"></div></div>
                <strong style="text-align:right;font-size:15px">{{ (int) $row['count'] }}</strong>
            </div>

            <div id="lan-det-{{ $row['key'] }}" style="display:none;margin-top:8px" class="oh-sub">
                @if(empty($items))
                    <span class="oh-muted">No active issues detected in this module.</span>
                @else
                    <div class="table-responsive">
                        <table class="table table-condensed" style="margin:0;font-size:12px">
                            <tbody>
                                @foreach(array_slice($items, 0, 20) as $it)
                                    <tr>
                                        <td>
                                            @if(!empty($it['device_id']))
                                                <a href="javascript:void(0)" onclick="window.openOpsHubDeviceActions({{ (int) $it['device_id'] }})"><strong>{{ $it['hostname'] ?? '' }}</strong></a>
                                            @endif
                                        </td>
                                        <td class="oh-muted">{{ $it['site'] ?? '—' }}</td>
                                        <td>
                                            {{ $it['ifName'] ?? $it['sensor_descr'] ?? $it['mac_address'] ?? $it['os'] ?? '' }}
                                            @if(!empty($it['ifAlias'])) <span class="oh-muted">({{ $it['ifAlias'] }})</span> @endif
                                            @if(isset($it['sensor_current'])) <strong>{{ $it['sensor_current'] }}</strong> @endif
                                            @if(!empty($it['transitions'])) <span class="text-warning">{{ (int) $it['transitions'] }} flaps/hr</span> @endif
                                            @if(!empty($it['message'])) {{ mb_substr((string) $it['message'], 0, 120) }} @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        </div>
    @endforeach
</div>

{{-- 2. Unified Change Timeline + 3. Monitoring the Monitoring --}}
<div class="row">
    <div class="col-md-7">
        <div class="oh-card">
            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:12px">
                <h4 style="margin:0;font-weight:700"><i class="fa fa-history" style="color:#c084fc"></i> Unified Change Timeline</h4>
                <form method="GET" action="{{ route('ops_hub.operations.index') }}" style="display:flex;gap:6px;align-items:center">
                    <select name="hours" class="form-control input-sm" onchange="this.form.submit()">
                        @foreach([6 => '6h', 24 => '24h', 72 => '72h', 168 => '7d'] as $hVal => $hLbl)
                            <option value="{{ $hVal }}" {{ $hours === $hVal ? 'selected' : '' }}>Last {{ $hLbl }}</option>
                        @endforeach
                    </select>
                    <select name="location_id" class="form-control input-sm" style="max-width:160px" onchange="this.form.submit()">
                        <option value="0">All sites</option>
                        @foreach($sites as $s)
                            <option value="{{ (int) $s['location_id'] }}" {{ $locationFilter === (int) $s['location_id'] ? 'selected' : '' }}>{{ $s['location_name'] }}</option>
                        @endforeach
                    </select>
                </form>
            </div>

            <div class="table-responsive" style="max-height:420px;overflow-y:auto">
                <table class="table table-condensed table-hover" style="margin:0;font-size:12.5px">
                    <thead><tr class="oh-muted"><th>Time</th><th>Source</th><th>Device / Site</th><th>Event</th></tr></thead>
                    <tbody>
                        @forelse($timeline as $ev)
                            <tr>
                                <td class="oh-muted" style="white-space:nowrap">{{ $ev['time'] }}</td>
                                <td><span class="oh-badge oh-b-muted">{{ $ev['source'] }}</span></td>
                                <td>
                                    @if(!empty($ev['device_id']))
                                        <a href="javascript:void(0)" onclick="window.openOpsHubDeviceActions({{ (int) $ev['device_id'] }})"><strong>{{ $ev['hostname'] }}</strong></a>
                                    @else
                                        <strong>{{ $ev['hostname'] }}</strong>
                                    @endif
                                    <div class="oh-muted" style="font-size:11px">{{ $ev['site'] }}</div>
                                </td>
                                <td>{{ mb_substr($ev['message'], 0, 140) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="oh-muted" style="text-align:center;padding:18px">No events in the selected window.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="col-md-5">
        <div class="oh-card">
            <h4 style="margin:0 0 12px;font-weight:700"><i class="fa fa-server" style="color:#10b981"></i> Monitoring the Monitoring</h4>
            @if(!empty($infra['stale_warning']))
                <div class="alert alert-warning" style="padding:8px 12px;font-size:12px;margin-bottom:10px">
                    <strong>Stale monitoring alert:</strong> {{ (int) $infra['overdue_devices'] }} active device(s) have not polled within 20 minutes.
                </div>
            @endif

            <div class="oh-kpi-grid" style="grid-template-columns:repeat(2, 1fr);margin-bottom:12px">
                <div class="oh-sub">
                    <div class="oh-muted" style="font-size:11px">MySQL Latency</div>
                    <strong style="font-size:20px">{{ $infra['mysql_latency_ms'] !== null ? $infra['mysql_latency_ms'].' ms' : '—' }}</strong>
                </div>
                <div class="oh-sub">
                    <div class="oh-muted" style="font-size:11px">Overdue Devices</div>
                    <strong style="font-size:20px;color:{{ $infra['overdue_devices'] > 0 ? '#f59e0b' : '#10b981' }}">{{ (int) $infra['overdue_devices'] }}</strong>
                </div>
                <div class="oh-sub">
                    <div class="oh-muted" style="font-size:11px">Queue / Failed Jobs</div>
                    <strong style="font-size:20px">{{ (int) $infra['pending_jobs'] }} / <span class="{{ $infra['failed_jobs'] > 0 ? 'text-danger' : '' }}">{{ (int) $infra['failed_jobs'] }}</span></strong>
                </div>
                <div class="oh-sub">
                    <div class="oh-muted" style="font-size:11px">Disk Free</div>
                    <strong style="font-size:20px">{{ $infra['disk_free_gb'] !== null ? $infra['disk_free_gb'].' GB' : '—' }}</strong>
                </div>
            </div>

            <div class="oh-sub" style="margin-bottom:10px;font-size:12px">
                <strong>Cache / Redis:</strong> {{ $infra['cache_status'] }}
            </div>

            @if(!empty($infra['pollers']))
                <h5 style="font-weight:700;margin-bottom:6px">Distributed Pollers ({{ count($infra['pollers']) }})</h5>
                <table class="table table-condensed" style="margin:0;font-size:12px">
                    <thead><tr class="oh-muted"><th>Poller</th><th>Devices</th><th>Runtime</th><th>Status</th></tr></thead>
                    <tbody>
                        @foreach($infra['pollers'] as $pl)
                            <tr>
                                <td><strong>{{ $pl['name'] }}</strong></td>
                                <td>{{ (int) $pl['devices'] }}</td>
                                <td>{{ $pl['time_taken'] }}s</td>
                                <td><span class="oh-badge {{ $pl['status'] === 'operational' ? 'oh-b-ok' : 'oh-b-warn' }}">{{ ucfirst($pl['status']) }}</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </div>
    </div>
</div>
@endsection

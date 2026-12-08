@extends('ops-hub::layouts.hub')

@section('ops_hub_content')
@php
    $incList = (array) ($incidents['incidents'] ?? []);
    $closedList = (array) ($incidents['recent_closed'] ?? []);
@endphp

<div class="oh-card">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:14px">
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
            <h4 style="margin:0;font-weight:700">Active Incidents</h4>
            <span class="oh-badge {{ ($incidents['critical_count'] ?? 0) > 0 ? 'oh-b-crit' : 'oh-b-ok' }}">
                {{ (int) ($incidents['correlated_count'] ?? 0) }} active
            </span>
            @if(($incidents['critical_count'] ?? 0) > 0)
                <span class="oh-badge oh-b-crit">{{ (int) $incidents['critical_count'] }} critical</span>
            @endif
        </div>
        <a href="{{ route('ops_hub.index') }}" class="btn btn-xs btn-default">&larr; Back to Overview</a>
    </div>

    @if(empty($incList))
        <div class="oh-sub" style="display:flex;align-items:center;gap:10px">
            <i class="fa fa-check-circle text-success" style="font-size:18px"></i>
            <div><strong>No active incidents.</strong> <span class="oh-muted">All monitored devices are healthy.</span></div>
        </div>
    @else
        @foreach($incList as $inc)
            @php
                $st = (string) ($inc['status'] ?? 'new');
                $isAck = $st !== 'new';
            @endphp
            <div class="oh-sub" style="margin-bottom:10px;border-left:3px solid {{ $inc['severity'] === 'critical' ? '#ef4444' : '#f59e0b' }}">
                <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:6px">
                    <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                        <span class="oh-badge {{ $inc['severity'] === 'critical' ? 'oh-b-crit' : 'oh-b-warn' }}">{{ ucfirst($inc['severity']) }}</span>
                        <strong>{{ $inc['title'] }}</strong>
                        <span class="oh-muted" style="font-size:12px">{{ $inc['site_name'] }} · {{ $inc['duration_human'] }} · {{ (int) ($inc['raw_alert_count'] ?? 1) }} alert(s)</span>
                    </div>
                    <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap">
                        @if(($inc['location_id'] ?? 0) > 0)
                            <a href="{{ route('ops_hub.sites.show', ['locationId' => (int) $inc['location_id']]) }}" class="btn btn-xs btn-default">Open Site</a>
                        @endif
                        @if(!empty($canManageIncidents))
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
                        @endif
                    </div>
                </div>

                @if(!empty($inc['confirmed_symptom']))
                    <div class="oh-muted" style="font-size:12.5px;margin-bottom:6px">{{ $inc['confirmed_symptom'] }}</div>
                @endif

                @if(!empty($inc['devices']))
                    <div style="display:flex;gap:6px;flex-wrap:wrap">
                        @foreach(array_slice($inc['devices'], 0, 10) as $dev)
                            <button type="button" class="oh-badge oh-b-muted" style="cursor:pointer" onclick="window.openOpsHubDeviceActions({{ (int) $dev['device_id'] }})">
                                <span class="oh-dot {{ $dev['status'] ? 'oh-dot-ok' : 'oh-dot-crit' }}"></span>
                                {{ $dev['hostname'] }}
                            </button>
                        @endforeach
                    </div>
                @endif
            </div>
        @endforeach
    @endif

    @if(!empty($closedList))
        <div style="margin-top:18px;padding-top:12px;border-top:1px solid var(--oh-border, rgba(148,163,184,.25))">
            <div class="oh-muted" style="font-size:12px;font-weight:600;margin-bottom:8px">Recently Resolved</div>
            @foreach(array_slice($closedList, 0, 8) as $cl)
                <div style="display:flex;justify-content:space-between;align-items:center;padding:5px 0;font-size:12.5px;border-bottom:1px solid var(--oh-border, rgba(148,163,184,.12))">
                    <div>
                        <span class="oh-badge oh-b-ok">Resolved</span>
                        <strong style="margin-left:6px">{{ $cl['title'] ?? '' }}</strong>
                        <span class="oh-muted" style="margin-left:6px">{{ $cl['site_name'] ?? '' }}</span>
                    </div>
                    <span class="oh-muted" style="font-size:11.5px">{{ $cl['resolved_at'] ?? '' }}</span>
                </div>
            @endforeach
        </div>
    @endif
</div>
@endsection

@extends('ops-hub::layouts.hub')

@section('ops_hub_content')
@include('ops-hub::governance._nav')

@php
    $sources = (array) ($calendar['sources'] ?? []);
    $sourceCounts = (array) ($calendar['source_counts'] ?? []);
    $summary = (array) ($calendar['summary'] ?? []);
    $conflicts = (array) ($calendar['conflicts'] ?? []);
    $byDay = (array) ($calendar['by_day'] ?? []);
    $locations = (array) ($calendar['locations'] ?? []);
@endphp

{{-- Overlapping-Infrastructure Conflict Alert Banner --}}
@if(!empty($conflicts))
    <div class="oh-card" style="border-left:4px solid {{ ((int) ($summary['critical_conflicts'] ?? 0)) > 0 ? '#ef4444' : '#f59e0b' }};margin-bottom:14px">
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:8px">
            <strong style="font-size:13.5px;color:{{ ((int) ($summary['critical_conflicts'] ?? 0)) > 0 ? '#ef4444' : '#f59e0b' }}">
                <i class="fa fa-exclamation-triangle"></i>
                {{ count($conflicts) }} Overlapping Change Conflict(s) Affecting Common Infrastructure
            </strong>
            <div style="display:flex;gap:6px">
                @if(((int) ($summary['critical_conflicts'] ?? 0)) > 0)
                    <span class="oh-badge oh-b-crit">{{ (int) $summary['critical_conflicts'] }} critical</span>
                @endif
                @if(((int) ($summary['warning_conflicts'] ?? 0)) > 0)
                    <span class="oh-badge oh-b-warn">{{ (int) $summary['warning_conflicts'] }} warning</span>
                @endif
            </div>
        </div>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:8px">
            @foreach(array_slice($conflicts, 0, 8) as $cf)
                <div class="oh-sub" style="border-left:3px solid {{ $cf['severity'] === 'critical' ? '#ef4444' : '#f59e0b' }};padding:9px 11px;font-size:12px">
                    <div style="display:flex;justify-content:space-between;gap:6px;margin-bottom:4px">
                        <span class="oh-badge {{ $cf['severity'] === 'critical' ? 'oh-b-crit' : 'oh-b-warn' }}" style="font-size:10px">{{ strtoupper($cf['severity']) }} · {{ (int) $cf['overlap_minutes'] }}m overlap</span>
                        <span class="oh-muted" style="font-size:10.5px">{{ substr($cf['overlap_start'], 0, 16) }} UTC</span>
                    </div>
                    <div style="font-weight:600;margin-bottom:3px">{{ $cf['reason'] }}</div>
                    <div class="oh-muted" style="font-size:11.5px">
                        <strong>[{{ $cf['event_a']['source_short'] }}]</strong> {{ $cf['event_a']['title'] }}
                        <span style="margin:0 4px">&harr;</span>
                        <strong>[{{ $cf['event_b']['source_short'] }}]</strong> {{ $cf['event_b']['title'] }}
                    </div>
                </div>
            @endforeach
        </div>
    </div>
@endif

{{-- Header, Filters & 6-Source Strip --}}
<div class="oh-card" style="margin-bottom:14px">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:12px">
        <div>
            <h4 style="margin:0;font-weight:700"><i class="fa fa-calendar" style="color:#3b82f6"></i> Global Change Calendar</h4>
            <div class="oh-muted" style="font-size:12px;margin-top:2px">
                {{ (int) ($summary['total_events'] ?? 0) }} window(s) across 6 sources ·
                <strong>{{ (int) ($summary['active_now'] ?? 0) }}</strong> active now ·
                <strong>{{ (int) ($summary['upcoming'] ?? 0) }}</strong> upcoming (next {{ $selectedDays }}d)
            </div>
        </div>
        <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
            <form method="GET" action="{{ route('ops_hub.calendar.index') }}" style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
                <select name="days" class="form-control input-sm" style="width:110px" onchange="this.form.submit()">
                    @foreach([14, 30, 60, 90] as $dOpt)
                        <option value="{{ $dOpt }}" {{ $dOpt === $selectedDays ? 'selected' : '' }}>Next {{ $dOpt }}d</option>
                    @endforeach
                </select>
                <select name="source" class="form-control input-sm" style="width:170px" onchange="this.form.submit()">
                    <option value="">All 6 sources</option>
                    @foreach($sources as $sk => $sm)
                        <option value="{{ $sk }}" {{ $sk === $selectedSource ? 'selected' : '' }}>{{ $sm['label'] }} ({{ (int) ($sourceCounts[$sk] ?? 0) }})</option>
                    @endforeach
                </select>
                @if(!empty($locations))
                    <select name="location_id" class="form-control input-sm" style="width:175px" onchange="this.form.submit()">
                        <option value="0">All sites</option>
                        @foreach($locations as $lid => $lname)
                            <option value="{{ (int) $lid }}" {{ (int) $lid === $selectedLocationId ? 'selected' : '' }}>{{ $lname }}</option>
                        @endforeach
                    </select>
                @endif
            </form>
            @if(!empty($canManageCalendar))
                <button type="button" class="btn btn-xs btn-primary" id="ohToggleAddChangeBtn">
                    <i class="fa fa-plus"></i> Schedule Change / Shutdown
                </button>
            @endif
        </div>
    </div>

    {{-- 6-Source Interactive Filter Cards --}}
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:8px;margin-bottom:10px">
        @foreach($sources as $sk => $sm)
            @php $isSel = $selectedSource === $sk; @endphp
            <a href="{{ route('ops_hub.calendar.index', ['days' => $selectedDays, 'source' => $isSel ? '' : $sk, 'location_id' => $selectedLocationId]) }}"
               class="oh-sub"
               style="text-decoration:none;border-left:4px solid {{ $sm['color'] }};padding:8px 10px;{{ $isSel ? 'outline:2px solid '.$sm['color'] : '' }}">
                <div style="display:flex;justify-content:space-between;align-items:center">
                    <i class="fa {{ $sm['icon'] }}" style="color:{{ $sm['color'] }}"></i>
                    <strong style="font-size:18px;color:var(--oh-text)">{{ (int) ($sourceCounts[$sk] ?? 0) }}</strong>
                </div>
                <div style="font-size:11.5px;font-weight:600;margin-top:3px;color:var(--oh-text)">{{ $sm['label'] }}</div>
            </a>
        @endforeach
    </div>

    {{-- Collapsible Schedule Change / Site Shutdown / Firmware Campaign Form --}}
    @if(!empty($canManageCalendar))
        <div id="ohAddChangePanel" class="oh-sub" style="display:none;margin-top:10px">
            <form method="POST" action="{{ route('ops_hub.calendar.store') }}">
                @csrf
                <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:8px;margin-bottom:8px">
                    <div>
                        <label class="oh-muted" style="font-size:11px">Source / Type</label>
                        <select name="source" class="form-control input-sm" required>
                            <option value="site_shutdown">Planned site shutdown</option>
                            <option value="firmware_campaign">Firmware campaign</option>
                            <option value="servicenow">ServiceNow change (CHG)</option>
                            <option value="nautobot">Nautobot maintenance</option>
                            <option value="semaphore">Semaphore deployment</option>
                            <option value="librenms">LibreNMS maintenance</option>
                        </select>
                    </div>
                    <div>
                        <label class="oh-muted" style="font-size:11px">Title</label>
                        <input type="text" name="title" class="form-control input-sm" placeholder="e.g. Plant A electrical shutdown / IOS-XE 17.12" required>
                    </div>
                    <div>
                        <label class="oh-muted" style="font-size:11px">Site / Scope</label>
                        <select name="location_id" class="form-control input-sm">
                            <option value="0">Global / Multi-site</option>
                            @foreach($locations as $lid => $lname)
                                <option value="{{ (int) $lid }}">{{ $lname }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="oh-muted" style="font-size:11px">External Ref (CHG / Ticket)</label>
                        <input type="text" name="external_ref" class="form-control input-sm" placeholder="CHG0012345">
                    </div>
                    <div>
                        <label class="oh-muted" style="font-size:11px">Start (UTC)</label>
                        <input type="datetime-local" name="start_at" class="form-control input-sm" required>
                    </div>
                    <div>
                        <label class="oh-muted" style="font-size:11px">End (UTC)</label>
                        <input type="datetime-local" name="end_at" class="form-control input-sm" required>
                    </div>
                    <div>
                        <label class="oh-muted" style="font-size:11px">Risk Level</label>
                        <select name="risk_level" class="form-control input-sm">
                            <option value="low">Low</option>
                            <option value="medium" selected>Medium</option>
                            <option value="high">High</option>
                            <option value="critical">Critical</option>
                        </select>
                    </div>
                    <div>
                        <label class="oh-muted" style="font-size:11px">Shared Infrastructure Tags</label>
                        <input type="text" name="infrastructure_tags" class="form-control input-sm" placeholder="core, wan, ot-ring, radius">
                    </div>
                </div>
                <div style="display:flex;justify-content:flex-end;gap:6px">
                    <button type="button" class="btn btn-xs btn-default" id="ohCancelAddChangeBtn">Cancel</button>
                    <button type="submit" class="btn btn-xs btn-primary"><i class="fa fa-check"></i> Save Window</button>
                </div>
            </form>
        </div>
    @endif
</div>

{{-- Chronological Grouped Change Schedule --}}
<div class="oh-card">
    @if(empty($byDay))
        <div class="oh-sub oh-muted" style="font-size:12.5px">
            No scheduled changes or maintenance windows found in the selected window. Use <strong>Schedule Change / Shutdown</strong> above or schedule maintenance in LibreNMS, Semaphore, Nautobot, or ServiceNow.
        </div>
    @else
        @foreach($byDay as $day => $dayEvents)
            <div style="margin-bottom:14px">
                <div style="display:flex;align-items:center;gap:8px;margin-bottom:6px;padding-bottom:4px;border-bottom:1px solid var(--oh-border)">
                    <strong style="font-size:13px">{{ $day }}</strong>
                    <span class="oh-badge oh-b-muted" style="font-size:10px">{{ count($dayEvents) }} change(s)</span>
                </div>
                <div class="table-responsive">
                    <table class="table table-condensed table-hover" style="margin:0;font-size:12px">
                        <thead>
                            <tr class="oh-muted">
                                <th style="width:145px">Window (UTC)</th>
                                <th style="width:145px">Source</th>
                                <th>Change / Campaign</th>
                                <th>Site / Infrastructure</th>
                                <th>Risk &amp; Overlap</th>
                                <th>Owner</th>
                                <th style="width:65px"></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($dayEvents as $ev)
                                <tr style="{{ !empty($ev['has_conflict']) ? 'background:rgba(239,68,68,.06)' : '' }}">
                                    <td style="white-space:nowrap">
                                        <strong>{{ substr($ev['start_at'], 11, 5) }}</strong> &ndash; {{ substr($ev['end_at'], 11, 5) }}
                                        @if(substr($ev['start_at'], 0, 10) !== substr($ev['end_at'], 0, 10))
                                            <div class="oh-muted" style="font-size:10px">until {{ substr($ev['end_at'], 0, 10) }}</div>
                                        @endif
                                    </td>
                                    <td>
                                        <span class="oh-badge oh-b-muted" style="border-left:3px solid {{ $ev['source_color'] }};font-size:10.5px">
                                            <i class="fa {{ $ev['source_icon'] }}" style="color:{{ $ev['source_color'] }}"></i> {{ $ev['source_short'] }}
                                        </span>
                                    </td>
                                    <td>
                                        <strong>{{ $ev['title'] }}</strong>
                                        @if(!empty($ev['external_ref'])) <code>{{ $ev['external_ref'] }}</code> @endif
                                        @if(!empty($ev['description'])) <div class="oh-muted" style="font-size:11px">{{ \Illuminate\Support\Str::limit($ev['description'], 95) }}</div> @endif
                                    </td>
                                    <td>
                                        @if(((int) ($ev['location_id'] ?? 0)) > 0)
                                            <a href="{{ route('ops_hub.sites.show', ['locationId' => (int) $ev['location_id']]) }}"><strong>{{ $ev['site_name'] ?: ('Site #'.$ev['location_id']) }}</strong></a>
                                        @else
                                            <span class="oh-muted">{{ $ev['site_name'] ?: 'Global / Multi-site' }}</span>
                                        @endif
                                        @if(!empty($ev['infrastructure_tags']))
                                            <div style="margin-top:2px">
                                                @foreach($ev['infrastructure_tags'] as $tg)
                                                    <span class="oh-badge oh-b-muted" style="font-size:9.5px;padding:1px 6px">{{ $tg }}</span>
                                                @endforeach
                                            </div>
                                        @endif
                                    </td>
                                    <td style="white-space:nowrap">
                                        @php $rCls = $ev['risk_level'] === 'critical' ? 'oh-b-crit' : ($ev['risk_level'] === 'high' ? 'oh-b-warn' : 'oh-b-muted'); @endphp
                                        <span class="oh-badge {{ $rCls }}" style="font-size:10px">{{ ucfirst($ev['risk_level']) }}</span>
                                        @if(!empty($ev['has_conflict']))
                                            <span class="oh-badge oh-b-crit" style="font-size:10px"><i class="fa fa-exclamation-triangle"></i> {{ (int) $ev['conflict_count'] }} overlap</span>
                                        @endif
                                    </td>
                                    <td class="oh-muted">{{ $ev['owner'] ?: '—' }}</td>
                                    <td style="text-align:right">
                                        @if(!empty($ev['editable']) && !empty($canManageCalendar))
                                            <form method="POST" action="{{ route('ops_hub.calendar.destroy', ['entryId' => (int) $ev['id']]) }}" style="display:inline" onsubmit="return confirm('Remove this scheduled window?')">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="btn btn-xs btn-default" title="Remove"><i class="fa fa-trash-o"></i></button>
                                            </form>
                                        @elseif(!empty($ev['url']))
                                            <a href="{{ $ev['url'] }}" class="btn btn-xs btn-default">Open &rsaquo;</a>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endforeach
    @endif
</div>

<script>
(function() {
    const panel = document.getElementById('ohAddChangePanel');
    document.getElementById('ohToggleAddChangeBtn')?.addEventListener('click', function() {
        if (panel) panel.style.display = panel.style.display === 'none' ? '' : 'none';
    });
    document.getElementById('ohCancelAddChangeBtn')?.addEventListener('click', function() {
        if (panel) panel.style.display = 'none';
    });
})();
</script>
@endsection

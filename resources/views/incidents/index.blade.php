@extends('ops-hub::layouts.hub')

@section('ops_hub_content')
<div class="row">
    {{-- Correlated Incidents (Left 7 cols) --}}
    <div class="col-md-7">
        <div class="oh-card">
            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:14px">
                <div>
                    <h4 style="margin:0;font-weight:700"><i class="fa fa-fire text-danger"></i> Correlated Incidents</h4>
                    <div class="oh-muted" style="font-size:12px">{{ (int) ($incidents['raw_alert_count'] ?? 0) }} raw alerts grouped into {{ (int) ($incidents['correlated_count'] ?? 0) }} operational incident(s) (raw alerts preserved)</div>
                </div>
                <span class="oh-badge {{ ($incidents['critical_count'] ?? 0) > 0 ? 'oh-b-crit' : 'oh-b-ok' }}">
                    {{ (int) ($incidents['critical_count'] ?? 0) }} critical
                </span>
            </div>

            @forelse($incidents['incidents'] ?? [] as $inc)
                <div class="oh-sub" style="margin-bottom:12px;border-left:3px solid {{ $inc['severity'] === 'critical' ? '#ef4444' : '#f59e0b' }}">
                    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:6px">
                        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                            <span class="oh-badge {{ $inc['severity'] === 'critical' ? 'oh-b-crit' : 'oh-b-warn' }}">{{ ucfirst($inc['severity']) }}</span>
                            <span class="oh-muted" style="font-size:12px">{{ $inc['incident_id'] }}</span>
                            @if(!empty($inc['escalation_reason']))
                                <span class="oh-badge oh-b-warn" title="Severity escalation">{{ $inc['escalation_reason'] }}</span>
                            @endif
                        </div>
                        <div style="display:flex;align-items:center;gap:6px">
                            <span class="oh-badge {{ $inc['status'] === 'new' ? 'oh-b-warn' : 'oh-b-info' }}">{{ ucfirst($inc['status']) }}{{ !empty($inc['owner']) ? ' · '.$inc['owner'] : '' }}</span>
                            @if($inc['status'] === 'new')
                                <form method="POST" action="{{ route('ops_hub.incidents.state') }}" style="margin:0">
                                    @csrf
                                    <input type="hidden" name="incident_key" value="{{ $inc['incident_key'] }}">
                                    <input type="hidden" name="state" value="investigating">
                                    <button type="submit" class="btn btn-xs btn-primary">Start Investigation</button>
                                </form>
                            @endif
                        </div>
                    </div>

                    <h4 style="margin:4px 0 10px;font-weight:700">
                        @if(($inc['location_id'] ?? 0) > 0)
                            <a href="{{ route('ops_hub.sites.show', ['locationId' => (int) $inc['location_id']]) }}" style="color:inherit">{{ $inc['title'] }}</a>
                        @else
                            {{ $inc['title'] }}
                        @endif
                    </h4>

                    <div style="display:grid;grid-template-columns:repeat(3, 1fr);gap:10px;margin-bottom:10px">
                        <div><div class="oh-muted" style="font-size:11px">Raw alerts</div><strong style="font-size:20px">{{ (int) $inc['raw_alert_count'] }}</strong></div>
                        <div><div class="oh-muted" style="font-size:11px">Affected devices</div><strong style="font-size:20px">{{ (int) $inc['device_count'] }}</strong></div>
                        <div><div class="oh-muted" style="font-size:11px">Duration</div><strong style="font-size:20px">{{ $inc['duration_human'] }}</strong></div>
                    </div>

                    <div style="margin-bottom:10px">
                        <div class="oh-muted" style="font-size:11.5px;font-weight:700">Confirmed symptom</div>
                        <div style="font-size:13px">{{ $inc['confirmed_symptom'] }}</div>
                        <div class="oh-muted" style="font-size:11.5px;font-weight:700;margin-top:6px">Probable root cause</div>
                        <div style="font-size:12.5px" class="{{ empty($inc['probable_root_cause']) ? 'oh-muted' : '' }}">
                            {{ $inc['probable_root_cause'] ?: 'Unknown — investigate upstream switch, logs, or power' }}
                        </div>
                    </div>

                    @if(!empty($inc['devices']))
                        <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:10px">
                            @foreach(array_slice($inc['devices'], 0, 8) as $dev)
                                <button type="button" class="oh-badge oh-b-muted" style="cursor:pointer" onclick="window.openOpsHubDeviceActions({{ (int) $dev['device_id'] }})">
                                    <span class="oh-dot {{ $dev['status'] ? 'oh-dot-ok' : 'oh-dot-crit' }}"></span>
                                    {{ $dev['hostname'] }}
                                </button>
                            @endforeach
                        </div>
                    @endif

                    @if(!empty($inc['timeline']))
                        <div style="border-top:1px solid var(--oh-border, #2c313a);padding-top:8px">
                            <div class="oh-muted" style="font-size:11.5px;font-weight:700;margin-bottom:6px">Incident timeline</div>
                            @foreach($inc['timeline'] as $ev)
                                <div style="display:flex;gap:8px;font-size:12px;margin-bottom:4px">
                                    <span class="oh-muted" style="white-space:nowrap">{{ substr((string) $ev['time'], 11, 5) ?: $ev['time'] }}</span>
                                    <span class="oh-badge oh-b-muted" style="padding:0 6px;font-size:10.5px">{{ $ev['source'] }}</span>
                                    <span>{{ $ev['message'] }}</span>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>
            @empty
                <div class="oh-sub" style="text-align:center;padding:24px">
                    <i class="fa fa-check-circle text-success" style="font-size:24px"></i>
                    <div style="margin-top:6px"><strong>No active correlated incidents.</strong></div>
                </div>
            @endforelse
        </div>
    </div>

    {{-- Global Follow-the-Sun Shift Handover (Right 5 cols) --}}
    <div class="col-md-5">
        <div class="oh-card">
            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:12px">
                <h4 style="margin:0;font-weight:700"><i class="fa fa-globe" style="color:#60a5fa"></i> Global shift handover</h4>
                <div style="display:flex;gap:6px;align-items:center">
                    <span class="oh-badge oh-b-info">{{ $direction }}</span>
                    <a href="{{ route('ops_hub.incidents.handover.export', ['shift' => $direction]) }}" class="btn btn-xs btn-default" title="Export Markdown"><i class="fa fa-download"></i> .md</a>
                </div>
            </div>

            <div class="oh-sub" style="margin-bottom:12px">
                <div style="display:flex;justify-content:space-between;padding:4px 0;font-size:13px">
                    <strong class="{{ ($incidents['critical_count'] ?? 0) > 0 ? 'text-danger' : '' }}">{{ (int) ($incidents['critical_count'] ?? 0) }} critical incidents</strong>
                    <span class="oh-muted">Require attention</span>
                </div>
                <div style="display:flex;justify-content:space-between;padding:4px 0;font-size:13px">
                    <strong>{{ count($notes) }} open handover note(s)</strong>
                    <span class="oh-muted">In progress</span>
                </div>
                <div style="display:flex;justify-content:space-between;padding:4px 0;font-size:13px">
                    <strong>{{ count($maintenance) }} active maintenance windows</strong>
                    <span class="oh-muted">Scheduled</span>
                </div>
            </div>

            <h5 style="font-weight:700;margin-bottom:8px">Handover notes</h5>
            @forelse($notes as $n)
                <div class="oh-sub" style="margin-bottom:8px;display:flex;justify-content:space-between;align-items:flex-start;gap:8px">
                    <div style="font-size:12.5px">
                        @if(!empty($n['site_name']))<strong>{{ $n['site_name'] }}:</strong> @endif
                        {{ $n['note'] }}
                        <div class="oh-muted" style="font-size:11px;margin-top:2px">
                            Owner: {{ $n['owner'] ?: $n['author'] }} · {{ $n['created_at'] ?? '' }}
                        </div>
                    </div>
                    @if(!empty($n['id']))
                        <form method="POST" action="{{ route('ops_hub.incidents.handover.resolve', ['noteId' => (int) $n['id']]) }}" style="margin:0">
                            @csrf
                            <button type="submit" class="btn btn-xs btn-default" title="Mark resolved">&check;</button>
                        </form>
                    @endif
                </div>
            @empty
                <div class="oh-muted" style="font-size:12.5px;margin-bottom:10px">No open shift handover notes yet.</div>
            @endforelse

            <form method="POST" action="{{ route('ops_hub.incidents.handover.store') }}" class="oh-sub" style="margin-top:10px">
                @csrf
                <div class="row">
                    <div class="col-sm-6 form-group" style="margin-bottom:8px">
                        <select name="shift_direction" class="form-control input-sm">
                            @foreach($directions as $dir)
                                <option value="{{ $dir }}" {{ $dir === $direction ? 'selected' : '' }}>{{ $dir }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-sm-6 form-group" style="margin-bottom:8px">
                        <input type="text" name="site_name" class="form-control input-sm" placeholder="Site (e.g. Arad)">
                    </div>
                </div>
                <div class="form-group" style="margin-bottom:8px">
                    <textarea name="note" rows="2" class="form-control input-sm" placeholder="Add shift handover note, replacement pending, or ongoing triage..." required></textarea>
                </div>
                <div style="display:flex;justify-content:space-between;align-items:center">
                    <button type="submit" class="btn btn-primary btn-xs"><i class="fa fa-plus"></i> Add Handover Note</button>
                    <button type="button" class="btn btn-default btn-xs" onclick="navigator.clipboard?.writeText(document.getElementById('ohMdBrief').value); this.textContent='Copied!';">
                        <i class="fa fa-magic"></i> Copy Shift Summary (MD)
                    </button>
                </div>
            </form>
            <textarea id="ohMdBrief" style="display:none">{{ $markdownBrief }}</textarea>
        </div>
    </div>
</div>
@endsection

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
                @php
                    $st = (string) ($inc['status'] ?? 'new');
                    $stLabel = \LibreNMS\Plugins\OpsHub\Services\IncidentHandoverService::stateLabel($st);
                    $stBadge = match($st) {
                        'new' => 'oh-b-crit',
                        'acknowledged', 'mitigated', 'monitoring_recovery' => 'oh-b-info',
                        'investigating' => 'oh-b-warn',
                        'resolved', 'archived' => 'oh-b-ok',
                        default => 'oh-b-muted',
                    };
                    $allowed = (array) ($inc['allowed_transitions'] ?? []);
                @endphp
                <div class="oh-sub" style="margin-bottom:12px;border-left:3px solid {{ $inc['severity'] === 'critical' ? '#ef4444' : '#f59e0b' }}">
                    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:6px">
                        <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap">
                            <span class="oh-badge {{ $inc['severity'] === 'critical' ? 'oh-b-crit' : 'oh-b-warn' }}">{{ ucfirst($inc['severity']) }}</span>
                            <strong style="font-size:12px">{{ $inc['incident_id'] }}</strong>
                            @if(!empty($inc['category_label']))
                                <span class="oh-badge oh-b-muted">{{ $inc['category_label'] }}</span>
                            @endif
                            @if(!empty($inc['servicenow_ticket']))
                                <span class="oh-badge oh-b-info"><i class="fa fa-ticket"></i> {{ $inc['servicenow_ticket'] }}</span>
                            @endif
                            @if(!empty($inc['reopened_count']))
                                <span class="oh-badge oh-b-warn">Reopened &times;{{ (int) $inc['reopened_count'] }}</span>
                            @endif
                            @if(!empty($inc['escalation_reason']))
                                <span class="oh-badge oh-b-warn" title="Severity escalation">{{ $inc['escalation_reason'] }}</span>
                            @endif
                        </div>
                        <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap">
                            <span class="oh-badge {{ $stBadge }}">{{ $stLabel }}{{ !empty($inc['assigned_engineer']) ? ' · '.$inc['assigned_engineer'] : '' }}</span>
                            @foreach($allowed as $nextSt)
                                @php
                                    $btnMeta = match($nextSt) {
                                        'acknowledged' => ['Acknowledge', 'btn-default'],
                                        'investigating' => [$st === 'monitoring_recovery' ? 'Return to Investigating' : 'Investigate', 'btn-primary'],
                                        'mitigated' => ['Mitigated', 'btn-info'],
                                        'monitoring_recovery' => ['Monitor Recovery', 'btn-info'],
                                        'resolved' => ['Resolve', 'btn-success'],
                                        'archived' => ['Archive', 'btn-default'],
                                        default => [ucfirst($nextSt), 'btn-default'],
                                    };
                                @endphp
                                <form method="POST" action="{{ route('ops_hub.incidents.state') }}" style="margin:0">
                                    @csrf
                                    @if(!empty($inc['id']))<input type="hidden" name="incident_db_id" value="{{ (int) $inc['id'] }}">@endif
                                    <input type="hidden" name="incident_key" value="{{ $inc['incident_key'] }}">
                                    <input type="hidden" name="state" value="{{ $nextSt }}">
                                    <button type="submit" class="btn btn-xs {{ $btnMeta[1] }}">{{ $btnMeta[0] }}</button>
                                </form>
                            @endforeach
                        </div>
                    </div>

                    <h4 style="margin:4px 0 8px;font-weight:700">
                        @if(($inc['location_id'] ?? 0) > 0)
                            <a href="{{ route('ops_hub.sites.show', ['locationId' => (int) $inc['location_id']]) }}" style="color:inherit">{{ $inc['title'] }}</a>
                        @else
                            {{ $inc['title'] }}
                        @endif
                    </h4>

                    @if(!empty($inc['correlation_reasons']))
                        <div class="oh-muted" style="font-size:11.5px;margin-bottom:8px">
                            <strong>Correlated via:</strong> {{ implode(' · ', $inc['correlation_reasons']) }}
                        </div>
                    @endif

                    <div style="display:grid;grid-template-columns:repeat(4, 1fr);gap:10px;margin-bottom:10px">
                        <div><div class="oh-muted" style="font-size:11px">Raw alerts</div><strong style="font-size:18px">{{ (int) $inc['raw_alert_count'] }}</strong></div>
                        <div><div class="oh-muted" style="font-size:11px">Affected devices</div><strong style="font-size:18px">{{ (int) $inc['device_count'] }}</strong></div>
                        <div><div class="oh-muted" style="font-size:11px">Duration</div><strong style="font-size:18px">{{ $inc['duration_human'] }}</strong></div>
                        <div><div class="oh-muted" style="font-size:11px">Ack / Owner</div><strong style="font-size:13px">{{ $inc['assigned_engineer'] ?: ($inc['acknowledged_by'] ?: 'Unassigned') }}</strong></div>
                    </div>

                    <div style="margin-bottom:10px">
                        <div class="oh-muted" style="font-size:11.5px;font-weight:700">Confirmed symptom</div>
                        <div style="font-size:13px">{{ $inc['confirmed_symptom'] }}</div>
                        <div class="oh-muted" style="font-size:11.5px;font-weight:700;margin-top:6px">Probable root cause</div>
                        <div style="font-size:12.5px" class="{{ empty($inc['probable_root_cause']) ? 'oh-muted' : '' }}">
                            {{ $inc['probable_root_cause'] ?: 'Unknown — investigate upstream switch, logs, or power' }}
                        </div>
                    </div>

                    {{-- Quick Assign / ServiceNow Ticket / Note --}}
                    <form method="POST" action="{{ route('ops_hub.incidents.state') }}" style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;margin-bottom:10px">
                        @csrf
                        @if(!empty($inc['id']))<input type="hidden" name="incident_db_id" value="{{ (int) $inc['id'] }}">@endif
                        <input type="hidden" name="incident_key" value="{{ $inc['incident_key'] }}">
                        <input type="hidden" name="state" value="{{ $st }}">
                        <input type="text" name="assigned_engineer" value="{{ $inc['assigned_engineer'] ?? '' }}" placeholder="Assign engineer" class="form-control input-sm" style="width:130px;height:26px;font-size:12px">
                        <input type="text" name="servicenow_ticket" value="{{ $inc['servicenow_ticket'] ?? '' }}" placeholder="ServiceNow (INC...)" class="form-control input-sm" style="width:140px;height:26px;font-size:12px">
                        <input type="text" name="note" placeholder="Add investigation note…" class="form-control input-sm" style="flex:1;min-width:150px;height:26px;font-size:12px">
                        <button type="submit" class="btn btn-xs btn-default">Save</button>
                    </form>

                    @if(!empty($inc['devices']))
                        <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;justify-content:space-between;margin-bottom:10px">
                            <div style="display:flex;gap:6px;flex-wrap:wrap">
                                @foreach(array_slice($inc['devices'], 0, 8) as $dev)
                                    <button type="button" class="oh-badge oh-b-muted" style="cursor:pointer" onclick="window.openOpsHubDeviceActions({{ (int) $dev['device_id'] }})">
                                        <span class="oh-dot {{ $dev['status'] ? 'oh-dot-ok' : 'oh-dot-crit' }}"></span>
                                        {{ $dev['hostname'] }}
                                    </button>
                                @endforeach
                            </div>
                            @if(!empty($canDiagnose))
                                <form method="POST" action="{{ route('ops_hub.incidents.ai_investigate') }}" style="margin:0" onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').innerHTML='<i class=\'fa fa-spinner fa-spin\'></i> Investigating (Read-Only)…';">
                                    @csrf
                                    @if(!empty($inc['id']))<input type="hidden" name="incident_db_id" value="{{ (int) $inc['id'] }}">@endif
                                    <input type="hidden" name="incident_key" value="{{ $inc['incident_key'] }}">
                                    <input type="hidden" name="location_id" value="{{ (int) ($inc['location_id'] ?? 0) }}">
                                    <button type="submit" class="btn btn-xs btn-default" style="border-color:#a78bfa;color:#a78bfa" title="Delegates read-only structured investigation to librenms-ai">
                                        <i class="fa fa-magic"></i> {{ !empty($inc['ai_investigation']) ? 'Re-run' : 'Run' }} AI Investigation (Read-Only)
                                    </button>
                                </form>
                            @endif
                        </div>
                    @endif

                    @if(!empty($inc['ai_investigation']))
                        @include('ops-hub::partials.ai_investigation_card', [
                            'inv' => $inc['ai_investigation'],
                            'canManageIncidents' => !empty($canManageIncidents),
                        ])
                    @endif

                    @if(!empty($inc['change_correlation']['has_correlation']))
                        @php
                            $cc = $inc['change_correlation'];
                            $ccConf = (string) ($cc['confidence'] ?? 'medium');
                            $ccBadge = $ccConf === 'high' ? 'oh-b-crit' : ($ccConf === 'medium' ? 'oh-b-warn' : 'oh-b-info');
                        @endphp
                        <div style="border-top:1px solid var(--oh-border, #2c313a);padding-top:10px;margin-top:8px;margin-bottom:8px">
                            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:6px;margin-bottom:8px">
                                <div style="font-size:12px;font-weight:700">
                                    <i class="fa fa-code-fork" style="color:#a78bfa"></i> Incident change correlation
                                    <span class="oh-badge {{ $ccBadge }}" style="margin-left:4px">{{ ucfirst($ccConf) }} correlation</span>
                                </div>
                                @if(!empty($plugins['ai']['available']))
                                    <a href="{{ $plugins['ai']['url'] ?? '/plugin/ai' }}" target="_blank" class="btn btn-xs btn-default">
                                        <i class="fa fa-magic"></i> Investigate with AI
                                    </a>
                                @endif
                            </div>
                            <div style="padding-left:4px">
                                @foreach($cc['timeline'] ?? [] as $idx => $cev)
                                    @php
                                        $cLast = ($idx === count($cc['timeline']) - 1);
                                        $cSev = (string) ($cev['severity'] ?? 'info');
                                        $cDotCol = match($cSev) {
                                            'critical' => '#ef4444',
                                            'warning' => '#f59e0b',
                                            'ai' => '#a78bfa',
                                            default => '#94a3b8',
                                        };
                                        $cIcon = match($cSev) {
                                            'critical' => 'fa-exclamation-circle',
                                            'warning' => 'fa-exclamation-triangle',
                                            'ai' => 'fa-magic',
                                            default => 'fa-dot-circle-o',
                                        };
                                    @endphp
                                    <div style="display:flex;gap:10px;align-items:stretch">
                                        <div style="display:flex;flex-direction:column;align-items:center;width:18px;flex-shrink:0">
                                            <i class="fa {{ $cIcon }}" style="color:{{ $cDotCol }};font-size:13px;margin-top:2px"></i>
                                            @if(!$cLast)
                                                <div style="width:2px;flex:1;min-height:18px;background:var(--oh-border, #334155);margin:3px 0"></div>
                                            @endif
                                        </div>
                                        <div style="flex:1;padding-bottom:{{ $cLast ? '2px' : '10px' }}">
                                            <div class="oh-muted" style="font-size:11.5px">
                                                <strong>{{ $cev['time_hhmm'] ?? '' }}</strong> &mdash; {{ $cev['source'] ?? 'LibreNMS' }}
                                            </div>
                                            <div style="font-size:12.5px;font-weight:700;margin-top:1px;color:{{ $cSev === 'ai' ? '#c4b5fd' : 'inherit' }}">
                                                {{ $cev['title'] ?? '' }}
                                            </div>
                                            @if(!empty($cev['detail']))
                                                <div class="oh-muted" style="font-size:11.5px">{{ $cev['detail'] }}</div>
                                            @endif
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    @endif

                    @if(!empty($inc['timeline']))
                        <div style="border-top:1px solid var(--oh-border, #2c313a);padding-top:8px">
                            <div class="oh-muted" style="font-size:11.5px;font-weight:700;margin-bottom:6px">Incident &amp; investigation timeline</div>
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

            @if(!empty($incidents['recent_closed']))
                <details style="margin-top:14px">
                    <summary class="oh-muted" style="cursor:pointer;font-weight:700;font-size:12.5px">
                        Recently Resolved / Archived Incidents ({{ count($incidents['recent_closed']) }})
                    </summary>
                    <div style="margin-top:8px">
                        @foreach($incidents['recent_closed'] as $cl)
                            <div class="oh-sub" style="margin-bottom:6px;display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap">
                                <div style="font-size:12.5px">
                                    <span class="oh-badge oh-b-ok">{{ \LibreNMS\Plugins\OpsHub\Services\IncidentHandoverService::stateLabel((string) $cl['state']) }}</span>
                                    <strong>{{ $cl['incident_id'] }}</strong> · {{ $cl['title'] }}
                                    <div class="oh-muted" style="font-size:11px">
                                        Owner: {{ $cl['assigned_engineer'] ?: '—' }}
                                        @if(!empty($cl['servicenow_ticket'])) · Ticket {{ $cl['servicenow_ticket'] }} @endif
                                        @if(!empty($cl['resolved_at'])) · Resolved {{ $cl['resolved_at'] }} @endif
                                    </div>
                                </div>
                                <div style="display:flex;gap:6px">
                                    @if(($cl['state'] ?? '') === 'resolved')
                                        <form method="POST" action="{{ route('ops_hub.incidents.state') }}" style="margin:0">
                                            @csrf
                                            <input type="hidden" name="incident_db_id" value="{{ (int) $cl['id'] }}">
                                            <input type="hidden" name="state" value="investigating">
                                            <button type="submit" class="btn btn-xs btn-warning">Reopen</button>
                                        </form>
                                        <form method="POST" action="{{ route('ops_hub.incidents.state') }}" style="margin:0">
                                            @csrf
                                            <input type="hidden" name="incident_db_id" value="{{ (int) $cl['id'] }}">
                                            <input type="hidden" name="state" value="archived">
                                            <button type="submit" class="btn btn-xs btn-default">Archive</button>
                                        </form>
                                    @endif
                                </div>
                            </div>
                        @endforeach
                    </div>
                </details>
            @endif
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

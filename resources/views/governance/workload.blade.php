@extends('ops-hub::layouts.hub')

@section('ops_hub_content')
@include('ops-hub::governance._nav')

@php
    $k = (array) ($workload['kpis'] ?? []);
    $repeated = (array) ($workload['repeated_incidents_list'] ?? []);
    $recSites = (array) ($workload['recurring_sites'] ?? []);
    $auto = (array) ($workload['automation'] ?? []);
    $doc = (array) ($workload['documentation_backlog'] ?? []);
    $gaps = (array) ($workload['monitoring_gaps'] ?? []);
    $recs = (array) ($workload['recommendations'] ?? []);
    $autoPct = $k['automation_success_pct'] ?? null;
@endphp

<div class="oh-card" style="margin-bottom:14px">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:12px">
        <div>
            <h4 style="margin:0;font-weight:700"><i class="fa fa-users" style="color:#3b82f6"></i> Network Engineering Workload Dashboard</h4>
            <div class="oh-muted" style="font-size:12px;margin-top:2px">
                Team-level measurements for <strong>process improvement &amp; capacity planning</strong> · Rolling {{ $selectedDays }}-day window
            </div>
        </div>
        <form method="GET" action="{{ route('ops_hub.workload.index') }}" style="display:flex;gap:6px;align-items:center">
            <select name="days" class="form-control input-sm" style="width:130px" onchange="this.form.submit()">
                @foreach([7, 14, 30, 60, 90] as $dOpt)
                    <option value="{{ $dOpt }}" {{ $dOpt === $selectedDays ? 'selected' : '' }}>Last {{ $dOpt }} days</option>
                @endforeach
            </select>
            <a href="{{ route('ops_hub.incidents.index') }}" class="btn btn-xs btn-default">Incident Center &rarr;</a>
        </form>
    </div>

    {{-- 9 Team-Level Measurements KPI Grid (3x3 symmetry on desktop) --}}
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(340px,1fr));gap:10px">
        <div class="oh-sub" style="border-left:4px solid {{ ((int) ($k['open_critical'] ?? 0)) > 0 ? '#ef4444' : '#3b82f6' }}">
            <div class="oh-muted" style="font-size:11.5px">1. Open Incidents</div>
            <div style="font-size:24px;font-weight:700;margin:3px 0">{{ (int) ($k['open_incidents'] ?? 0) }}</div>
            <div class="oh-muted" style="font-size:11px">{{ (int) ($k['open_critical'] ?? 0) }} critical active</div>
        </div>

        <div class="oh-sub" style="border-left:4px solid {{ ((int) ($k['unassigned_incidents'] ?? 0)) > 0 ? '#f59e0b' : '#10b981' }}">
            <div class="oh-muted" style="font-size:11.5px">2. Unassigned Incidents</div>
            <div style="font-size:24px;font-weight:700;color:{{ ((int) ($k['unassigned_incidents'] ?? 0)) > 0 ? '#f59e0b' : '#10b981' }};margin:3px 0">{{ (int) ($k['unassigned_incidents'] ?? 0) }}</div>
            <div class="oh-muted" style="font-size:11px">{{ number_format((float) ($k['unassigned_pct'] ?? 0), 0) }}% of open queue</div>
        </div>

        <div class="oh-sub" style="border-left:4px solid #3b82f6">
            <div class="oh-muted" style="font-size:11.5px">3. Median Acknowledgement Time</div>
            <div style="font-size:24px;font-weight:700;margin:3px 0">{{ $k['median_ack_human'] ?? 'N/A' }}</div>
            <div class="oh-muted" style="font-size:11px">{{ (int) ($k['ack_sample_count'] ?? 0) }} acknowledged sample(s)</div>
        </div>

        <div class="oh-sub" style="border-left:4px solid #8b5cf6">
            <div class="oh-muted" style="font-size:11.5px">4. Median Investigation Time</div>
            <div style="font-size:24px;font-weight:700;margin:3px 0">{{ $k['median_investigation_human'] ?? 'N/A' }}</div>
            <div class="oh-muted" style="font-size:11px">{{ (int) ($k['investigation_sample_count'] ?? 0) }} resolved sample(s)</div>
        </div>

        <div class="oh-sub" style="border-left:4px solid {{ ((int) ($k['repeated_incidents'] ?? 0)) > 0 ? '#f59e0b' : '#10b981' }}">
            <div class="oh-muted" style="font-size:11.5px">5. Repeated Incidents</div>
            <div style="font-size:24px;font-weight:700;color:{{ ((int) ($k['repeated_incidents'] ?? 0)) > 0 ? '#f59e0b' : '#10b981' }};margin:3px 0">{{ (int) ($k['repeated_incidents'] ?? 0) }}</div>
            <div class="oh-muted" style="font-size:11px">{{ (int) ($k['repeated_patterns_count'] ?? 0) }} recurring root pattern(s)</div>
        </div>

        <div class="oh-sub" style="border-left:4px solid {{ ((int) ($k['sites_with_recurring_issues'] ?? 0)) > 0 ? '#ef4444' : '#10b981' }}">
            <div class="oh-muted" style="font-size:11.5px">6. Sites with Recurring Issues</div>
            <div style="font-size:24px;font-weight:700;color:{{ ((int) ($k['sites_with_recurring_issues'] ?? 0)) > 0 ? '#ef4444' : '#10b981' }};margin:3px 0">{{ (int) ($k['sites_with_recurring_issues'] ?? 0) }}</div>
            <div class="oh-muted" style="font-size:11px">&ge;2 incidents in {{ $selectedDays }}d</div>
        </div>

        <div class="oh-sub" style="border-left:4px solid {{ $autoPct === null ? '#64748b' : ($autoPct >= 90 ? '#10b981' : '#f59e0b') }}">
            <div class="oh-muted" style="font-size:11.5px">7. Automation Success</div>
            <div style="font-size:24px;font-weight:700;color:{{ $autoPct === null ? 'inherit' : ($autoPct >= 90 ? '#10b981' : '#f59e0b') }};margin:3px 0">{{ $autoPct !== null ? number_format((float) $autoPct, 1).'%' : 'N/A' }}</div>
            <div class="oh-muted" style="font-size:11px">{{ (int) ($auto['succeeded'] ?? 0) }} ok / {{ (int) ($auto['failed'] ?? 0) }} failed (Semaphore)</div>
        </div>

        <div class="oh-sub" style="border-left:4px solid {{ ((int) ($k['documentation_backlog'] ?? 0)) > 0 ? '#f59e0b' : '#10b981' }}">
            <div class="oh-muted" style="font-size:11.5px">8. Documentation Backlog</div>
            <div style="font-size:24px;font-weight:700;margin:3px 0">{{ (int) ($k['documentation_backlog'] ?? 0) }}</div>
            <div class="oh-muted" style="font-size:11px">Serials, metadata &amp; maps</div>
        </div>

        <div class="oh-sub" style="border-left:4px solid {{ ((int) ($k['unresolved_monitoring_gaps'] ?? 0)) > 0 ? '#ef4444' : '#10b981' }}">
            <div class="oh-muted" style="font-size:11.5px">9. Unresolved Monitoring Gaps</div>
            <div style="font-size:24px;font-weight:700;color:{{ ((int) ($k['unresolved_monitoring_gaps'] ?? 0)) > 0 ? '#ef4444' : '#10b981' }};margin:3px 0">{{ (int) ($k['unresolved_monitoring_gaps'] ?? 0) }}</div>
            <div class="oh-muted" style="font-size:11px">Stale/disabled devices &amp; sites</div>
        </div>
    </div>
</div>

{{-- Process Improvement & Capacity Planning Recommendations --}}
@if(!empty($recs))
    <div class="oh-card" style="margin-bottom:14px">
        <h4 style="margin:0 0 10px;font-weight:700"><i class="fa fa-lightbulb-o" style="color:#f59e0b"></i> Process Improvement &amp; Capacity Insights</h4>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(310px,1fr));gap:8px">
            @foreach($recs as $rec)
                @php
                    $rCol = $rec['severity'] === 'high' ? '#ef4444' : ($rec['severity'] === 'warning' ? '#f59e0b' : '#3b82f6');
                    $rCls = $rec['severity'] === 'high' ? 'oh-b-crit' : ($rec['severity'] === 'warning' ? 'oh-b-warn' : 'oh-b-info');
                @endphp
                <div class="oh-sub" style="border-left:3px solid {{ $rCol }};padding:9px 11px;font-size:12px">
                    <span class="oh-badge {{ $rCls }}" style="font-size:10px;margin-bottom:4px">{{ $rec['area'] }}</span>
                    <div>{{ $rec['message'] }}</div>
                </div>
            @endforeach
        </div>
    </div>
@endif

<div class="row">
    {{-- Left Column: Recurring Sites & Repeated Incident Patterns --}}
    <div class="col-md-7">
        <div class="oh-card">
            <h4 style="margin:0 0 10px;font-weight:700"><i class="fa fa-repeat" style="color:#ef4444"></i> Sites with Recurring Issues ({{ count($recSites) }})</h4>
            @if(empty($recSites))
                <div class="oh-sub text-success" style="font-size:12.5px"><i class="fa fa-check-circle"></i> No sites experienced repeated incidents over the last {{ $selectedDays }} days.</div>
            @else
                <div class="table-responsive">
                    <table class="table table-condensed table-hover" style="margin:0;font-size:12px">
                        <thead><tr class="oh-muted"><th>Site</th><th>Incidents</th><th>Critical</th><th>Reopened</th><th>Top Category</th></tr></thead>
                        <tbody>
                            @foreach($recSites as $rs)
                                <tr>
                                    <td>
                                        @if(((int) ($rs['location_id'] ?? 0)) > 0)
                                            <a href="{{ route('ops_hub.sites.show', ['locationId' => (int) $rs['location_id']]) }}"><strong>{{ $rs['site_name'] }}</strong></a>
                                        @else
                                            <strong>{{ $rs['site_name'] }}</strong>
                                        @endif
                                    </td>
                                    <td><strong>{{ (int) $rs['incident_count'] }}</strong></td>
                                    <td class="{{ ((int) $rs['critical_count']) > 0 ? 'text-danger' : 'oh-muted' }}">{{ (int) $rs['critical_count'] }}</td>
                                    <td class="{{ ((int) $rs['reopened_count']) > 0 ? 'text-warning' : 'oh-muted' }}">{{ (int) $rs['reopened_count'] }}</td>
                                    <td><span class="oh-badge oh-b-muted" style="font-size:10px">{{ $rs['top_category'] }}</span></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

        <div class="oh-card">
            <h4 style="margin:0 0 10px;font-weight:700"><i class="fa fa-history" style="color:#f59e0b"></i> Repeated Incident Patterns ({{ count($repeated) }})</h4>
            @if(empty($repeated))
                <div class="oh-sub oh-muted" style="font-size:12.5px">No repeated or reopened incident fingerprints recorded in this window.</div>
            @else
                <div class="table-responsive">
                    <table class="table table-condensed table-hover" style="margin:0;font-size:12px">
                        <thead><tr class="oh-muted"><th>Site</th><th>Incident Pattern</th><th>Category</th><th>Repeats</th><th>Last Seen</th></tr></thead>
                        <tbody>
                            @foreach($repeated as $rp)
                                <tr>
                                    <td><strong>{{ $rp['site_name'] }}</strong></td>
                                    <td>{{ \Illuminate\Support\Str::limit($rp['title'], 65) }}</td>
                                    <td><span class="oh-badge oh-b-muted" style="font-size:10px">{{ $rp['category'] }}</span></td>
                                    <td><span class="oh-badge oh-b-warn" style="font-size:10px">{{ (int) $rp['effective_repeats'] }}x</span></td>
                                    <td class="oh-muted" style="white-space:nowrap">{{ substr((string) $rp['last_seen_at'], 0, 16) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>

    {{-- Right Column: Automation Reliability, Documentation Backlog & Monitoring Gaps --}}
    <div class="col-md-5">
        <div class="oh-card">
            <h4 style="margin:0 0 10px;font-weight:700"><i class="fa fa-cogs" style="color:#3b82f6"></i> Automation Reliability (Semaphore)</h4>
            @if(empty($auto['telemetry_available']))
                <div class="oh-sub oh-muted" style="font-size:12px">No Semaphore automation runs recorded in the last {{ $selectedDays }} days.</div>
            @else
                <div style="display:flex;justify-content:space-between;font-size:12.5px;margin-bottom:6px">
                    <span>Success rate ({{ (int) $auto['succeeded'] }}/{{ (int) $auto['total_runs'] }} runs)</span>
                    <strong style="color:{{ ($autoPct ?? 0) >= 90 ? '#10b981' : '#f59e0b' }}">{{ $autoPct !== null ? number_format((float) $autoPct, 1).'%' : 'N/A' }}</strong>
                </div>
                <div class="oh-bar-track" style="height:8px;margin-bottom:10px">
                    <div class="oh-bar-fill" style="width:{{ $autoPct ?? 0 }}%;background:{{ ($autoPct ?? 0) >= 90 ? '#10b981' : '#f59e0b' }}"></div>
                </div>
                @if(!empty($auto['top_failed_templates']))
                    <div class="oh-muted" style="font-size:11px;font-weight:700;text-transform:uppercase;margin-bottom:4px">Top Failing Playbooks</div>
                    @foreach($auto['top_failed_templates'] as $tpl => $cnt)
                        <div style="display:flex;justify-content:space-between;padding:4px 0;border-top:1px solid var(--oh-border);font-size:12px">
                            <span>{{ $tpl }}</span>
                            <span class="oh-badge oh-b-crit" style="font-size:10px">{{ (int) $cnt }} fail(s)</span>
                        </div>
                    @endforeach
                @endif
            @endif
        </div>

        <div class="oh-card">
            <h4 style="margin:0 0 10px;font-weight:700"><i class="fa fa-book" style="color:#a855f7"></i> Documentation Backlog ({{ (int) ($doc['total'] ?? 0) }})</h4>
            <div style="font-size:12.5px">
                <div style="display:flex;justify-content:space-between;padding:5px 0;border-bottom:1px solid var(--oh-border)">
                    <span>Active devices missing serial number</span>
                    <strong>{{ (int) ($doc['devices_missing_serial'] ?? 0) }}</strong>
                </div>
                <div style="display:flex;justify-content:space-between;padding:5px 0;border-bottom:1px solid var(--oh-border)">
                    <span>Active devices missing hardware model</span>
                    <strong>{{ (int) ($doc['devices_missing_hardware'] ?? 0) }}</strong>
                </div>
                <div style="display:flex;justify-content:space-between;padding:5px 0;border-bottom:1px solid var(--oh-border)">
                    <span>Sites missing Nautobot metadata</span>
                    <strong>{{ (int) ($doc['sites_missing_metadata'] ?? 0) }}</strong>
                </div>
                <div style="display:flex;justify-content:space-between;padding:5px 0">
                    <span>Sites without curated Custom Map</span>
                    <strong>{{ (int) ($doc['sites_missing_custom_map'] ?? 0) }}</strong>
                </div>
            </div>
        </div>

        <div class="oh-card">
            <h4 style="margin:0 0 10px;font-weight:700"><i class="fa fa-eye-slash" style="color:#ef4444"></i> Unresolved Monitoring Gaps ({{ (int) ($gaps['total'] ?? 0) }})</h4>
            <div style="font-size:12.5px">
                <div style="display:flex;justify-content:space-between;padding:5px 0;border-bottom:1px solid var(--oh-border)">
                    <span>Disabled or ignored devices</span>
                    <strong>{{ (int) ($gaps['disabled_devices'] ?? 0) }}</strong>
                </div>
                <div style="display:flex;justify-content:space-between;padding:5px 0;border-bottom:1px solid var(--oh-border)">
                    <span>Devices with stale polling (&gt;30m)</span>
                    <strong class="{{ ((int) ($gaps['stale_polling_devices'] ?? 0)) > 0 ? 'text-danger' : '' }}">{{ (int) ($gaps['stale_polling_devices'] ?? 0) }}</strong>
                </div>
                <div style="display:flex;justify-content:space-between;padding:5px 0;border-bottom:1px solid var(--oh-border)">
                    <span>Unmonitored locations (0 devices)</span>
                    <strong>{{ (int) ($gaps['unmonitored_sites'] ?? 0) }}</strong>
                </div>
                <div style="display:flex;justify-content:space-between;padding:5px 0;border-bottom:1px solid var(--oh-border)">
                    <span>Stale site snapshots</span>
                    <strong class="{{ ((int) ($gaps['stale_sites'] ?? 0)) > 0 ? 'text-warning' : '' }}">{{ (int) ($gaps['stale_sites'] ?? 0) }}</strong>
                </div>
                <div style="display:flex;justify-content:space-between;padding:5px 0">
                    <span>Degraded / unavailable integrations</span>
                    <strong class="{{ ((int) ($gaps['degraded_integrations'] ?? 0)) > 0 ? 'text-danger' : '' }}">{{ (int) ($gaps['degraded_integrations'] ?? 0) }}</strong>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection

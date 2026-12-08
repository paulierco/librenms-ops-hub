@extends('ops-hub::layouts.hub')

@section('ops_hub_content')
{{-- Operations Sub-Navigation --}}
<div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px">
    <a href="{{ route('ops_hub.operations.index', ['tab' => 'lan']) }}" class="oh-tab {{ $subTab === 'lan' ? 'active' : '' }}">
        <i class="fa fa-sliders"></i> LAN Health
    </a>
    <a href="{{ route('ops_hub.operations.index', ['tab' => 'proactive']) }}" class="oh-tab {{ $subTab === 'proactive' ? 'active' : '' }}">
        <i class="fa fa-line-chart"></i> Proactive LAN
    </a>
    <a href="{{ route('ops_hub.operations.index', ['tab' => 'redundancy']) }}" class="oh-tab {{ $subTab === 'redundancy' ? 'active' : '' }}">
        <i class="fa fa-shield"></i> Redundancy
    </a>
    <a href="{{ route('ops_hub.operations.index', ['tab' => 'compliance']) }}" class="oh-tab {{ $subTab === 'compliance' ? 'active' : '' }}">
        <i class="fa fa-check-square-o"></i> Compliance
    </a>
    <a href="{{ route('ops_hub.operations.index', ['tab' => 'timeline']) }}" class="oh-tab {{ $subTab === 'timeline' ? 'active' : '' }}">
        <i class="fa fa-history"></i> Event &amp; Change Timeline ({{ (int) ($timeline['group_count'] ?? 0) }})
    </a>
    <a href="{{ route('ops_hub.operations.index', ['tab' => 'infra']) }}" class="oh-tab {{ $subTab === 'infra' ? 'active' : '' }}">
        <i class="fa fa-server"></i> Monitoring Infra
    </a>
    <a href="{{ route('ops_hub.operations.index', ['tab' => 'endpoint']) }}" class="oh-tab {{ $subTab === 'endpoint' ? 'active' : '' }}">
        <i class="fa fa-crosshairs"></i> Endpoint Finder
    </a>
    <a href="{{ route('ops_hub.operations.index', ['tab' => 'path']) }}" class="oh-tab {{ $subTab === 'path' ? 'active' : '' }}">
        <i class="fa fa-random"></i> LAN Path Explorer
    </a>
</div>

{{-- SUBTAB 1: LAN HEALTH (3-Column Telemetry-Aware Card Grid + Interactive Detail Drawer) --}}
@if($subTab === 'lan')
<div class="oh-card">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:14px">
        <div>
            <h4 style="margin:0;font-weight:700">LAN Operational Health</h4>
            <div class="oh-muted" style="font-size:12px">
                <strong>{{ (int) ($lanHealth['operational_total'] ?? 0) }}</strong> operational finding(s) ·
                Backups ({{ $lanHealth['backup_source'] ?? 'Oxidized' }}):
                <strong>{{ ($lanHealth['backup_total'] ?? null) !== null ? (int) $lanHealth['backup_total'].' issue(s)' : 'N/A' }}</strong>
                @if(($lanHealth['backup_compliance_pct'] ?? null) !== null) ({{ number_format((float) $lanHealth['backup_compliance_pct'], 1) }}%) @endif ·
                Inventory gaps: <strong>{{ (int) ($lanHealth['inventory_total'] ?? 0) }}</strong> ·
                <code>N/A</code> indicates telemetry is not collected for that module
            </div>
        </div>
    </div>

    <div style="display:grid;grid-template-columns:repeat(auto-fill, minmax(220px, 1fr));gap:12px;margin-bottom:16px">
        @foreach($lanHealth['summary'] ?? [] as $m)
            @php
                $hasTel = !empty($m['has_telemetry']);
                $col = !$hasTel ? '#64748b' : ($m['severity'] === 'critical' ? '#ef4444' : ($m['severity'] === 'warning' ? '#f59e0b' : '#10b981'));
            @endphp
            <div id="lan-{{ $m['key'] }}" class="oh-sub" style="cursor:pointer;border-left:3px solid {{ $col }}"
                 onclick="showLanModule('{{ $m['key'] }}')">
                <div style="display:flex;justify-content:space-between;align-items:center">
                    <i class="fa {{ $m['icon'] }}" style="color:{{ $col }};font-size:16px"></i>
                    @if(!$hasTel)
                        <span class="oh-badge oh-b-muted">No telemetry</span>
                    @elseif($m['is_compliance'])
                        <span class="oh-badge oh-b-muted">{{ $m['source'] ?? 'Compliance' }}</span>
                    @endif
                </div>
                <div style="font-size:28px;font-weight:700;margin:6px 0 2px;color:{{ $col }}">{{ $hasTel ? (int) $m['count'] : 'N/A' }}</div>
                <div style="font-size:13px;font-weight:600">{{ $m['label'] }}</div>
            </div>
        @endforeach
    </div>

    {{-- Detail Panels per Module --}}
    @foreach($lanHealth['summary'] ?? [] as $m)
        @php $items = $lanHealth['details'][$m['key']] ?? []; @endphp
        <div id="lan-panel-{{ $m['key'] }}" class="oh-sub oh-lan-detail" style="display:none">
            <div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:8px;margin-bottom:10px">
                <div>
                    <h4 style="margin:0;font-weight:700"><i class="fa {{ $m['icon'] }}"></i> {{ $m['label'] }}</h4>
                    <div class="oh-muted" style="font-size:12px;margin-top:2px"><strong>Detection criteria:</strong> {{ $m['criteria'] }}</div>
                </div>
                <button type="button" class="btn btn-xs btn-default" onclick="this.closest('.oh-lan-detail').style.display='none'">Close</button>
            </div>

            @if(!empty($m['actions']))
                <div style="font-size:12px;margin-bottom:10px" class="oh-muted">
                    <strong>Recommended checks:</strong> {{ implode(' · ', $m['actions']) }}
                </div>
            @endif

            @if(!$m['has_telemetry'])
                <div class="oh-muted">No telemetry records found in LibreNMS for this module yet. Missing telemetry is reported as <code>N/A</code> rather than healthy.</div>
            @elseif(empty($items))
                <div class="text-success"><i class="fa fa-check-circle"></i> Telemetry active — zero issues detected.</div>
            @else
                @php $pg = $lanHealth['pagination'][$m['key']] ?? ['total' => count($items), 'returned' => count($items), 'has_more' => false, 'page' => 1, 'per_page' => 40]; @endphp
                <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:8px;font-size:12px" class="oh-muted">
                    <span id="lan-meta-{{ $m['key'] }}">
                        Showing <strong>{{ (int) $pg['returned'] }}</strong> of <strong>{{ number_format((int) $pg['total']) }}</strong> finding(s)
                        @if(!empty($pg['has_more'])) (page {{ (int) $pg['page'] }}) @endif
                    </span>
                    @if(!empty($pg['has_more']))
                        <div style="display:flex;gap:6px">
                            <button type="button" class="btn btn-xs btn-default" id="lan-prev-{{ $m['key'] }}" disabled onclick="loadLanPage('{{ $m['key'] }}', -1)">&laquo; Prev</button>
                            <button type="button" class="btn btn-xs btn-default" id="lan-next-{{ $m['key'] }}" onclick="loadLanPage('{{ $m['key'] }}', 1)">Next &raquo;</button>
                        </div>
                    @endif
                </div>
                <div class="table-responsive">
                    <table class="table table-condensed table-hover" style="margin:0;font-size:12.5px">
                        <thead><tr class="oh-muted"><th>Device</th><th>Site</th><th>Details</th></tr></thead>
                        <tbody id="lan-tbody-{{ $m['key'] }}">
                            @foreach($items as $it)
                                <tr>
                                    <td>
                                        @if(!empty($it['device_id']))
                                            <a href="javascript:void(0)" onclick="window.openOpsHubDeviceActions({{ (int) $it['device_id'] }})"><strong>{{ $it['hostname'] ?? '' }}</strong></a>
                                        @endif
                                    </td>
                                    <td class="oh-muted">{{ $it['site'] ?? '—' }}</td>
                                    <td>
                                        @if(!empty($it['normalized_state']))
                                            <span class="oh-badge {{ ($it['severity'] ?? '') === 'critical' ? 'oh-b-crit' : 'oh-b-warn' }}">{{ str_replace('_', ' ', (string) $it['normalized_state']) }}</span>
                                        @elseif(!empty($it['backup_status']))
                                            <span class="oh-badge {{ ($it['backup_status'] ?? '') === 'failed' ? 'oh-b-crit' : 'oh-b-warn' }}">{{ ucfirst((string) $it['backup_status']) }}</span>
                                        @endif
                                        {{ $it['ifName'] ?? $it['sensor_descr'] ?? $it['mac_address'] ?? '' }}
                                        @if(!empty($it['ifAlias'])) <span class="oh-muted">({{ $it['ifAlias'] }})</span> @endif
                                        @if(!empty($it['age_human'])) <span class="oh-muted">· {{ $it['age_human'] }}</span> @endif
                                        @if(isset($it['sensor_current']) && empty($it['normalized_state'])) <strong>{{ $it['sensor_current'] }}</strong> @endif
                                        @if(!empty($it['transitions'])) <span class="text-warning">{{ (int) $it['transitions'] }} flaps/hr</span> @endif
                                        @if(!empty($it['message'])) <span class="oh-muted">{{ mb_substr((string) $it['message'], 0, 160) }}</span> @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    @endforeach
</div>
<script>
const lanPageState = {};
function showLanModule(key) {
    document.querySelectorAll('.oh-lan-detail').forEach(el => el.style.display = 'none');
    const p = document.getElementById('lan-panel-' + key);
    if (p) { p.style.display = 'block'; p.scrollIntoView({ behavior: 'smooth', block: 'nearest' }); }
}
function loadLanPage(key, delta) {
    const cur = lanPageState[key] || 1;
    const next = Math.max(1, cur + delta);
    const tbody = document.getElementById('lan-tbody-' + key);
    if (!tbody) return;
    tbody.innerHTML = '<tr><td colspan="3" class="oh-muted">Loading page ' + next + '…</td></tr>';
    const esc = s => { const d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; };
    fetch('{{ url('/plugin/ops-hub/operations/lan-module') }}/' + encodeURIComponent(key) + '?page=' + next + '&per_page=40', { headers: { 'Accept': 'application/json' } })
        .then(r => r.json())
        .then(res => {
            lanPageState[key] = res.page || next;
            const meta = document.getElementById('lan-meta-' + key);
            if (meta) {
                const start = ((lanPageState[key] - 1) * (res.per_page || 40)) + (res.returned > 0 ? 1 : 0);
                const end = ((lanPageState[key] - 1) * (res.per_page || 40)) + (res.returned || 0);
                meta.innerHTML = 'Showing <strong>' + start + '–' + end + '</strong> of <strong>' + Number(res.total || 0).toLocaleString() + '</strong> finding(s) (page ' + lanPageState[key] + ')';
            }
            const prevBtn = document.getElementById('lan-prev-' + key);
            const nextBtn = document.getElementById('lan-next-' + key);
            if (prevBtn) prevBtn.disabled = lanPageState[key] <= 1;
            if (nextBtn) nextBtn.disabled = !res.has_more;
            tbody.innerHTML = (res.items || []).map(it => {
                let badge = '';
                if (it.normalized_state) {
                    badge = '<span class="oh-badge ' + (it.severity === 'critical' ? 'oh-b-crit' : 'oh-b-warn') + '">' + esc(String(it.normalized_state).replace(/_/g, ' ')) + '</span> ';
                } else if (it.backup_status) {
                    badge = '<span class="oh-badge ' + (it.backup_status === 'failed' ? 'oh-b-crit' : 'oh-b-warn') + '">' + esc(it.backup_status) + '</span> ';
                }
                const label = esc(it.ifName || it.sensor_descr || it.mac_address || '');
                const alias = it.ifAlias ? ' <span class="oh-muted">(' + esc(it.ifAlias) + ')</span>' : '';
                const age = it.age_human ? ' <span class="oh-muted">· ' + esc(it.age_human) + '</span>' : '';
                const flaps = it.transitions ? ' <span class="text-warning">' + Number(it.transitions) + ' flaps/hr</span>' : '';
                const msg = it.message ? ' <span class="oh-muted">' + esc(String(it.message).slice(0, 160)) + '</span>' : '';
                return '<tr><td><a href="javascript:void(0)" onclick="window.openOpsHubDeviceActions(' + Number(it.device_id || 0) + ')"><strong>' + esc(it.hostname || '') + '</strong></a></td><td class="oh-muted">' + esc(it.site || '—') + '</td><td>' + badge + label + alias + age + flaps + msg + '</td></tr>';
            }).join('') || '<tr><td colspan="3" class="oh-muted">No items on this page.</td></tr>';
        })
        .catch(() => { tbody.innerHTML = '<tr><td colspan="3" class="text-danger">Failed to load page.</td></tr>'; });
}
</script>
@endif

{{-- SUBTAB 2: DEDUPLICATED EVENT & CHANGE TIMELINE --}}
@if($subTab === 'timeline')
<div class="oh-card">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:14px">
        <div>
            <h4 style="margin:0;font-weight:700">Unified Event &amp; Change Timeline</h4>
            <div class="oh-muted" style="font-size:12px">
                {{ (int) $timeline['raw_count'] }} raw events deduplicated into <strong>{{ (int) $timeline['group_count'] }}</strong> logical group(s) (original events preserved)
            </div>
        </div>
        <form method="GET" action="{{ route('ops_hub.operations.index') }}" style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
            <input type="hidden" name="tab" value="timeline">
            <select name="category" class="form-control input-sm" onchange="this.form.submit()">
                @foreach(['all' => 'All categories', 'Performance' => 'Performance', 'Configuration' => 'Configuration', 'Availability' => 'Availability', 'Monitoring' => 'Monitoring', 'Security' => 'Security', 'System' => 'System'] as $cv => $cl)
                    <option value="{{ $cv }}" {{ $category === $cv ? 'selected' : '' }}>{{ $cl }}</option>
                @endforeach
            </select>
            <select name="hours" class="form-control input-sm" onchange="this.form.submit()">
                @foreach([6 => 'Last 6h', 24 => 'Last 24h', 72 => 'Last 72h', 168 => 'Last 7d'] as $hv => $hl)
                    <option value="{{ $hv }}" {{ $hours === $hv ? 'selected' : '' }}>{{ $hl }}</option>
                @endforeach
            </select>
            <select name="location_id" class="form-control input-sm" style="max-width:170px" onchange="this.form.submit()">
                <option value="0">All sites</option>
                @foreach($sites as $s)
                    <option value="{{ (int) $s['location_id'] }}" {{ $locationFilter === (int) $s['location_id'] ? 'selected' : '' }}>{{ $s['location_name'] }}</option>
                @endforeach
            </select>
            <a href="{{ route('ops_hub.operations.index', ['tab' => 'timeline', 'hours' => $hours, 'category' => $category, 'location_id' => $locationFilter, 'raw' => $rawMode ? 0 : 1]) }}"
               class="btn btn-sm {{ $rawMode ? 'btn-primary' : 'btn-default' }}">
                {{ $rawMode ? 'Grouped view' : 'Raw events' }}
            </a>
        </form>
    </div>

    @if(!$rawMode)
        @forelse($timeline['groups'] as $idx => $g)
            <div class="oh-sub" style="margin-bottom:8px">
                <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;cursor:pointer"
                     onclick="const el=document.getElementById('tl-grp-{{ $idx }}'); el.style.display=el.style.display==='none'?'block':'none';">
                    <div>
                        <strong>{{ $g['title'] }}</strong>
                        <div class="oh-muted" style="font-size:12px">
                            @if(!empty($g['device_id']))
                                <a href="javascript:void(0)" onclick="event.stopPropagation(); window.openOpsHubDeviceActions({{ (int) $g['device_id'] }})">{{ $g['hostname'] }}</a>
                            @else
                                {{ $g['hostname'] }}
                            @endif
                            · {{ $g['site'] }} · {{ $g['category'] }} · Latest {{ $g['latest_time'] }}
                        </div>
                    </div>
                    <span class="oh-badge oh-b-info">{{ (int) $g['count'] }} event{{ $g['count'] === 1 ? '' : 's' }} &#9662;</span>
                </div>
                <div id="tl-grp-{{ $idx }}" style="display:none;margin-top:8px;padding-top:8px;border-top:1px solid var(--oh-border, #2c313a)">
                    @foreach($g['events'] as $ev)
                        <div style="font-size:12px;padding:3px 0;display:flex;gap:10px">
                            <span class="oh-muted" style="white-space:nowrap">{{ $ev['time'] }}</span>
                            <span class="oh-badge oh-b-muted" style="padding:0 6px;font-size:10.5px">{{ $ev['source'] }}</span>
                            <span>{{ $ev['message'] }}</span>
                        </div>
                    @endforeach
                </div>
            </div>
        @empty
            <div class="oh-sub oh-muted" style="text-align:center;padding:24px">No events in the selected window.</div>
        @endforelse
    @else
        <div class="table-responsive">
            <table class="table table-condensed table-hover" style="margin:0;font-size:12.5px">
                <thead><tr class="oh-muted"><th>Time</th><th>Category</th><th>Source</th><th>Device</th><th>Message</th></tr></thead>
                <tbody>
                    @foreach($timeline['raw'] as $ev)
                        <tr>
                            <td class="oh-muted" style="white-space:nowrap">{{ $ev['time'] }}</td>
                            <td><span class="oh-badge oh-b-muted">{{ $ev['category'] }}</span></td>
                            <td>{{ $ev['source'] }}</td>
                            <td><strong>{{ $ev['hostname'] }}</strong></td>
                            <td>{{ $ev['message'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if(!empty($timeline['has_more']) && !empty($timeline['next_before_id']))
        <div style="margin-top:12px;display:flex;justify-content:space-between;align-items:center">
            <span class="oh-muted" style="font-size:12px">Keyset cursor pagination active (indexed <code>event_id &lt; {{ (int) $timeline['next_before_id'] }}</code>)</span>
            <a href="{{ route('ops_hub.operations.index', ['tab' => 'timeline', 'hours' => $hours, 'category' => $category, 'location_id' => $locationFilter, 'raw' => $rawMode ? 1 : 0, 'before_id' => (int) $timeline['next_before_id']]) }}"
               class="btn btn-sm btn-default">
                Load Older Events &rarr;
            </a>
        </div>
    @endif
</div>
@endif

{{-- SUBTAB 3: MONITORING INFRASTRUCTURE (Full-Width Clean Layout) --}}
@if($subTab === 'infra')
<div class="oh-card">
    <h4 style="margin:0 0 14px;font-weight:700"><i class="fa fa-server" style="color:#10b981"></i> Monitoring Infrastructure Health</h4>

    @if(!empty($infra['stale_warning']))
        <div class="alert alert-warning" style="padding:8px 12px;font-size:12.5px;margin-bottom:14px">
            <strong>Stale monitoring alert:</strong> {{ (int) $infra['overdue_devices'] }} active device(s) have not polled within 20 minutes.
        </div>
    @endif

    <div class="oh-kpi-grid" style="grid-template-columns:repeat(auto-fit, minmax(200px, 1fr))">
        <div class="oh-sub">
            <div class="oh-muted" style="font-size:12px">MySQL Latency</div>
            <div class="oh-kpi-val" style="font-size:24px">{{ $infra['mysql_latency_ms'] !== null ? number_format((float) $infra['mysql_latency_ms'], 2).' ms' : 'N/A' }}</div>
            <div class="oh-muted" style="font-size:11.5px">Live SELECT 1 probe</div>
        </div>
        <div class="oh-sub">
            <div class="oh-muted" style="font-size:12px">Overdue Devices</div>
            <div class="oh-kpi-val" style="font-size:24px;color:{{ $infra['overdue_devices'] > 0 ? '#f59e0b' : '#10b981' }}">{{ (int) $infra['overdue_devices'] }}</div>
            <div class="oh-muted" style="font-size:11.5px">&gt;20 min since last poll</div>
        </div>
        <div class="oh-sub">
            <div class="oh-muted" style="font-size:12px">Queue &amp; Failed Jobs</div>
            <div class="oh-kpi-val" style="font-size:22px">
                @if($infra['pending_jobs'] !== null)
                    {{ (int) $infra['pending_jobs'] }} / {{ (int) ($infra['failed_jobs'] ?? 0) }}
                @else
                    N/A
                @endif
            </div>
            <div class="oh-muted" style="font-size:11.5px">Driver: <code>{{ $infra['queue_driver'] }}</code>@if($infra['failed_jobs'] !== null) · {{ (int) $infra['failed_jobs'] }} failed @endif</div>
        </div>
        <div class="oh-sub">
            <div class="oh-muted" style="font-size:12px">Disk Free &amp; Cache</div>
            <div class="oh-kpi-val" style="font-size:24px">{{ $infra['disk_free_gb'] !== null ? $infra['disk_free_gb'].' GB' : 'N/A' }}</div>
            <div class="oh-muted" style="font-size:11.5px">Cache: {{ $infra['cache_status'] }}</div>
        </div>
    </div>

    <div class="row">
        <div class="col-md-7">
            <h5 style="font-weight:700;margin-bottom:8px">Distributed Pollers ({{ count($infra['pollers']) }})</h5>
            @if(empty($infra['pollers']))
                <div class="oh-sub oh-muted">No poller heartbeats found in <code>pollers</code> table.</div>
            @else
                <table class="table table-condensed" style="margin:0">
                    <thead><tr class="oh-muted"><th>Poller</th><th>Devices</th><th>Runtime</th><th>Last Poll</th><th>Status</th></tr></thead>
                    <tbody>
                        @foreach($infra['pollers'] as $pl)
                            <tr>
                                <td><strong>{{ $pl['name'] }}</strong></td>
                                <td>{{ (int) $pl['devices'] }}</td>
                                <td>{{ $pl['time_taken'] }}s</td>
                                <td class="oh-muted">{{ $pl['last_polled'] }}</td>
                                <td><span class="oh-badge {{ $pl['status'] === 'operational' ? 'oh-b-ok' : 'oh-b-warn' }}">{{ ucfirst($pl['status']) }}</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </div>
        <div class="col-md-5">
            @php
                $sched = $infra['scheduler_health'] ?? ['status' => 'disabled', 'jobs' => []];
                $schedBadge = match($sched['status'] ?? 'disabled') {
                    'healthy' => ['oh-b-ok', 'Healthy'],
                    'degraded' => ['oh-b-warn', 'Delayed'],
                    'missed' => ['oh-b-crit', 'Missed Runs'],
                    default => ['oh-b-muted', 'Disabled'],
                };
            @endphp
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px">
                <h5 style="font-weight:700;margin:0">Ops Hub Scheduler Monitor</h5>
                <span class="oh-badge {{ $schedBadge[0] }}">{{ $schedBadge[1] }}</span>
            </div>
            @foreach($sched['jobs'] ?? [] as $sj)
                @php
                    $jBadge = match($sj['health'] ?? 'disabled') {
                        'ok' => 'oh-b-ok',
                        'delayed' => 'oh-b-warn',
                        'missed', 'error' => 'oh-b-crit',
                        default => 'oh-b-muted',
                    };
                @endphp
                <div class="oh-sub" style="margin-bottom:6px;display:flex;justify-content:space-between;align-items:center;gap:8px">
                    <div>
                        <code>{{ $sj['job'] }}</code> <span class="oh-muted" style="font-size:11px">(every {{ $sj['expected_interval_human'] }})</span>
                        <div class="oh-muted" style="font-size:11px">{{ $sj['message'] ?: ($sj['last_run_at'] ? 'Last run '.$sj['last_run_at'] : 'No heartbeat recorded yet') }}</div>
                    </div>
                    <span class="oh-badge {{ $jBadge }}">{{ strtoupper((string) $sj['health']) }}</span>
                </div>
            @endforeach
        </div>
    </div>

    {{-- Production Performance Targets & Measured Query Durations (Section 8) --}}
    @if(!empty($infra['performance_slos']))
        <div style="margin-top:16px;padding-top:14px;border-top:1px solid var(--oh-border, #2c313a)">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;flex-wrap:wrap;gap:6px">
                <h5 style="font-weight:700;margin:0"><i class="fa fa-tachometer" style="color:#38bdf8"></i> Query &amp; Refresh Duration Telemetry (24h vs SLO Targets)</h5>
                <span class="oh-muted" style="font-size:11.5px">Measured p50 / p95 durations across frontend &amp; background operations</span>
            </div>
            <div class="table-responsive">
                <table class="table table-condensed" style="margin:0;font-size:12.5px">
                    <thead><tr class="oh-muted"><th>Operation</th><th>Scope</th><th>Target</th><th>Last</th><th>p50</th><th>p95</th><th>Samples</th><th>SLO Status</th></tr></thead>
                    <tbody>
                        @foreach($infra['performance_slos'] as $pslo)
                            @php
                                $sCls = match($pslo['status'] ?? 'no_data') {
                                    'ok' => 'oh-b-ok',
                                    'degraded' => 'oh-b-warn',
                                    'breached' => 'oh-b-crit',
                                    default => 'oh-b-muted',
                                };
                            @endphp
                            <tr>
                                <td><strong>{{ $pslo['label'] }}</strong></td>
                                <td class="oh-muted">{{ ucfirst((string) $pslo['mode']) }}</td>
                                <td>&le; {{ number_format((int) $pslo['target_ms']) }} ms</td>
                                <td>{{ $pslo['last_ms'] !== null ? number_format((int) $pslo['last_ms']).' ms' : '—' }}</td>
                                <td>{{ $pslo['p50_ms'] !== null ? number_format((int) $pslo['p50_ms']).' ms' : '—' }}</td>
                                <td><strong>{{ $pslo['p95_ms'] !== null ? number_format((int) $pslo['p95_ms']).' ms' : '—' }}</strong></td>
                                <td class="oh-muted">{{ (int) $pslo['sample_count'] }}</td>
                                <td><span class="oh-badge {{ $sCls }}">{{ $pslo['status'] === 'no_data' ? 'No samples' : strtoupper((string) $pslo['status']) }}</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</div>
@endif

{{-- SUBTAB 4: UNIFIED ENDPOINT FINDER --}}
@if($subTab === 'endpoint')
<div class="oh-card" style="max-width:960px">
    <h4 style="margin:0 0 4px;font-weight:700"><i class="fa fa-crosshairs" style="color:#60a5fa"></i> Unified Endpoint Finder</h4>
    <div class="oh-muted" style="font-size:12.5px;margin-bottom:14px">Locate any IPv4, IPv6, MAC address, or 802.1X username across ARP, IPv6 ND, switch FDB, VLANs, and NAC — scoped by Site, VLAN, or VRF to handle overlapping industrial IPs.</div>

    <form method="GET" action="{{ route('ops_hub.operations.index') }}" style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:16px">
        <input type="hidden" name="tab" value="endpoint">
        <input type="text" name="q" value="{{ $endpointQuery }}" class="form-control" style="flex:1;min-width:240px" placeholder="IPv4, IPv6, MAC, or 802.1X username…" required>
        <select name="ep_site" class="form-control" style="width:180px">
            <option value="0">All sites</option>
            @foreach($sites as $s)
                <option value="{{ (int) $s['location_id'] }}" {{ (int) ($epSite ?? 0) === (int) $s['location_id'] ? 'selected' : '' }}>{{ $s['location_name'] }}</option>
            @endforeach
        </select>
        <input type="number" name="ep_vlan" value="{{ $epVlan ?? '' }}" class="form-control" style="width:105px" placeholder="VLAN ID">
        <input type="text" name="ep_vrf" value="{{ $epVrf ?? '' }}" class="form-control" style="width:130px" placeholder="VRF context">
        <button type="submit" class="btn btn-primary"><i class="fa fa-search"></i> Locate</button>
    </form>

    @if($endpointResult !== null)
        @if(empty($endpointResult['results']))
            <div class="oh-sub oh-muted">No matching ARP / IPv6 ND / FDB / NAC records found for <code>{{ $endpointQuery }}</code> across your authorized devices and filters.</div>
        @else
            @foreach($endpointResult['results'] as $ep)
                @php $conf = (int) ($ep['confidence'] ?? 0); @endphp
                <div class="oh-sub" style="margin-bottom:12px">
                    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:10px">
                        <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap">
                            <span class="oh-badge {{ $ep['is_edge_port'] ? 'oh-b-ok' : 'oh-b-muted' }}">{{ $ep['is_edge_port'] ? 'Edge Access Port' : 'Inter-Switch Trunk' }}</span>
                            <span class="oh-badge {{ $conf >= 75 ? 'oh-b-ok' : ($conf >= 50 ? 'oh-b-warn' : 'oh-b-muted') }}">Confidence: {{ $conf }}%</span>
                            @if(!empty($ep['vrf']))<span class="oh-badge oh-b-info">VRF: {{ $ep['vrf'] }}</span>@endif
                            @foreach($ep['sources'] as $src)
                                <span class="oh-badge oh-b-muted">{{ $src }}</span>
                            @endforeach
                        </div>
                        <button type="button" class="btn btn-xs btn-default" onclick="window.openOpsHubDeviceActions({{ (int) $ep['device_id'] }})">
                            <i class="fa fa-bolt"></i> Switch Actions &rsaquo;
                        </button>
                    </div>
                    <table class="table table-condensed" style="margin:0;font-size:13px">
                        <tbody>
                            <tr><td class="oh-muted" style="width:180px">IP address</td><td><strong>{{ $ep['ip'] ?: '—' }}</strong></td></tr>
                            <tr><td class="oh-muted">MAC / Vendor (OUI)</td><td><code>{{ $ep['mac'] }}</code> @if(!empty($ep['vendor'])) <span class="oh-muted">· {{ $ep['vendor'] }}</span> @endif</td></tr>
                            <tr><td class="oh-muted">Site</td><td>@if($ep['location_id'])<a href="{{ route('ops_hub.sites.show', ['locationId' => (int) $ep['location_id']]) }}"><strong>{{ $ep['site'] }}</strong></a>@else{{ $ep['site'] }}@endif</td></tr>
                            <tr><td class="oh-muted">Switch</td><td><a href="/device/{{ (int) $ep['device_id'] }}"><strong>{{ $ep['switch'] }}</strong></a></td></tr>
                            <tr><td class="oh-muted">Interface</td><td><strong>{{ $ep['interface'] }}</strong> @if($ep['if_alias'])<span class="oh-muted">({{ $ep['if_alias'] }})</span>@endif @if(!empty($ep['lldp_neighbor']))<span class="oh-muted"> · LLDP: {{ $ep['lldp_neighbor'] }}</span>@endif</td></tr>
                            <tr><td class="oh-muted">VLAN / VRF</td><td>{{ $ep['vlan'] ?: '—' }} @if(!empty($ep['vrf'])) <span class="oh-muted">· VRF {{ $ep['vrf'] }}</span> @endif</td></tr>
                            <tr><td class="oh-muted">Last observed</td><td><strong>{{ $ep['last_seen_human'] ?? 'unknown' }}</strong> @if(!empty($ep['last_seen'])) <span class="oh-muted">({{ $ep['last_seen'] }})</span> @endif @if(($ep['observed_ports_count'] ?? 0) > 1) · <span class="text-warning">seen on {{ (int) $ep['observed_ports_count'] }} ports</span> @endif</td></tr>
                            <tr><td class="oh-muted">NAC status</td><td>{{ $ep['nac_status'] ? $ep['nac_status'].($ep['nac_user'] ? ' ('.$ep['nac_user'].')' : '') : 'N/A' }}</td></tr>
                            <tr><td class="oh-muted">Port status</td><td><span class="oh-badge {{ $ep['port_status'] === 'Up' ? 'oh-b-ok' : 'oh-b-crit' }}">{{ $ep['port_status'] }}</span></td></tr>
                        </tbody>
                    </table>
                </div>
            @endforeach
        @endif
    @endif
</div>
@endif

{{-- SUBTAB 5: LAN PATH EXPLORER (5.1) --}}
@if($subTab === 'path')
<div class="oh-card" style="max-width:960px">
    <h4 style="margin:0 0 4px;font-weight:700"><i class="fa fa-random" style="color:#60a5fa"></i> LAN Path Explorer</h4>
    <div class="oh-muted" style="font-size:12.5px;margin-bottom:14px">
        Reconstruct the Layer 2 forwarding &amp; LLDP/CDP topology path between two endpoints — combining FDB, ARP/ND, LLDP/CDP, VLAN membership, STP state, LACP bundle health, optical RX dBm, and interface error counters.
    </div>

    <form method="GET" action="{{ route('ops_hub.operations.index') }}" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:16px">
        <input type="hidden" name="tab" value="path">
        <input type="text" id="ohPathSrc" name="src" value="{{ $pathSrc ?? '' }}" class="form-control" style="flex:1;min-width:190px" placeholder="Source (IP, MAC, user, or host)" required>
        <button type="button" class="btn btn-default" title="Swap Source and Destination" onclick="const s=document.getElementById('ohPathSrc'),d=document.getElementById('ohPathDst'),t=s.value;s.value=d.value;d.value=t;">&#8644;</button>
        <input type="text" id="ohPathDst" name="dst" value="{{ $pathDst ?? '' }}" class="form-control" style="flex:1;min-width:190px" placeholder="Destination (IP, MAC, user, or host)" required>
        <select name="path_site" class="form-control" style="width:165px">
            <option value="0">All sites</option>
            @foreach($sites as $s)
                <option value="{{ (int) $s['location_id'] }}" {{ (int) ($pathSite ?? 0) === (int) $s['location_id'] ? 'selected' : '' }}>{{ $s['location_name'] }}</option>
            @endforeach
        </select>
        <input type="text" name="path_vrf" value="{{ $pathVrf ?? '' }}" class="form-control" style="width:110px" placeholder="VRF">
        <button type="submit" class="btn btn-primary"><i class="fa fa-search"></i> Trace Path</button>
    </form>

    @if($pathResult !== null)
        @if(!empty($pathResult['needs_disambiguation']))
            <div class="oh-sub" style="padding:14px;border-left:3px solid #f59e0b">
                <div style="font-weight:700;margin-bottom:6px"><i class="fa fa-sitemap" style="color:#f59e0b"></i> Endpoint Disambiguation Required</div>
                <div class="oh-muted" style="font-size:12.5px;margin-bottom:10px">{{ $pathResult['error'] ?? 'Multiple candidate endpoints match across sites or VRFs. Select the exact source and destination to trace.' }}</div>
                <form method="GET" action="{{ route('ops_hub.operations.index') }}" style="display:flex;gap:12px;flex-wrap:wrap;align-items:flex-end">
                    <input type="hidden" name="tab" value="path">
                    <input type="hidden" name="path_src" value="{{ $pathSrc ?? '' }}">
                    <input type="hidden" name="path_dst" value="{{ $pathDst ?? '' }}">
                    <input type="hidden" name="path_site" value="{{ $pathSite ?? '' }}">
                    <input type="hidden" name="path_vrf" value="{{ $pathVrf ?? '' }}">
                    @if(!empty($pathResult['source_candidates']))
                        <div style="min-width:260px;flex:1">
                            <label style="font-size:11.5px;display:block;margin-bottom:4px">Source candidate</label>
                            <select name="src_device_id" class="form-control input-sm">
                                @foreach($pathResult['source_candidates'] as $cand)
                                    <option value="{{ (int) ($cand['device_id'] ?? 0) }}">
                                        {{ $cand['site'] ?? 'Site' }} · {{ $cand['hostname'] ?? 'Switch' }} ({{ $cand['port'] ?? 'port' }}) · VLAN {{ $cand['vlan'] ?? '?' }} · {{ $cand['mac'] ?? '' }}
                                    </option>
                                @endforeach
                            </select>
                        </div>
                    @endif
                    @if(!empty($pathResult['destination_candidates']))
                        <div style="min-width:260px;flex:1">
                            <label style="font-size:11.5px;display:block;margin-bottom:4px">Destination candidate</label>
                            <select name="dst_device_id" class="form-control input-sm">
                                @foreach($pathResult['destination_candidates'] as $cand)
                                    <option value="{{ (int) ($cand['device_id'] ?? 0) }}">
                                        {{ $cand['site'] ?? 'Site' }} · {{ $cand['hostname'] ?? 'Switch' }} ({{ $cand['port'] ?? 'port' }}) · VLAN {{ $cand['vlan'] ?? '?' }} · {{ $cand['mac'] ?? '' }}
                                    </option>
                                @endforeach
                            </select>
                        </div>
                    @endif
                    <button type="submit" class="btn btn-sm btn-primary"><i class="fa fa-check"></i> Trace Selected Endpoints</button>
                </form>
            </div>
        @elseif(empty($pathResult['ok']))
            <div class="alert alert-warning" style="margin:0">{{ $pathResult['error'] ?? 'Could not reconstruct path.' }}</div>
        @else
            @php
                $vType = (string) ($pathResult['verification'] ?? 'inferred_lldp');
                $vBadge = match($vType) {
                    'validated_l2' => 'oh-b-ok',
                    'partially_validated' => 'oh-b-info',
                    'cross_vlan_l3' => 'oh-b-info',
                    'inferred_lldp' => 'oh-b-warn',
                    'blocked_inconsistent' => 'oh-b-crit',
                    default => 'oh-b-crit',
                };
            @endphp
            <div class="oh-sub" style="padding:16px">
                <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:14px;padding-bottom:10px;border-bottom:1px solid var(--oh-border, #2c313a)">
                    <div>
                        <span class="oh-muted" style="font-size:11.5px">Source</span>
                        <strong style="font-size:15px;margin:0 8px 0 4px">{{ $pathResult['source']['label'] ?? $pathSrc }}</strong>
                        <span class="oh-muted">&harr;</span>
                        <span class="oh-muted" style="font-size:11.5px;margin-left:8px">Destination</span>
                        <strong style="font-size:15px;margin-left:4px">{{ $pathResult['destination']['label'] ?? $pathDst }}</strong>
                    </div>
                    <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
                        <span class="oh-badge {{ $vBadge }}">{{ $pathResult['verification_label'] ?? $vType }}</span>
                        @if(!empty($plugins['mtr']['enabled']) && !empty($pathResult['destination']['ip']))
                            <a href="{{ ($plugins['mtr']['url'] ?? '/plugin/mtr').'?target='.urlencode((string) $pathResult['destination']['ip']) }}" class="btn btn-xs btn-default">
                                <i class="fa fa-exchange"></i> Run MTR &rarr;
                            </a>
                        @endif
                    </div>
                </div>

                {{-- Vertical Step-by-Step Hop Chain --}}
                <div style="padding-left:6px">
                    @foreach($pathResult['hops'] ?? [] as $idx => $hop)
                        @php
                            $hSt = (string) ($hop['status'] ?? 'ok');
                            $hBadge = match($hSt) { 'critical' => 'oh-b-crit', 'degraded' => 'oh-b-warn', default => 'oh-b-ok' };
                            $isLast = $idx === count($pathResult['hops']) - 1;
                        @endphp
                        <div style="display:flex;gap:12px">
                            <div style="display:flex;flex-direction:column;align-items:center;width:24px;flex-shrink:0">
                                <div style="width:22px;height:22px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:11px;font-weight:700;background:{{ $hSt === 'critical' ? '#ef4444' : ($hSt === 'degraded' ? '#f59e0b' : '#1e3a5f') }};color:#fff">
                                    {{ (int) $hop['step'] }}
                                </div>
                                @if(!$isLast)
                                    <div style="width:2px;flex:1;min-height:24px;background:var(--oh-border, #334155);margin:3px 0"></div>
                                @endif
                            </div>
                            <div style="flex:1;padding-bottom:{{ $isLast ? '4px' : '14px' }}">
                                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                                    @if(!empty($hop['device_id']))
                                        <a href="javascript:void(0)" onclick="window.openOpsHubDeviceActions({{ (int) $hop['device_id'] }})" style="font-weight:700;font-size:14px">{{ $hop['title'] }}</a>
                                    @else
                                        <strong style="font-size:14px">{{ $hop['title'] }}</strong>
                                    @endif
                                    <span class="oh-badge {{ $hBadge }}">{{ $hop['status_label'] }}</span>
                                    @if(!empty($hop['device_id']) && !empty($hop['port_id']))
                                        <a href="/device/{{ (int) $hop['device_id'] }}/tab=port/port={{ (int) $hop['port_id'] }}" class="oh-muted" style="font-size:11.5px">Port graph &nearr;</a>
                                    @endif
                                </div>
                                @if(!empty($hop['subtitle']))
                                    <div class="oh-muted" style="font-size:12.5px;margin-top:3px">{{ $hop['subtitle'] }}</div>
                                @endif
                            </div>
                        </div>
                    @endforeach
                </div>

                {{-- Potential Bottlenecks & Anomalies --}}
                @if(!empty($pathResult['bottlenecks']))
                    <div style="margin-top:12px;display:flex;flex-direction:column;gap:8px">
                        @foreach($pathResult['bottlenecks'] as $bn)
                            @php
                                $bCol = ($bn['severity'] ?? '') === 'critical' ? '#ef4444' : (($bn['severity'] ?? '') === 'info' ? '#3b82f6' : '#f59e0b');
                                $bBg = ($bn['severity'] ?? '') === 'critical' ? 'rgba(239,68,68,.12)' : (($bn['severity'] ?? '') === 'info' ? 'rgba(59,130,246,.12)' : 'rgba(245,158,11,.12)');
                            @endphp
                            <div style="padding:10px 12px;border-radius:8px;border:1px solid {{ $bCol }};background:{{ $bBg }}">
                                <div style="font-weight:700;color:{{ $bCol }};font-size:13px">{{ $bn['title'] }}</div>
                                <div style="font-size:12.5px;margin-top:2px">{{ $bn['detail'] }}</div>
                            </div>
                        @endforeach
                    </div>
                @else
                    <div class="text-success" style="margin-top:12px;font-size:12.5px">
                        <i class="fa fa-check-circle"></i> No LACP degradation, STP blocks, high utilization, low optical RX, or interface errors detected along this path.
                    </div>
                @endif
            </div>
        @endif
    @endif
</div>
@endif

{{-- SUBTAB 6: REDUNDANCY & RESILIENCE DASHBOARD (5.3) --}}
@if($subTab === 'redundancy')
@php $red = $redundancyData ?? []; $redScore = (int) ($red['resilience_score'] ?? 100); @endphp
<div class="oh-card">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:14px">
        <div>
            <h4 style="margin:0;font-weight:700"><i class="fa fa-shield" style="color:#60a5fa"></i> Network Redundancy &amp; Resilience</h4>
            <div class="oh-muted" style="font-size:12px">
                Answers <em>&ldquo;Can the network survive the next failure?&rdquo;</em> across Core, LACP, Stack, PSU, Firewall HA, STP Root, RADIUS &amp; Access Uplinks.
            </div>
        </div>
        <form method="GET" action="{{ route('ops_hub.operations.index') }}" style="display:flex;gap:6px;align-items:center">
            <input type="hidden" name="tab" value="redundancy">
            <select name="location_id" class="form-control input-sm" onchange="this.form.submit()" style="width:200px">
                <option value="0">All sites</option>
                @foreach($sites as $s)
                    <option value="{{ (int) $s['location_id'] }}" {{ (int) $locationFilter === (int) $s['location_id'] ? 'selected' : '' }}>{{ $s['location_name'] }}</option>
                @endforeach
            </select>
        </form>
    </div>

    <div class="oh-kpi-grid" style="grid-template-columns:repeat(auto-fit, minmax(170px, 1fr));margin-bottom:16px">
        <div class="oh-sub">
            <div class="oh-muted" style="font-size:11.5px">Resilience Readiness</div>
            <strong style="font-size:26px;color:{{ $redScore >= 90 ? '#10b981' : ($redScore >= 70 ? '#f59e0b' : '#ef4444') }}">{{ $redScore }} / 100</strong>
        </div>
        <div class="oh-sub">
            <div class="oh-muted" style="font-size:11.5px">Checks Passing</div>
            <strong style="font-size:26px">{{ (int) ($red['checks_passing'] ?? 0) }} / {{ (int) ($red['checks_evaluated'] ?? 0) }}</strong>
        </div>
        <div class="oh-sub">
            <div class="oh-muted" style="font-size:11.5px">Critical SPOFs</div>
            <strong style="font-size:26px;color:{{ ((int) ($red['critical_findings'] ?? 0)) > 0 ? '#ef4444' : '#10b981' }}">{{ (int) ($red['critical_findings'] ?? 0) }}</strong>
        </div>
        <div class="oh-sub">
            <div class="oh-muted" style="font-size:11.5px">Degraded Redundancy</div>
            <strong style="font-size:26px;color:{{ ((int) ($red['warning_findings'] ?? 0)) > 0 ? '#f59e0b' : '#10b981' }}">{{ (int) ($red['warning_findings'] ?? 0) }}</strong>
        </div>
    </div>

    <div style="display:grid;grid-template-columns:repeat(auto-fill, minmax(220px, 1fr));gap:10px;margin-bottom:16px">
        @foreach($red['checks'] ?? [] as $chk)
            @php
                $st = (string) ($chk['status'] ?? 'no_telemetry');
                $cCol = match($st) {
                    'critical' => '#ef4444',
                    'degraded' => '#f59e0b',
                    'resilient' => '#10b981',
                    default => '#64748b',
                };
                $cBadge = match($st) {
                    'critical' => ['oh-b-crit', 'At Risk'],
                    'degraded' => ['oh-b-warn', 'Degraded'],
                    'resilient' => ['oh-b-ok', 'Resilient'],
                    default => ['oh-b-muted', 'No Telemetry'],
                };
            @endphp
            <div class="oh-sub" style="border-left:3px solid {{ $cCol }};cursor:pointer" onclick="ohFilterRedundancy('{{ $chk['key'] }}')">
                <div style="display:flex;justify-content:space-between;align-items:center">
                    <i class="fa {{ $chk['icon'] }}" style="color:{{ $cCol }}"></i>
                    <span class="oh-badge {{ $cBadge[0] }}">{{ $cBadge[1] }}</span>
                </div>
                <div style="font-size:24px;font-weight:700;margin:6px 0 2px;color:{{ $cCol }}">
                    {{ $st === 'no_telemetry' ? 'N/A' : (int) $chk['total'] }}
                </div>
                <div style="font-size:13px;font-weight:600">{{ $chk['label'] }}</div>
                <div class="oh-muted" style="font-size:11px;margin-top:2px">{{ $chk['description'] }}</div>
            </div>
        @endforeach
    </div>

    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;flex-wrap:wrap;gap:8px">
        <strong style="font-size:13px">Redundancy Risks &amp; Single Points of Failure ({{ (int) ($red['total_findings'] ?? 0) }})</strong>
        <button type="button" class="btn btn-xs btn-default" onclick="ohFilterRedundancy('all')">Show all checks</button>
    </div>

    @if(empty($red['findings']))
        <div class="oh-sub text-success" style="text-align:center;padding:20px">
            <i class="fa fa-check-circle"></i> All evaluated redundancy checks passed across the selected scope.
        </div>
    @else
        <div class="table-responsive">
            <table class="table table-condensed table-hover" id="ohRedTable" style="margin:0;font-size:12.5px">
                <thead><tr class="oh-muted"><th>Check</th><th>Site</th><th>Device</th><th>Finding</th><th>Details &amp; Recommendation</th><th>Severity</th></tr></thead>
                <tbody>
                    @foreach($red['findings'] as $rf)
                        <tr data-check="{{ $rf['check_key'] ?? '' }}">
                            <td><strong>{{ $rf['check_label'] ?? '' }}</strong></td>
                            <td>
                                @if(!empty($rf['location_id']))
                                    <a href="{{ route('ops_hub.sites.show', ['locationId' => (int) $rf['location_id']]) }}">{{ $rf['site'] }}</a>
                                @else
                                    {{ $rf['site'] ?? '—' }}
                                @endif
                            </td>
                            <td>
                                @if(!empty($rf['device_id']))
                                    <a href="javascript:void(0)" onclick="window.openOpsHubDeviceActions({{ (int) $rf['device_id'] }})"><strong>{{ $rf['hostname'] }}</strong></a>
                                @else
                                    <strong>{{ $rf['hostname'] ?? '—' }}</strong>
                                @endif
                            </td>
                            <td><strong>{{ $rf['summary'] ?? '' }}</strong></td>
                            <td class="oh-muted">
                                {{ $rf['detail'] ?? '' }}
                                @if(!empty($rf['recommendation']))<div style="font-size:11px;margin-top:2px"><em>Next step: {{ $rf['recommendation'] }}</em></div>@endif
                            </td>
                            <td><span class="oh-badge {{ ($rf['severity'] ?? '') === 'critical' ? 'oh-b-crit' : 'oh-b-warn' }}">{{ ucfirst((string) ($rf['severity'] ?? 'warning')) }}</span></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
<script>
function ohFilterRedundancy(key) {
    document.querySelectorAll('#ohRedTable tbody tr[data-check]').forEach(tr => {
        tr.style.display = (key === 'all' || tr.dataset.check === key) ? '' : 'none';
    });
}
</script>
@endif

{{-- SUBTAB 7: AUTHORITATIVE CONFIGURATION COMPLIANCE (5.4 — Nautobot Golden Config + Oxidized) --}}
@if($subTab === 'compliance')
@php
    $comp = $complianceData ?? [];
    $csum = $comp['summary'] ?? [];
    $cPct = (float) ($csum['compliance_pct'] ?? 100.0);
    $isAuthGc = ($comp['source'] ?? '') === 'nautobot_golden_config';
@endphp
<div class="oh-card">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:14px">
        <div>
            <h4 style="margin:0;font-weight:700">
                <i class="fa fa-check-square-o" style="color:#10b981"></i> Configuration Compliance
                <span class="oh-badge {{ $isAuthGc ? 'oh-b-ok' : 'oh-b-info' }}" style="margin-left:6px">{{ $comp['source_label'] ?? 'Compliance' }}</span>
            </h4>
            <div class="oh-muted" style="font-size:12px;margin-top:2px">
                Uses <strong>Nautobot Golden Config</strong> as the authoritative policy engine enriched with <strong>Oxidized</strong> backup freshness.
            </div>
        </div>
        <div style="display:flex;gap:8px;align-items:center">
            @if(!empty($comp['nautobot_ui_url']))
                <a href="{{ $comp['nautobot_ui_url'] }}" target="_blank" class="btn btn-xs btn-default">Open Nautobot Golden Config &nearr;</a>
            @endif
            <form method="GET" action="{{ route('ops_hub.operations.index') }}" style="display:flex;gap:6px;margin:0">
                <input type="hidden" name="tab" value="compliance">
                <select name="location_id" class="form-control input-sm" onchange="this.form.submit()" style="width:190px">
                    <option value="0">All sites</option>
                    @foreach($sites as $s)
                        <option value="{{ (int) $s['location_id'] }}" {{ (int) $locationFilter === (int) $s['location_id'] ? 'selected' : '' }}>{{ $s['location_name'] }}</option>
                    @endforeach
                </select>
            </form>
        </div>
    </div>

    @if(!$isAuthGc)
        <div class="oh-sub" style="margin-bottom:14px;border-left:3px solid #3b82f6;font-size:12.5px">
            <strong>Nautobot Golden Config plugin not detected</strong> — showing factual LibreNMS + Oxidized baseline telemetry (SNMPv3, legacy SNMPv1/v2c, firmware consistency, Oxidized backups). Install <code>nautobot-golden-config</code> in Nautobot to automatically surface authoritative NTP, RADIUS, SSH/Telnet, Management VLAN, STP, NAC, Syslog, and switch hardening compliance here.
        </div>
    @endif

    <div class="oh-kpi-grid" style="grid-template-columns:repeat(auto-fit, minmax(170px, 1fr));margin-bottom:16px">
        <div class="oh-sub">
            <div class="oh-muted" style="font-size:11.5px">Policy Compliance</div>
            <strong style="font-size:26px;color:{{ $cPct >= 95 ? '#10b981' : ($cPct >= 80 ? '#f59e0b' : '#ef4444') }}">{{ number_format($cPct, 1) }}%</strong>
        </div>
        <div class="oh-sub">
            <div class="oh-muted" style="font-size:11.5px">Compliant Devices</div>
            <strong style="font-size:26px">{{ (int) ($csum['devices_compliant'] ?? 0) }} / {{ (int) ($csum['devices_evaluated'] ?? 0) }}</strong>
        </div>
        <div class="oh-sub">
            <div class="oh-muted" style="font-size:11.5px">Non-Compliant Devices</div>
            <strong style="font-size:26px;color:{{ ((int) ($csum['devices_non_compliant'] ?? 0)) > 0 ? '#f59e0b' : '#10b981' }}">{{ (int) ($csum['devices_non_compliant'] ?? 0) }}</strong>
        </div>
        <div class="oh-sub">
            <div class="oh-muted" style="font-size:11.5px">Oxidized Backups OK / Changed 24h</div>
            <strong style="font-size:22px">{{ (int) ($csum['oxidized']['ok'] ?? 0) }} <span class="oh-muted" style="font-size:14px">/ {{ (int) ($csum['oxidized']['changed_24h'] ?? 0) }} chg</span></strong>
        </div>
    </div>

    {{-- Policy Breakdown Table --}}
    <h5 style="font-weight:700;margin:0 0 8px">Compliance by Policy</h5>
    <div class="table-responsive" style="margin-bottom:16px">
        <table class="table table-condensed" style="margin:0;font-size:12.5px">
            <thead><tr class="oh-muted"><th>Policy</th><th>Compliant</th><th>Non-Compliant</th><th style="width:220px">Score</th></tr></thead>
            <tbody>
                @forelse($comp['policies'] ?? [] as $pol)
                    @php $pp = (float) ($pol['pct'] ?? 100); $pcol = $pp >= 95 ? '#10b981' : ($pp >= 80 ? '#f59e0b' : '#ef4444'); @endphp
                    <tr>
                        <td><strong>{{ $pol['label'] }}</strong></td>
                        <td class="text-success">{{ (int) $pol['compliant'] }}</td>
                        <td class="{{ ((int) $pol['non_compliant']) > 0 ? 'text-danger' : 'oh-muted' }}">{{ (int) $pol['non_compliant'] }}</td>
                        <td>
                            <div style="display:flex;align-items:center;gap:8px">
                                <div class="oh-bar-track" style="flex:1;margin:0"><div class="oh-bar-fill" style="width:{{ $pp }}%;background:{{ $pcol }}"></div></div>
                                <strong style="width:44px;text-align:right">{{ number_format($pp, 1) }}%</strong>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="oh-muted">No policy checks available for this scope.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{-- Non-Compliant Device Drill-Down --}}
    <h5 style="font-weight:700;margin:0 0 8px">Non-Compliant Devices ({{ (int) ($comp['total_non_compliant_devices'] ?? 0) }})</h5>
    @if(empty($comp['non_compliant_devices']))
        <div class="oh-sub text-success"><i class="fa fa-check-circle"></i> All evaluated devices are compliant.</div>
    @else
        <div class="table-responsive">
            <table class="table table-condensed table-hover" style="margin:0;font-size:12.5px">
                <thead><tr class="oh-muted"><th>Device</th><th>Site</th><th>Failed Policies</th><th>Oxidized Backup</th><th>Action</th></tr></thead>
                <tbody>
                    @foreach($comp['non_compliant_devices'] as $nd)
                        @php $oxSt = (string) ($nd['oxidized']['status'] ?? 'missing'); @endphp
                        <tr>
                            <td>
                                @if(!empty($nd['device_id']))
                                    <a href="javascript:void(0)" onclick="window.openOpsHubDeviceActions({{ (int) $nd['device_id'] }})"><strong>{{ $nd['hostname'] }}</strong></a>
                                @else
                                    <strong>{{ $nd['hostname'] }}</strong>
                                @endif
                                @if(!empty($nd['diff_preview']))
                                    <div class="oh-muted" style="font-size:11px;font-family:monospace">{{ $nd['diff_preview'] }}</div>
                                @endif
                            </td>
                            <td>
                                @if(!empty($nd['location_id']))
                                    <a href="{{ route('ops_hub.sites.show', ['locationId' => (int) $nd['location_id']]) }}">{{ $nd['site'] }}</a>
                                @else
                                    {{ $nd['site'] }}
                                @endif
                            </td>
                            <td>
                                @foreach($nd['failed_policies'] ?? [] as $fp)
                                    <span class="oh-badge oh-b-warn" style="margin:1px">{{ $fp }}</span>
                                @endforeach
                            </td>
                            <td>
                                <span class="oh-badge {{ $oxSt === 'ok' ? 'oh-b-ok' : ($oxSt === 'failed' ? 'oh-b-crit' : 'oh-b-muted') }}">{{ ucfirst($oxSt) }}</span>
                            </td>
                            <td>
                                @if(!empty($nd['ui_url']))
                                    <a href="{{ $nd['ui_url'] }}" target="_blank" class="btn btn-xs btn-default">Inspect &nearr;</a>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if(!empty($timeline['has_more']) && !empty($timeline['next_before_id']))
        <div style="margin-top:12px;display:flex;justify-content:space-between;align-items:center">
            <span class="oh-muted" style="font-size:12px">Keyset cursor pagination active (indexed <code>event_id &lt; {{ (int) $timeline['next_before_id'] }}</code>)</span>
            <a href="{{ route('ops_hub.operations.index', ['tab' => 'timeline', 'hours' => $hours, 'category' => $category, 'location_id' => $locationFilter, 'raw' => $rawMode ? 1 : 0, 'before_id' => (int) $timeline['next_before_id']]) }}"
               class="btn btn-sm btn-default">
                Load Older Events &rarr;
            </a>
        </div>
    @endif
</div>
@endif

{{-- SUBTAB 8: PROACTIVE LAN HEALTH & EARLY-WARNING TRENDS (5.5) --}}
@if($subTab === 'proactive')
@php $pro = $proactiveData ?? []; @endphp
<div class="oh-card">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:14px">
        <div>
            <h4 style="margin:0;font-weight:700"><i class="fa fa-line-chart" style="color:#38bdf8"></i> Proactive LAN Health &amp; Degradation Trends</h4>
            <div class="oh-muted" style="font-size:12px">
                Detects developing issues before failure across 10 LAN telemetry signals ·
                Baseline history: <strong>{{ (int) ($pro['sample_days_collected'] ?? 0) }}</strong> day(s) captured (auto-collected by <code>ops-hub:refresh</code>)
                @php $cov = (array) ($pro['coverage'] ?? []); @endphp
                @if(!empty($cov['eligible_total']))
                    · Coverage: <strong>{{ (int) ($cov['sampled_count'] ?? 0) }} / {{ (int) ($cov['eligible_total'] ?? 0) }}</strong>
                    ({{ number_format((float) ($cov['coverage_pct'] ?? 0), 1) }}% ·
                    <span class="oh-badge {{ ($cov['strategy'] ?? '') === 'complete' ? 'oh-b-ok' : 'oh-b-warn' }}" style="font-size:10.5px">
                        {{ ($cov['strategy'] ?? '') === 'complete' ? 'Complete coverage' : 'Prioritized sampling' }}
                    </span>)
                @endif
            </div>
        </div>
        <form method="GET" action="{{ route('ops_hub.operations.index') }}" style="display:flex;gap:6px;align-items:center">
            <input type="hidden" name="tab" value="proactive">
            <select name="days" class="form-control input-sm" onchange="this.form.submit()" style="width:110px">
                <option value="7" {{ (int) $proactiveDays === 7 ? 'selected' : '' }}>7 days</option>
                <option value="14" {{ (int) $proactiveDays === 14 ? 'selected' : '' }}>14 days</option>
                <option value="30" {{ (int) $proactiveDays === 30 ? 'selected' : '' }}>30 days</option>
            </select>
            <select name="location_id" class="form-control input-sm" onchange="this.form.submit()" style="width:190px">
                <option value="0">All sites</option>
                @foreach($sites as $s)
                    <option value="{{ (int) $s['location_id'] }}" {{ (int) $locationFilter === (int) $s['location_id'] ? 'selected' : '' }}>{{ $s['location_name'] }}</option>
                @endforeach
            </select>
        </form>
    </div>

    {{-- Featured Optical RX Degradation Chart (5.5 Inline SVG) --}}
    @if(!empty($pro['featured_optical']['svg_chart']))
        @php $fo = $pro['featured_optical']; @endphp
        <div class="oh-sub" style="margin-bottom:16px;border-left:3px solid {{ ($fo['severity'] ?? '') === 'critical' ? '#ef4444' : '#3b82f6' }}">
            <div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:8px;margin-bottom:8px">
                <div>
                    <strong style="font-size:13.5px"><i class="fa fa-signal" style="color:#3b82f6"></i> Optical RX Power Degradation — {{ $fo['hostname'] }} ({{ $fo['entity'] }})</strong>
                    <div class="oh-muted" style="font-size:12px">{{ $fo['site'] }} · Current: <strong>{{ $fo['current_label'] }}</strong> · Trend: <strong>{{ $fo['trend_label'] }}</strong></div>
                </div>
                <span class="oh-badge {{ ($fo['severity'] ?? '') === 'critical' ? 'oh-b-crit' : 'oh-b-warn' }}">{{ $fo['recommendation'] }}</span>
            </div>
            <div style="margin:6px 0">{!! $fo['svg_chart'] !!}</div>
            <div style="display:flex;gap:16px;justify-content:center;font-size:11.5px;margin-top:4px" class="oh-muted">
                <span><span style="display:inline-block;width:9px;height:9px;border-radius:50%;background:#3b82f6;margin-right:4px"></span>Optical RX power</span>
                <span><span style="display:inline-block;width:9px;height:9px;border-radius:50%;background:#22c55e;margin-right:4px"></span>Transceiver warning threshold ({{ $fo['threshold_label'] ?? '-22 dBm' }})</span>
            </div>
        </div>
    @endif

    {{-- 10 Proactive Metric Cards --}}
    <div style="display:grid;grid-template-columns:repeat(auto-fill, minmax(195px, 1fr));gap:10px;margin-bottom:16px">
        @foreach($pro['modules'] ?? [] as $mKey => $pm)
            @php
                $hasTel = !empty($pm['has_telemetry']);
                $cnt = (int) ($pm['total'] ?? 0);
                $pCol = !$hasTel ? '#64748b' : ($cnt > 0 ? '#f59e0b' : '#10b981');
            @endphp
            <div class="oh-sub" style="border-left:3px solid {{ $pCol }};cursor:pointer" onclick="ohFilterProactive('{{ $mKey }}')">
                <div style="display:flex;justify-content:space-between;align-items:center">
                    <i class="fa {{ $pm['icon'] ?? 'fa-line-chart' }}" style="color:{{ $pCol }}"></i>
                    <span class="oh-badge {{ !$hasTel ? 'oh-b-muted' : ($cnt > 0 ? 'oh-b-warn' : 'oh-b-ok') }}">{{ !$hasTel ? 'N/A' : ($cnt > 0 ? 'Developing' : 'Stable') }}</span>
                </div>
                <div style="font-size:24px;font-weight:700;margin:6px 0 2px;color:{{ $pCol }}">{{ $hasTel ? $cnt : 'N/A' }}</div>
                <div style="font-size:13px;font-weight:600">{{ $pm['label'] ?? $mKey }}</div>
                <div class="oh-muted" style="font-size:11px;margin-top:2px">{{ $pm['detection'] ?? '' }}</div>
            </div>
        @endforeach
    </div>

    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;flex-wrap:wrap;gap:8px">
        <strong style="font-size:13px">Developing Issues &amp; Early Warnings ({{ (int) ($pro['total_findings'] ?? 0) }})</strong>
        <button type="button" class="btn btn-xs btn-default" onclick="ohFilterProactive('all')">Show all 10 metrics</button>
    </div>

    @if(empty($pro['findings']))
        <div class="oh-sub text-success" style="text-align:center;padding:20px">
            <i class="fa fa-check-circle"></i> No developing LAN degradation trends detected over the last {{ (int) $proactiveDays }} day(s).
        </div>
    @else
        <div class="table-responsive">
            <table class="table table-condensed table-hover" id="ohProTable" style="margin:0;font-size:12.5px">
                <thead><tr class="oh-muted"><th>Metric</th><th>Site</th><th>Device / Entity</th><th>Current</th><th>Trend / Margin</th><th>Recommended Action</th><th>Severity</th></tr></thead>
                <tbody>
                    @foreach($pro['findings'] as $pf)
                        <tr data-metric="{{ $pf['metric_key'] ?? '' }}">
                            <td><strong>{{ $pf['metric_label'] ?? '' }}</strong></td>
                            <td>
                                @if(!empty($pf['location_id']))
                                    <a href="{{ route('ops_hub.sites.show', ['locationId' => (int) $pf['location_id']]) }}">{{ $pf['site'] }}</a>
                                @else
                                    {{ $pf['site'] ?? '—' }}
                                @endif
                            </td>
                            <td>
                                <a href="javascript:void(0)" onclick="window.openOpsHubDeviceActions({{ (int) ($pf['device_id'] ?? 0) }})"><strong>{{ $pf['hostname'] ?? '' }}</strong></a>
                                <div class="oh-muted" style="font-size:11px">{{ $pf['entity'] ?? '' }}</div>
                            </td>
                            <td><strong>{{ $pf['current_label'] ?? '' }}</strong></td>
                            <td class="oh-muted">{{ $pf['trend_label'] ?? '' }}</td>
                            <td class="oh-muted" style="font-size:12px">{{ $pf['recommendation'] ?? '' }}</td>
                            <td><span class="oh-badge {{ ($pf['severity'] ?? '') === 'critical' ? 'oh-b-crit' : 'oh-b-warn' }}">{{ ucfirst((string) ($pf['severity'] ?? 'warning')) }}</span></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
<script>
function ohFilterProactive(key) {
    document.querySelectorAll('#ohProTable tbody tr[data-metric]').forEach(tr => {
        tr.style.display = (key === 'all' || tr.dataset.metric === key) ? '' : 'none';
    });
}
</script>
@endif
@endsection

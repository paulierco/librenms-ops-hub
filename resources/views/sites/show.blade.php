@extends('ops-hub::layouts.hub')

@section('ops_hub_content')
@php
    $st = (string) ($site['status'] ?? 'healthy');
    $badgeClass = $st === 'critical' ? 'oh-b-crit' : ($st === 'degraded' ? 'oh-b-warn' : 'oh-b-ok');
    $topo = $site['topology'] ?? ['wan' => ['label' => 'WAN / Internet', 'status' => 'healthy'], 'cores' => [], 'zones' => []];
    $colorMap = [
        'healthy' => ['fill' => '#143325', 'stroke' => '#22c55e'],
        'degraded' => ['fill' => '#3b2e13', 'stroke' => '#f59e0b'],
        'critical' => ['fill' => '#3f1518', 'stroke' => '#ef4444'],
    ];
@endphp

{{-- Unified Site Overview Card (Hero KPIs + Logical Topology + AI Summary) --}}
<div class="oh-card">
    <div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:10px;margin-bottom:18px">
        <div>
            <h2 style="margin:0;font-weight:700">{{ $site['location_name'] }} — Network overview</h2>
            <div class="oh-muted" style="font-size:13px;margin-top:3px">
                Site operations dashboard · Health score <strong>{{ (int) $site['health_score'] }}/100</strong>
                @if(!empty($site['refreshed_at'])) · Updated {{ $site['refreshed_at'] }} @endif
            </div>
        </div>
        <div style="display:flex;gap:8px;align-items:center">
            <span class="oh-badge {{ $badgeClass }}">{{ ucfirst($st) }}</span>
            <a href="{{ route('ops_hub.sites.show', ['locationId' => $site['location_id'], 'refresh' => 1]) }}" class="btn btn-default btn-xs">
                <i class="fa fa-refresh"></i> Refresh
            </a>
        </div>
    </div>

    {{-- 6 Hero KPIs matching Unified Site Dashboard --}}
    <div class="oh-kpi-grid" style="grid-template-columns:repeat(auto-fit, minmax(180px, 1fr));margin-bottom:20px">
        <div class="oh-sub">
            <div class="oh-muted" style="font-size:12px">Network devices</div>
            <div class="oh-kpi-val">{{ (int) $site['devices_total'] }}</div>
            <div style="font-size:12px">
                <span class="text-success">{{ (int) $site['devices_online'] }} online</span>
                @if($site['devices_down'] > 0) · <span class="text-danger">{{ (int) $site['devices_down'] }} down</span> @endif
            </div>
        </div>
        <div class="oh-sub">
            <div class="oh-muted" style="font-size:12px">Active alerts</div>
            <div class="oh-kpi-val" style="color:{{ $site['alerts_critical'] > 0 ? '#ef4444' : ($site['alerts_active'] > 0 ? '#f59e0b' : '#10b981') }}">{{ (int) $site['alerts_active'] }}</div>
            <div class="oh-muted" style="font-size:12px">{{ (int) $site['alerts_critical'] }} critical</div>
        </div>
        <div class="oh-sub">
            <div class="oh-muted" style="font-size:12px">WAN circuits</div>
            <div class="oh-kpi-val">{{ (int) $site['wan_total'] }}</div>
            <div style="font-size:12px" class="{{ $site['wan_degraded'] > 0 ? 'text-warning' : 'oh-muted' }}">
                {{ $site['wan_degraded'] > 0 ? ((int) $site['wan_degraded'].' degraded') : 'All nominal' }}
            </div>
        </div>
        <div class="oh-sub">
            <div class="oh-muted" style="font-size:12px">Documentation</div>
            <div class="oh-kpi-val">{{ $site['documentation_pct'] !== null ? number_format((float) $site['documentation_pct'], 0).'%' : '—' }}</div>
            <div class="oh-muted" style="font-size:12px">Nautobot SoT</div>
        </div>
        <div class="oh-sub">
            <div class="oh-muted" style="font-size:12px">Compliance</div>
            <div class="oh-kpi-val">{{ $site['compliance_pct'] !== null ? number_format((float) $site['compliance_pct'], 0).'%' : '—' }}</div>
            <div class="oh-muted" style="font-size:12px">Golden Config</div>
        </div>
        <div class="oh-sub">
            <div class="oh-muted" style="font-size:12px">Recent changes</div>
            <div class="oh-kpi-val">{{ (int) $site['recent_changes_24h'] }}</div>
            <div class="oh-muted" style="font-size:12px">Last 24 hours</div>
        </div>
    </div>

    {{-- Logical Role & Area Topology SVG --}}
    @php
        $cores = $topo['cores'] ?? [];
        $zones = $topo['zones'] ?? [];
        $wanC = $colorMap[$topo['wan']['status'] ?? 'healthy'] ?? ['fill' => '#334155', 'stroke' => '#64748b'];
        $svgW = 860;
        $svgH = 310;
    @endphp
    <div class="oh-sub" style="margin-bottom:16px;text-align:center;overflow-x:auto">
        <svg viewBox="0 0 {{ $svgW }} {{ $svgH }}" style="max-width:100%;height:auto;max-height:310px">
            {{-- WAN Tier --}}
            <rect x="330" y="16" width="200" height="46" rx="10" fill="#2c3545" stroke="{{ $wanC['stroke'] }}" stroke-width="2" />
            <text x="430" y="44" text-anchor="middle" fill="#f8fafc" font-size="16" font-weight="600">WAN / Internet</text>

            {{-- Connector WAN -> Cores/Zones --}}
            <line x1="430" y1="62" x2="430" y2="92" stroke="#64748b" stroke-width="2" />

            @if(count($cores) > 0)
                @php
                    $cCount = count($cores);
                    $cWidth = 170;
                    $cGap = 50;
                    $cTotalW = ($cCount * $cWidth) + (($cCount - 1) * $cGap);
                    $cStartX = (int) (($svgW - $cTotalW) / 2);
                    $firstCX = $cStartX + (int) ($cWidth / 2);
                    $lastCX = $cStartX + $cTotalW - (int) ($cWidth / 2);
                @endphp
                @if($cCount > 1)
                    <line x1="{{ $firstCX }}" y1="92" x2="{{ $lastCX }}" y2="92" stroke="#64748b" stroke-width="2" />
                @endif
                @foreach($cores as $i => $core)
                    @php
                        $cx = $cStartX + $i * ($cWidth + $cGap);
                        $midX = $cx + (int) ($cWidth / 2);
                        $cc = $colorMap[$core['status']] ?? $colorMap['healthy'];
                    @endphp
                    <line x1="{{ $midX }}" y1="92" x2="{{ $midX }}" y2="112" stroke="#64748b" stroke-width="2" />
                    <a href="/device/{{ (int) $core['device_id'] }}">
                        <rect x="{{ $cx }}" y="112" width="{{ $cWidth }}" height="52" rx="10" fill="{{ $cc['fill'] }}" stroke="{{ $cc['stroke'] }}" stroke-width="2" />
                        <text x="{{ $midX }}" y="143" text-anchor="middle" fill="#f8fafc" font-size="15" font-weight="600">{{ $core['label'] }}</text>
                    </a>
                    <line x1="{{ $midX }}" y1="164" x2="{{ $midX }}" y2="196" stroke="#64748b" stroke-width="2" />
                @endforeach
                <line x1="{{ $firstCX }}" y1="196" x2="{{ $lastCX }}" y2="196" stroke="#64748b" stroke-width="2" />
            @endif

            {{-- Access / Functional Zone Tier --}}
            @if(count($zones) > 0)
                @php
                    $zCount = count($zones);
                    $zWidth = min(185, (int) floor(($svgW - 60 - ($zCount - 1) * 16) / max(1, $zCount)));
                    $zGap = 16;
                    $zTotalW = ($zCount * $zWidth) + (($zCount - 1) * $zGap);
                    $zStartX = (int) (($svgW - $zTotalW) / 2);
                    $zBusY = count($cores) > 0 ? 196 : 92;
                    $firstZX = $zStartX + (int) ($zWidth / 2);
                    $lastZX = $zStartX + $zTotalW - (int) ($zWidth / 2);
                @endphp
                <line x1="{{ $firstZX }}" y1="{{ $zBusY }}" x2="{{ $lastZX }}" y2="{{ $zBusY }}" stroke="#64748b" stroke-width="2" />
                @foreach($zones as $j => $z)
                    @php
                        $zx = $zStartX + $j * ($zWidth + $zGap);
                        $zMid = $zx + (int) ($zWidth / 2);
                        $zc = $colorMap[$z['status']] ?? $colorMap['healthy'];
                    @endphp
                    <line x1="{{ $zMid }}" y1="{{ $zBusY }}" x2="{{ $zMid }}" y2="224" stroke="#64748b" stroke-width="2" />
                    <rect x="{{ $zx }}" y="224" width="{{ $zWidth }}" height="64" rx="10" fill="{{ $zc['fill'] }}" stroke="{{ $zc['stroke'] }}" stroke-width="2" />
                    <text x="{{ $zMid }}" y="250" text-anchor="middle" fill="#f8fafc" font-size="14" font-weight="600">{{ $z['name'] }}</text>
                    <text x="{{ $zMid }}" y="272" text-anchor="middle" fill="#cbd5e1" font-size="12">{{ $z['count'] }} devices{{ $z['down'] > 0 ? ' ('.$z['down'].' down)' : '' }}</text>
                @endforeach
            @else
                <text x="430" y="240" text-anchor="middle" fill="#94a3b8" font-size="13">No access-layer devices mapped to this location yet.</text>
            @endif
        </svg>
    </div>

    {{-- AI Site Summary Card --}}
    <div class="oh-sub" style="border-left:3px solid #3b82f6">
        <div style="font-size:12px;font-weight:700;margin-bottom:4px"><i class="fa fa-magic"></i> AI site summary</div>
        <div style="font-size:13px">{{ $site['ai_summary'] }}</div>
    </div>

    {{-- Site-Contextual External Tools --}}
    @if(!empty($site['site_tools']))
        <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:14px">
            @foreach($site['site_tools'] as $stTool)
                <a href="{{ $stTool['resolved_url'] }}" target="_blank" rel="noopener noreferrer" class="btn btn-default btn-xs">
                    <i class="fa {{ $stTool['icon'] ?? 'fa-external-link' }}"></i> {{ $stTool['name'] }} &nearr;
                </a>
            @endforeach
        </div>
    @endif
</div>

{{-- Progressive Async 12-Domain Tabs --}}
<div class="oh-card">
    <ul class="nav nav-tabs" id="ohSiteTabs" style="margin-bottom:14px">
        <li class="active"><a href="#tab-devices" data-toggle="tab">Devices ({{ count($site['devices']) }})</a></li>
        <li><a href="#tab-async" data-section="wan">WAN &amp; BGP</a></li>
        <li><a href="#tab-async" data-section="traffic">Traffic Utilization</a></li>
        <li><a href="#tab-async" data-section="compliance">Compliance &amp; Docs</a></li>
        <li><a href="#tab-async" data-section="changes">Recent Changes</a></li>
        <li><a href="#tab-async" data-section="incidents">Active Incidents</a></li>
        <li><a href="#tab-async" data-section="security">Firmware &amp; Security</a></li>
        <li><a href="#tab-async" data-section="contacts">App Experience &amp; Contacts</a></li>
    </ul>

    <div id="ohTabDevices">
        <div class="table-responsive">
            <table class="table table-condensed table-hover" style="margin:0">
                <thead><tr class="oh-muted"><th>Hostname</th><th>Status</th><th>OS / Firmware</th><th>Hardware</th><th>Alerts</th><th>Quick Tabs</th></tr></thead>
                <tbody>
                    @foreach($site['devices'] as $d)
                        <tr>
                            <td><a href="/device/{{ (int) $d['device_id'] }}"><strong>{{ $d['hostname'] }}</strong></a></td>
                            <td><span class="oh-badge {{ $d['status'] ? 'oh-b-ok' : 'oh-b-crit' }}">{{ $d['status'] ? 'Online' : 'Down' }}</span></td>
                            <td>{{ $d['os'] }} {{ $d['version'] }}</td>
                            <td class="oh-muted">{{ $d['hardware'] ?: '—' }}</td>
                            <td>{{ (int) $d['alerts'] }}</td>
                            <td>
                                <a href="/device/{{ (int) $d['device_id'] }}" class="btn btn-xs btn-default">Overview</a>
                                @if(!empty($plugins['akvorado-flow']['enabled']))<a href="/device/{{ (int) $d['device_id'] }}/tab=akvorado" class="btn btn-xs btn-default">Flow</a>@endif
                                @if(!empty($plugins['nautobot']['enabled']))<a href="/device/{{ (int) $d['device_id'] }}/tab=nautobot" class="btn btn-xs btn-default">Nautobot</a>@endif
                                @if(!empty($plugins['mtr']['enabled']))<a href="/device/{{ (int) $d['device_id'] }}/tab=mtr" class="btn btn-xs btn-default">MTR</a>@endif
                                @if(!empty($plugins['webssh']['enabled']))<a href="/device/{{ (int) $d['device_id'] }}/tab=webssh" class="btn btn-xs btn-default">SSH</a>@endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    <div id="ohTabAsync" style="display:none">
        <div id="ohAsyncBody" class="oh-muted" style="padding:14px">Loading...</div>
    </div>
</div>

<script>
(function() {
    const tabs = document.querySelectorAll('#ohSiteTabs a');
    const devPane = document.getElementById('ohTabDevices');
    const asyncPane = document.getElementById('ohTabAsync');
    const asyncBody = document.getElementById('ohAsyncBody');
    const cache = {};
    function esc(s) { const d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }

    tabs.forEach(a => a.addEventListener('click', function(e) {
        e.preventDefault();
        tabs.forEach(t => t.parentElement.classList.remove('active'));
        this.parentElement.classList.add('active');
        const sec = this.dataset.section;
        if (!sec) {
            devPane.style.display = '';
            asyncPane.style.display = 'none';
            return;
        }
        devPane.style.display = 'none';
        asyncPane.style.display = '';
        if (cache[sec]) { asyncBody.innerHTML = cache[sec]; return; }
        asyncBody.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Loading ' + esc(sec) + '...';
        fetch('{{ url('/plugin/ops-hub/sites/'.$site['location_id'].'/section') }}/' + encodeURIComponent(sec), { headers: { 'Accept': 'application/json' } })
            .then(r => r.json())
            .then(data => {
                const html = '<pre style="background:transparent;border:0;color:inherit;font-size:12px;max-height:420px;overflow:auto">' + esc(JSON.stringify(data, null, 2)) + '</pre>';
                cache[sec] = html;
                asyncBody.innerHTML = html;
            })
            .catch(() => { asyncBody.innerHTML = '<div class="text-danger">Failed to load section data.</div>'; });
    }));
})();
</script>
@endsection

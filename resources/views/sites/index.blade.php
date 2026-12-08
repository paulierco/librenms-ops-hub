@extends('ops-hub::layouts.hub')

@section('ops_hub_content')
{{-- Global Site Heatmap (Air-Gap Friendly) --}}
<div class="oh-card">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:14px">
        <div>
            <h4 style="margin:0;font-weight:700">Global site health heatmap</h4>
            <div class="oh-muted" style="font-size:12px">{{ number_format(count($sites)) }} locations · click any tile to open Site 360°</div>
        </div>
        <div style="display:flex;gap:8px;align-items:center">
            <a href="{{ route('ops_hub.sites.index', ['group' => 'prefix']) }}" class="btn btn-xs {{ $groupBy === 'prefix' ? 'btn-primary' : 'btn-default' }}">Group by region/prefix</a>
            <a href="{{ route('ops_hub.sites.index', ['group' => 'status']) }}" class="btn btn-xs {{ $groupBy === 'status' ? 'btn-primary' : 'btn-default' }}">Group by status</a>
            <a href="{{ route('ops_hub.sites.index', ['group' => 'all']) }}" class="btn btn-xs {{ $groupBy === 'all' ? 'btn-primary' : 'btn-default' }}">Flat grid</a>
        </div>
    </div>

    @foreach($heatmapGroups as $gName => $gSites)
        <div style="margin-bottom:12px">
            <div style="font-size:12.5px;margin-bottom:6px">
                <strong>{{ $gName }}</strong> <span class="oh-muted">{{ count($gSites) }} site{{ count($gSites) === 1 ? '' : 's' }}</span>
            </div>
            <div style="display:flex;flex-wrap:wrap;gap:4px">
                @foreach($gSites as $hs)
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
                        $mon = (int) ($hs['devices_monitored'] ?? ((int) ($hs['devices_online'] ?? 0) + (int) ($hs['devices_down'] ?? 0)));
                        $scoreDisp = isset($hs['health_score']) && is_numeric($hs['health_score']) ? ((int) $hs['health_score'].'/100') : 'N/A';
                    @endphp
                    <a href="{{ route('ops_hub.sites.show', ['locationId' => (int) $hs['location_id']]) }}"
                       class="oh-heat-tile"
                       style="background:{{ $bg }}"
                       title="{{ $hs['location_name'] }} · {{ ucfirst($st) }} ({{ $scoreDisp }}) · {{ (int) ($hs['devices_online'] ?? 0) }}/{{ $mon }} online{{ !empty($hs['primary_issue']) ? ' · '.$hs['primary_issue'] : '' }}">
                    </a>
                @endforeach
            </div>
        </div>
    @endforeach

    <div style="display:flex;gap:14px;flex-wrap:wrap;font-size:11.5px;margin-top:8px" class="oh-muted">
        <span><span class="oh-dot oh-dot-ok"></span> Healthy</span>
        <span><span class="oh-dot oh-dot-warn"></span> Degraded</span>
        <span><span class="oh-dot oh-dot-crit"></span> Critical</span>
        <span><span class="oh-dot oh-dot-muted"></span> Unknown / Unmonitored</span>
        <span><span class="oh-dot" style="background:#3b82f6"></span> Maintenance</span>
    </div>
</div>

{{-- 600-Site Searchable Directory --}}
<div class="oh-card">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:12px">
        <h4 style="margin:0;font-weight:700">Site Operations Directory ({{ number_format(count($sites)) }})</h4>
        <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
            <input type="text" id="ohSiteSearch" class="form-control input-sm" placeholder="Search 600+ sites..." style="width:220px">
            <div class="btn-group btn-group-xs" id="ohSiteStatusFilter">
                <button type="button" class="btn btn-primary" data-st="all">All</button>
                <button type="button" class="btn btn-default" data-st="affected">Affected</button>
                <button type="button" class="btn btn-default" data-st="critical">Critical</button>
                <button type="button" class="btn btn-default" data-st="degraded">Degraded</button>
                <button type="button" class="btn btn-default" data-st="healthy">Healthy</button>
            </div>
        </div>
    </div>

    <div class="table-responsive">
        <table class="table table-hover table-condensed" id="ohSiteTable" style="margin:0">
            <thead>
                <tr class="oh-muted">
                    <th>Site / Location</th>
                    <th>Status</th>
                    <th>Health</th>
                    <th>Primary Issue</th>
                    <th>Monitored Devices</th>
                    <th>Disabled / Ignored</th>
                    <th>Active Alerts</th>
                    <th>Since</th>
                </tr>
            </thead>
            <tbody>
                @forelse($sites as $s)
                    @php
                        $st = (string) ($s['status'] ?? 'healthy');
                        $bClass = match($st) {
                            'critical' => 'oh-b-crit',
                            'degraded' => 'oh-b-warn',
                            'unknown' => 'oh-b-muted',
                            'maintenance' => 'oh-b-info',
                            default => 'oh-b-ok',
                        };
                        $mon = (int) ($s['devices_monitored'] ?? ((int) ($s['devices_online'] ?? 0) + (int) ($s['devices_down'] ?? 0)));
                        $dis = (int) ($s['devices_disabled'] ?? 0);
                        $ign = (int) ($s['devices_ignored'] ?? 0);
                    @endphp
                    <tr data-st="{{ $st }}" data-name="{{ strtolower((string) ($s['location_name'] ?? '')) }}">
                        <td><a href="{{ route('ops_hub.sites.show', ['locationId' => (int) $s['location_id']]) }}"><strong>{{ $s['location_name'] }}</strong></a></td>
                        <td><span class="oh-badge {{ $bClass }}">{{ ucfirst($st) }}</span></td>
                        <td><strong>{{ isset($s['health_score']) && is_numeric($s['health_score']) ? ((int) $s['health_score'].'/100') : 'N/A' }}</strong></td>
                        <td class="oh-muted">{{ $s['primary_issue'] ?: '—' }}</td>
                        <td>
                            {{ (int) ($s['devices_online'] ?? 0) }} / {{ $mon }}
                            @if(($s['devices_down'] ?? 0) > 0)<span class="text-danger">({{ (int) $s['devices_down'] }} down)</span>@endif
                        </td>
                        <td class="oh-muted">
                            @if($dis > 0 || $ign > 0){{ $dis }} dis{{ $ign > 0 ? ' · '.$ign.' ign' : '' }}@else—@endif
                        </td>
                        <td>
                            {{ (int) ($s['alerts_active'] ?? 0) }}
                            @if(($s['alerts_critical'] ?? 0) > 0)<span class="text-danger">({{ (int) $s['alerts_critical'] }} crit)</span>@endif
                        </td>
                        <td class="oh-muted">{{ $s['since_human'] ?: '—' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="oh-muted" style="text-align:center;padding:24px">No sites found.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

<script>
(function() {
    const input = document.getElementById('ohSiteSearch');
    const btns = document.querySelectorAll('#ohSiteStatusFilter button');
    let stFilter = 'all';
    function apply() {
        const q = (input ? input.value : '').trim().toLowerCase();
        document.querySelectorAll('#ohSiteTable tbody tr[data-st]').forEach(tr => {
            const st = tr.dataset.st;
            const okSt = stFilter === 'all' || (stFilter === 'affected' ? st !== 'healthy' : st === stFilter);
            const okQ = !q || (tr.dataset.name || '').includes(q);
            tr.style.display = (okSt && okQ) ? '' : 'none';
        });
    }
    input && input.addEventListener('input', apply);
    btns.forEach(b => b.addEventListener('click', function() {
        stFilter = this.dataset.st;
        btns.forEach(x => { x.classList.remove('btn-primary'); x.classList.add('btn-default'); });
        this.classList.remove('btn-default'); this.classList.add('btn-primary');
        apply();
    }));
})();
</script>
@endsection

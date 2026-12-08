@extends('ops-hub::layouts.hub')

@section('ops_hub_content')
<div class="oh-card">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:14px">
        <div>
            <h3 style="margin:0;font-weight:700"><i class="fa fa-building-o"></i> Site Operations Directory ({{ number_format(count($sites)) }})</h3>
            <div class="oh-muted" style="font-size:12px">Sorted worst-first by deterministic site health score</div>
        </div>
        <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
            <input type="text" id="ohSiteSearch" class="form-control input-sm" placeholder="Search 600+ sites..." style="width:220px">
            <div class="btn-group btn-group-sm" id="ohSiteStatusFilter">
                <button type="button" class="btn btn-primary" data-st="all">All</button>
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
                    <th>Health Score</th>
                    <th>Devices</th>
                    <th>Active Alerts</th>
                    <th>WAN</th>
                    <th>Docs / Compliance</th>
                    <th>Changes (24h)</th>
                </tr>
            </thead>
            <tbody>
                @forelse($sites as $s)
                    @php
                        $st = (string) ($s['status'] ?? 'healthy');
                        $bClass = $st === 'critical' ? 'oh-b-crit' : ($st === 'degraded' ? 'oh-b-warn' : 'oh-b-ok');
                    @endphp
                    <tr data-st="{{ $st }}" data-name="{{ strtolower((string) ($s['location_name'] ?? '')) }}">
                        <td>
                            <a href="{{ route('ops_hub.sites.show', ['locationId' => (int) $s['location_id']]) }}">
                                <strong>{{ $s['location_name'] }}</strong>
                            </a>
                        </td>
                        <td><span class="oh-badge {{ $bClass }}">{{ ucfirst($st) }}</span></td>
                        <td><strong>{{ (int) ($s['health_score'] ?? 100) }}</strong>/100</td>
                        <td>
                            {{ (int) ($s['devices_online'] ?? 0) }} / {{ (int) ($s['devices_total'] ?? 0) }}
                            @if(($s['devices_down'] ?? 0) > 0)
                                <span class="text-danger">({{ (int) $s['devices_down'] }} down)</span>
                            @endif
                        </td>
                        <td>
                            {{ (int) ($s['alerts_active'] ?? 0) }}
                            @if(($s['alerts_critical'] ?? 0) > 0)
                                <span class="text-danger">({{ (int) $s['alerts_critical'] }} crit)</span>
                            @endif
                        </td>
                        <td>
                            @if(($s['wan_total'] ?? 0) > 0)
                                {{ (int) $s['wan_total'] }}
                                @if(($s['wan_degraded'] ?? 0) > 0)
                                    <span class="text-warning">({{ (int) $s['wan_degraded'] }} deg)</span>
                                @endif
                            @else
                                <span class="oh-muted">—</span>
                            @endif
                        </td>
                        <td>
                            {{ $s['documentation_pct'] !== null ? number_format((float) $s['documentation_pct'], 0).'%' : '—' }}
                            /
                            {{ $s['compliance_pct'] !== null ? number_format((float) $s['compliance_pct'], 0).'%' : '—' }}
                        </td>
                        <td>{{ (int) ($s['recent_changes_24h'] ?? 0) }}</td>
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
            const okSt = stFilter === 'all' || tr.dataset.st === stFilter;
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

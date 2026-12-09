@extends('ops-hub::layouts.hub')

@section('ops_hub_content')
{{-- 4.2 Collapsible, Adaptive-Density 600-Site Heatmap with Nautobot Metadata Grouping --}}
<div class="oh-card">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:12px">
        <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
            <h4 style="margin:0;font-weight:700">Global network health</h4>
            <span class="oh-muted" style="font-size:12px">{{ number_format(count($sites)) }} locations · Metadata: <strong>{{ !empty($hasNautobotMeta) ? 'Nautobot' : 'Derived' }}</strong></span>
        </div>
        <span class="oh-badge {{ ($totalAffected ?? 0) > 0 ? 'oh-b-warn' : 'oh-b-ok' }}">
            {{ (int) ($totalAffected ?? 0) }} affected
        </span>
    </div>

    @if(count($sites) > 30)
        <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:14px">
            @foreach([
                'region' => 'By region',
                'country' => 'By country',
                'site_type' => 'By site type',
                'business_unit' => 'By business unit',
                'criticality' => 'By criticality',
                'network_zone' => 'IT / OT',
                'status' => 'By status',
                'all' => 'Flat grid',
            ] as $gk => $gl)
                <a href="{{ route('ops_hub.sites.index', ['group' => $gk]) }}"
                   class="btn btn-xs {{ $groupBy === $gk ? 'btn-primary' : 'btn-default' }}">{{ $gl }}</a>
            @endforeach
        </div>
    @endif

    @foreach($heatmapGroups as $gName => $gSites)
        @php
            $gCount = count($gSites);
            $gAffected = count(array_filter($gSites, static fn (array $x): bool => in_array((string) ($x['status'] ?? 'healthy'), ['critical', 'degraded', 'unknown'], true)));
            // Adaptive density: named compact tiles when <= 12 sites in group, dense unnamed 12x12 tiles for 600-site scale!
            $useNamedTiles = $gCount <= 12 && count($sites) <= 60;
        @endphp
        <details open style="margin-bottom:12px">
            <summary style="display:flex;justify-content:space-between;align-items:center;cursor:pointer;list-style:none;padding:4px 0;margin-bottom:6px">
                <span>
                    <strong style="font-size:13.5px">{{ $gName }}</strong>
                    <span class="oh-muted" style="font-size:12px;margin-left:6px">{{ number_format($gCount) }} site{{ $gCount === 1 ? '' : 's' }}</span>
                </span>
                @if($gAffected > 0)
                    <span style="font-size:12px;font-weight:600;color:#f59e0b">{{ $gAffected }} affected</span>
                @else
                    <span class="oh-muted" style="font-size:11.5px">All healthy</span>
                @endif
            </summary>

            @if($useNamedTiles)
                <div style="display:flex;flex-wrap:wrap;gap:6px">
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
                            $scoreDisp = isset($hs['health_score']) && is_numeric($hs['health_score']) ? ((int) $hs['health_score']) : 'N/A';
                        @endphp
                        <a href="{{ route('ops_hub.sites.show', ['locationId' => (int) $hs['location_id']]) }}"
                           class="oh-sub"
                           style="padding:5px 10px;display:inline-flex;align-items:center;gap:6px;text-decoration:none;color:inherit;border-left:3px solid {{ $bg }};font-size:12px"
                           title="{{ $hs['location_name'] }} · {{ ucfirst($st) }} ({{ $scoreDisp }}) · {{ $hs['site_type'] ?? 'Site' }} · {{ $hs['network_zone'] ?? 'IT' }}">
                            <span class="oh-dot" style="background:{{ $bg }}"></span>
                            <strong>{{ $hs['location_name'] }}</strong>
                            <span class="oh-muted" style="font-size:11px">{{ $scoreDisp }}</span>
                        </a>
                    @endforeach
                </div>
            @else
                <div style="display:flex;flex-wrap:wrap;gap:3px">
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
                           style="width:12px;height:12px;border-radius:2px;display:inline-block;background:{{ $bg }}"
                           title="{{ $hs['location_name'] }} · {{ ucfirst($st) }} ({{ $scoreDisp }}) · {{ (int) ($hs['devices_online'] ?? 0) }}/{{ $mon }} online · {{ $hs['site_type'] ?? 'Site' }} ({{ $hs['network_zone'] ?? 'IT' }}){{ !empty($hs['primary_issue']) ? ' · '.$hs['primary_issue'] : '' }}">
                        </a>
                    @endforeach
                </div>
            @endif
        </details>
    @endforeach

    <div style="display:flex;gap:14px;flex-wrap:wrap;font-size:11.5px;margin-top:8px;padding-top:8px;border-top:1px solid var(--oh-border, #2c313a)" class="oh-muted">
        <span><span class="oh-dot oh-dot-ok"></span> Healthy</span>
        <span><span class="oh-dot oh-dot-warn"></span> Degraded</span>
        <span><span class="oh-dot oh-dot-crit"></span> Critical</span>
        <span><span class="oh-dot oh-dot-muted"></span> Unknown / Unmonitored</span>
        <span><span class="oh-dot" style="background:#3b82f6"></span> Maintenance</span>
    </div>
</div>

{{-- 600-Site Searchable Directory with Metadata Columns --}}
<div class="oh-card">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:12px">
        <h4 style="margin:0;font-weight:700">Sites ({{ number_format(count($sites)) }})</h4>
        <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
            <input type="text" id="ohSiteSearch" class="form-control input-sm" placeholder="Search sites..." style="width:210px">
            <div class="btn-group btn-group-xs" id="ohSiteStatusFilter">
                <button type="button" class="btn btn-primary" data-st="all">All</button>
                <button type="button" class="btn btn-default" data-st="affected">Needs Attention</button>
                <button type="button" class="btn btn-default" data-st="healthy">Healthy</button>
            </div>
        </div>
    </div>

    <div class="table-responsive">
        <table class="table table-hover table-condensed" id="ohSiteTable" style="margin:0">
            <thead>
                <tr class="oh-muted">
                    <th>Site / Location</th>
                    <th>Region / Type</th>
                    <th>Status</th>
                    <th>Health</th>
                    <th>Primary Issue</th>
                    <th>Monitored Devices</th>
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
                        $metaStr = strtolower(trim(($s['location_name'] ?? '').' '.($s['region'] ?? '').' '.($s['country'] ?? '').' '.($s['site_type'] ?? '').' '.($s['network_zone'] ?? '')));
                    @endphp
                    <tr data-st="{{ $st }}" data-name="{{ $metaStr }}">
                        <td><a href="{{ route('ops_hub.sites.show', ['locationId' => (int) $s['location_id']]) }}"><strong>{{ $s['location_name'] }}</strong></a></td>
                        <td class="oh-muted" style="font-size:12px">
                            {{ $s['region'] ?? '—' }}
                            @if(!empty($s['site_type']) && $s['site_type'] !== 'Site') · {{ $s['site_type'] }} @endif
                            <span class="oh-badge oh-b-muted" style="font-size:10px;padding:1px 6px">{{ $s['network_zone'] ?? 'IT' }}</span>
                        </td>
                        <td><span class="oh-badge {{ $bClass }}">{{ ucfirst($st) }}</span></td>
                        <td><strong>{{ isset($s['health_score']) && is_numeric($s['health_score']) ? ((int) $s['health_score'].'/100') : 'N/A' }}</strong></td>
                        <td class="oh-muted">{{ $s['primary_issue'] ?: '—' }}</td>
                        <td>
                            {{ (int) ($s['devices_online'] ?? 0) }} / {{ $mon }}
                            @if(($s['devices_down'] ?? 0) > 0)<span class="text-danger">({{ (int) $s['devices_down'] }} down)</span>@endif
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

    <div id="ohSitePager" style="display:none;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-top:12px;padding-top:10px;border-top:1px solid var(--oh-border)">
        <span id="ohSitePagerInfo" class="oh-muted" style="font-size:12px"></span>
        <div style="display:flex;gap:6px;align-items:center">
            <button type="button" id="ohSitePrev" class="btn btn-xs btn-default">&larr; Prev</button>
            <button type="button" id="ohSiteNext" class="btn btn-xs btn-default">Next &rarr;</button>
        </div>
    </div>
</div>

<script>
(function() {
    const input = document.getElementById('ohSiteSearch');
    const btns = document.querySelectorAll('#ohSiteStatusFilter button');
    const pager = document.getElementById('ohSitePager');
    const pagerInfo = document.getElementById('ohSitePagerInfo');
    const prevBtn = document.getElementById('ohSitePrev');
    const nextBtn = document.getElementById('ohSiteNext');
    const pageSize = 25;
    let stFilter = 'all';
    let page = 1;

    function apply(resetPage) {
        if (resetPage) page = 1;
        const q = (input ? input.value : '').trim().toLowerCase();
        const rows = Array.from(document.querySelectorAll('#ohSiteTable tbody tr[data-st]'));
        const matched = [];
        rows.forEach(tr => {
            const st = tr.dataset.st;
            const okSt = stFilter === 'all' || (stFilter === 'affected' ? st !== 'healthy' : st === stFilter);
            const okQ = !q || (tr.dataset.name || '').includes(q);
            if (okSt && okQ) {
                matched.push(tr);
            } else {
                tr.style.display = 'none';
            }
        });

        const total = matched.length;
        const totalPages = Math.max(1, Math.ceil(total / pageSize));
        if (page > totalPages) page = totalPages;
        const start = (page - 1) * pageSize;
        const end = start + pageSize;

        matched.forEach((tr, idx) => {
            tr.style.display = (idx >= start && idx < end) ? '' : 'none';
        });

        if (pager) {
            pager.style.display = total > pageSize ? 'flex' : 'none';
            if (pagerInfo) {
                pagerInfo.textContent = 'Showing ' + (total === 0 ? 0 : start + 1) + '–' + Math.min(end, total) + ' of ' + total + ' sites (Page ' + page + ' of ' + totalPages + ')';
            }
            if (prevBtn) prevBtn.disabled = page <= 1;
            if (nextBtn) nextBtn.disabled = page >= totalPages;
        }
    }

    input && input.addEventListener('input', () => apply(true));
    prevBtn && prevBtn.addEventListener('click', () => { if (page > 1) { page--; apply(false); } });
    nextBtn && nextBtn.addEventListener('click', () => { page++; apply(false); });
    btns.forEach(b => b.addEventListener('click', function() {
        stFilter = this.dataset.st;
        btns.forEach(x => { x.classList.remove('btn-primary'); x.classList.add('btn-default'); });
        this.classList.remove('btn-default'); this.classList.add('btn-primary');
        apply(true);
    }));
    apply(false);
})();
</script>
@endsection

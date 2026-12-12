@extends('ops-hub::layouts.hub')

@section('ops_hub_content')
@include('ops-hub::governance._nav')

@php
    $summary = (array) ($report['summary'] ?? []);
    $catAvgs = (array) ($report['category_averages'] ?? []);
    $sites = (array) ($report['sites'] ?? []);
    $fleetScore = (int) ($summary['fleet_score'] ?? 0);
    $fleetGrade = (string) ($summary['fleet_grade'] ?? 'F');
    $weakest = $summary['weakest_category'] ?? null;
    $scoreColor = static function (?int $sc): string {
        if ($sc === null) { return '#64748b'; }
        if ($sc >= 85) { return '#10b981'; }
        if ($sc >= 70) { return '#f59e0b'; }
        return '#ef4444';
    };
    $scoreBadge = static function (?int $sc): string {
        if ($sc === null) { return 'oh-b-muted'; }
        if ($sc >= 85) { return 'oh-b-ok'; }
        if ($sc >= 70) { return 'oh-b-warn'; }
        return 'oh-b-crit';
    };
@endphp

<div class="oh-card" style="margin-bottom:14px">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:12px">
        <div>
            <h4 style="margin:0;font-weight:700"><i class="fa fa-shield" style="color:#3b82f6"></i> Monthly Site Readiness &amp; Resilience Report</h4>
            <div class="oh-muted" style="font-size:12px;margin-top:2px">
                Reporting period <strong>{{ $selectedMonth }}</strong> · Generated {{ $report['generated_at'] ?? '' }}
            </div>
        </div>
        <form method="GET" action="{{ route('ops_hub.readiness.index') }}" style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
            <select name="month" class="form-control input-sm" style="width:125px" onchange="this.form.submit()">
                @foreach($months as $m)
                    <option value="{{ $m }}" {{ $m === $selectedMonth ? 'selected' : '' }}>{{ $m }}</option>
                @endforeach
            </select>
            @if(!empty($regions))
                <select name="region" class="form-control input-sm" style="width:150px" onchange="this.form.submit()">
                    <option value="">All regions</option>
                    @foreach($regions as $reg)
                        <option value="{{ $reg }}" {{ strcasecmp($reg, $selectedRegion) === 0 ? 'selected' : '' }}>{{ $reg }}</option>
                    @endforeach
                </select>
            @endif
            <a href="{{ route('ops_hub.readiness.index', array_filter(['month' => $selectedMonth, 'region' => $selectedRegion, 'location_id' => $selectedLocationId ?: null, 'format' => 'csv'])) }}" class="btn btn-xs btn-default">
                <i class="fa fa-download"></i> Export CSV
            </a>
            <button type="button" class="btn btn-xs btn-primary" id="ohPrintReadinessBtn">
                <i class="fa fa-file-pdf-o"></i> Print / Save PDF
            </button>
        </form>
    </div>

    {{-- Fleet Readiness KPI Strip --}}
    <div class="oh-kpi-grid" style="grid-template-columns:repeat(auto-fit,minmax(175px,1fr));margin-bottom:12px">
        <div class="oh-sub" style="border-left:4px solid {{ $scoreColor($fleetScore) }}">
            <div class="oh-muted" style="font-size:11.5px">Fleet Readiness Score</div>
            <div style="display:flex;align-items:baseline;gap:8px;margin-top:4px">
                <strong style="font-size:26px;color:{{ $scoreColor($fleetScore) }}">{{ $fleetScore }}</strong>
                <span class="oh-muted">/ 100</span>
                <span class="oh-badge {{ $scoreBadge($fleetScore) }}">Grade {{ $fleetGrade }}</span>
            </div>
        </div>
        <div class="oh-sub" style="border-left:4px solid #10b981">
            <div class="oh-muted" style="font-size:11.5px">Ready Sites (&ge;85)</div>
            <div style="font-size:26px;font-weight:700;color:#10b981;margin-top:4px">{{ (int) ($summary['ready_sites'] ?? 0) }}</div>
            <div class="oh-muted" style="font-size:11px">of {{ (int) ($summary['total_sites'] ?? 0) }} sites</div>
        </div>
        <div class="oh-sub" style="border-left:4px solid #f59e0b">
            <div class="oh-muted" style="font-size:11.5px">Needs Attention (70–84)</div>
            <div style="font-size:26px;font-weight:700;color:#f59e0b;margin-top:4px">{{ (int) ($summary['attention_sites'] ?? 0) }}</div>
            <div class="oh-muted" style="font-size:11px">Targeted remediation</div>
        </div>
        <div class="oh-sub" style="border-left:4px solid #ef4444">
            <div class="oh-muted" style="font-size:11.5px">At Risk (&lt;70)</div>
            <div style="font-size:26px;font-weight:700;color:{{ ((int) ($summary['at_risk_sites'] ?? 0)) > 0 ? '#ef4444' : 'inherit' }};margin-top:4px">{{ (int) ($summary['at_risk_sites'] ?? 0) }}</div>
            <div class="oh-muted" style="font-size:11px">Priority engineering focus</div>
        </div>
        <div class="oh-sub" style="border-left:4px solid #3b82f6">
            <div class="oh-muted" style="font-size:11.5px">Weakest Category</div>
            @if(is_array($weakest))
                <div style="font-size:16px;font-weight:700;margin-top:6px;color:{{ $scoreColor($weakest['score']) }}">{{ $weakest['label'] }} ({{ $weakest['score'] }})</div>
                <div class="oh-muted" style="font-size:11px">Lowest fleet average</div>
            @else
                <div class="oh-muted" style="margin-top:6px">No telemetry yet</div>
            @endif
        </div>
    </div>

    {{-- 8-Category Fleet Scorecard Grid (4x2 symmetry on desktop) --}}
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(290px,1fr));gap:8px">
        @foreach($categories as $cKey => $cMeta)
            @php
                $avg = $catAvgs[$cKey]['score'] ?? null;
                $col = $scoreColor($avg);
            @endphp
            <div class="oh-sub" style="padding:10px 12px">
                <div style="display:flex;justify-content:space-between;align-items:center;font-size:12px">
                    <span><i class="fa {{ $cMeta['icon'] }}" style="color:{{ $col }};width:15px"></i> <strong>{{ $cMeta['label'] }}</strong></span>
                    <strong style="font-size:14px;color:{{ $col }}">{{ $avg !== null ? $avg : 'N/A' }}</strong>
                </div>
                <div class="oh-bar-track" style="margin:6px 0 4px">
                    <div class="oh-bar-fill" style="width:{{ $avg !== null ? $avg : 0 }}%;background:{{ $col }}"></div>
                </div>
                <div class="oh-muted" style="font-size:10.5px">{{ $cMeta['description'] }}</div>
            </div>
        @endforeach
    </div>
</div>

{{-- Per-Site Monthly Readiness Scorecard Table --}}
<div class="oh-card" id="ohReadinessPrintable">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:10px">
        <h4 style="margin:0;font-weight:700">Site-by-Site Monthly Readiness ({{ count($sites) }})</h4>
        <input type="text" id="ohReadinessSearch" class="form-control input-sm" placeholder="Filter by site or region..." style="width:240px">
    </div>

    @if(empty($sites))
        <div class="oh-sub oh-muted">No authorized sites available for this reporting period.</div>
    @else
        <div class="table-responsive">
            <table class="table table-condensed table-hover" id="ohReadinessTable" style="margin:0;font-size:12px">
                <thead>
                    <tr class="oh-muted">
                        <th>Site</th>
                        <th style="text-align:center">Score</th>
                        @foreach($categories as $cKey => $cMeta)
                            <th style="text-align:center" title="{{ $cMeta['label'] }}: {{ $cMeta['description'] }}">{{ $cMeta['short'] }}</th>
                        @endforeach
                        <th>Top Priority</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($sites as $idx => $s)
                        @php
                            $sc = (int) ($s['overall_score'] ?? 0);
                            $cats = (array) ($s['categories'] ?? []);
                            $prios = (array) ($s['priorities'] ?? []);
                        @endphp
                        <tr data-search="{{ strtolower(($s['location_name'] ?? '').' '.($s['region'] ?? '').' '.($s['country'] ?? '')) }}">
                            <td>
                                <a href="{{ route('ops_hub.sites.show', ['locationId' => (int) $s['location_id']]) }}"><strong>{{ $s['location_name'] }}</strong></a>
                                <div class="oh-muted" style="font-size:10.5px">{{ $s['region'] }} · {{ (int) $s['devices_monitored'] }} dev · {{ $s['network_zone'] }}</div>
                            </td>
                            <td style="text-align:center;white-space:nowrap">
                                <span class="oh-badge {{ $scoreBadge($sc) }}">{{ $sc }} ({{ $s['grade'] }})</span>
                            </td>
                            @foreach($categories as $cKey => $cMeta)
                                @php
                                    $cVal = $cats[$cKey]['score'] ?? null;
                                    $cDet = (string) ($cats[$cKey]['detail'] ?? '');
                                @endphp
                                <td style="text-align:center" title="{{ $cMeta['label'] }}: {{ $cDet }}">
                                    <span style="font-weight:700;color:{{ $scoreColor($cVal) }}">{{ $cVal !== null ? $cVal : '—' }}</span>
                                </td>
                            @endforeach
                            <td style="max-width:290px">
                                @if(!empty($prios))
                                    <button type="button" class="btn btn-xs btn-default" data-toggle-detail="ohSiteDetail{{ $idx }}" style="margin-right:4px">Details</button>
                                    <span class="oh-muted" style="font-size:11px">{{ \Illuminate\Support\Str::limit($prios[0], 68) }}</span>
                                @else
                                    <span class="oh-badge oh-b-ok" style="font-size:10px">All categories healthy</span>
                                @endif
                            </td>
                        </tr>
                        <tr id="ohSiteDetail{{ $idx }}" style="display:none;background:var(--oh-sub)">
                            <td colspan="{{ count($categories) + 3 }}" style="padding:10px 14px">
                                <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(270px,1fr));gap:8px;margin-bottom:8px">
                                    @foreach($categories as $cKey => $cMeta)
                                        @php
                                            $cItem = (array) ($cats[$cKey] ?? []);
                                            $cVal = $cItem['score'] ?? null;
                                        @endphp
                                        <div style="font-size:11.5px;padding:6px 8px;border:1px solid var(--oh-border);border-radius:6px;background:var(--oh-card)">
                                            <div style="display:flex;justify-content:space-between">
                                                <strong>{{ $cMeta['label'] }}</strong>
                                                <strong style="color:{{ $scoreColor($cVal) }}">{{ $cVal !== null ? $cVal.'/100' : 'N/A' }}</strong>
                                            </div>
                                            <div class="oh-muted" style="font-size:11px;margin-top:2px">{{ $cItem['detail'] ?? '' }}</div>
                                        </div>
                                    @endforeach
                                </div>
                                @if(!empty($prios))
                                    <div style="font-size:11.5px"><strong>Remediation priorities:</strong> {{ implode(' | ', $prios) }}</div>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>

<script>
(function() {
    document.getElementById('ohReadinessSearch')?.addEventListener('input', function() {
        const q = this.value.trim().toLowerCase();
        document.querySelectorAll('#ohReadinessTable tbody tr[data-search]').forEach(tr => {
            const match = !q || (tr.dataset.search || '').includes(q);
            tr.style.display = match ? '' : 'none';
            const next = tr.nextElementSibling;
            if (next && next.id && next.id.startsWith('ohSiteDetail') && !match) {
                next.style.display = 'none';
            }
        });
    });

    // Event delegation for per-site detail rows
    document.getElementById('ohReadinessTable')?.addEventListener('click', function(e) {
        const btn = e.target.closest('[data-toggle-detail]');
        if (!btn) return;
        const row = document.getElementById(btn.dataset.toggleDetail);
        if (row) row.style.display = row.style.display === 'none' ? '' : 'none';
    });

    document.getElementById('ohPrintReadinessBtn')?.addEventListener('click', function() {
        const printable = document.getElementById('ohReadinessPrintable');
        if (!printable) return;
        const w = window.open('', '_blank', 'width=1180,height=840');
        if (!w) { window.print(); return; }
        const baseHref = window.location.origin + '/';
        w.document.open();
        w.document.write('<!doctype html><html><head><meta charset="utf-8"><base href="' + baseHref + '"><title>Site Readiness Report {{ $selectedMonth }}</title>'
            + '<style>body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;padding:20px;color:#0f172a}table{width:100%;border-collapse:collapse;font-size:11.5px}th,td{border:1px solid #cbd5e1;padding:6px 8px;text-align:left}th{background:#f1f5f9}.btn{display:none}</style>'
            + '</head><body><h2>Monthly Site Readiness &amp; Resilience Report — {{ $selectedMonth }}</h2>'
            + '<p>Fleet Readiness Score: <strong>{{ $fleetScore }}/100 (Grade {{ $fleetGrade }})</strong> · Generated {{ $report['generated_at'] ?? '' }}</p>'
            + printable.innerHTML + '</body></html>');
        w.document.close();
        w.focus();
        setTimeout(() => w.print(), 250);
    });
})();
</script>
@endsection

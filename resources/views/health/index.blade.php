@extends('ops-hub::layouts.hub')

@section('ops_hub_content')
@php
    $hs = $health['summary'] ?? [];
    $degCnt = (int) ($hs['degraded'] ?? 0);
    $downCnt = (int) ($hs['unavailable'] ?? 0);
@endphp

{{-- 4 Polished KPI Cards with Subtle Status Left-Accents --}}
<div class="oh-kpi-grid" style="grid-template-columns:repeat(auto-fit, minmax(180px, 1fr))">
    <div class="oh-kpi-card" style="border-left:4px solid #10b981">
        <div class="oh-muted" style="font-size:12px">Operational</div>
        <div class="oh-kpi-val" style="color:#10b981">{{ (int) ($hs['operational'] ?? 0) }} <span class="oh-muted" style="font-size:15px;font-weight:500">/ {{ (int) ($hs['active_total'] ?? 0) }}</span></div>
        <div class="oh-muted" style="font-size:11.5px">Active integrations</div>
    </div>
    <div class="oh-kpi-card" style="border-left:4px solid {{ $degCnt > 0 ? '#f59e0b' : '#10b981' }}">
        <div class="oh-muted" style="font-size:12px">Degraded</div>
        <div class="oh-kpi-val" style="color:{{ $degCnt > 0 ? '#f59e0b' : '#10b981' }}">{{ $degCnt }}</div>
        <div class="oh-muted" style="font-size:11.5px">High latency or partial</div>
    </div>
    <div class="oh-kpi-card" style="border-left:4px solid {{ $downCnt > 0 ? '#ef4444' : '#10b981' }}">
        <div class="oh-muted" style="font-size:12px">Unavailable</div>
        <div class="oh-kpi-val" style="color:{{ $downCnt > 0 ? '#ef4444' : '#10b981' }}">{{ $downCnt }}</div>
        <div class="oh-muted" style="font-size:11.5px">Connection or auth issue</div>
    </div>
    <div class="oh-kpi-card" style="border-left:4px solid #64748b">
        <div class="oh-muted" style="font-size:12px">Disabled</div>
        <div class="oh-kpi-val oh-muted">{{ (int) (($hs['disabled'] ?? 0) + ($hs['unknown'] ?? 0)) }}</div>
        <div class="oh-muted" style="font-size:11.5px">Not enabled</div>
    </div>
</div>

{{-- Clean 2-Column Integration Health Cards --}}
<div class="oh-card">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:14px">
        <div>
            <h4 style="margin:0;font-weight:700">Integration Health</h4>
            <div class="oh-muted" style="font-size:12px">
                @if(!empty($health['checked_at'])) Last checked {{ $health['checked_at'] }} @else Live status of LibreNMS plugins and external tools @endif
            </div>
        </div>
        <div style="display:flex;gap:8px;align-items:center">
            @if($isAdmin)
                <a href="{{ route('ops_hub.settings') }}#tools" class="btn btn-default btn-xs"><i class="fa fa-cog"></i> Manage Tools</a>
                <button type="button" id="ohProbeNowBtn" class="btn btn-primary btn-xs"><i class="fa fa-refresh"></i> Probe Now</button>
            @endif
        </div>
    </div>

    <div style="display:grid;grid-template-columns:repeat(auto-fill, minmax(320px, 1fr));gap:10px">
        @foreach($health['items'] as $item)
            @php
                $st = (string) ($item['status'] ?? 'unknown');
                $badge = match($st) {
                    'operational', 'connected' => ['oh-b-ok', 'oh-dot-ok', 'Operational'],
                    'degraded' => ['oh-b-warn', 'oh-dot-warn', 'Degraded'],
                    'unavailable', 'down' => ['oh-b-crit', 'oh-dot-crit', 'Unavailable'],
                    'disabled', 'not_installed' => ['oh-b-muted', 'oh-dot-muted', 'Disabled'],
                    default => ['oh-b-muted', 'oh-dot-muted', 'Unknown'],
                };
                $latency = isset($item['latency_ms']) && $item['latency_ms'] !== null ? ((int) $item['latency_ms'].' ms') : null;
            @endphp
            <div class="oh-sub" style="padding:12px 14px;display:flex;justify-content:space-between;align-items:center;gap:12px;{{ $st === 'disabled' ? 'opacity:.62' : '' }}">
                <div style="min-width:0;flex:1">
                    <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap">
                        <span class="oh-dot {{ $badge[1] }}"></span>
                        <strong style="font-size:13.5px">{{ $item['name'] }}</strong>
                        @if(!empty($item['version']))
                            <span class="oh-muted" style="font-size:11px">v{{ ltrim((string) $item['version'], 'v') }}</span>
                        @endif
                    </div>
                    <div class="oh-muted" style="font-size:12px;margin-top:3px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis" title="{{ $item['summary'] }}">
                        {{ $item['summary'] }}
                    </div>
                </div>
                <div style="display:flex;align-items:center;gap:8px;flex-shrink:0">
                    @if($latency !== null)
                        <span class="oh-muted" style="font-size:11.5px">{{ $latency }}</span>
                    @endif
                    <span class="oh-badge {{ $badge[0] }}">{{ $badge[2] }}</span>
                    @if(!empty($item['settings_url']) && $isAdmin)
                        <a href="{{ $item['settings_url'] }}" class="btn btn-xs btn-default" title="Settings"><i class="fa fa-cog"></i></a>
                    @endif
                </div>
            </div>
        @endforeach
    </div>

    {{-- #17 Integration Dependency & Operational Impact Visualization --}}
    @if(!empty($dependencyImpact))
        @php
            $impOps = (string) ($dependencyImpact['ops_hub_status'] ?? 'operational');
            $impBadge = match($impOps) {
                'degraded' => 'oh-b-crit',
                'partially_operational' => 'oh-b-warn',
                default => 'oh-b-ok',
            };
            $impCov = (int) ($dependencyImpact['coverage_pct'] ?? 100);
        @endphp
        <div class="oh-sub" style="margin-top:16px;padding:14px 16px">
            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:12px">
                <div>
                    <strong style="font-size:14px"><i class="fa fa-sitemap" style="color:#60a5fa"></i> Operational Dependency &amp; Evidence Impact</strong>
                    <div class="oh-muted" style="font-size:12px">Shows how degraded or unavailable integrations affect Ops Hub and AI investigation coverage.</div>
                </div>
                <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
                    <span class="oh-badge {{ $impBadge }}">{{ $dependencyImpact['ops_hub_label'] ?? 'Ops Hub operational' }}</span>
                    <span class="oh-badge {{ $impCov < 100 ? 'oh-b-warn' : 'oh-b-ok' }}">Evidence Coverage: {{ $impCov }}%</span>
                </div>
            </div>

            <div style="display:grid;grid-template-columns:minmax(320px, 1.4fr) minmax(260px, 1fr);gap:14px;align-items:start">
                <div style="background:var(--oh-card);border:1px solid var(--oh-border);border-radius:8px;padding:12px;overflow-x:auto">
                    <div class="mermaid" id="ohDependencyMermaid">{{ $dependencyImpact['mermaid'] ?? '' }}</div>
                </div>
                <div style="display:flex;flex-direction:column;gap:10px">
                    <div style="background:var(--oh-card);border:1px solid var(--oh-border);border-radius:8px;padding:11px 13px">
                        <div style="font-size:12px;font-weight:700;color:#10b981;margin-bottom:6px">
                            <i class="fa fa-check-circle"></i> Trustworthy Evidence Dimensions ({{ count($dependencyImpact['trustworthy_dimensions'] ?? []) }})
                        </div>
                        @if(!empty($dependencyImpact['trustworthy_dimensions']))
                            <ul style="margin:0;padding-left:18px;font-size:12px;line-height:1.55">
                                @foreach($dependencyImpact['trustworthy_dimensions'] as $dim)
                                    <li>{{ $dim }}</li>
                                @endforeach
                            </ul>
                        @else
                            <div class="oh-muted" style="font-size:12px">No operational dimensions reported.</div>
                        @endif
                    </div>

                    @if(!empty($dependencyImpact['affected_integrations']))
                        <div style="background:var(--oh-card);border:1px solid rgba(239,68,68,.35);border-radius:8px;padding:11px 13px">
                            <div style="font-size:12px;font-weight:700;color:#f59e0b;margin-bottom:6px">
                                <i class="fa fa-exclamation-triangle"></i> Reduced / Missing Evidence ({{ count($dependencyImpact['affected_integrations']) }})
                            </div>
                            @foreach($dependencyImpact['affected_integrations'] as $aff)
                                <div style="margin-bottom:8px;padding-bottom:8px;border-bottom:1px solid var(--oh-border)">
                                    <div style="font-size:12.5px;font-weight:700">
                                        {{ $aff['name'] }}
                                        <span class="oh-badge {{ ($aff['status'] ?? '') === 'degraded' ? 'oh-b-warn' : 'oh-b-crit' }}" style="margin-left:4px">{{ ucfirst((string) ($aff['status'] ?? 'unavailable')) }}</span>
                                    </div>
                                    <ul style="margin:4px 0 0;padding-left:18px;font-size:11.5px" class="oh-muted">
                                        @foreach($aff['consequences'] ?? [] as $c)
                                            <li>{{ $c }}</li>
                                        @endforeach
                                    </ul>
                                </div>
                            @endforeach
                        </div>
                    @else
                        <div style="background:var(--oh-card);border:1px solid rgba(16,185,129,.3);border-radius:8px;padding:11px 13px;font-size:12px" class="oh-muted">
                            <i class="fa fa-shield" style="color:#10b981"></i> All active integrations are operational. Ops Hub and AI investigations have full evidence coverage.
                        </div>
                    @endif
                </div>
            </div>
        </div>
    @endif

    {{-- Tucked-away Technical Details (Background Jobs) --}}
    <details style="margin-top:14px;padding-top:10px;border-top:1px solid var(--oh-border)">
        <summary class="oh-muted" style="cursor:pointer;font-size:12px;font-weight:600">Background Job Status</summary>
        <div class="oh-muted" style="margin-top:8px;margin-bottom:8px;font-size:11.5px">Storage: <strong>{{ $storageDriver }}</strong></div>
        @if(!empty($health['jobs']))
            <table class="table table-condensed" style="margin:0;font-size:12px">
                <thead><tr class="oh-muted"><th>Job</th><th>Status</th><th>Last Run (UTC)</th><th>Message</th></tr></thead>
                <tbody>
                    @foreach($health['jobs'] as $job)
                        <tr>
                            <td><code>{{ $job['name'] ?? '' }}</code></td>
                            <td><span class="oh-badge {{ ($job['status'] ?? '') === 'ok' ? 'oh-b-ok' : 'oh-b-warn' }}">{{ strtoupper((string) ($job['status'] ?? 'unknown')) }}</span></td>
                            <td class="oh-muted">{{ $job['last_run_at'] ?? '—' }}</td>
                            <td>{{ $job['message'] ?? '' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </details>
</div>

@if($isAdmin)
<script>
document.getElementById('ohProbeNowBtn')?.addEventListener('click', function() {
    const btn = this; btn.disabled = true; btn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Probing...';
    fetch('{{ route('ops_hub.health.probe') }}', { method: 'POST', headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Accept': 'application/json' } })
        .then(() => window.location.reload())
        .catch(() => { btn.disabled = false; btn.innerHTML = '<i class="fa fa-refresh"></i> Probe Now'; });
});
</script>
@endif

@if(!empty($dependencyImpact['mermaid']))
<script>
(function() {
    const el = document.getElementById('ohDependencyMermaid');
    if (!el) return;
    function renderGraph() {
        if (!window.mermaid) return;
        try {
            window.mermaid.initialize({
                startOnLoad: false,
                theme: document.documentElement.classList.contains('dark') ? 'dark' : 'neutral',
                securityLevel: 'antiscript',
                flowchart: { htmlLabels: false, useMaxWidth: true }
            });
            window.mermaid.run({ nodes: [el] });
        } catch (e) {
            // Keep readable Mermaid source text if rendering fails
        }
    }
    if (window.mermaid) {
        renderGraph();
    } else {
        const s = document.createElement('script');
        s.src = 'https://cdn.jsdelivr.net/npm/mermaid@10/dist/mermaid.min.js';
        s.async = true;
        s.onload = renderGraph;
        document.head.appendChild(s);
    }
})();
</script>
@endif
@endsection

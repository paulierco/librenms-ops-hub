@extends('ops-hub::layouts.hub')

@section('ops_hub_content')
@php $hs = $health['summary'] ?? []; @endphp

<div class="oh-kpi-grid" style="grid-template-columns:repeat(auto-fit, minmax(180px, 1fr))">
    <div class="oh-kpi-card">
        <div class="oh-muted" style="font-size:12px">Active Integrations</div>
        <div class="oh-kpi-val" style="color:#10b981">{{ (int) ($hs['operational'] ?? 0) }} / {{ (int) ($hs['active_total'] ?? 0) }}</div>
        <div class="oh-muted" style="font-size:11.5px">Disabled excluded from score</div>
    </div>
    <div class="oh-kpi-card">
        <div class="oh-muted" style="font-size:12px">Degraded</div>
        <div class="oh-kpi-val" style="color:{{ ($hs['degraded'] ?? 0) > 0 ? '#f59e0b' : '#10b981' }}">{{ (int) ($hs['degraded'] ?? 0) }}</div>
        <div class="oh-muted" style="font-size:11.5px">High latency / partial probes</div>
    </div>
    <div class="oh-kpi-card">
        <div class="oh-muted" style="font-size:12px">Unavailable</div>
        <div class="oh-kpi-val" style="color:{{ ($hs['unavailable'] ?? 0) > 0 ? '#ef4444' : '#10b981' }}">{{ (int) ($hs['unavailable'] ?? 0) }}</div>
        <div class="oh-muted" style="font-size:11.5px">Connection or auth failure</div>
    </div>
    <div class="oh-kpi-card">
        <div class="oh-muted" style="font-size:12px">Disabled / Unconfigured</div>
        <div class="oh-kpi-val oh-muted">{{ (int) (($hs['disabled'] ?? 0) + ($hs['unknown'] ?? 0)) }}</div>
        <div class="oh-muted" style="font-size:11.5px">Not penalizing health score</div>
    </div>
</div>

<div class="oh-card">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:14px">
        <div>
            <h4 style="margin:0;font-weight:700">Integration Health 2.0</h4>
            <div class="oh-muted" style="font-size:12px">
                Connectivity, Authentication &amp; Functional verification · Storage: <strong>{{ $storageDriver }}</strong>
                @if(!empty($health['checked_at'])) · Checked {{ $health['checked_at'] }} @endif
            </div>
        </div>
        <div style="display:flex;gap:8px;align-items:center">
            <a href="{{ route('ops_hub.api.health') }}" target="_blank" class="btn btn-default btn-xs"><i class="fa fa-code"></i> JSON</a>
            <a href="{{ route('ops_hub.api.metrics') }}" target="_blank" class="btn btn-default btn-xs"><i class="fa fa-line-chart"></i> Prometheus</a>
            @if($isAdmin)
                <a href="{{ route('ops_hub.settings') }}#tools" class="btn btn-default btn-xs"><i class="fa fa-rocket"></i> Manage Tools</a>
                <button type="button" id="ohProbeNowBtn" class="btn btn-primary btn-xs"><i class="fa fa-refresh"></i> Probe All Now</button>
            @endif
        </div>
    </div>

    <div class="table-responsive">
        <table class="table table-condensed table-hover" style="margin:0">
            <thead>
                <tr class="oh-muted">
                    <th>Integration</th>
                    <th>Connectivity</th>
                    <th>Auth</th>
                    <th>Functional Check</th>
                    <th>Latency</th>
                    <th>Cred Rotation</th>
                    <th>Status</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                @foreach($health['items'] as $item)
                    @php
                        $st = (string) ($item['status'] ?? 'unknown');
                        $badge = match($st) {
                            'operational', 'connected' => ['oh-b-ok', 'Operational'],
                            'degraded' => ['oh-b-warn', 'Degraded'],
                            'unavailable', 'down' => ['oh-b-crit', 'Unavailable'],
                            'disabled', 'not_installed' => ['oh-b-muted', 'Disabled'],
                            default => ['oh-b-muted', 'Unknown'],
                        };
                        $chk = is_array($item['checks'] ?? null) ? $item['checks'] : ['connectivity' => 'na', 'authentication' => 'na', 'functional' => 'na'];
                        $dotFor = static fn (string $v): string => match($v) { 'ok' => 'oh-dot-ok', 'warn', 'auth_required' => 'oh-dot-warn', 'fail' => 'oh-dot-crit', default => 'oh-dot-muted' };
                        $cred = is_array($item['credential_rotation'] ?? null) ? $item['credential_rotation'] : [];
                    @endphp
                    <tr style="{{ $st === 'disabled' ? 'opacity:.6' : '' }}">
                        <td>
                            <strong>{{ $item['name'] }}</strong>
                            @if(!empty($item['version'])) <span class="oh-muted" style="font-size:11px">v{{ ltrim((string) $item['version'], 'v') }}</span> @endif
                            <div class="oh-muted" style="font-size:11.5px">{{ $item['summary'] }}</div>
                        </td>
                        <td><span class="oh-dot {{ $dotFor((string) ($chk['connectivity'] ?? 'na')) }}"></span> <span class="oh-muted" style="font-size:12px">{{ strtoupper((string) ($chk['connectivity'] ?? '—')) }}</span></td>
                        <td><span class="oh-dot {{ $dotFor((string) ($chk['authentication'] ?? 'na')) }}"></span> <span class="oh-muted" style="font-size:12px">{{ strtoupper((string) ($chk['authentication'] ?? '—')) }}</span></td>
                        <td>
                            <span class="oh-dot {{ $dotFor((string) ($chk['functional'] ?? 'na')) }}"></span>
                            <span class="oh-muted" style="font-size:12px">{{ $item['functional_label'] ?? strtoupper((string) ($chk['functional'] ?? '—')) }}</span>
                        </td>
                        <td class="oh-muted">{{ isset($item['latency_ms']) && $item['latency_ms'] !== null ? ((int) $item['latency_ms'].' ms') : '—' }}</td>
                        <td>
                            @if(($cred['status'] ?? '') === 'overdue')
                                <span class="oh-badge oh-b-crit">Overdue</span>
                            @elseif(($cred['status'] ?? '') === 'warning')
                                <span class="oh-badge oh-b-warn">{{ (int) $cred['days_remaining'] }}d left</span>
                            @elseif(($cred['status'] ?? '') === 'ok')
                                <span class="oh-muted" style="font-size:11.5px">{{ (int) $cred['days_remaining'] }}d left</span>
                            @else
                                <span class="oh-muted">—</span>
                            @endif
                        </td>
                        <td><span class="oh-badge {{ $badge[0] }}">{{ $badge[1] }}</span></td>
                        <td style="text-align:right">
                            @if(!empty($item['settings_url']) && $isAdmin)
                                <a href="{{ $item['settings_url'] }}" class="btn btn-xs btn-default">Settings</a>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>

{{-- Scheduled-Job Heartbeats --}}
<div class="oh-card">
    <h4 style="margin:0 0 10px;font-weight:700"><i class="fa fa-calendar-check-o"></i> Scheduled-Job Heartbeats</h4>
    @if(empty($health['jobs']))
        <div class="oh-sub oh-muted">No scheduled heartbeats yet. Run <code>php artisan ops-hub:refresh</code>.</div>
    @else
        <table class="table table-condensed" style="margin:0;font-size:12.5px">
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
</div>

@if($isAdmin)
<script>
document.getElementById('ohProbeNowBtn')?.addEventListener('click', function() {
    const btn = this; btn.disabled = true; btn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Probing...';
    fetch('{{ route('ops_hub.health.probe') }}', { method: 'POST', headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Accept': 'application/json' } })
        .then(() => window.location.reload()).catch(() => { btn.disabled = false; });
});
</script>
@endif
@endsection

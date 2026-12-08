@extends('ops-hub::layouts.hub')

@section('ops_hub_content')
<div class="oh-card">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:16px">
        <div>
            <h2 style="margin:0;font-weight:700">Integration health</h2>
            <div class="oh-muted" style="font-size:13px">
                Centralized administration interface for your plugin ecosystem, sidecars &amp; external tools
                · Storage: <strong>{{ $storageDriver }}</strong>
                @if(!empty($health['checked_at'])) · Last checked: {{ $health['checked_at'] }} @endif
            </div>
        </div>
        <div style="display:flex;gap:8px;align-items:center">
            <a href="{{ route('ops_hub.api.health') }}" target="_blank" class="btn btn-default btn-xs"><i class="fa fa-code"></i> JSON API</a>
            <a href="{{ route('ops_hub.api.metrics') }}" target="_blank" class="btn btn-default btn-xs"><i class="fa fa-line-chart"></i> Prometheus</a>
            @if($isAdmin)
                <button type="button" id="ohProbeNowBtn" class="btn btn-primary btn-xs"><i class="fa fa-refresh"></i> Probe All Now</button>
            @endif
        </div>
    </div>

    <div style="display:flex;flex-direction:column;gap:10px">
        @foreach($health['items'] as $item)
            @php
                $st = (string) ($item['status'] ?? 'unconfigured');
                $badge = match($st) {
                    'connected' => ['oh-b-ok', 'fa-check-circle text-success', 'Connected'],
                    'degraded' => ['oh-b-warn', 'fa-exclamation-triangle text-warning', 'Degraded'],
                    'down' => ['oh-b-crit', 'fa-times-circle text-danger', 'Down'],
                    'not_installed' => ['oh-b-muted', 'fa-minus-circle oh-muted', 'Not installed'],
                    default => ['oh-b-muted', 'fa-circle-o oh-muted', 'Unconfigured'],
                };
                $cred = is_array($item['credential_rotation'] ?? null) ? $item['credential_rotation'] : [];
            @endphp
            <div class="oh-sub" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px">
                <div style="display:flex;align-items:center;gap:12px;min-width:260px">
                    <i class="fa {{ $badge[1] }}" style="font-size:20px"></i>
                    <div>
                        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                            <strong style="font-size:15px">{{ $item['name'] }}</strong>
                            @if(!empty($item['version']))
                                <span class="oh-muted" style="font-size:11px">v{{ ltrim((string) $item['version'], 'v') }}</span>
                            @endif
                            <span class="oh-muted" style="font-size:11px;text-transform:uppercase">{{ $item['category'] }}</span>
                        </div>
                        <div class="oh-muted" style="font-size:12px">{{ $item['summary'] }}</div>
                    </div>
                </div>

                <div style="display:flex;align-items:center;gap:14px;flex-wrap:wrap;font-size:12px">
                    @if(isset($item['latency_ms']) && $item['latency_ms'] !== null)
                        <span class="oh-muted" title="Probe latency / P95"><i class="fa fa-clock-o"></i> {{ (int) $item['latency_ms'] }} ms</span>
                    @endif
                    @if(($item['error_count_1h'] ?? 0) > 0)
                        <span class="text-danger"><i class="fa fa-warning"></i> {{ (int) $item['error_count_1h'] }} err</span>
                    @endif
                    @if(($cred['status'] ?? '') === 'overdue')
                        <span class="oh-badge oh-b-crit" title="Credential rotation overdue">Key overdue</span>
                    @elseif(($cred['status'] ?? '') === 'warning')
                        <span class="oh-badge oh-b-warn" title="Credential rotation due soon">Key {{ (int) $cred['days_remaining'] }}d</span>
                    @endif
                    @if(!empty($item['settings_url']) && $isAdmin)
                        <a href="{{ $item['settings_url'] }}" class="btn btn-xs btn-default">Settings</a>
                    @endif
                    <span class="oh-badge {{ $badge[0] }}">{{ $badge[2] }}</span>
                </div>
            </div>
        @endforeach
    </div>
</div>

{{-- Scheduled Jobs & Heartbeats --}}
<div class="oh-card">
    <h4 style="margin:0 0 10px;font-weight:700"><i class="fa fa-calendar-check-o"></i> Scheduled-Job Heartbeats</h4>
    @if(empty($health['jobs']))
        <div class="oh-sub oh-muted">No background refresh heartbeats recorded yet. Run <code>php artisan ops-hub:refresh</code> (or enable the Laravel scheduler cron).</div>
    @else
        <table class="table table-condensed" style="margin:0">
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
    const btn = this;
    btn.disabled = true;
    btn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Probing...';
    fetch('{{ route('ops_hub.health.probe') }}', {
        method: 'POST',
        headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Accept': 'application/json' }
    }).then(() => window.location.reload()).catch(() => { btn.disabled = false; });
});
</script>
@endif
@endsection

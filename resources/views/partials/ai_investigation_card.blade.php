@php
    $rep = (array) ($inv['report'] ?? []);
    $conf = (array) ($rep['confidence'] ?? ['level' => $inv['confidence_level'] ?? 'medium', 'pct' => $inv['confidence_pct'] ?? 50, 'rationale' => '']);
    $confLevel = strtolower((string) ($conf['level'] ?? 'medium'));
    $confBadge = match($confLevel) {
        'high' => 'oh-b-ok',
        'low' => 'oh-b-crit',
        default => 'oh-b-warn',
    };
    $revStatus = (string) ($inv['review_status'] ?? 'pending_review');
    $revLabel = \LibreNMS\Plugins\OpsHub\Services\AiInvestigationBridgeService::reviewStatusLabel($revStatus);
    $revBadge = match($revStatus) {
        'approved_for_remediation' => 'oh-b-ok',
        'reviewed_no_action' => 'oh-b-info',
        'dismissed' => 'oh-b-muted',
        default => 'oh-b-warn',
    };
    $tools = (array) ($inv['tools_used'] ?? []);
    $isRunning = ((string) ($inv['status'] ?? '')) === 'running';
    $invDbId = (int) ($inv['id'] ?? 0);
@endphp

@if($isRunning)
<div class="oh-sub" id="oh-ai-running-{{ $invDbId }}" style="margin-top:10px;border-left:3px solid #a78bfa;background:rgba(167,139,250,.08)">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
            <i class="fa fa-spinner fa-spin" style="color:#a78bfa;font-size:15px"></i>
            <strong style="font-size:12.5px;color:#a78bfa">{{ $inv['investigation_ref'] ?? 'AI Investigation' }} — Running in Background (Read-Only)…</strong>
            <span class="oh-badge oh-b-info"><i class="fa fa-lock"></i> Read-Only AI</span>
        </div>
        <span class="oh-muted" style="font-size:11.5px">Querying <code>librenms-ai</code> &amp; MCP tools — page refreshes automatically when ready</span>
    </div>
</div>
@if($invDbId > 0)
<script>
(function(){
    var url = @json(route('ops_hub.incidents.ai_status', ['investigationId' => $invDbId]));
    var attempts = 0;
    var timer = setInterval(function(){
        attempts++;
        if (attempts > 120) { clearInterval(timer); return; }
        fetch(url, {headers: {'Accept': 'application/json'}, credentials: 'same-origin'})
            .then(function(r){ return r.ok ? r.json() : null; })
            .then(function(d){
                if (d && d.ok && d.status && d.status !== 'running') {
                    clearInterval(timer);
                    window.location.reload();
                }
            })
            .catch(function(){});
    }, 3000);
})();
</script>
@endif
@else
<div class="oh-sub" style="margin-top:10px;border-left:3px solid #a78bfa;background:rgba(167,139,250,.05)">
    {{-- Header & Governance Bar --}}
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:6px;margin-bottom:10px">
        <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap">
            <strong style="font-size:12.5px;color:#a78bfa"><i class="fa fa-magic"></i> {{ $inv['investigation_ref'] ?? 'AI Investigation' }}</strong>
            <span class="oh-badge oh-b-info" title="Read-only AI execution enforced by default"><i class="fa fa-lock"></i> Read-Only AI</span>
            <span class="oh-badge oh-b-muted">Engine: {{ $inv['engine'] ?? 'librenms-ai' }}</span>
            <span class="oh-badge {{ $confBadge }}">Confidence: {{ ucfirst($confLevel) }} ({{ (int) ($conf['pct'] ?? 50) }}%)</span>
        </div>
        <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap">
            <span class="oh-badge {{ $revBadge }}">{{ $revLabel }}</span>
            <span class="oh-muted" style="font-size:11px">{{ $inv['created_at'] ?? '' }}</span>
        </div>
    </div>

    @if(!empty($rep['error']))
        <div class="oh-sub" style="margin-bottom:10px;border-left:3px solid #f59e0b;font-size:12px">
            <strong>Notice:</strong> {{ $rep['error'] }}
        </div>
    @endif

    @if(!empty($tools))
        <div class="oh-muted" style="font-size:11px;margin-bottom:10px">
            <strong>Read-only evidence tools queried ({{ count($tools) }}):</strong>
            @foreach(array_slice($tools, 0, 12) as $tu)
                <code style="font-size:10.5px;margin-right:3px">{{ $tu['name'] }}</code>
            @endforeach
        </div>
    @endif

    {{-- 9 Mandatory Structured Investigation Sections --}}
    <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(260px, 1fr));gap:10px;font-size:12px">
        {{-- 1. Confirmed facts --}}
        <div class="oh-sub" style="padding:8px 10px">
            <div style="font-weight:700;margin-bottom:4px;color:#10b981"><i class="fa fa-check-circle"></i> 1. Confirmed facts</div>
            <ul style="margin:0;padding-left:16px">
                @forelse((array) ($rep['confirmed_facts'] ?? []) as $fact)
                    <li>{{ $fact }}</li>
                @empty
                    <li class="oh-muted">None recorded.</li>
                @endforelse
            </ul>
        </div>

        {{-- 2. Possible root causes --}}
        <div class="oh-sub" style="padding:8px 10px">
            <div style="font-weight:700;margin-bottom:4px;color:#f59e0b"><i class="fa fa-search"></i> 2. Possible root causes</div>
            @forelse((array) ($rep['possible_root_causes'] ?? []) as $rc)
                <div style="margin-bottom:4px">
                    <span class="oh-badge {{ ($rc['likelihood'] ?? '') === 'high' ? 'oh-b-crit' : (($rc['likelihood'] ?? '') === 'low' ? 'oh-b-muted' : 'oh-b-warn') }}">{{ ucfirst((string) ($rc['likelihood'] ?? 'medium')) }}</span>
                    <strong>{{ $rc['cause'] ?? '' }}</strong>
                    @if(!empty($rc['explanation']))<div class="oh-muted" style="font-size:11.5px">{{ $rc['explanation'] }}</div>@endif
                </div>
            @empty
                <div class="oh-muted">No root cause hypotheses generated yet.</div>
            @endforelse
        </div>

        {{-- 3. Supporting evidence --}}
        <div class="oh-sub" style="padding:8px 10px">
            <div style="font-weight:700;margin-bottom:4px;color:#38bdf8"><i class="fa fa-plus-circle"></i> 3. Supporting evidence</div>
            <ul style="margin:0;padding-left:16px">
                @forelse((array) ($rep['supporting_evidence'] ?? []) as $se)
                    <li><strong>[{{ $se['source'] ?? 'Telemetry' }}]</strong> {{ $se['detail'] ?? '' }}</li>
                @empty
                    <li class="oh-muted">No supporting evidence items cited.</li>
                @endforelse
            </ul>
        </div>

        {{-- 4. Contradictory evidence --}}
        <div class="oh-sub" style="padding:8px 10px">
            <div style="font-weight:700;margin-bottom:4px;color:#94a3b8"><i class="fa fa-minus-circle"></i> 4. Contradictory evidence</div>
            <ul style="margin:0;padding-left:16px">
                @forelse((array) ($rep['contradictory_evidence'] ?? []) as $ce)
                    <li>{{ $ce }}</li>
                @empty
                    <li class="oh-muted">No contradictory evidence reported.</li>
                @endforelse
            </ul>
        </div>

        {{-- 5. Missing information --}}
        <div class="oh-sub" style="padding:8px 10px">
            <div style="font-weight:700;margin-bottom:4px;color:#fbbf24"><i class="fa fa-question-circle"></i> 5. Missing information</div>
            <ul style="margin:0;padding-left:16px">
                @forelse((array) ($rep['missing_information'] ?? []) as $mi)
                    <li>{{ $mi }}</li>
                @empty
                    <li class="oh-muted">No telemetry gaps noted.</li>
                @endforelse
            </ul>
        </div>

        {{-- 6. Recommended diagnostic commands (read-only sanitized) --}}
        <div class="oh-sub" style="padding:8px 10px">
            <div style="font-weight:700;margin-bottom:4px"><i class="fa fa-terminal"></i> 6. Recommended diagnostic commands <span class="oh-muted" style="font-weight:400">(read-only)</span></div>
            @forelse((array) ($rep['recommended_diagnostic_commands'] ?? []) as $cmd)
                <div style="margin-bottom:3px"><code style="display:block;padding:3px 6px;font-size:11px">{{ $cmd }}</code></div>
            @empty
                <div class="oh-muted">No CLI commands suggested.</div>
            @endforelse
        </div>

        {{-- 7. Suggested resolution --}}
        <div class="oh-sub" style="padding:8px 10px">
            <div style="font-weight:700;margin-bottom:4px;color:#60a5fa"><i class="fa fa-wrench"></i> 7. Suggested resolution</div>
            <ol style="margin:0;padding-left:16px">
                @forelse((array) ($rep['suggested_resolution'] ?? []) as $sr)
                    <li>{{ $sr }}</li>
                @empty
                    <li class="oh-muted">Complete diagnostics before proposing a configuration change.</li>
                @endforelse
            </ol>
            <div class="oh-muted" style="font-size:11px;margin-top:6px">
                <i class="fa fa-shield"></i> {{ $rep['governance']['execution_policy'] ?? 'Configuration changes require engineer approval and audited execution via Semaphore.' }}
            </div>
        </div>

        {{-- 8. Confidence level & rationale --}}
        <div class="oh-sub" style="padding:8px 10px">
            <div style="font-weight:700;margin-bottom:4px"><i class="fa fa-tachometer"></i> 8. Confidence level</div>
            <div style="display:flex;align-items:center;gap:8px;margin-bottom:4px">
                <span class="oh-badge {{ $confBadge }}" style="font-size:12px">{{ ucfirst($confLevel) }} · {{ (int) ($conf['pct'] ?? 50) }}%</span>
            </div>
            <div class="oh-muted" style="font-size:11.5px">{{ $conf['rationale'] ?? 'Based on collected telemetry.' }}</div>
        </div>

        {{-- 9. Previous similar incidents --}}
        <div class="oh-sub" style="padding:8px 10px">
            <div style="font-weight:700;margin-bottom:4px"><i class="fa fa-history"></i> 9. Previous similar incidents</div>
            @forelse((array) ($rep['previous_similar_incidents'] ?? []) as $ps)
                <div style="margin-bottom:4px">
                    <strong>{{ $ps['incident_id'] ?? 'Historical' }}</strong> · {{ $ps['title'] ?? '' }}
                    <div class="oh-muted" style="font-size:11px">{{ $ps['similarity'] ?? '' }}@if(!empty($ps['resolution'])) · {{ $ps['resolution'] }}@endif</div>
                </div>
            @empty
                <div class="oh-muted">No matching historical incidents found in Ops Hub.</div>
            @endforelse
        </div>
    </div>

    {{-- Engineer Review Gate & Audited Semaphore Execution Handoff --}}
    <div style="margin-top:10px;padding-top:8px;border-top:1px solid var(--oh-border, #2c313a);display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
        @if(!empty($inv['id']) && !empty($canManageIncidents))
            <form method="POST" action="{{ route('ops_hub.incidents.ai_review', ['investigationId' => (int) $inv['id']]) }}" style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;margin:0;flex:1">
                @csrf
                <select name="review_status" class="form-control input-sm" style="width:210px;height:26px;font-size:11.5px">
                    <option value="approved_for_remediation" {{ $revStatus === 'approved_for_remediation' ? 'selected' : '' }}>Approve for Semaphore Execution</option>
                    <option value="reviewed_no_action" {{ $revStatus === 'reviewed_no_action' ? 'selected' : '' }}>Reviewed — No Config Change</option>
                    <option value="dismissed" {{ $revStatus === 'dismissed' ? 'selected' : '' }}>Dismiss Hypothesis</option>
                </select>
                <input type="text" name="review_notes" value="{{ $inv['review_notes'] ?? '' }}" placeholder="Engineer review rationale…" class="form-control input-sm" style="flex:1;min-width:140px;height:26px;font-size:11.5px">
                <button type="submit" class="btn btn-xs btn-primary">Record Review</button>
            </form>
        @elseif(!empty($inv['reviewed_by']))
            <div class="oh-muted" style="font-size:11.5px">
                Reviewed by <strong>{{ $inv['reviewed_by'] }}</strong> ({{ $inv['reviewed_at'] ?? '' }})
                @if(!empty($inv['review_notes'])) — {{ $inv['review_notes'] }} @endif
            </div>
        @endif

        @if(!empty($inv['semaphore_url']))
            <a href="{{ $inv['semaphore_url'] }}" target="_blank" class="btn btn-xs {{ $revStatus === 'approved_for_remediation' ? 'btn-success' : 'btn-default' }}" title="Execute approved change with permissions and auditing in Semaphore">
                <i class="fa fa-play-circle"></i> Execute Approved Change in Semaphore &nearr;
            </a>
        @endif
    </div>
</div>
@endif

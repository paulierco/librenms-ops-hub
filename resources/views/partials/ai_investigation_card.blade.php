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
    $modalId = 'oh-ai-modal-'.($invDbId > 0 ? $invDbId : substr(md5((string) ($inv['investigation_ref'] ?? uniqid())), 0, 8));

    $facts = (array) ($rep['confirmed_facts'] ?? []);
    $causes = (array) ($rep['possible_root_causes'] ?? []);
    $supporting = (array) ($rep['supporting_evidence'] ?? []);
    $contradictory = (array) ($rep['contradictory_evidence'] ?? []);
    $missing = (array) ($rep['missing_information'] ?? []);
    $commands = (array) ($rep['recommended_diagnostic_commands'] ?? []);
    $resolutions = (array) ($rep['suggested_resolution'] ?? []);
    $similar = (array) ($rep['previous_similar_incidents'] ?? []);

    $topCause = $causes[0] ?? null;
    $topAction = isset($resolutions[0]) ? trim((string) $resolutions[0]) : '';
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
{{-- Compact Executive Summary Card (keeps the Incidents queue clean & scannable) --}}
<div class="oh-sub" style="margin-top:10px;border-left:3px solid #a78bfa;background:rgba(167,139,250,.05)">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:6px;margin-bottom:8px">
        <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap">
            <strong style="font-size:12.5px;color:#a78bfa"><i class="fa fa-magic"></i> {{ $inv['investigation_ref'] ?? 'AI Investigation' }}</strong>
            <span class="oh-badge oh-b-info" title="Read-only AI execution enforced by default"><i class="fa fa-lock"></i> Read-Only AI</span>
            <span class="oh-badge {{ $confBadge }}">Confidence: {{ ucfirst($confLevel) }} ({{ (int) ($conf['pct'] ?? 50) }}%)</span>
            <span class="oh-badge {{ $revBadge }}">{{ $revLabel }}</span>
        </div>
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
            <span class="oh-muted" style="font-size:11px">{{ $inv['created_at'] ?? '' }}</span>
            <button type="button" class="btn btn-xs btn-primary" onclick="window.ohOpenAiModal('{{ $modalId }}')" style="background:#7c3aed;border-color:#7c3aed">
                <i class="fa fa-expand"></i> View Full Report (9 Sections)
            </button>
        </div>
    </div>

    @if(!empty($rep['error']))
        <div style="margin-bottom:8px;padding:6px 10px;border-left:3px solid #f59e0b;background:rgba(245,158,11,.08);font-size:12px;border-radius:4px">
            <strong>Notice:</strong> {{ $rep['error'] }}
        </div>
    @endif

    {{-- 2-Line Executive Takeaway --}}
    <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(240px, 1fr));gap:8px;font-size:12px;margin-bottom:8px">
        <div style="padding:7px 10px;border:1px solid var(--oh-border, rgba(148,163,184,.25));border-radius:6px">
            <div class="oh-muted" style="font-size:10.5px;text-transform:uppercase;letter-spacing:.3px;margin-bottom:2px">Top Probable Root Cause</div>
            @if(is_array($topCause) && !empty($topCause['cause']))
                <div>
                    <span class="oh-badge {{ ($topCause['likelihood'] ?? '') === 'high' ? 'oh-b-crit' : (($topCause['likelihood'] ?? '') === 'low' ? 'oh-b-muted' : 'oh-b-warn') }}">{{ ucfirst((string) ($topCause['likelihood'] ?? 'medium')) }}</span>
                    <strong>{{ \Illuminate\Support\Str::limit((string) $topCause['cause'], 120) }}</strong>
                    @if(count($causes) > 1)<span class="oh-muted" style="font-size:11px"> (+{{ count($causes) - 1 }} more)</span>@endif
                </div>
            @else
                <span class="oh-muted">No root cause hypothesis generated.</span>
            @endif
        </div>
        <div style="padding:7px 10px;border:1px solid var(--oh-border, rgba(148,163,184,.25));border-radius:6px">
            <div class="oh-muted" style="font-size:10.5px;text-transform:uppercase;letter-spacing:.3px;margin-bottom:2px">Recommended Next Step</div>
            @if($topAction !== '')
                <div>{{ \Illuminate\Support\Str::limit($topAction, 150) }}</div>
            @else
                <span class="oh-muted">Open full report for diagnostics &amp; evidence.</span>
            @endif
        </div>
    </div>

    <div class="oh-muted" style="font-size:11px;display:flex;gap:12px;flex-wrap:wrap;margin-bottom:8px">
        <span><i class="fa fa-check-circle" style="color:#10b981"></i> {{ count($facts) }} facts</span>
        <span><i class="fa fa-search" style="color:#f59e0b"></i> {{ count($causes) }} root causes</span>
        <span><i class="fa fa-plus-circle" style="color:#38bdf8"></i> {{ count($supporting) }} evidence</span>
        <span><i class="fa fa-terminal"></i> {{ count($commands) }} read-only commands</span>
        @if(!empty($tools))<span><i class="fa fa-wrench"></i> {{ count($tools) }} MCP/AI tools queried</span>@endif
    </div>

    {{-- Engineer Review Gate & Audited Semaphore Execution Handoff --}}
    <div style="padding-top:8px;border-top:1px solid var(--oh-border, rgba(148,163,184,.25));display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
        @if(!empty($inv['id']) && !empty($canManageIncidents))
            <form method="POST" action="{{ route('ops_hub.incidents.ai_review', ['investigationId' => (int) $inv['id']]) }}" style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;margin:0;flex:1">
                @csrf
                <select name="review_status" class="form-control input-sm" style="width:auto;height:26px;font-size:11.5px;padding:2px 6px">
                    <option value="approved_for_remediation" {{ $revStatus === 'approved_for_remediation' ? 'selected' : '' }}>Approve for Semaphore Remediation</option>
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

{{-- Full-Width Tabbed Modal Reader for the 9-Section AI Report --}}
<div id="{{ $modalId }}" class="oh-ai-modal-backdrop" style="display:none;position:fixed;inset:0;z-index:10050;background:rgba(15,23,42,.72);padding:24px;overflow-y:auto" onclick="if(event.target===this)window.ohCloseAiModal('{{ $modalId }}')">
    <div style="max-width:1060px;margin:20px auto;background:var(--oh-surface, #ffffff);color:var(--oh-text, #0f172a);border:1px solid var(--oh-border, #cbd5e1);border-radius:10px;box-shadow:0 20px 60px rgba(0,0,0,.35);overflow:hidden">
        {{-- Modal Header --}}
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;padding:14px 18px;border-bottom:1px solid var(--oh-border, #e2e8f0)">
            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                <strong style="font-size:15px;color:#7c3aed"><i class="fa fa-magic"></i> {{ $inv['investigation_ref'] ?? 'AI Investigation' }}</strong>
                <span class="oh-badge oh-b-info"><i class="fa fa-lock"></i> Read-Only AI</span>
                <span class="oh-badge oh-b-muted">Engine: {{ $inv['engine'] ?? 'librenms-ai' }}</span>
                <span class="oh-badge {{ $confBadge }}">Confidence: {{ ucfirst($confLevel) }} ({{ (int) ($conf['pct'] ?? 50) }}%)</span>
                <span class="oh-badge {{ $revBadge }}">{{ $revLabel }}</span>
            </div>
            <button type="button" class="btn btn-xs btn-default" onclick="window.ohCloseAiModal('{{ $modalId }}')"><i class="fa fa-times"></i> Close</button>
        </div>

        {{-- Modal Tabs --}}
        <div style="display:flex;gap:6px;padding:10px 18px;border-bottom:1px solid var(--oh-border, #e2e8f0);flex-wrap:wrap">
            <button type="button" class="btn btn-xs btn-primary oh-ai-tab-btn" data-modal="{{ $modalId }}" data-pane="diag" onclick="window.ohSwitchAiTab('{{ $modalId }}','diag',this)">
                <i class="fa fa-search"></i> Diagnosis &amp; Resolution ({{ count($causes) }})
            </button>
            <button type="button" class="btn btn-xs btn-default oh-ai-tab-btn" data-modal="{{ $modalId }}" data-pane="evid" onclick="window.ohSwitchAiTab('{{ $modalId }}','evid',this)">
                <i class="fa fa-check-circle"></i> Evidence &amp; Gaps ({{ count($facts) + count($supporting) }})
            </button>
            <button type="button" class="btn btn-xs btn-default oh-ai-tab-btn" data-modal="{{ $modalId }}" data-pane="cmds" onclick="window.ohSwitchAiTab('{{ $modalId }}','cmds',this)">
                <i class="fa fa-terminal"></i> Diagnostic Commands &amp; History ({{ count($commands) }})
            </button>
        </div>

        {{-- Modal Body (Scrollable) --}}
        <div style="padding:16px 18px;max-height:70vh;overflow-y:auto;font-size:13px;line-height:1.5">
            {{-- PANE 1: Diagnosis & Resolution --}}
            <div class="oh-ai-pane" data-modal="{{ $modalId }}" data-pane="diag">
                <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(380px, 1fr));gap:14px">
                    <div class="oh-sub" style="padding:12px 14px">
                        <div style="font-weight:700;margin-bottom:8px;color:#f59e0b"><i class="fa fa-search"></i> 2. Possible Root Causes</div>
                        @forelse($causes as $rc)
                            <div style="margin-bottom:8px;padding-bottom:8px;border-bottom:1px solid var(--oh-border, rgba(148,163,184,.2))">
                                <span class="oh-badge {{ ($rc['likelihood'] ?? '') === 'high' ? 'oh-b-crit' : (($rc['likelihood'] ?? '') === 'low' ? 'oh-b-muted' : 'oh-b-warn') }}">{{ ucfirst((string) ($rc['likelihood'] ?? 'medium')) }}</span>
                                <strong>{{ $rc['cause'] ?? '' }}</strong>
                                @if(!empty($rc['explanation']))<div class="oh-muted" style="font-size:12px;margin-top:3px">{{ $rc['explanation'] }}</div>@endif
                            </div>
                        @empty
                            <div class="oh-muted">No root cause hypotheses generated yet.</div>
                        @endforelse
                    </div>

                    <div class="oh-sub" style="padding:12px 14px">
                        <div style="font-weight:700;margin-bottom:8px;color:#3b82f6"><i class="fa fa-wrench"></i> 7. Suggested Resolution</div>
                        <ol style="margin:0;padding-left:18px">
                            @forelse($resolutions as $sr)
                                <li style="margin-bottom:6px">{{ $sr }}</li>
                            @empty
                                <li class="oh-muted">Complete diagnostics before proposing a configuration change.</li>
                            @endforelse
                        </ol>
                        <div class="oh-muted" style="font-size:11.5px;margin-top:10px;padding-top:8px;border-top:1px solid var(--oh-border, rgba(148,163,184,.2))">
                            <i class="fa fa-shield"></i> {{ $rep['governance']['execution_policy'] ?? 'Configuration changes require engineer approval and audited execution via Semaphore.' }}
                        </div>
                    </div>
                </div>

                <div class="oh-sub" style="padding:12px 14px;margin-top:14px">
                    <div style="font-weight:700;margin-bottom:4px"><i class="fa fa-tachometer"></i> 8. Confidence Level &amp; Rationale</div>
                    <span class="oh-badge {{ $confBadge }}" style="margin-right:6px">{{ ucfirst($confLevel) }} · {{ (int) ($conf['pct'] ?? 50) }}%</span>
                    <span class="oh-muted">{{ $conf['rationale'] ?? 'Based on collected telemetry.' }}</span>
                </div>
            </div>

            {{-- PANE 2: Evidence & Gaps --}}
            <div class="oh-ai-pane" data-modal="{{ $modalId }}" data-pane="evid" style="display:none">
                <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(380px, 1fr));gap:14px">
                    <div class="oh-sub" style="padding:12px 14px">
                        <div style="font-weight:700;margin-bottom:8px;color:#10b981"><i class="fa fa-check-circle"></i> 1. Confirmed Facts ({{ count($facts) }})</div>
                        <ul style="margin:0;padding-left:18px">
                            @forelse($facts as $fact)
                                <li style="margin-bottom:5px">{{ $fact }}</li>
                            @empty
                                <li class="oh-muted">None recorded.</li>
                            @endforelse
                        </ul>
                    </div>

                    <div class="oh-sub" style="padding:12px 14px">
                        <div style="font-weight:700;margin-bottom:8px;color:#0284c7"><i class="fa fa-plus-circle"></i> 3. Supporting Evidence ({{ count($supporting) }})</div>
                        <ul style="margin:0;padding-left:18px">
                            @forelse($supporting as $se)
                                <li style="margin-bottom:5px"><strong>[{{ $se['source'] ?? 'Telemetry' }}]</strong> {{ $se['detail'] ?? '' }}</li>
                            @empty
                                <li class="oh-muted">No supporting evidence items cited.</li>
                            @endforelse
                        </ul>
                    </div>

                    <div class="oh-sub" style="padding:12px 14px">
                        <div style="font-weight:700;margin-bottom:8px;color:#64748b"><i class="fa fa-minus-circle"></i> 4. Contradictory Evidence ({{ count($contradictory) }})</div>
                        <ul style="margin:0;padding-left:18px">
                            @forelse($contradictory as $ce)
                                <li style="margin-bottom:5px">{{ $ce }}</li>
                            @empty
                                <li class="oh-muted">No contradictory evidence reported.</li>
                            @endforelse
                        </ul>
                    </div>

                    <div class="oh-sub" style="padding:12px 14px">
                        <div style="font-weight:700;margin-bottom:8px;color:#d97706"><i class="fa fa-question-circle"></i> 5. Missing Information ({{ count($missing) }})</div>
                        <ul style="margin:0;padding-left:18px">
                            @forelse($missing as $mi)
                                <li style="margin-bottom:5px">{{ $mi }}</li>
                            @empty
                                <li class="oh-muted">No telemetry gaps noted.</li>
                            @endforelse
                        </ul>
                    </div>
                </div>
            </div>

            {{-- PANE 3: Diagnostic Commands & History --}}
            <div class="oh-ai-pane" data-modal="{{ $modalId }}" data-pane="cmds" style="display:none">
                <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(380px, 1fr));gap:14px">
                    <div class="oh-sub" style="padding:12px 14px">
                        <div style="font-weight:700;margin-bottom:8px"><i class="fa fa-terminal"></i> 6. Recommended Diagnostic Commands <span class="oh-muted" style="font-weight:400">(read-only sanitized)</span></div>
                        @forelse($commands as $cmd)
                            <div style="margin-bottom:5px"><code style="display:block;padding:5px 8px;font-size:12px;white-space:pre-wrap;word-break:break-word">{{ $cmd }}</code></div>
                        @empty
                            <div class="oh-muted">No CLI commands suggested.</div>
                        @endforelse
                    </div>

                    <div class="oh-sub" style="padding:12px 14px">
                        <div style="font-weight:700;margin-bottom:8px"><i class="fa fa-history"></i> 9. Previous Similar Incidents ({{ count($similar) }})</div>
                        @forelse($similar as $ps)
                            <div style="margin-bottom:8px">
                                <strong>{{ $ps['incident_id'] ?? 'Historical' }}</strong> · {{ $ps['title'] ?? '' }}
                                <div class="oh-muted" style="font-size:12px">{{ $ps['similarity'] ?? '' }}@if(!empty($ps['resolution'])) · {{ $ps['resolution'] }}@endif</div>
                            </div>
                        @empty
                            <div class="oh-muted">No matching historical incidents found in Ops Hub.</div>
                        @endforelse

                        @if(!empty($tools))
                            <div style="margin-top:12px;padding-top:10px;border-top:1px solid var(--oh-border, rgba(148,163,184,.2))">
                                <div style="font-weight:700;margin-bottom:6px;font-size:12px">Read-Only Tools Queried ({{ count($tools) }})</div>
                                <div style="display:flex;flex-wrap:wrap;gap:4px">
                                    @foreach($tools as $tu)
                                        <code style="font-size:11px;padding:2px 6px">{{ $tu['name'] }}</code>
                                    @endforeach
                                </div>
                            </div>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

@once
<script>
window.ohOpenAiModal = function(id) {
    var el = document.getElementById(id);
    if (el) { el.style.display = 'block'; document.body.style.overflow = 'hidden'; }
};
window.ohCloseAiModal = function(id) {
    var el = document.getElementById(id);
    if (el) { el.style.display = 'none'; document.body.style.overflow = ''; }
};
window.ohSwitchAiTab = function(modalId, pane, btn) {
    document.querySelectorAll('.oh-ai-pane[data-modal="' + modalId + '"]').forEach(function(p) {
        p.style.display = p.getAttribute('data-pane') === pane ? 'block' : 'none';
    });
    document.querySelectorAll('.oh-ai-tab-btn[data-modal="' + modalId + '"]').forEach(function(b) {
        b.classList.remove('btn-primary');
        b.classList.add('btn-default');
    });
    if (btn) { btn.classList.remove('btn-default'); btn.classList.add('btn-primary'); }
};
document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
        document.querySelectorAll('.oh-ai-modal-backdrop').forEach(function(m) { m.style.display = 'none'; });
        document.body.style.overflow = '';
    }
});
</script>
@endonce
@endif

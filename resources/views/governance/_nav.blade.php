<div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:14px">
    <div style="display:inline-flex;gap:6px;padding:4px;border-radius:10px;background:var(--oh-card);border:1px solid var(--oh-border);flex-wrap:wrap">
        <a href="{{ route('ops_hub.readiness.index') }}" class="oh-tab {{ ($govTab ?? '') === 'readiness' ? 'active' : '' }}">
            <i class="fa fa-bar-chart"></i> Site Readiness Report
        </a>
        <a href="{{ route('ops_hub.calendar.index') }}" class="oh-tab {{ ($govTab ?? '') === 'calendar' ? 'active' : '' }}">
            <i class="fa fa-calendar"></i> Global Change Calendar
        </a>
        <a href="{{ route('ops_hub.workload.index') }}" class="oh-tab {{ ($govTab ?? '') === 'workload' ? 'active' : '' }}">
            <i class="fa fa-users"></i> Engineering Workload
        </a>
    </div>
    <div class="oh-muted" style="font-size:12px">
        Process improvement, governance &amp; capacity planning
    </div>
</div>

@extends('ops-hub::layouts.hub')

@section('ops_hub_content')
@php
    $st = (string) ($site['status'] ?? 'healthy');
    $ck = is_array($cockpit ?? null)
        ? $cockpit
        : \LibreNMS\Plugins\OpsHub\Services\SiteAggregatorService::buildSiteCockpit(
            $site,
            $siteIncidents ?? [],
            $siteLanHealth ?? [],
            $siteRedundancy ?? [],
            $siteMaintenance ?? [],
            $siteInvestigations ?? [],
            $siteMeta ?? null,
        );
    $badgeClass = (string) ($ck['verdict_class'] ?? 'oh-b-ok');
    $hasScore = isset($site['health_score']) && is_numeric($site['health_score']);
    $score = $hasScore ? (int) $site['health_score'] : 0;
    $ringColor = (string) ($ck['verdict_accent'] ?? '#10b981');
    $circumference = 2 * M_PI * 44;
    $dashOffset = $hasScore ? ($circumference * (1 - ($score / 100))) : $circumference;
    $history = $site['health_history'] ?? [];
    $topo = $site['topology'] ?? ['wan' => ['label' => 'WAN / Internet', 'status' => 'healthy'], 'cores' => [], 'zones' => []];
    $customMaps = $site['custom_maps'] ?? [];
    $colorMap = [
        'healthy' => ['fill' => '#143325', 'stroke' => '#22c55e'],
        'degraded' => ['fill' => '#3b2e13', 'stroke' => '#f59e0b'],
        'critical' => ['fill' => '#3f1518', 'stroke' => '#ef4444'],
    ];
    $primaryDeviceId = (int) ($site['current_issue']['device_id'] ?? ($site['devices'][0]['device_id'] ?? 0));
@endphp

{{-- Site Operational Cockpit — Answers: (1) Is it operational? (2) What is wrong? (3) Where to investigate? --}}
<div class="oh-card" id="ohSiteCockpit">
    <div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:10px;margin-bottom:12px">
        <div>
            @if(!empty($siteMeta))
                <div class="oh-muted" style="font-size:12px;margin-bottom:3px;display:flex;align-items:center;gap:6px;flex-wrap:wrap">
                    <span>{{ $siteMeta['breadcrumb'] ?? $siteMeta['region'] }}</span>
                    @if(!empty($siteMeta['network_zone']))<span class="oh-badge oh-b-muted" style="font-size:10px;padding:1px 6px">{{ $siteMeta['network_zone'] }}</span>@endif
                    @if(!empty($siteMeta['criticality']) && $siteMeta['criticality'] !== 'Standard')<span class="oh-badge oh-b-info" style="font-size:10px;padding:1px 6px">{{ $siteMeta['criticality'] }}</span>@endif
                    @if(($siteMeta['metadata_source'] ?? '') === 'nautobot')<span class="oh-muted" style="font-size:10.5px">· Nautobot</span>@endif
                </div>
            @endif
            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                <h2 style="margin:0;font-weight:700">{{ $site['location_name'] }}</h2>
                <span class="oh-badge {{ $badgeClass }}">{{ $ck['verdict'] }}</span>
                <span class="oh-badge {{ $ck['freshness_badge'] }}" title="Monitoring data freshness ({{ $site['refreshed_at'] ?? '' }})">
                    <i class="fa fa-clock-o"></i> {{ $ck['freshness_label'] }}
                </span>
                @if(!empty($site['override']))
                    <span class="oh-badge oh-b-warn" title="Hard operational override applied">{{ $site['override'] }}</span>
                @endif
            </div>
        </div>
        <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
            <a href="{{ route('ops_hub.sites.index') }}" class="btn btn-default btn-xs">&larr; All Sites</a>
            <a href="{{ route('ops_hub.readiness.index', ['location_id' => (int) $site['location_id']]) }}" class="btn btn-default btn-xs" title="Open Monthly Site Readiness &amp; Resilience Report"><i class="fa fa-bar-chart"></i> Readiness Report</a>
            <a href="{{ route('ops_hub.calendar.index', ['location_id' => (int) $site['location_id']]) }}" class="btn btn-default btn-xs" title="View Planned Changes &amp; Conflicts for this site"><i class="fa fa-calendar"></i> Changes</a>
            <a href="{{ route('ops_hub.sites.show', ['locationId' => $site['location_id'], 'refresh' => 1]) }}" class="btn btn-default btn-xs"><i class="fa fa-refresh"></i> Refresh</a>
        </div>
    </div>

    {{-- 3-Question Operational Cockpit Grid --}}
    <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(290px, 1fr));gap:12px;margin-bottom:10px">
        {{-- Q1: Is the site operational? --}}
        <div class="oh-sub" style="border-left:4px solid {{ $ringColor }};display:flex;flex-direction:column;justify-content:space-between;gap:10px">
            <div>
                <div class="oh-muted" style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.04em;margin-bottom:6px">1. Is the site operational?</div>
                <div style="display:flex;justify-content:space-between;align-items:baseline;gap:8px;margin-bottom:8px">
                    <div style="font-size:21px;font-weight:700;color:{{ $ringColor }}">{{ $ck['verdict'] }}</div>
                    <div style="font-size:14px;font-weight:700">
                        {{ $hasScore ? $score.'/100' : 'N/A' }}
                        <span class="oh-muted" style="font-size:12px;font-weight:500">· {{ (int) $ck['devices_online'] }}/{{ (int) $ck['devices_monitored'] }} up</span>
                    </div>
                </div>
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:6px;font-size:12px">
                    <a href="javascript:void(0)" data-oh-jump-tab="wan" style="text-decoration:none;color:inherit;padding:6px 8px;border-radius:6px;border:1px solid var(--oh-border)">
                        <div class="oh-muted" style="font-size:10.5px">Uplink utilization</div>
                        <span class="oh-badge {{ $ck['uplink_badge'] }}" style="font-size:10.5px;margin-top:2px">{{ $ck['uplink_label'] }}</span>
                    </a>
                    <a href="javascript:void(0)" data-oh-jump-tab="redundancy" style="text-decoration:none;color:inherit;padding:6px 8px;border-radius:6px;border:1px solid var(--oh-border)">
                        <div class="oh-muted" style="font-size:10.5px">Redundancy</div>
                        <span class="oh-badge {{ $ck['redundancy_badge'] }}" style="font-size:10.5px;margin-top:2px">{{ $ck['redundancy_label'] }}</span>
                    </a>
                    <div style="padding:6px 8px;border-radius:6px;border:1px solid var(--oh-border)">
                        <div class="oh-muted" style="font-size:10.5px">Monitoring freshness</div>
                        <span class="oh-badge {{ $ck['freshness_badge'] }}" style="font-size:10.5px;margin-top:2px">{{ $ck['freshness_label'] }}</span>
                    </div>
                    <div style="padding:6px 8px;border-radius:6px;border:1px solid var(--oh-border)" title="{{ !empty($ck['maintenance_active'][0]['end']) ? 'Ends '.$ck['maintenance_active'][0]['end'] : (!empty($ck['maintenance_upcoming'][0]['start']) ? 'Starts '.$ck['maintenance_upcoming'][0]['start'] : 'No LibreNMS alert_schedule window') }}">
                        <div class="oh-muted" style="font-size:10.5px">Planned maintenance</div>
                        <span class="oh-badge {{ $ck['maintenance_badge'] }}" style="font-size:10.5px;margin-top:2px;max-width:100%;overflow:hidden;text-overflow:ellipsis">{{ \Illuminate\Support\Str::limit($ck['maintenance_label'], 24) }}</span>
                    </div>
                </div>
            </div>
        </div>

        {{-- Q2: What is currently wrong? --}}
        <div class="oh-sub" style="border-left:4px solid {{ empty($ck['is_clean']) ? '#f59e0b' : '#10b981' }};display:flex;flex-direction:column;justify-content:space-between;gap:8px">
            <div>
                <div class="oh-muted" style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.04em;margin-bottom:6px">2. What is currently wrong?</div>
                <div style="display:grid;grid-template-columns:repeat(4, 1fr);gap:6px;margin-bottom:8px;text-align:center">
                    <a href="javascript:void(0)" data-oh-jump-tab="incidents" style="text-decoration:none;color:inherit;padding:5px 4px;border-radius:6px;border:1px solid var(--oh-border)">
                        <div style="font-size:16px;font-weight:700;color:{{ $ck['active_incidents_count'] > 0 ? '#ef4444' : 'inherit' }}">{{ (int) $ck['active_incidents_count'] }}</div>
                        <div class="oh-muted" style="font-size:10px">Incidents</div>
                    </a>
                    <a href="javascript:void(0)" data-oh-jump-tab="incidents" style="text-decoration:none;color:inherit;padding:5px 4px;border-radius:6px;border:1px solid var(--oh-border)">
                        <div style="font-size:16px;font-weight:700;color:{{ $ck['critical_alerts_count'] > 0 ? '#ef4444' : ($ck['active_alerts_count'] > 0 ? '#f59e0b' : 'inherit') }}">{{ (int) $ck['critical_alerts_count'] }}</div>
                        <div class="oh-muted" style="font-size:10px">Crit Alerts</div>
                    </a>
                    <a href="javascript:void(0)" data-oh-jump-tab="lan" style="text-decoration:none;color:inherit;padding:5px 4px;border-radius:6px;border:1px solid var(--oh-border)">
                        <div style="font-size:16px;font-weight:700;color:{{ ($ck['nac_issues_count'] ?? 0) > 0 ? '#f59e0b' : 'inherit' }}">{{ $ck['nac_has_telemetry'] ? (int) $ck['nac_issues_count'] : 'N/A' }}</div>
                        <div class="oh-muted" style="font-size:10px">Auth / NAC</div>
                    </a>
                    <a href="javascript:void(0)" data-oh-jump-tab="changes" style="text-decoration:none;color:inherit;padding:5px 4px;border-radius:6px;border:1px solid var(--oh-border)">
                        <div style="font-size:16px;font-weight:700;color:{{ $ck['recent_changes_24h'] > 0 ? '#60a5fa' : 'inherit' }}">{{ (int) $ck['recent_changes_24h'] }}</div>
                        <div class="oh-muted" style="font-size:10px">Changes 24h</div>
                    </a>
                </div>
                @if(!empty($ck['is_clean']))
                    <div style="padding:8px 10px;border-radius:7px;background:rgba(16,185,129,.1);border:1px solid rgba(16,185,129,.25);font-size:12px;color:#10b981">
                        <i class="fa fa-check-circle"></i> No active incidents, critical alerts, or authentication failures.
                    </div>
                @else
                    <div style="display:flex;flex-direction:column;gap:5px">
                        @foreach($ck['problems'] as $pr)
                            @php $pCls = $pr['severity'] === 'critical' ? 'oh-b-crit' : ($pr['severity'] === 'info' ? 'oh-b-info' : 'oh-b-warn'); @endphp
                            <a href="javascript:void(0)" data-oh-jump-tab="{{ $pr['tab'] }}" style="text-decoration:none;color:inherit;display:flex;align-items:flex-start;gap:7px;font-size:12px;padding:4px 6px;border-radius:6px;background:rgba(148,163,184,.06)">
                                <span class="oh-badge {{ $pCls }}" style="font-size:10px;flex-shrink:0">{{ $pr['label'] }}</span>
                                <span style="flex:1;min-width:0;line-height:1.3">{{ $pr['detail'] }}</span>
                            </a>
                        @endforeach
                    </div>
                @endif
            </div>
        </div>

        {{-- Q3: Where should the engineer investigate? --}}
        <div class="oh-sub" style="border-left:4px solid #3b82f6;display:flex;flex-direction:column;justify-content:space-between;gap:8px">
            <div>
                <div class="oh-muted" style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.04em;margin-bottom:6px">3. Where to investigate?</div>
                <div style="font-size:12.5px;padding:7px 9px;border-radius:7px;background:rgba(59,130,246,.08);border:1px solid rgba(59,130,246,.22);margin-bottom:8px;line-height:1.35">
                    {{ $ck['starting_point'] }}
                    <div style="margin-top:6px">
                        <button type="button" class="btn btn-primary btn-xs" data-oh-jump-tab="{{ $ck['recommended_tab'] }}">
                            <i class="fa fa-arrow-down"></i> {{ $ck['recommended_action_label'] }}
                        </button>
                    </div>
                </div>
                <div style="display:flex;flex-direction:column;gap:5px;font-size:12px">
                    <div style="display:flex;justify-content:space-between;align-items:center;gap:6px">
                        <span class="oh-muted"><i class="fa fa-search"></i> Current investigation:</span>
                        @if(!empty($ck['current_investigation']))
                            <a href="javascript:void(0)" data-oh-jump-tab="{{ $ck['current_investigation']['tab'] }}" style="text-align:right">
                                <span class="oh-badge oh-b-info" style="font-size:10px">{{ ucfirst($ck['current_investigation']['status']) }}</span>
                                <span style="font-size:11.5px">{{ \Illuminate\Support\Str::limit($ck['current_investigation']['owner'], 18) }}</span>
                            </a>
                        @else
                            <a href="javascript:void(0)" data-oh-jump-tab="ai" class="oh-muted" style="font-size:11.5px">None active · Start AI &rsaquo;</a>
                        @endif
                    </div>
                    <div style="display:flex;justify-content:space-between;align-items:center;gap:6px">
                        <span class="oh-muted"><i class="fa fa-user"></i> Local IT contact:</span>
                        <a href="javascript:void(0)" data-oh-jump-tab="contacts" style="font-size:11.5px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:190px" title="{{ $ck['local_contact_primary'] ?? 'Open Apps & Contacts tab' }}">
                            {{ $ck['local_contact_primary'] ?? 'View contacts' }}
                        </a>
                    </div>
                </div>
            </div>
            <div style="display:flex;gap:5px;flex-wrap:wrap;padding-top:6px;border-top:1px solid var(--oh-border)">
                <a href="{{ !empty($plugins['webssh']['enabled']) && $primaryDeviceId ? '/device/'.$primaryDeviceId.'/tab=webssh' : '#' }}" class="oh-icon-btn" style="padding:4px 8px;font-size:11.5px"><i class="fa fa-terminal" style="color:#10b981"></i> SSH</a>
                <a href="{{ !empty($plugins['graylog']['enabled']) && $primaryDeviceId ? '/device/'.$primaryDeviceId.'/tab=logs/section=graylog' : '/eventlog' }}" class="oh-icon-btn" style="padding:4px 8px;font-size:11.5px"><i class="fa fa-file-text-o" style="color:#ef4444"></i> Syslog</a>
                <a href="{{ !empty($plugins['akvorado-flow']['enabled']) && $primaryDeviceId ? '/device/'.$primaryDeviceId.'/tab=akvorado' : ($plugins['akvorado-flow']['url'] ?? '#') }}" class="oh-icon-btn" style="padding:4px 8px;font-size:11.5px"><i class="fa fa-area-chart" style="color:#06b6d4"></i> Flows</a>
                <a href="{{ $primaryDeviceId ? '/device/'.$primaryDeviceId.'/tab=showconfig' : '#' }}" class="oh-icon-btn" style="padding:4px 8px;font-size:11.5px"><i class="fa fa-archive" style="color:#60a5fa"></i> Backup</a>
                <a href="{{ !empty($plugins['mtr']['enabled']) && $primaryDeviceId ? '/device/'.$primaryDeviceId.'/tab=mtr' : ($plugins['mtr']['url'] ?? '#') }}" class="oh-icon-btn" style="padding:4px 8px;font-size:11.5px"><i class="fa fa-exchange" style="color:#f59e0b"></i> MTR</a>
                <a href="javascript:void(0)" data-oh-jump-tab="ai" class="oh-icon-btn" style="padding:4px 8px;font-size:11.5px"><i class="fa fa-magic" style="color:#c084fc"></i> AI</a>
                @foreach($site['site_tools'] ?? [] as $stTool)
                    <a href="{{ $stTool['resolved_url'] }}" target="_blank" rel="noopener" class="oh-icon-btn" style="padding:4px 8px;font-size:11.5px"><i class="fa {{ $stTool['icon'] ?? 'fa-external-link' }}"></i> {{ $stTool['name'] }} &nearr;</a>
                @endforeach
            </div>
        </div>
    </div>

    {{-- Collapsible Score Breakdown & 24h Trend (kept 1-click away so Network Topology stays above the fold) --}}
    <details class="oh-sub" style="padding:8px 12px">
        <summary style="cursor:pointer;font-size:12px;font-weight:600" class="oh-muted">
            <i class="fa fa-line-chart"></i> Health Score Breakdown &amp; 24h Trend ({{ $hasScore ? $score.'/100' : 'N/A' }}@if(count($history) >= 2) · {{ count($history) }} snapshots @endif)
        </summary>
        <div class="row" style="margin-top:10px">
            <div class="col-md-6">
                <div style="display:flex;gap:16px;align-items:center;flex-wrap:wrap">
                    <svg width="96" height="96" viewBox="0 0 110 110" style="flex-shrink:0">
                        <circle cx="55" cy="55" r="44" fill="none" stroke="rgba(148,163,184,.2)" stroke-width="10" />
                        <circle cx="55" cy="55" r="44" fill="none" stroke="{{ $ringColor }}" stroke-width="10"
                                stroke-dasharray="{{ round($circumference, 2) }}"
                                stroke-dashoffset="{{ round($dashOffset, 2) }}"
                                stroke-linecap="round" transform="rotate(-90 55 55)" />
                        <text x="55" y="54" text-anchor="middle" fill="currentColor" font-size="22" font-weight="700">{{ $hasScore ? $score : 'N/A' }}</text>
                        <text x="55" y="70" text-anchor="middle" fill="#94a3b8" font-size="10">{{ $hasScore ? 'out of 100' : ucfirst($st) }}</text>
                    </svg>
                    <div style="flex:1;min-width:200px">
                        @foreach($site['dimensions'] ?? [] as $dim)
                            @php
                                $dp = $dim['pct'];
                                $dc = $dp === null ? '#64748b' : ($dp >= 90 ? '#22c55e' : ($dp >= 65 ? '#f59e0b' : '#ef4444'));
                            @endphp
                            <div style="margin-bottom:5px">
                                <div style="display:flex;justify-content:space-between;font-size:11.5px">
                                    <span class="oh-muted">{{ $dim['label'] }} ({{ $dim['weight'] }}%)</span>
                                    <strong>{{ $dp !== null ? $dp.'%' : 'N/A' }}</strong>
                                </div>
                                <div class="oh-bar-track" style="height:5px;margin:2px 0"><div class="oh-bar-fill" style="width:{{ $dp ?? 0 }}%;background:{{ $dc }}"></div></div>
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>
            <div class="col-md-6">
                <div style="font-size:12px;font-weight:700;margin-bottom:4px">Why is this site {{ $st }}?</div>
                <ul style="margin:0 0 8px;padding-left:18px;font-size:12px" class="oh-muted">
                    @foreach($site['reasons'] ?? [] as $reason)
                        <li>{{ $reason }}</li>
                    @endforeach
                </ul>
                @if(count($history) >= 2)
                    @php
                        $hW = 540; $hH = 72; $pad = 8;
                        $pts = []; $nPts = count($history);
                        foreach ($history as $i => $hp) {
                            $x = $pad + ($i / max(1, $nPts - 1)) * ($hW - 2 * $pad);
                            $v = is_numeric($hp['health_score']) ? max(0, min(100, (int) $hp['health_score'])) : 0;
                            $y = $pad + ((100 - $v) / 100) * ($hH - 2 * $pad);
                            $pts[] = round($x, 1).','.round($y, 1);
                        }
                        $lineStr = implode(' ', $pts);
                        $areaStr = $pad.','.($hH - $pad).' '.$lineStr.' '.($hW - $pad).','.($hH - $pad);
                    @endphp
                    <svg viewBox="0 0 {{ $hW }} {{ $hH }}" style="width:100%;height:72px;display:block">
                        <line x1="{{ $pad }}" y1="{{ $pad }}" x2="{{ $hW - $pad }}" y2="{{ $pad }}" stroke="rgba(148,163,184,.18)" />
                        <line x1="{{ $pad }}" y1="{{ $hH - $pad }}" x2="{{ $hW - $pad }}" y2="{{ $hH - $pad }}" stroke="rgba(148,163,184,.18)" />
                        <polygon points="{{ $areaStr }}" fill="{{ $ringColor }}" fill-opacity="0.16" />
                        <polyline points="{{ $lineStr }}" fill="none" stroke="{{ $ringColor }}" stroke-width="2" stroke-linejoin="round" />
                    </svg>
                @endif
            </div>
        </div>
    </details>
</div>

{{-- 4-Mode Topology Panel (LibreNMS Custom Maps | Logical Tier SVG | Discovered LLDP/CDP | Device Dependencies) --}}
<div class="oh-card">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:12px">
        <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center" id="ohTopoModes">
            <strong style="margin-right:6px">Topology</strong>
            <button type="button" class="btn btn-xs {{ count($customMaps) > 0 ? 'btn-primary' : 'btn-default' }}" data-mode="custom">Custom Map ({{ count($customMaps) }})</button>
            <button type="button" class="btn btn-xs {{ count($customMaps) === 0 ? 'btn-primary' : 'btn-default' }}" data-mode="logical">Logical view</button>
            <button type="button" class="btn btn-xs btn-default" data-mode="discovered">Discovered LLDP/CDP</button>
            <button type="button" class="btn btn-xs btn-default" data-mode="dependencies">Device dependencies</button>
        </div>
        <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap">
            <button type="button" class="btn btn-xs btn-default" id="ohExportPngBtn" onclick="ohExportTopology('png')" title="Download current topology view as high-resolution PNG">
                <i class="fa fa-picture-o"></i> PNG
            </button>
            <button type="button" class="btn btn-xs btn-default" id="ohExportPdfBtn" onclick="ohExportTopology('pdf')" title="Export current topology view and port table as printable PDF">
                <i class="fa fa-file-pdf-o"></i> PDF
            </button>
            @if(count($customMaps) > 0)
                @if($isAdmin)
                    <form method="POST" action="{{ route('ops_hub.sites.custom_map.generate', ['locationId' => $site['location_id']]) }}" style="margin:0">
                        @csrf
                        <button type="submit" class="btn btn-xs btn-default" title="Sync new devices & LLDP links while preserving manual node positions">
                            <i class="fa fa-refresh"></i> Sync LLDP
                        </button>
                    </form>
                    <form method="POST" action="{{ route('ops_hub.sites.custom_map.generate', ['locationId' => $site['location_id']]) }}" style="margin:0" onsubmit="return confirm('Recompute clean hierarchical layout, spacing, and role colors for all managed nodes on this map?')">
                        @csrf
                        <input type="hidden" name="reset_layout" value="1">
                        <button type="submit" class="btn btn-xs btn-default" title="Re-apply clean hierarchical Sugiyama layout, centered canvas, and modern link colors">
                            <i class="fa fa-magic"></i> Re-Layout Map
                        </button>
                    </form>
                @endif
                <a href="{{ $customMaps[0]['edit_url'] }}" target="_blank" class="btn btn-xs btn-default" id="ohEditCustomMapBtn"><i class="fa fa-pencil"></i> Edit</a>
                <a href="{{ route('ops_hub.sites.topology.fullscreen', ['locationId' => $site['location_id'], 'map' => $customMaps[0]['id']]) }}" target="_blank" class="btn btn-xs btn-primary" id="ohViewCustomMapBtn"><i class="fa fa-expand"></i> Fullscreen</a>
            @else
                <a href="/maps/custom" target="_blank" class="btn btn-xs btn-default"><i class="fa fa-map-o"></i> Open Custom Maps &nearr;</a>
            @endif
        </div>
    </div>

    {{-- Mode 1: LibreNMS Custom Maps (auto-discovered + admin-linked, bare full-bleed canvas) --}}
    <div id="ohTopo-custom" style="{{ count($customMaps) > 0 ? '' : 'display:none' }}">
        @if(count($customMaps) > 0)
            @if(count($customMaps) > 1)
                <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:10px">
                    @foreach($customMaps as $idx => $cm)
                        <button type="button" class="btn btn-xs {{ $idx === 0 ? 'btn-info' : 'btn-default' }} oh-cm-switch"
                                data-embed="{{ $cm['embed_url'] ?? ($cm['view_url'].'?bare=yes') }}"
                                data-view="{{ $cm['view_url'] }}"
                                data-fullscreen="{{ route('ops_hub.sites.topology.fullscreen', ['locationId' => $site['location_id'], 'map' => $cm['id']]) }}"
                                data-edit="{{ $cm['edit_url'] }}">
                            {{ $cm['name'] }} <span style="opacity:.7">({{ $cm['source'] }})</span>
                        </button>
                    @endforeach
                </div>
            @endif
            <iframe id="ohCustomMapFrame" src="{{ $customMaps[0]['embed_url'] ?? ($customMaps[0]['view_url'].'?bare=yes') }}" style="width:100%;height:540px;border:1px solid var(--oh-border);border-radius:10px;background:var(--oh-sub)"></iframe>
        @else
            <div class="oh-sub oh-muted" style="text-align:center;padding:24px">
                <div>No LibreNMS Custom Map contains devices from <strong>{{ $site['location_name'] }}</strong> yet.</div>
                <div style="display:flex;gap:10px;justify-content:center;align-items:center;flex-wrap:wrap;margin-top:12px">
                    @if($isAdmin)
                        <form method="POST" action="{{ route('ops_hub.sites.custom_map.generate', ['locationId' => $site['location_id']]) }}" style="margin:0">
                            @csrf
                            <button type="submit" class="btn btn-primary btn-sm"><i class="fa fa-magic"></i> Auto-Generate Custom Map from LLDP</button>
                        </form>
                    @endif
                    @if($isAdmin && !empty($site['all_custom_maps']))
                        <form method="POST" action="{{ route('ops_hub.sites.custom_map.link', ['locationId' => $site['location_id']]) }}" style="display:inline-flex;gap:6px;align-items:center;margin:0">
                            @csrf
                            <select name="custom_map_id" class="form-control input-sm" style="width:220px">
                                @foreach($site['all_custom_maps'] as $am)
                                    <option value="{{ $am['id'] }}">{{ $am['name'] }}</option>
                                @endforeach
                            </select>
                            <button type="submit" class="btn btn-default btn-sm">Link Existing Map</button>
                        </form>
                    @endif
                </div>
            </div>
        @endif
    </div>

    {{-- Mode 2: Logical Role & Area SVG --}}
    @php
        $cores = $topo['cores'] ?? [];
        $zones = $topo['zones'] ?? [];
        $wanC = $colorMap[$topo['wan']['status'] ?? 'healthy'] ?? ['fill' => '#334155', 'stroke' => '#64748b'];
        $svgW = 880; $svgH = 300;
    @endphp
    <div id="ohTopo-logical" class="oh-sub" style="text-align:center;overflow-x:auto;{{ count($customMaps) === 0 ? '' : 'display:none' }}">
        <svg id="ohLogicalSvg" viewBox="0 0 {{ $svgW }} {{ $svgH }}" style="max-width:100%;height:auto;max-height:300px">
            <rect x="340" y="14" width="200" height="44" rx="10" fill="#2c3545" stroke="{{ $wanC['stroke'] }}" stroke-width="2" />
            <text x="440" y="41" text-anchor="middle" fill="#f8fafc" font-size="15" font-weight="600">WAN / Firewall</text>
            <line x1="440" y1="58" x2="440" y2="88" stroke="#64748b" stroke-width="2" />

            @if(count($cores) > 0)
                @php
                    $cCount = count($cores); $cW = 170; $cGap = 50;
                    $cTot = ($cCount * $cW) + (($cCount - 1) * $cGap);
                    $cStart = (int) (($svgW - $cTot) / 2);
                    $firstCX = $cStart + (int) ($cW / 2); $lastCX = $cStart + $cTot - (int) ($cW / 2);
                @endphp
                @if($cCount > 1)<line x1="{{ $firstCX }}" y1="88" x2="{{ $lastCX }}" y2="88" stroke="#64748b" stroke-width="2" />@endif
                @foreach($cores as $i => $core)
                    @php $cx = $cStart + $i * ($cW + $cGap); $mid = $cx + (int) ($cW / 2); $cc = $colorMap[$core['status']] ?? $colorMap['healthy']; @endphp
                    <line x1="{{ $mid }}" y1="88" x2="{{ $mid }}" y2="108" stroke="#64748b" stroke-width="2" />
                    <g style="cursor:pointer" onclick="window.openOpsHubDeviceActions({{ (int) $core['device_id'] }})">
                        <rect x="{{ $cx }}" y="108" width="{{ $cW }}" height="50" rx="10" fill="{{ $cc['fill'] }}" stroke="{{ $cc['stroke'] }}" stroke-width="2" />
                        <text x="{{ $mid }}" y="138" text-anchor="middle" fill="#f8fafc" font-size="14" font-weight="600">{{ $core['label'] }}</text>
                    </g>
                    <line x1="{{ $mid }}" y1="158" x2="{{ $mid }}" y2="190" stroke="#64748b" stroke-width="2" />
                @endforeach
                <line x1="{{ $firstCX }}" y1="190" x2="{{ $lastCX }}" y2="190" stroke="#64748b" stroke-width="2" />
            @endif

            @if(count($zones) > 0)
                @php
                    $zCount = count($zones); $zW = min(185, (int) floor(($svgW - 60 - ($zCount - 1) * 16) / max(1, $zCount))); $zGap = 16;
                    $zTot = ($zCount * $zW) + (($zCount - 1) * $zGap); $zStart = (int) (($svgW - $zTot) / 2);
                    $zBusY = count($cores) > 0 ? 190 : 88;
                    $firstZX = $zStart + (int) ($zW / 2); $lastZX = $zStart + $zTot - (int) ($zW / 2);
                @endphp
                <line x1="{{ $firstZX }}" y1="{{ $zBusY }}" x2="{{ $lastZX }}" y2="{{ $zBusY }}" stroke="#64748b" stroke-width="2" />
                @foreach($zones as $j => $z)
                    @php $zx = $zStart + $j * ($zW + $zGap); $zMid = $zx + (int) ($zW / 2); $zc = $colorMap[$z['status']] ?? $colorMap['healthy']; @endphp
                    <line x1="{{ $zMid }}" y1="{{ $zBusY }}" x2="{{ $zMid }}" y2="218" stroke="#64748b" stroke-width="2" />
                    <rect x="{{ $zx }}" y="218" width="{{ $zW }}" height="62" rx="10" fill="{{ $zc['fill'] }}" stroke="{{ $zc['stroke'] }}" stroke-width="2" />
                    <text x="{{ $zMid }}" y="244" text-anchor="middle" fill="#f8fafc" font-size="14" font-weight="600">{{ $z['name'] }}</text>
                    <text x="{{ $zMid }}" y="265" text-anchor="middle" fill="#cbd5e1" font-size="12">{{ $z['online'] }}/{{ $z['count'] }} up{{ $z['down'] > 0 ? ' · '.$z['down'].' down' : '' }}</text>
                @endforeach
            @endif
        </svg>
    </div>

    {{-- Mode 3: Site-Scoped Interactive Hierarchical LLDP/CDP Topology + Searchable Adjacency Table --}}
    <div id="ohTopo-discovered" style="display:none">
        @php
            $lgNodes = $lldpGraph['nodes'] ?? [];
            $lgEdges = $lldpGraph['edges'] ?? [];
            $lgAdj = $lldpGraph['adjacencies'] ?? [];
            $lgW = (int) ($lldpGraph['width'] ?? 860);
            $lgH = (int) ($lldpGraph['height'] ?? 260);
        @endphp
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:10px">
            @php $inferredCnt = count(array_filter($lgEdges, static fn (array $e): bool => ! empty($e['inferred']))); @endphp
            <div class="oh-muted" style="font-size:12px">
                Site-scoped LLDP/CDP topology: <strong>{{ count($lgNodes) }}</strong> nodes · <strong>{{ count($lgEdges) }}</strong> links
                @if($inferredCnt > 0) · <span class="oh-badge oh-b-info" style="font-size:10px;padding:1px 6px">{{ $inferredCnt }} via MAC/ARP</span>@endif
                (click any device for actions)
            </div>
            <div style="display:flex;gap:6px;align-items:center">
                <button type="button" class="btn btn-xs btn-default" onclick="ohZoomLldp(0.15)"><i class="fa fa-search-plus"></i></button>
                <button type="button" class="btn btn-xs btn-default" onclick="ohZoomLldp(-0.15)"><i class="fa fa-search-minus"></i></button>
                <button type="button" class="btn btn-xs btn-default" onclick="ohZoomLldp(0)">Reset</button>
                @if($isAdmin && count($lgNodes) > 0)
                    <form method="POST" action="{{ route('ops_hub.sites.custom_map.generate', ['locationId' => $site['location_id']]) }}" style="margin:0" onsubmit="return confirm('Auto-generate a native LibreNMS Custom Map from this site LLDP/CDP layout?')">
                        @csrf
                        <button type="submit" class="btn btn-xs btn-primary"><i class="fa fa-magic"></i> Auto-Generate Custom Map</button>
                    </form>
                @endif
            </div>
        </div>

        @if(count($lgNodes) === 0 || count($lgEdges) === 0)
            <div class="oh-sub oh-muted" style="text-align:center;padding:24px">
                No active LLDP/CDP neighbor links discovered in LibreNMS <code>links</code> table for <strong>{{ $site['location_name'] }}</strong> yet.
            </div>
        @else
            @php
                $isDarkMap = ($mapTheme ?? 'light') === 'dark';
                $svgSubtitle = (string) ($siteSubtitle ?? \LibreNMS\Plugins\OpsHub\Services\CustomMapBlueprintKit::formatSiteSubtitle($siteMeta ?? null));
                $pillBg = $isDarkMap ? '#1e293b' : '#ffffff';
                $pillDownBg = $isDarkMap ? '#450a0a' : '#fef2f2';
                $pillTxt = $isDarkMap ? '#f1f5f9' : '#1e293b';
                $pillDownTxt = $isDarkMap ? '#fca5a5' : '#dc2626';
                $portBg = $isDarkMap ? '#0f172a' : '#ffffff';
                $portStroke = $isDarkMap ? '#475569' : '#cbd5e1';
                $portTxt = $isDarkMap ? '#e2e8f0' : '#334155';
                $cardBg = $isDarkMap ? '#1e293b' : '#ffffff';
                $cardDefaultStroke = $isDarkMap ? '#334155' : '#cbd5e1';
                $cardTitleTxt = $isDarkMap ? '#f1f5f9' : '#0f172a';
                $cardDownTxt = $isDarkMap ? '#f87171' : '#b91c1c';
                $cardBadgeTxt = $isDarkMap ? '#94a3b8' : '#64748b';
                $evLayers = \LibreNMS\Plugins\OpsHub\Services\TopologyEvidenceLayerService::LAYERS;
                $activeLayers = (array) ($lldpGraph['active_layers'] ?? \LibreNMS\Plugins\OpsHub\Services\TopologyEvidenceLayerService::defaultLayers());
                $layerCounts = (array) ($lldpGraph['layer_counts'] ?? []);
            @endphp

            {{-- Selectable Topology Evidence Layers Bar (9) --}}
            <div id="ohLayerBar" class="oh-sub" style="margin-bottom:10px;padding:8px 10px;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
                <div style="display:flex;align-items:center;gap:5px;flex-wrap:wrap">
                    <span class="oh-muted" style="font-size:11px;font-weight:700;text-transform:uppercase;margin-right:4px">Evidence layers:</span>
                    @foreach($evLayers as $lKey => $lMeta)
                        @php $isOn = in_array($lKey, $activeLayers, true); @endphp
                        <button type="button"
                                class="btn btn-xs {{ $isOn ? 'btn-primary' : 'btn-default' }}"
                                data-oh-layer="{{ $lKey }}"
                                data-active="{{ $isOn ? '1' : '0' }}"
                                title="{{ $lMeta['description'] }}">
                            {{ $lMeta['label'] }}@if(($layerCounts[$lKey] ?? 0) > 0) <span style="opacity:.8">({{ (int) $layerCounts[$lKey] }})</span>@endif
                        </button>
                    @endforeach
                </div>
                <div class="oh-muted" style="font-size:10.5px;display:flex;gap:10px;flex-wrap:wrap;align-items:center">
                    <span><strong style="color:#16a34a">&mdash;</strong> Confirmed</span>
                    <span><strong style="color:#16a34a">- -</strong> Inferred</span>
                    <span><strong style="color:#94a3b8">&middot;&middot;&middot;</strong> Documented</span>
                    <span><span class="oh-dot oh-dot-crit"></span> Problem</span>
                    <span><span class="oh-dot oh-dot-warn"></span> Degraded / SPOF</span>
                    <span><span class="oh-dot oh-dot-muted"></span> Unknown</span>
                    <span><span class="oh-dot" style="background:#3b82f6"></span> Path / Changed</span>
                </div>
            </div>

            <div class="oh-sub" style="overflow:auto;max-height:540px;margin-bottom:12px;text-align:center;border-radius:10px;padding:12px;{{ $isDarkMap ? 'background:#0b1220' : '' }}">
                <svg id="ohLldpSvg" viewBox="0 0 {{ $lgW }} {{ $lgH }}" style="width:100%;max-width:{{ $lgW }}px;height:auto;transition:transform .12s;transform-origin:top center">
                    {{-- Architectural Blueprint Background (Header Banner, Nautobot Subtitle, Numbered Tier Swimlanes & Utilization Legend) --}}
                    {!! \LibreNMS\Plugins\OpsHub\Services\CustomMapBlueprintKit::renderBackgroundInnerSvg((string) ($site['location_name'] ?? 'Site'), $lldpGraph, $svgSubtitle, $isDarkMap ? 'dark' : 'light') !!}

                    {{-- Aggregated LLDP/CDP Links (Smooth Cubic Bezier & Arched Peer Paths + Near-Device Port Tags) --}}
                    @foreach($lgEdges as $e)
                        @php
                            $uPct = (float) ($e['util_pct'] ?? 0);
                            $isDownEdge = ($e['status'] ?? 'up') === 'down';
                            $isInferred = ! empty($e['inferred']);
                            $isDocOnly = ! empty($e['documented_only']);
                            $evKind = (string) ($e['evidence_kind'] ?? ($isDocOnly ? 'physical' : ($isInferred ? 'inferred' : 'discovered')));
                            $isLogical = ! empty($e['lag_logical']) || ((int) ($e['link_count'] ?? 1) > 1) || ((int) ($e['lag_member_count'] ?? 1) > 1);
                            $isSpof = ! empty($e['is_spof_bridge']);
                            $vl = is_array($e['visual_layer'] ?? null) ? $e['visual_layer'] : null;
                            $eCol = $vl['stroke_color'] ?? ($isDownEdge
                                ? '#ef4444'
                                : ($uPct >= 75 || ($e['status'] ?? '') === 'degraded' ? '#f97316' : (($e['status'] ?? '') === 'unknown' ? '#94a3b8' : '#16a34a')));
                            $dashAttr = $vl !== null
                                ? ($vl['stroke_dash'] !== '' ? 'stroke-dasharray="'.$vl['stroke_dash'].'"' : '')
                                : ($isDocOnly ? 'stroke-dasharray="2,4"' : ($isInferred ? 'stroke-dasharray="5,4"' : ''));
                            $eVis = ($vl['visible'] ?? true) ? '' : 'display:none';
                            $lx = (int) ($e['label_x'] ?? $e['mx']);
                            $ly = (int) ($e['label_y'] ?? $e['my']);
                            $spdLine = trim((string) ($e['label'] ?? ''));
                            $lblW = max(54, min(138, mb_strlen($spdLine) * 6.6 + 18));
                            $srcPort = trim((string) ($e['source_port_label'] ?? ''));
                            $dstPort = trim((string) ($e['target_port_label'] ?? ''));
                            $srcPos = is_array($e['source_port_pos'] ?? null) ? $e['source_port_pos'] : null;
                            $dstPos = is_array($e['target_port_pos'] ?? null) ? $e['target_port_pos'] : null;
                        @endphp
                        <g class="oh-topo-edge"
                           style="{{ $eVis }}"
                           data-evidence="{{ $evKind }}"
                           data-logical="{{ $isLogical ? '1' : '0' }}"
                           data-spof="{{ $isSpof ? '1' : '0' }}"
                           data-status="{{ (string) ($e['status'] ?? 'up') }}"
                           data-incident="{{ in_array('incident', (array) ($vl['tags'] ?? []), true) ? '1' : '0' }}"
                           data-op-color="{{ $isDownEdge ? '#ef4444' : ($uPct >= 75 || ($e['status'] ?? '') === 'degraded' ? '#f97316' : (($e['status'] ?? '') === 'unknown' ? '#94a3b8' : '#16a34a')) }}">
                            <title>{{ $e['tooltip'] }}</title>
                            @if(!empty($e['svg_path']))
                                <path class="oh-edge-stroke" d="{{ $e['svg_path'] }}" fill="none" stroke="{{ $eCol }}" stroke-width="{{ $e['link_count'] > 1 ? 3.5 : 2.2 }}" stroke-linecap="round" {!! $dashAttr !!} />
                            @else
                                <line class="oh-edge-stroke" x1="{{ $e['x1'] }}" y1="{{ $e['y1'] }}" x2="{{ $e['x2'] }}" y2="{{ $e['y2'] }}"
                                      stroke="{{ $eCol }}" stroke-width="{{ $e['link_count'] > 1 ? 3.5 : 2.2 }}" {!! $dashAttr !!} />
                            @endif
                            @if($spdLine !== '')
                                <rect class="oh-edge-pill" x="{{ $lx - (int) ($lblW / 2) }}" y="{{ $ly - 10 }}" width="{{ $lblW }}" height="20" rx="10" fill="{{ $isDownEdge ? $pillDownBg : $pillBg }}" stroke="{{ $eCol }}" stroke-width="{{ $isDownEdge ? '1.5' : '1.2' }}" />
                                <text x="{{ $lx }}" y="{{ $ly + 3.5 }}" text-anchor="middle" fill="{{ $isDownEdge ? $pillDownTxt : $pillTxt }}" font-size="9.5" font-weight="{{ $isDownEdge ? '700' : '600' }}">{{ $spdLine }}</text>
                            @endif
                            @if($srcPort !== '' && $srcPos !== null)
                                @php $spW = max(34, min(92, mb_strlen($srcPort) * 5.6 + 10)); @endphp
                                <rect x="{{ (int) $srcPos['x'] - (int) ($spW / 2) }}" y="{{ (int) $srcPos['y'] - 8 }}" width="{{ $spW }}" height="16" rx="4" fill="{{ $portBg }}" stroke="{{ $portStroke }}" stroke-width="1" />
                                <text x="{{ (int) $srcPos['x'] }}" y="{{ (int) $srcPos['y'] + 3 }}" text-anchor="middle" fill="{{ $portTxt }}" font-size="8.5" font-weight="700">{{ $srcPort }}</text>
                            @endif
                            @if($dstPort !== '' && $dstPos !== null)
                                @php $dpW = max(34, min(92, mb_strlen($dstPort) * 5.6 + 10)); @endphp
                                <rect x="{{ (int) $dstPos['x'] - (int) ($dpW / 2) }}" y="{{ (int) $dstPos['y'] - 8 }}" width="{{ $dpW }}" height="16" rx="4" fill="{{ $portBg }}" stroke="{{ $portStroke }}" stroke-width="1" />
                                <text x="{{ (int) $dstPos['x'] }}" y="{{ (int) $dstPos['y'] + 3 }}" text-anchor="middle" fill="{{ $portTxt }}" font-size="8.5" font-weight="700">{{ $dstPort }}</text>
                            @endif
                        </g>
                    @endforeach

                    {{-- Device Nodes with Modern Circular Medallion Icons (Light & Dark Theme Aware) --}}
                    @foreach($lgNodes as $n)
                        @php
                            $role = (string) ($n['role'] ?? 'access');
                            $rs = is_array($n['role_style'] ?? null)
                                ? $n['role_style']
                                : \LibreNMS\Plugins\OpsHub\Services\SiteLldpTopologyService::nodeStyleForRole($role);
                            $stDot = match($n['status']) {
                                'critical' => '#dc2626',
                                'degraded' => '#f59e0b',
                                'external' => '#64748b',
                                default => '#16a34a',
                            };
                            $strokeCol = $n['status'] === 'critical' ? '#dc2626' : ($n['status'] === 'degraded' ? '#f59e0b' : $cardDefaultStroke);
                            $nvl = is_array($n['visual_layer'] ?? null) ? $n['visual_layer'] : [];
                        @endphp
                        <g class="oh-topo-node"
                           data-status="{{ (string) ($n['status'] ?? 'healthy') }}"
                           data-incident="{{ !empty($nvl['in_incident']) ? '1' : '0' }}"
                           data-changed="{{ !empty($nvl['recently_changed']) ? '1' : '0' }}"
                           data-default-stroke="{{ $strokeCol }}"
                           style="cursor:{{ !empty($n['device_id']) ? 'pointer' : 'default' }}"
                           @if(!empty($n['device_id'])) onclick="window.openOpsHubDeviceActions({{ (int) $n['device_id'] }})" @endif>
                            <title>{{ $n['hostname'] }} ({{ $rs['badge'] }}){{ $n['external'] ? ' · Upstream / External' : '' }}</title>
                            <rect class="oh-node-card" x="{{ $n['x'] }}" y="{{ $n['y'] }}" width="{{ $n['w'] }}" height="{{ $n['h'] }}" rx="10"
                                  fill="{{ $cardBg }}" stroke="{{ $strokeCol }}" stroke-width="{{ $n['status'] === 'critical' ? 2.5 : 1.5 }}"
                                  @if(!empty($n['external'])) stroke-dasharray="5,3" @endif />
                            <svg x="{{ (int) $n['x'] + 8 }}" y="{{ (int) $n['cy'] - 19 }}" width="38" height="38" viewBox="0 0 64 64">
                                {!! \LibreNMS\Plugins\OpsHub\Services\CustomMapBlueprintKit::iconInnerForRole($role) !!}
                            </svg>
                            <circle cx="{{ $n['x'] + $n['w'] - 11 }}" cy="{{ $n['y'] + 11 }}" r="4" fill="{{ $stDot }}" stroke="{{ $cardBg }}" stroke-width="1.2" />
                            <text x="{{ $n['x'] + 54 }}" y="{{ $n['y'] + 24 }}" text-anchor="start" fill="{{ $n['status'] === 'critical' ? $cardDownTxt : $cardTitleTxt }}" font-size="11.5" font-weight="700">{{ $n['label'] }}</text>
                            <text x="{{ $n['x'] + 54 }}" y="{{ $n['y'] + 40 }}" text-anchor="start" fill="{{ $cardBadgeTxt }}" font-size="9.5" font-weight="600">{{ $rs['badge'] }}</text>
                        </g>
                    @endforeach
                </svg>
            </div>

            {{-- Interactive Topology Time Travel & Failure Impact Simulation Panels --}}
            <div class="row" style="margin-bottom:12px">
                {{-- Topology Time Travel --}}
                <div class="col-md-6">
                    <div class="oh-sub" style="height:100%">
                        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:6px;margin-bottom:8px">
                            <strong style="font-size:12.5px"><i class="fa fa-history" style="color:#60a5fa"></i> Topology Time Travel</strong>
                            @if($isAdmin)
                                <button type="button" class="btn btn-xs btn-default" id="ohTopoSnapBtn"><i class="fa fa-camera"></i> Capture Snapshot</button>
                            @endif
                        </div>
                        <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:8px">
                            <select id="ohTopoTimeSelect" class="form-control input-sm" style="flex:1;min-width:180px">
                                <option value="preset:current">Current topology (live)</option>
                                <option value="preset:before_incident">Before an incident</option>
                                <option value="preset:during_incident">During an incident</option>
                                <option value="preset:after_remediation">After remediation</option>
                                <option value="preset:before_change">Before a planned change</option>
                                @foreach($topologySnapshots ?? [] as $tsnap)
                                    <option value="snap:{{ $tsnap['id'] }}">{{ $tsnap['captured_at'] }} — {{ $tsnap['label'] ?: $tsnap['trigger_type'] }} ({{ (int) $tsnap['edge_count'] }} links)</option>
                                @endforeach
                            </select>
                            <button type="button" class="btn btn-xs btn-primary" id="ohTopoDiffBtn">Compare</button>
                        </div>
                        <div id="ohTopoTimeResult" class="oh-muted" style="font-size:12px">
                            {{ count($topologySnapshots ?? []) }} stored snapshot(s) (retention {{ (int) (\LibreNMS\Plugins\OpsHub\Services\SettingsStore::all()['topology_snapshot_retention_days'] ?? 30) }}d). Select a point in time to highlight topology changes.
                        </div>
                    </div>
                </div>

                {{-- Failure Impact Simulation (Semaphore Deployment Planning) --}}
                <div class="col-md-6">
                    <div class="oh-sub" style="height:100%">
                        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:6px;margin-bottom:8px">
                            <strong style="font-size:12.5px"><i class="fa fa-bolt" style="color:#f59e0b"></i> Failure Impact Simulation</strong>
                            <span class="oh-muted" style="font-size:11px">Blast radius &amp; Semaphore precheck</span>
                        </div>
                        <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:8px">
                            <select id="ohFailTargetSelect" class="form-control input-sm" style="flex:1;min-width:180px">
                                <option value="">Select device or link to fail…</option>
                                @if(!empty($simulationTargets['devices']))
                                    <optgroup label="Devices">
                                        @foreach($simulationTargets['devices'] as $sd)
                                            <option value="device:{{ $sd['id'] }}">{{ $sd['label'] }} ({{ $sd['role'] }})</option>
                                        @endforeach
                                    </optgroup>
                                @endif
                                @if(!empty($simulationTargets['links']))
                                    <optgroup label="Links &amp; LAG Members">
                                        @foreach($simulationTargets['links'] as $sl)
                                            <option value="link:{{ $sl['id'] }}">{{ $sl['label'] }}{{ $sl['is_lag_member'] ? ' [LAG]' : '' }}</option>
                                        @endforeach
                                    </optgroup>
                                @endif
                            </select>
                            <button type="button" class="btn btn-xs btn-warning" id="ohFailSimBtn">Simulate</button>
                        </div>
                        <div id="ohFailSimResult" class="oh-muted" style="font-size:12px">
                            Preview isolated switches, reduced LAG capacity, potentially affected endpoints, and topology confidence before maintenance.
                        </div>
                    </div>
                </div>
            </div>

            {{-- Searchable LLDP/CDP Neighbor Table --}}
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px">
                <strong style="font-size:12.5px">Discovered LLDP/CDP Adjacencies ({{ count($lgAdj) }})</strong>
                <input type="text" id="ohLldpSearch" class="form-control input-sm" placeholder="Filter switch, port, or status..." style="width:240px">
            </div>
            <div class="table-responsive" style="max-height:260px;overflow-y:auto">
                <table class="table table-condensed table-hover" id="ohLldpTable" style="margin:0;font-size:12px">
                    <thead><tr class="oh-muted"><th>Local Switch : Port</th><th>Remote Neighbor : Port</th><th>Proto</th><th>Speed / Util</th><th>Status</th></tr></thead>
                    <tbody>
                        @foreach($lgAdj as $adj)
                            <tr data-q="{{ strtolower($adj['local_host'].' '.$adj['local_port'].' '.$adj['remote_host'].' '.$adj['remote_port'].' '.$adj['status']) }}">
                                <td><a href="javascript:void(0)" onclick="window.openOpsHubDeviceActions({{ (int) $adj['local_device_id'] }})"><strong>{{ $adj['local_host'] }}</strong></a> : <code>{{ $adj['local_port'] }}</code></td>
                                <td>
                                    @if(!empty($adj['remote_device_id']))
                                        <a href="javascript:void(0)" onclick="window.openOpsHubDeviceActions({{ (int) $adj['remote_device_id'] }})"><strong>{{ $adj['remote_host'] }}</strong></a>
                                    @else
                                        <strong>{{ $adj['remote_host'] }}</strong>
                                    @endif
                                    @if(!empty($adj['remote_port'])) : <code>{{ $adj['remote_port'] }}</code> @endif
                                    @if(!empty($adj['external'])) <span class="oh-badge oh-b-muted" style="font-size:10px">Upstream</span> @endif
                                </td>
                                <td class="oh-muted">
                                    @if(in_array(strtoupper((string) ($adj['protocol'] ?? '')), ['FDB', 'ARP+FDB', 'ARP'], true))
                                        @php
                                            $infConf = (string) ($adj['inferred_confidence'] ?? '');
                                            $infFresh = (string) ($adj['inferred_freshness'] ?? '');
                                            $infReason = (string) ($adj['inferred_reason'] ?? 'Inferred from switch MAC/ARP table (no LLDP/CDP)');
                                        @endphp
                                        <span class="oh-badge oh-b-info" style="font-size:10px" title="{{ $infReason }}">{{ $adj['protocol'] }}</span>
                                        @if($infConf !== '' && $infConf !== 'high')
                                            <span class="oh-badge {{ $infConf === 'low' ? 'oh-b-warn' : 'oh-b-muted' }}" style="font-size:9.5px" title="{{ $infReason }}">{{ $infConf }}</span>
                                        @endif
                                        @if($infFresh === 'stale')
                                            <span class="oh-badge oh-b-warn" style="font-size:9.5px" title="FDB observation is stale">stale</span>
                                        @endif
                                    @else
                                        {{ $adj['protocol'] }}
                                    @endif
                                </td>
                                <td>{{ $adj['speed_label'] ?: '—' }}@if($adj['util_pct'] > 0) · {{ $adj['util_pct'] }}%@endif</td>
                                <td>
                                    <span class="oh-badge {{ $adj['status'] === 'down' ? 'oh-b-crit' : ($adj['status'] === 'degraded' ? 'oh-b-warn' : ($adj['status'] === 'unknown' ? 'oh-b-muted' : 'oh-b-ok')) }}">{{ ucfirst($adj['status']) }}</span>
                                    @if($adj['errors'] > 0)<span class="text-danger" style="font-size:11px"> {{ (int) $adj['errors'] }} err</span>@endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        @php
            $ambigFdb = $lldpGraph['ambiguous_attachments'] ?? [];
            $histFdb = $lldpGraph['historical_fdb_observations'] ?? [];
        @endphp
        @if(!empty($ambigFdb))
            <div class="oh-sub" style="margin-top:12px;border-left:3px solid #f59e0b;padding:10px 12px">
                <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:6px;margin-bottom:6px">
                    <strong style="font-size:12.5px"><i class="fa fa-exclamation-triangle text-warning"></i> Ambiguous FDB/ARP Attachments ({{ count($ambigFdb) }})</strong>
                    <span class="oh-muted" style="font-size:11.5px">Competing ports tied — physical links withheld rather than guessed</span>
                </div>
                <div class="table-responsive">
                    <table class="table table-condensed" style="margin:0;font-size:12px">
                        <thead><tr class="oh-muted"><th>Unlinked Device</th><th>Candidate #1 (Best)</th><th>Candidate #2</th><th>Delta</th><th>Freshness</th></tr></thead>
                        <tbody>
                            @foreach($ambigFdb as $amb)
                                @php $b1 = $amb['best'] ?? []; $b2 = $amb['second_best'] ?? []; @endphp
                                <tr>
                                    <td><a href="javascript:void(0)" onclick="window.openOpsHubDeviceActions({{ (int) ($amb['device_id'] ?? 0) }})"><strong>{{ $amb['hostname'] ?? '' }}</strong></a></td>
                                    <td><strong>{{ $b1['hostname'] ?? '' }}</strong> : <code>{{ $b1['port'] ?? '' }}</code> <span class="oh-muted">(score {{ (int) ($b1['score'] ?? 0) }}, {{ (int) ($b1['mac_count'] ?? 0) }} MAC, {{ $b1['port_state'] ?? 'unknown' }})</span></td>
                                    <td><strong>{{ $b2['hostname'] ?? '' }}</strong> : <code>{{ $b2['port'] ?? '' }}</code> <span class="oh-muted">(score {{ (int) ($b2['score'] ?? 0) }}, {{ (int) ($b2['mac_count'] ?? 0) }} MAC, {{ $b2['port_state'] ?? 'unknown' }})</span></td>
                                    <td><span class="oh-badge oh-b-warn">&Delta;{{ (int) ($amb['score_delta'] ?? 0) }}</span></td>
                                    <td class="oh-muted">{{ $amb['freshness'] ?? 'unknown' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        @if(!empty($histFdb))
            <details class="oh-sub" style="margin-top:10px;padding:8px 12px">
                <summary style="cursor:pointer;font-size:12px;font-weight:600" class="oh-muted">
                    <i class="fa fa-history"></i> Historical FDB Sightings Excluded From Current Topology ({{ count($histFdb) }}) — kept for incident troubleshooting
                </summary>
                <div class="table-responsive" style="margin-top:8px">
                    <table class="table table-condensed" style="margin:0;font-size:11.5px">
                        <thead><tr class="oh-muted"><th>Device</th><th>Last Seen Switch : Port</th><th>MAC</th><th>Port State</th><th>Observed</th></tr></thead>
                        <tbody>
                            @foreach(array_slice($histFdb, 0, 25) as $hf)
                                <tr>
                                    <td><a href="javascript:void(0)" onclick="window.openOpsHubDeviceActions({{ (int) ($hf['device_id'] ?? 0) }})"><strong>{{ $hf['hostname'] ?? '' }}</strong></a></td>
                                    <td><strong>{{ $hf['switch_hostname'] ?? '' }}</strong> : <code>{{ $hf['port'] ?? '' }}</code></td>
                                    <td><code>{{ $hf['mac'] ?? '' }}</code></td>
                                    <td><span class="oh-badge {{ ($hf['port_state'] ?? '') === 'up' ? 'oh-b-ok' : (($hf['port_state'] ?? '') === 'down' ? 'oh-b-crit' : 'oh-b-muted') }}">{{ $hf['port_state'] ?? 'unknown' }}</span></td>
                                    <td class="oh-muted">{{ $hf['updated_at'] ?? '—' }} ({{ (int) round(((int) ($hf['age_seconds'] ?? 0)) / 60) }}m ago)</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </details>
        @endif
    </div>

    {{-- Mode 4: Site-Scoped Device Dependencies --}}
    <div id="ohTopo-dependencies" style="display:none">
        @php $deps = $lldpGraph['dependencies'] ?? []; @endphp
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px">
            <span class="oh-muted" style="font-size:12px">Parent-child dependencies configured for <strong>{{ $site['location_name'] }}</strong> ({{ count($deps) }})</span>
            <a href="/device-dependencies" target="_blank" class="btn btn-xs btn-default">Manage Dependencies in LibreNMS &nearr;</a>
        </div>
        @if(empty($deps))
            <div class="oh-sub oh-muted" style="text-align:center;padding:20px">No explicit parent-child device dependencies configured in LibreNMS for this site yet.</div>
        @else
            <table class="table table-condensed" style="margin:0;font-size:12.5px">
                <thead><tr class="oh-muted"><th>Parent (Upstream)</th><th></th><th>Child (Downstream)</th><th>Child Status</th></tr></thead>
                <tbody>
                    @foreach($deps as $dp)
                        <tr>
                            <td><a href="javascript:void(0)" onclick="window.openOpsHubDeviceActions({{ (int) $dp['parent_id'] }})"><strong>{{ $dp['parent_host'] }}</strong></a></td>
                            <td class="oh-muted">&rarr;</td>
                            <td><a href="javascript:void(0)" onclick="window.openOpsHubDeviceActions({{ (int) $dp['child_id'] }})"><strong>{{ $dp['child_host'] }}</strong></a></td>
                            <td><span class="oh-badge {{ $dp['child_status'] ? 'oh-b-ok' : 'oh-b-crit' }}">{{ $dp['child_status'] ? 'Online' : 'Down' }}</span></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>
    {{-- Logical vs Discovered Topology Compliance Drift Check (4.3) --}}
    @if(!empty($topologyDrift['has_curated_map']))
        <div class="oh-sub" style="margin-top:10px;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;font-size:12px">
            <div>
                <strong>Logical Map vs Discovered LLDP Compliance:</strong>
                @if(!empty($topologyDrift['in_sync']))
                    <span class="oh-badge oh-b-ok">100% In Sync</span>
                @else
                    <span class="oh-badge oh-b-warn">{{ number_format((float) ($topologyDrift['compliance_pct'] ?? 0), 1) }}% Match</span>
                    @if(!empty($topologyDrift['undocumented_devices']))
                        <span class="oh-muted" style="margin-left:6px">{{ count($topologyDrift['undocumented_devices']) }} discovered device(s) missing from curated map</span>
                    @endif
                    @if(!empty($topologyDrift['missing_from_discovery']))
                        <span class="oh-muted" style="margin-left:6px">· {{ count($topologyDrift['missing_from_discovery']) }} map node(s) absent from live LLDP</span>
                    @endif
                @endif
            </div>
            <span class="oh-muted">Curated Custom Map vs Observed LLDP/CDP</span>
        </div>
    @endif
</div>

{{-- Site Operational Drill-Down Tabs --}}
<div class="oh-card" id="ohSiteDrilldown">
    <ul class="nav nav-tabs" id="ohSiteTabs" style="margin-bottom:12px">
        <li class="active"><a href="#tab-devices" data-local="devices">Devices ({{ count($site['devices']) }})</a></li>
        <li><a href="#tab-lan" data-local="lan">LAN Health ({{ (int) ($siteLanHealth['operational_total'] ?? 0) }})</a></li>
        <li><a href="#tab-redundancy" data-local="redundancy">Redundancy ({{ (int) ($siteRedundancy['total_findings'] ?? 0) }})</a></li>
        <li><a href="#tab-endpoints" data-local="endpoints"><i class="fa fa-crosshairs"></i> Endpoints</a></li>
        <li><a href="#tab-path" data-local="path"><i class="fa fa-random"></i> Path Explorer</a></li>
        <li><a href="#tab-ai" data-local="ai"><i class="fa fa-magic"></i> Investigation ({{ count($siteInvestigations ?? []) }})</a></li>
        <li><a href="#tab-async" data-section="wan">WAN &amp; BGP</a></li>
        <li><a href="#tab-async" data-section="traffic">Traffic</a></li>
        <li><a href="#tab-async" data-section="incidents">Incidents ({{ (int) ($ck['active_incidents_count'] ?? 0) }})</a></li>
        <li><a href="#tab-async" data-section="changes">Changes ({{ (int) ($ck['recent_changes_24h'] ?? 0) }})</a></li>
        <li><a href="#tab-async" data-section="compliance">Compliance</a></li>
        <li><a href="#tab-async" data-section="security">Firmware &amp; Security</a></li>
        <li><a href="#tab-async" data-section="contacts">Apps &amp; Contacts</a></li>
    </ul>

    <div id="ohTabDevices">
        <div class="table-responsive">
            <table class="table table-condensed table-hover" style="margin:0">
                <thead><tr class="oh-muted"><th>Hostname</th><th>Status</th><th>OS / Version</th><th>Hardware</th><th>Alerts</th><th style="text-align:right">Actions</th></tr></thead>
                <tbody>
                    @foreach($site['devices'] as $d)
                        <tr style="{{ !empty($d['disabled']) ? 'opacity:.55' : '' }}">
                            <td><a href="/device/{{ (int) $d['device_id'] }}"><strong>{{ $d['hostname'] }}</strong></a> <span class="oh-muted" style="font-size:11px">{{ $d['ip'] !== $d['hostname'] ? $d['ip'] : '' }}</span></td>
                            <td>
                                @if(!empty($d['disabled']))
                                    <span class="oh-badge oh-b-muted">Disabled</span>
                                @elseif(!empty($d['ignore']))
                                    <span class="oh-badge oh-b-muted">Ignored</span>
                                @elseif($d['status'])
                                    <span class="oh-badge oh-b-ok">Online</span>
                                @else
                                    <span class="oh-badge oh-b-crit">Down</span>
                                @endif
                            </td>
                            <td>{{ $d['os'] }} {{ $d['version'] }}</td>
                            <td class="oh-muted">{{ $d['hardware'] ?: '—' }}</td>
                            <td>{{ (int) $d['alerts'] }}</td>
                            <td style="text-align:right">
                                <button type="button" class="btn btn-xs btn-default" onclick="window.openOpsHubDeviceActions({{ (int) $d['device_id'] }})">
                                    <i class="fa fa-bolt"></i> Actions &rsaquo;
                                </button>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    {{-- In-Page Site-Scoped LAN Health Tab (4.3) --}}
    <div id="ohTabLan" style="display:none">
        <div style="display:grid;grid-template-columns:repeat(auto-fill, minmax(175px, 1fr));gap:10px;margin-bottom:12px">
            @foreach($siteLanHealth['summary'] ?? [] as $sm)
                @php
                    $hasT = !empty($sm['has_telemetry']);
                    $sc = !$hasT ? '#64748b' : ($sm['severity'] === 'critical' ? '#ef4444' : ($sm['severity'] === 'warning' ? '#f59e0b' : '#10b981'));
                @endphp
                <div class="oh-sub" style="border-left:3px solid {{ $sc }};padding:10px">
                    <div style="display:flex;justify-content:space-between;align-items:center">
                        <i class="fa {{ $sm['icon'] }}" style="color:{{ $sc }}"></i>
                        <strong style="font-size:20px;color:{{ $sc }}">{{ $hasT ? number_format((int) $sm['count']) : 'N/A' }}</strong>
                    </div>
                    <div style="font-size:12.5px;font-weight:600;margin-top:4px">{{ $sm['label'] }}</div>
                </div>
            @endforeach
        </div>
        @php $anyLanItems = false; @endphp
        @foreach($siteLanHealth['summary'] ?? [] as $sm)
            @php $sitItems = $siteLanHealth['details'][$sm['key']] ?? []; @endphp
            @if(!empty($sitItems))
                @php $anyLanItems = true; @endphp
                <h5 style="font-weight:700;margin:10px 0 6px"><i class="fa {{ $sm['icon'] }}"></i> {{ $sm['label'] }} ({{ (int) $sm['count'] }})</h5>
                <div class="table-responsive" style="margin-bottom:10px">
                    <table class="table table-condensed" style="margin:0;font-size:12.5px">
                        <tbody>
                            @foreach(array_slice($sitItems, 0, 15) as $it)
                                <tr>
                                    <td style="width:200px"><a href="javascript:void(0)" onclick="window.openOpsHubDeviceActions({{ (int) ($it['device_id'] ?? 0) }})"><strong>{{ $it['hostname'] ?? '' }}</strong></a></td>
                                    <td>
                                        @if(!empty($it['normalized_state']))<span class="oh-badge {{ ($it['severity'] ?? '') === 'critical' ? 'oh-b-crit' : 'oh-b-warn' }}">{{ str_replace('_', ' ', (string) $it['normalized_state']) }}</span>@endif
                                        @if(!empty($it['backup_status']))<span class="oh-badge {{ ($it['backup_status'] ?? '') === 'failed' ? 'oh-b-crit' : 'oh-b-warn' }}">{{ ucfirst((string) $it['backup_status']) }}</span>@endif
                                        {{ $it['ifName'] ?? $it['sensor_descr'] ?? '' }}
                                        <span class="oh-muted">{{ $it['message'] ?? '' }}</span>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        @endforeach
        @if(!$anyLanItems)
            <div class="oh-sub text-success"><i class="fa fa-check-circle"></i> Zero active LAN anomalies detected in this site.</div>
        @endif

        {{-- Compact Site-Scoped Proactive LAN Degradation Callout (5.5) --}}
        @if(!empty($siteProactive['findings']))
            <div class="oh-sub" style="margin-top:12px;border-left:3px solid #38bdf8">
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px">
                    <strong style="font-size:12.5px"><i class="fa fa-line-chart" style="color:#38bdf8"></i> Proactive Early Warnings ({{ (int) ($siteProactive['total_findings'] ?? 0) }})</strong>
                    <a href="{{ route('ops_hub.operations.index', ['tab' => 'proactive', 'location_id' => $site['location_id']]) }}" class="btn btn-xs btn-default">Full Trend Analysis &rarr;</a>
                </div>
                @if(!empty($siteProactive['featured_optical']['svg_chart']))
                    <div style="margin:6px 0 8px">{!! $siteProactive['featured_optical']['svg_chart'] !!}</div>
                @endif
                @foreach(array_slice($siteProactive['findings'], 0, 5) as $spf)
                    <div style="font-size:12px;margin-bottom:4px">
                        <span class="oh-badge {{ ($spf['severity'] ?? '') === 'critical' ? 'oh-b-crit' : 'oh-b-warn' }}">{{ $spf['metric_label'] ?? '' }}</span>
                        <strong>{{ $spf['hostname'] ?? '' }}</strong> ({{ $spf['entity'] ?? '' }}): {{ $spf['current_label'] ?? '' }}
                        <span class="oh-muted">&mdash; {{ $spf['recommendation'] ?? '' }}</span>
                    </div>
                @endforeach
            </div>
        @endif
    </div>

    {{-- In-Page Site Redundancy & Resilience Tab (5.3) --}}
    <div id="ohTabRedundancy" style="display:none">
        @php $sr = $siteRedundancy ?? []; $srScore = (int) ($sr['resilience_score'] ?? 100); @endphp
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:10px">
            <div style="font-size:12.5px">
                <strong>Site Resilience Readiness:</strong>
                <span class="oh-badge {{ $srScore >= 90 ? 'oh-b-ok' : ($srScore >= 70 ? 'oh-b-warn' : 'oh-b-crit') }}">{{ $srScore }} / 100</span>
                <span class="oh-muted" style="margin-left:6px">{{ (int) ($sr['checks_passing'] ?? 0) }} / {{ (int) ($sr['checks_evaluated'] ?? 0) }} evaluated checks resilient</span>
            </div>
            <a href="{{ route('ops_hub.operations.index', ['tab' => 'redundancy', 'location_id' => $site['location_id']]) }}" class="btn btn-xs btn-default">Global Redundancy Dashboard &rarr;</a>
        </div>
        <div style="display:grid;grid-template-columns:repeat(auto-fill, minmax(175px, 1fr));gap:8px;margin-bottom:12px">
            @foreach($sr['checks'] ?? [] as $chk)
                @php
                    $cst = (string) ($chk['status'] ?? 'no_telemetry');
                    $cc = match($cst) { 'critical' => '#ef4444', 'degraded' => '#f59e0b', 'resilient' => '#10b981', default => '#64748b' };
                @endphp
                <div class="oh-sub" style="border-left:3px solid {{ $cc }};padding:8px 10px">
                    <div style="display:flex;justify-content:space-between;align-items:center">
                        <i class="fa {{ $chk['icon'] }}" style="color:{{ $cc }}"></i>
                        <strong style="color:{{ $cc }};font-size:18px">{{ $cst === 'no_telemetry' ? 'N/A' : (int) $chk['total'] }}</strong>
                    </div>
                    <div style="font-size:12px;font-weight:600;margin-top:3px">{{ $chk['label'] }}</div>
                </div>
            @endforeach
        </div>
        @if(empty($sr['findings']))
            <div class="oh-sub text-success"><i class="fa fa-check-circle"></i> No redundancy single-points-of-failure detected in {{ $site['location_name'] }}.</div>
        @else
            <div class="table-responsive">
                <table class="table table-condensed" style="margin:0;font-size:12.5px">
                    <thead><tr class="oh-muted"><th>Check</th><th>Device</th><th>Finding</th><th>Details</th><th>Severity</th></tr></thead>
                    <tbody>
                        @foreach($sr['findings'] as $rf)
                            <tr>
                                <td><strong>{{ $rf['check_label'] ?? '' }}</strong></td>
                                <td><a href="javascript:void(0)" onclick="window.openOpsHubDeviceActions({{ (int) ($rf['device_id'] ?? 0) }})"><strong>{{ $rf['hostname'] ?? '' }}</strong></a></td>
                                <td><strong>{{ $rf['summary'] ?? '' }}</strong></td>
                                <td class="oh-muted">{{ $rf['detail'] ?? '' }}</td>
                                <td><span class="oh-badge {{ ($rf['severity'] ?? '') === 'critical' ? 'oh-b-crit' : 'oh-b-warn' }}">{{ ucfirst((string) ($rf['severity'] ?? 'warning')) }}</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    {{-- In-Page Site-Locked Universal Endpoint Investigation Tab (12) --}}
    <div id="ohTabEndpoints" style="display:none">
        <form id="ohSiteEpForm" style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px">
            <input type="text" id="ohSiteEpQuery" class="form-control input-sm" style="flex:1;min-width:260px" placeholder="IP, MAC, hostname, username, serial/inventory ID, or interface description in {{ $site['location_name'] }}…" required>
            <input type="number" id="ohSiteEpVlan" class="form-control input-sm" style="width:100px" placeholder="VLAN">
            <input type="text" id="ohSiteEpVrf" class="form-control input-sm" style="width:120px" placeholder="VRF">
            <button type="submit" class="btn btn-primary btn-sm"><i class="fa fa-search"></i> Investigate Endpoint</button>
        </form>
        <div id="ohSiteEpResults" class="oh-muted" style="font-size:12.5px">Universal 9-source investigation (LibreNMS FDB, NAC, VLAN, BlueCat/IPAM, Akvorado, Nautobot, Port History/Graylog, MTR &amp; AI Summary) scoped strictly to <strong>{{ $site['location_name'] }}</strong>.</div>
    </div>

    {{-- In-Page Site-Locked LAN Path Explorer Tab (5.1) --}}
    <div id="ohTabPath" style="display:none">
        <form id="ohSitePathForm" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:12px">
            <input type="text" id="ohSitePathSrc" class="form-control input-sm" style="flex:1;min-width:180px" placeholder="Source (IP, MAC, user, or host)" required>
            <button type="button" class="btn btn-default btn-sm" onclick="const s=document.getElementById('ohSitePathSrc'),d=document.getElementById('ohSitePathDst'),t=s.value;s.value=d.value;d.value=t;">&#8644;</button>
            <input type="text" id="ohSitePathDst" class="form-control input-sm" style="flex:1;min-width:180px" placeholder="Destination (IP, MAC, user, or host)" required>
            <button type="submit" class="btn btn-primary btn-sm"><i class="fa fa-search"></i> Trace Path</button>
        </form>
        <div id="ohSitePathResults" class="oh-muted" style="font-size:12.5px">Reconstruct the Layer 2 forwarding / LLDP path between two endpoints inside <strong>{{ $site['location_name'] }}</strong> (checks LACP, STP, VLANs, errors &amp; optics).</div>
    </div>

    {{-- In-Page Site Read-Only AI Investigations Tab (Section 6 — Delegates to librenms-ai) --}}
    <div id="ohTabAi" style="display:none">
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:10px">
            <div style="font-size:12.5px" class="oh-muted">
                Ops Hub sends structured site context to <code>librenms-ai</code> in <strong>strict read-only mode</strong> (MCP Gateway / LibreNMS / Nautobot / Graylog / Akvorado / Oxidized / MTR) and displays the 9-section report for engineer review.
            </div>
            @if(!empty($canDiagnose))
                <form method="POST" action="{{ route('ops_hub.incidents.ai_investigate') }}" style="margin:0" onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').innerHTML='<i class=\'fa fa-spinner fa-spin\'></i> Investigating (Read-Only)…';">
                    @csrf
                    <input type="hidden" name="location_id" value="{{ (int) $site['location_id'] }}">
                    <input type="hidden" name="site_name" value="{{ $site['location_name'] }}">
                    <button type="submit" class="btn btn-primary btn-xs"><i class="fa fa-magic"></i> Run Read-Only AI Investigation</button>
                </form>
            @endif
        </div>
        @forelse($siteInvestigations ?? [] as $sinv)
            @include('ops-hub::partials.ai_investigation_card', [
                'inv' => $sinv,
                'canManageIncidents' => !empty($canManageIncidents),
            ])
        @empty
            <div class="oh-sub oh-muted" style="text-align:center;padding:20px">
                No AI investigations recorded for <strong>{{ $site['location_name'] }}</strong> yet. Click <strong>Run Read-Only AI Investigation</strong> above to delegate a structured analysis to <code>librenms-ai</code>.
            </div>
        @endforelse
    </div>

    <div id="ohTabAsync" style="display:none">
        <div id="ohAsyncMetaBar" style="display:none;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:10px;padding:6px 10px;border-radius:7px;background:var(--oh-sub-bg,rgba(148,163,184,0.08));font-size:12px">
            <span id="ohAsyncFreshness" class="oh-muted"></span>
            <button type="button" class="btn btn-xs btn-default" data-oh-async-refresh="1"><i class="fa fa-refresh"></i> Refresh</button>
        </div>
        <div id="ohAsyncBody"></div>
    </div>
</div>

<script>
(function() {
    // Topology Mode Switcher
    let activeTopoMode = '{{ count($customMaps) > 0 ? 'custom' : 'logical' }}';
    const modeBtns = document.querySelectorAll('#ohTopoModes button[data-mode]');
    modeBtns.forEach(btn => btn.addEventListener('click', function() {
        const mode = this.dataset.mode;
        activeTopoMode = mode;
        modeBtns.forEach(b => { b.classList.remove('btn-primary'); b.classList.add('btn-default'); });
        this.classList.remove('btn-default'); this.classList.add('btn-primary');
        ['custom', 'logical', 'discovered', 'dependencies'].forEach(m => {
            const el = document.getElementById('ohTopo-' + m);
            if (el) el.style.display = (m === mode) ? '' : 'none';
        });
    }));

    // Topology Export (High-Resolution PNG & Printable Landscape PDF for Custom Map and SVG views)
    const ohExportSiteName = @json((string) ($site['location_name'] ?? 'Site'));
    const ohExportSlug = ohExportSiteName.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '') || 'site';

    function ohTriggerDownload(dataUrl, filename) {
        const a = document.createElement('a');
        a.href = dataUrl;
        a.download = filename;
        document.body.appendChild(a);
        a.click();
        a.remove();
    }

    function ohBuildAdjacencyPrintHtml() {
        const tbl = document.getElementById('ohLldpTable');
        if (!tbl) return '';
        const rows = Array.from(tbl.querySelectorAll('tbody tr'));
        if (!rows.length) return '';
        let html = '<div class="adj-section"><h3>Discovered Links &amp; Ports (' + rows.length + ')</h3><table><thead><tr><th>Local Device : Port</th><th>Remote Neighbor : Port</th><th>Proto</th><th>Speed / Util</th><th>Status</th></tr></thead><tbody>';
        rows.forEach(tr => {
            const cells = Array.from(tr.querySelectorAll('td')).map(td => '<td>' + td.textContent.replace(/</g, '&lt;').replace(/>/g, '&gt;').trim() + '</td>');
            html += '<tr>' + cells.join('') + '</tr>';
        });
        return html + '</tbody></table></div>';
    }

    function ohOpenPdfPrintPopup(diagramHtml, subtitle) {
        const w = window.open('', '_blank', 'width=1280,height=860');
        if (!w) {
            alert('Please allow popups for this LibreNMS site to export PDF.');
            return;
        }
        const safeSite = ohExportSiteName.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
        const safeSub = String(subtitle || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
        const stamp = new Date().toISOString().replace('T', ' ').slice(0, 19) + ' UTC';
        const adjHtml = ohBuildAdjacencyPrintHtml();
        w.document.open();
        w.document.write(`<!doctype html><html><head><meta charset="utf-8"><base href="${window.location.origin}/"><title>${safeSite} — Network Topology</title><style>
            @page { size: landscape; margin: 10mm; }
            body { font-family: system-ui, -apple-system, Segoe UI, Roboto, Arial, sans-serif; color: #0f172a; margin: 0; padding: 14px; background: #fff; }
            .hdr { display: flex; justify-content: space-between; align-items: baseline; border-bottom: 2px solid #e2e8f0; padding-bottom: 8px; margin-bottom: 12px; }
            .hdr h1 { font-size: 18px; margin: 0; }
            .hdr .meta { font-size: 11px; color: #64748b; }
            .canvas-box { text-align: center; border: 1px solid #e2e8f0; border-radius: 8px; padding: 10px; background: #fff; }
            .canvas-box img, .canvas-box svg { max-width: 100%; max-height: 76vh; height: auto; }
            .adj-section { margin-top: 16px; page-break-before: always; break-before: page; }
            .adj-section h3 { font-size: 13px; margin: 0 0 6px; color: #1e293b; }
            table { width: 100%; border-collapse: collapse; font-size: 10.5px; }
            tr { break-inside: avoid; page-break-inside: avoid; }
            th, td { text-align: left; padding: 4px 7px; border-bottom: 1px solid #e2e8f0; }
            th { background: #f8fafc; color: #475569; font-weight: 600; }
            @media print { body { padding: 0; } }
        </style></head><body>
            <div class="hdr"><h1>${safeSite} — Network Topology</h1><div class="meta">${safeSub} · Exported ${stamp}</div></div>
            <div class="canvas-box">${diagramHtml}</div>
            ${adjHtml}
        </body></html>`);
        w.document.close();
        setTimeout(() => { try { w.focus(); w.print(); } catch (e) {} }, 250);
    }

    const ohMapBgFill = @json(($mapTheme ?? 'light') === 'dark' ? '#0b1220' : '#ffffff');

    function ohExportSvgElement(svgEl, format, viewLabel) {
        const clone = svgEl.cloneNode(true);
        const vb = (svgEl.getAttribute('viewBox') || '0 0 1200 700').split(/\s+/).map(Number);
        const vw = vb[2] || 1200;
        const vh = vb[3] || 700;
        clone.setAttribute('xmlns', 'http://www.w3.org/2000/svg');
        clone.setAttribute('width', String(vw));
        clone.setAttribute('height', String(vh));
        clone.style.transform = '';
        const bg = document.createElementNS('http://www.w3.org/2000/svg', 'rect');
        bg.setAttribute('width', '100%');
        bg.setAttribute('height', '100%');
        bg.setAttribute('fill', ohMapBgFill);
        clone.insertBefore(bg, clone.firstChild);
        const svgStr = new XMLSerializer().serializeToString(clone);

        if (format === 'pdf') {
            ohOpenPdfPrintPopup(svgStr, viewLabel);
            return;
        }

        const scale = 2;
        const blob = new Blob([svgStr], { type: 'image/svg+xml;charset=utf-8' });
        const url = URL.createObjectURL(blob);
        const img = new Image();
        img.onload = function() {
            const c = document.createElement('canvas');
            c.width = vw * scale;
            c.height = vh * scale;
            const ctx = c.getContext('2d');
            ctx.scale(scale, scale);
            ctx.fillStyle = ohMapBgFill;
            ctx.fillRect(0, 0, vw, vh);
            ctx.drawImage(img, 0, 0, vw, vh);
            URL.revokeObjectURL(url);
            ohTriggerDownload(c.toDataURL('image/png'), ohExportSlug + '-topology.png');
        };
        img.onerror = function() { URL.revokeObjectURL(url); };
        img.src = url;
    }

    function ohCropCanvasWhitespace(srcCanvas, pad) {
        const w = srcCanvas.width, h = srcCanvas.height;
        const tmp = document.createElement('canvas');
        tmp.width = w; tmp.height = h;
        const tctx = tmp.getContext('2d', { willReadFrequently: true });
        tctx.fillStyle = ohMapBgFill;
        tctx.fillRect(0, 0, w, h);
        tctx.drawImage(srcCanvas, 0, 0);
        let minX = w, minY = h, maxX = -1, maxY = -1;
        try {
            const data = tctx.getImageData(0, 0, w, h).data;
            const bgR = data[0], bgG = data[1], bgB = data[2];
            const step = Math.max(1, Math.floor(Math.min(w, h) / 700));
            for (let y = 0; y < h; y += step) {
                const row = y * w * 4;
                for (let x = 0; x < w; x += step) {
                    const i = row + x * 4;
                    if (Math.abs(data[i] - bgR) > 6 || Math.abs(data[i + 1] - bgG) > 6 || Math.abs(data[i + 2] - bgB) > 6) {
                        if (x < minX) minX = x;
                        if (y < minY) minY = y;
                        if (x > maxX) maxX = x;
                        if (y > maxY) maxY = y;
                    }
                }
            }
        } catch (e) {
            return tmp;
        }
        if (maxX <= minX || maxY <= minY) return tmp;
        const sx = Math.max(0, minX - 8), sy = Math.max(0, minY - 8);
        const sw = Math.min(w - sx, (maxX - minX) + 16), sh = Math.min(h - sy, (maxY - minY) + 16);
        const out = document.createElement('canvas');
        out.width = sw + pad * 2;
        out.height = sh + pad * 2;
        const octx = out.getContext('2d');
        octx.fillStyle = ohMapBgFill;
        octx.fillRect(0, 0, out.width, out.height);
        octx.drawImage(tmp, sx, sy, sw, sh, pad, pad, sw, sh);
        return out;
    }

    window.ohExportTopology = function(format) {
        if (activeTopoMode === 'custom') {
            const frame = document.getElementById('ohCustomMapFrame');
            if (frame) {
                try {
                    const srcCanvas = frame.contentDocument && frame.contentDocument.querySelector('canvas');
                    if (srcCanvas && srcCanvas.width > 0 && srcCanvas.height > 0) {
                        const out = ohCropCanvasWhitespace(srcCanvas, 18);
                        const dataUrl = out.toDataURL('image/png');
                        if (format === 'pdf') {
                            ohOpenPdfPrintPopup('<img src="' + dataUrl + '" alt="Network Topology">', 'LibreNMS Custom Map');
                        } else {
                            ohTriggerDownload(dataUrl, ohExportSlug + '-custom-map.png');
                        }
                        return;
                    }
                } catch (err) {
                    // Fall back cleanly to inline SVG export if iframe canvas is unavailable or cross-origin
                }
            }
        }
        const svgTarget = activeTopoMode === 'logical'
            ? (document.getElementById('ohLogicalSvg') || document.getElementById('ohLldpSvg'))
            : (document.getElementById('ohLldpSvg') || document.getElementById('ohLogicalSvg'));
        if (svgTarget) {
            ohExportSvgElement(svgTarget, format, activeTopoMode === 'logical' ? 'Logical View' : 'Discovered LLDP/CDP');
        } else {
            alert('No topology diagram available to export for this site yet.');
        }
    };

    // LLDP Zoom & Neighbor Table Filter
    let lldpScale = 1.0;
    window.ohZoomLldp = function(delta) {
        lldpScale = delta === 0 ? 1.0 : Math.max(0.5, Math.min(2.2, lldpScale + delta));
        const svg = document.getElementById('ohLldpSvg');
        if (svg) svg.style.transform = 'scale(' + lldpScale + ')';
    };
    document.getElementById('ohLldpSearch')?.addEventListener('input', function() {
        const q = this.value.trim().toLowerCase();
        document.querySelectorAll('#ohLldpTable tbody tr[data-q]').forEach(tr => {
            tr.style.display = (!q || (tr.dataset.q || '').includes(q)) ? '' : 'none';
        });
    });

    // Multi Custom-Map Switcher
    document.querySelectorAll('.oh-cm-switch').forEach(btn => btn.addEventListener('click', function() {
        document.querySelectorAll('.oh-cm-switch').forEach(b => { b.classList.remove('btn-info'); b.classList.add('btn-default'); });
        this.classList.remove('btn-default'); this.classList.add('btn-info');
        const frame = document.getElementById('ohCustomMapFrame');
        const editBtn = document.getElementById('ohEditCustomMapBtn');
        const viewBtn = document.getElementById('ohViewCustomMapBtn');
        if (frame) frame.src = this.dataset.embed || (this.dataset.view + '?bare=yes');
        if (editBtn) editBtn.href = this.dataset.edit;
        if (viewBtn) viewBtn.href = this.dataset.fullscreen || this.dataset.view;
    }));

    // Async Domain Tabs with Rich Structured Renderers (zero raw JSON dumps!)
    const tabs = document.querySelectorAll('#ohSiteTabs a');
    const devPane = document.getElementById('ohTabDevices');
    const lanPane = document.getElementById('ohTabLan');
    const redPane = document.getElementById('ohTabRedundancy');
    const epPane = document.getElementById('ohTabEndpoints');
    const pathPane = document.getElementById('ohTabPath');
    const aiPane = document.getElementById('ohTabAi');
    const asyncPane = document.getElementById('ohTabAsync');
    const asyncBody = document.getElementById('ohAsyncBody');
    const asyncMetaBar = document.getElementById('ohAsyncMetaBar');
    const asyncFreshness = document.getElementById('ohAsyncFreshness');
    const cache = {};
    const inFlight = {};
    const sectionQueue = [];
    const MAX_CONCURRENT_SECTIONS = 2;
    let activeFetches = 0;
    let activeAsyncSec = null;
    function esc(s) { const d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
    function fmtBps(bps) {
        const v = Number(bps) || 0;
        if (v >= 1e9) return (v / 1e9).toFixed(2) + ' Gbps';
        if (v >= 1e6) return (v / 1e6).toFixed(1) + ' Mbps';
        if (v >= 1e3) return (v / 1e3).toFixed(0) + ' kbps';
        return Math.round(v) + ' bps';
    }
    function fmtSpeed(bps) {
        const v = Number(bps) || 0;
        if (v >= 1e9) return (v / 1e9).toFixed(v % 1e9 === 0 ? 0 : 1) + 'G';
        if (v >= 1e6) return Math.round(v / 1e6) + 'M';
        return '—';
    }
    function utilBar(pct) {
        const p = Math.max(0, Math.min(100, Number(pct) || 0));
        const col = p >= 85 ? '#ef4444' : (p >= 65 ? '#f59e0b' : '#10b981');
        return `<div style="display:flex;align-items:center;gap:8px;min-width:130px"><div class="oh-bar-track" style="flex:1;margin:0"><div class="oh-bar-fill" style="width:${p}%;background:${col}"></div></div><strong style="width:42px;text-align:right;font-size:12px">${p.toFixed(1)}%</strong></div>`;
    }
    function devLink(id, host) {
        return `<a href="javascript:void(0)" onclick="window.openOpsHubDeviceActions(${Number(id)})"><strong>${esc(host)}</strong></a>`;
    }

    function renderSection(sec, data) {
        if (data.message && !data.section) {
            return `<div class="alert alert-danger" style="margin:0">${esc(data.message)}</div>`;
        }
        if (sec === 'wan') {
            const wans = data.wan_ports || [];
            const bgps = data.bgp_peers || [];
            let html = `<h5 style="font-weight:700;margin:0 0 8px">WAN &amp; Uplink Interfaces (${wans.length})</h5>`;
            if (!wans.length) {
                html += '<div class="oh-sub oh-muted" style="margin-bottom:14px">No ports matched WAN/ISP/MPLS/DIA/Internet/Uplink interface descriptions in this site.</div>';
            } else {
                html += '<div class="table-responsive" style="margin-bottom:16px"><table class="table table-condensed table-hover" style="margin:0;font-size:12.5px"><thead><tr class="oh-muted"><th>Device</th><th>Interface / Alias</th><th>Speed</th><th>In / Out</th><th>Utilization</th><th>Errors</th><th>Status</th></tr></thead><tbody>';
                wans.forEach(p => {
                    const up = String(p.ifOperStatus || '').toLowerCase() === 'up';
                    html += `<tr><td>${devLink(p.device_id, p.hostname)}</td><td><a href="/device/${Number(p.device_id)}/tab=port/port=${Number(p.port_id)}"><code>${esc(p.ifName)}</code></a> <span class="oh-muted">${esc(p.ifAlias || '')}</span></td><td>${fmtSpeed(p.ifSpeed)}</td><td class="oh-muted">${fmtBps(p.in_bps)} / ${fmtBps(p.out_bps)}</td><td>${utilBar(p.util_pct)}</td><td>${Number(p.err_discards) > 0 ? '<span class="text-danger">'+Number(p.err_discards)+'</span>' : '0'}</td><td><span class="oh-badge ${up ? 'oh-b-ok' : 'oh-b-crit'}">${up ? 'Up' : esc(p.ifOperStatus || 'Down')}</span></td></tr>`;
                });
                html += '</tbody></table></div>';
            }
            html += `<h5 style="font-weight:700;margin:0 0 8px">BGP Sessions (${bgps.length})</h5>`;
            if (!bgps.length) {
                html += '<div class="oh-sub oh-muted">No BGP peers configured on devices in this site.</div>';
            } else {
                html += '<div class="table-responsive"><table class="table table-condensed table-hover" style="margin:0;font-size:12.5px"><thead><tr class="oh-muted"><th>Device</th><th>Peer IP</th><th>Remote AS</th><th>Description</th><th>State</th></tr></thead><tbody>';
                bgps.forEach(b => {
                    const est = String(b.bgpPeerState || '').toLowerCase() === 'established';
                    html += `<tr><td>${devLink(b.device_id, b.hostname)}</td><td><code>${esc(b.bgpPeerIdentifier)}</code></td><td>AS${esc(b.bgpPeerRemoteAs)}</td><td class="oh-muted">${esc(b.bgpPeerDescr || '—')}</td><td><span class="oh-badge ${est ? 'oh-b-ok' : 'oh-b-crit'}">${esc(b.bgpPeerState || 'Unknown')}</span></td></tr>`;
                });
                html += '</tbody></table></div>';
            }
            return html;
        }

        if (sec === 'traffic') {
            const ports = data.top_ports || [];
            if (!ports.length) return '<div class="oh-sub oh-muted">No active interfaces with traffic rate data found in this site.</div>';
            let html = '<div class="table-responsive"><table class="table table-condensed table-hover" style="margin:0;font-size:12.5px"><thead><tr class="oh-muted"><th>Device</th><th>Interface / Alias</th><th>Speed</th><th>In Rate</th><th>Out Rate</th><th>Peak Utilization</th><th>Err / Discards</th></tr></thead><tbody>';
            ports.forEach(p => {
                html += `<tr><td>${devLink(p.device_id, p.hostname)}</td><td><a href="/device/${Number(p.device_id)}/tab=port/port=${Number(p.port_id)}"><code>${esc(p.ifName)}</code></a> <span class="oh-muted">${esc(p.ifAlias || '')}</span></td><td>${fmtSpeed(p.ifSpeed)}</td><td>${fmtBps(p.in_bps)}</td><td>${fmtBps(p.out_bps)}</td><td>${utilBar(p.util_pct)}</td><td>${Number(p.err_discards) > 0 ? '<span class="text-danger">'+Number(p.err_discards)+'</span>' : '0'}</td></tr>`;
            });
            return html + '</tbody></table></div>';
        }

        if (sec === 'compliance') {
            const pct = Number(data.inventory_serial_completeness_pct || 0);
            const missing = data.missing_serial_devices || [];
            const bk = data.backups || { has_telemetry: false, source: 'Oxidized (not configured)', items: [] };
            const bkPct = bk.compliance_pct != null ? Number(bk.compliance_pct) : null;
            const gc = data.golden_config || null;

            let html = '';
            if (gc && gc.summary) {
                const gcPct = Number(gc.summary.compliance_pct || 0);
                const isAuth = gc.source === 'nautobot_golden_config';
                html += `<div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:6px;margin-bottom:8px">
                    <h5 style="font-weight:700;margin:0"><i class="fa fa-check-square-o"></i> Policy Compliance <span class="oh-badge ${isAuth ? 'oh-b-ok' : 'oh-b-info'}">${esc(gc.source_label || 'Compliance')}</span></h5>
                    ${gc.nautobot_ui_url ? `<a href="${esc(gc.nautobot_ui_url)}" target="_blank" class="btn btn-xs btn-default">Nautobot Golden Config &nearr;</a>` : ''}
                </div>`;
                html += `<div class="oh-kpi-grid" style="grid-template-columns:repeat(auto-fit,minmax(160px,1fr));margin-bottom:10px">
                    <div class="oh-sub"><div class="oh-muted" style="font-size:11.5px">Compliance Score</div><strong style="font-size:20px;color:${gcPct >= 95 ? '#10b981' : (gcPct >= 80 ? '#f59e0b' : '#ef4444')}">${gcPct.toFixed(1)}%</strong></div>
                    <div class="oh-sub"><div class="oh-muted" style="font-size:11.5px">Compliant Devices</div><strong style="font-size:20px">${Number(gc.summary.devices_compliant || 0)} / ${Number(gc.summary.devices_evaluated || 0)}</strong></div>
                    <div class="oh-sub"><div class="oh-muted" style="font-size:11.5px">Non-Compliant Rules</div><strong style="font-size:20px;color:${Number(gc.summary.non_compliant_rules || 0) > 0 ? '#f59e0b' : '#10b981'}">${Number(gc.summary.non_compliant_rules || 0)}</strong></div>
                </div>`;
                const pols = gc.policies || [];
                if (pols.length) {
                    html += '<div class="table-responsive" style="margin-bottom:16px"><table class="table table-condensed" style="margin:0;font-size:12px"><thead><tr class="oh-muted"><th>Policy</th><th>Compliant</th><th>Non-Compliant</th><th style="width:160px">Score</th></tr></thead><tbody>';
                    pols.forEach(p => {
                        html += `<tr><td><strong>${esc(p.label)}</strong></td><td class="text-success">${Number(p.compliant)}</td><td class="${Number(p.non_compliant) > 0 ? 'text-danger' : 'oh-muted'}">${Number(p.non_compliant)}</td><td>${utilBar(p.pct)}</td></tr>`;
                    });
                    html += '</tbody></table></div>';
                }
            }

            html += `<h5 style="font-weight:700;margin:0 0 8px"><i class="fa fa-archive"></i> Configuration Backups <span class="oh-badge oh-b-muted">${esc(bk.source || 'Oxidized')}</span></h5>`;
            if (!bk.has_telemetry) {
                html += `<div class="oh-sub oh-muted" style="margin-bottom:16px">Oxidized telemetry unavailable (${esc(bk.source || 'not configured')}). Configure Oxidized in LibreNMS or Ops Hub Settings to track real backup freshness.</div>`;
            } else {
                html += `<div class="oh-kpi-grid" style="grid-template-columns:repeat(auto-fit,minmax(160px,1fr));margin-bottom:12px">
                    <div class="oh-sub"><div class="oh-muted" style="font-size:11.5px">Backup Compliance (&le;${Number(bk.stale_hours || 48)}h)</div><strong style="font-size:20px;color:${bkPct === null ? '#64748b' : (bkPct >= 95 ? '#10b981' : '#f59e0b')}">${bkPct !== null ? bkPct.toFixed(1)+'%' : 'N/A'}</strong></div>
                    <div class="oh-sub"><div class="oh-muted" style="font-size:11.5px">Failed Backups</div><strong style="font-size:20px;color:${Number(bk.failed_count || 0) > 0 ? '#ef4444' : '#10b981'}">${Number(bk.failed_count || 0)}</strong></div>
                    <div class="oh-sub"><div class="oh-muted" style="font-size:11.5px">Stale / Never Backed Up</div><strong style="font-size:20px;color:${(Number(bk.stale_count || 0) + Number(bk.missing_count || 0)) > 0 ? '#f59e0b' : '#10b981'}">${Number(bk.stale_count || 0)} / ${Number(bk.missing_count || 0)}</strong></div>
                    <div class="oh-sub"><div class="oh-muted" style="font-size:11.5px">Config Changes (24h)</div><strong style="font-size:20px">${Number(bk.changed_24h_count || 0)}</strong></div>
                </div>`;
                const bkItems = bk.items || [];
                if (bkItems.length) {
                    html += '<div class="table-responsive" style="margin-bottom:16px"><table class="table table-condensed table-hover" style="margin:0;font-size:12.5px"><thead><tr class="oh-muted"><th>Device</th><th>Status</th><th>Last Backup</th><th>Details</th></tr></thead><tbody>';
                    bkItems.forEach(b => {
                        const bCls = b.backup_status === 'failed' ? 'oh-b-crit' : 'oh-b-warn';
                        html += `<tr><td>${devLink(b.device_id, b.hostname)}</td><td><span class="oh-badge ${bCls}">${esc(b.backup_status || 'issue')}</span></td><td class="oh-muted">${esc(b.age_human || 'Never')}</td><td class="oh-muted">${esc(b.message || '')}</td></tr>`;
                    });
                    html += '</tbody></table></div>';
                } else {
                    html += '<div class="oh-sub text-success" style="margin-bottom:16px"><i class="fa fa-check-circle"></i> All eligible devices backed up cleanly within policy.</div>';
                }
            }

            html += `<h5 style="font-weight:700;margin:0 0 8px"><i class="fa fa-list-alt"></i> Inventory Completeness <span class="oh-badge oh-b-muted">SoT: ${esc(data.authoritative_compliance_sot || 'nautobot')}</span></h5>
            <div class="oh-kpi-grid" style="grid-template-columns:repeat(auto-fit,minmax(190px,1fr));margin-bottom:12px">
                <div class="oh-sub"><div class="oh-muted" style="font-size:11.5px">Serial Completeness</div><strong style="font-size:20px;color:${pct >= 90 ? '#10b981' : '#f59e0b'}">${pct.toFixed(1)}%</strong><div class="oh-bar-track"><div class="oh-bar-fill" style="width:${pct}%;background:${pct >= 90 ? '#10b981' : '#f59e0b'}"></div></div></div>
                <div class="oh-sub"><div class="oh-muted" style="font-size:11.5px">Devices Missing Serial</div><strong style="font-size:20px;color:${Number(data.missing_serial_count || 0) > 0 ? '#f59e0b' : '#10b981'}">${Number(data.missing_serial_count || 0)}</strong> <span class="oh-muted">/ ${Number(data.total_devices || 0)} monitored</span></div>
            </div>`;
            if (missing.length) {
                html += '<div class="table-responsive"><table class="table table-condensed" style="margin:0;font-size:12.5px"><thead><tr class="oh-muted"><th>Device</th><th>OS</th><th>Hardware</th><th>Role / Type</th><th>Serial</th></tr></thead><tbody>';
                missing.forEach(d => {
                    html += `<tr><td>${devLink(d.device_id, d.hostname)}</td><td>${esc(d.os || '—')}</td><td class="oh-muted">${esc(d.hardware || 'Missing')}</td><td class="oh-muted">${esc(d.type || 'Missing')}</td><td class="oh-muted">${esc(d.serial || 'Missing')}</td></tr>`;
                });
                html += '</tbody></table></div>';
            }
            return html;
        }

        if (sec === 'changes') {
            const ci = data.change_intelligence || null;
            const ciEvs = (ci && ci.events) ? ci.events : [];
            const evs = data.events || [];
            let html = '';
            if (ciEvs.length) {
                html += `<h5 style="font-weight:700;margin:0 0 8px"><i class="fa fa-code-fork" style="color:#a78bfa"></i> Change Intelligence (${ciEvs.length} correlated signals across Semaphore, Oxidized &amp; Syslog/Graylog)</h5>`;
                html += '<div class="table-responsive" style="margin-bottom:14px"><table class="table table-condensed table-hover" style="margin:0;font-size:12.5px"><thead><tr class="oh-muted"><th>Time</th><th>Source</th><th>Device</th><th>Event</th><th>Details</th></tr></thead><tbody>';
                ciEvs.slice(0, 25).forEach(e => {
                    const bCls = e.severity === 'critical' ? 'oh-b-crit' : (e.severity === 'warning' ? 'oh-b-warn' : 'oh-b-info');
                    html += `<tr><td class="oh-muted" style="white-space:nowrap">${esc(e.time)}</td><td><span class="oh-badge ${bCls}">${esc(e.source)}</span></td><td>${e.device_id ? devLink(e.device_id, e.hostname) : esc(e.hostname || 'Site')}</td><td><strong>${esc(e.title)}</strong></td><td class="oh-muted">${esc(e.detail || '')}</td></tr>`;
                });
                html += '</tbody></table></div>';
            }
            if (!evs.length && !ciEvs.length) return '<div class="oh-sub oh-muted">No recorded change or system events in the last 7 days.</div>';
            if (evs.length) {
                html += '<h5 style="font-weight:700;margin:0 0 8px">LibreNMS Eventlog (7 days)</h5><div class="table-responsive"><table class="table table-condensed table-hover" style="margin:0;font-size:12.5px"><thead><tr class="oh-muted"><th>Time</th><th>Type</th><th>Device</th><th>User</th><th>Message</th></tr></thead><tbody>';
                evs.forEach(e => {
                    html += `<tr><td class="oh-muted" style="white-space:nowrap">${esc(e.datetime)}</td><td><span class="oh-badge oh-b-muted">${esc(e.type || 'system')}</span></td><td>${e.device_id ? devLink(e.device_id, e.hostname) : esc(e.hostname || 'System')}</td><td class="oh-muted">${esc(e.username || '—')}</td><td>${esc(e.message)}</td></tr>`;
                });
                html += '</tbody></table></div>';
            }
            return html;
        }

        if (sec === 'incidents') {
            const alerts = data.active_alerts || [];
            if (!alerts.length) return '<div class="oh-sub text-success"><i class="fa fa-check-circle"></i> No active alerts in this site.</div>';
            let html = '<div class="table-responsive"><table class="table table-condensed table-hover" style="margin:0;font-size:12.5px"><thead><tr class="oh-muted"><th>Severity</th><th>Triggered</th><th>Device</th><th>Rule</th><th>State</th></tr></thead><tbody>';
            alerts.forEach(a => {
                const crit = String(a.severity || '').toLowerCase() === 'critical';
                html += `<tr><td><span class="oh-badge ${crit ? 'oh-b-crit' : 'oh-b-warn'}">${esc(a.severity || 'warning')}</span></td><td class="oh-muted" style="white-space:nowrap">${esc(a.timestamp)}</td><td>${devLink(a.device_id, a.hostname)}</td><td><strong>${esc(a.rule_name || 'Alert #' + a.id)}</strong></td><td class="oh-muted">${Number(a.state) === 2 ? 'Acknowledged' : 'Active'}</td></tr>`;
            });
            return html + '</tbody></table></div>';
        }

        if (sec === 'security') {
            const fw = data.firmware_matrix || {};
            const snmp = data.legacy_snmp_devices || [];
            let html = `<div class="row"><div class="col-md-6"><h5 style="font-weight:700;margin:0 0 8px">OS / Firmware Matrix (SoT: ${esc(data.authoritative_firmware_sot || 'nautobot')})</h5><table class="table table-condensed" style="margin:0;font-size:12.5px"><thead><tr class="oh-muted"><th>OS &amp; Version</th><th style="text-align:right">Devices</th></tr></thead><tbody>`;
            Object.entries(fw).forEach(([k, cnt]) => {
                html += `<tr><td><code>${esc(k)}</code></td><td style="text-align:right"><strong>${Number(cnt)}</strong></td></tr>`;
            });
            html += `</tbody></table></div><div class="col-md-6"><h5 style="font-weight:700;margin:0 0 8px">Legacy SNMP (v1/v2c) Exposure (${Number(data.legacy_snmp_count || 0)})</h5>`;
            if (data.snmp_telemetry_available === false) {
                html += '<div class="oh-sub oh-muted"><i class="fa fa-info-circle"></i> SNMP version metadata could not be read from LibreNMS polling credentials.</div>';
            } else if (!snmp.length) {
                html += '<div class="oh-sub text-success"><i class="fa fa-shield"></i> All monitored devices in this site use SNMPv3 or no legacy SNMPv1/v2c detected.</div>';
            } else {
                html += '<table class="table table-condensed" style="margin:0;font-size:12.5px"><thead><tr class="oh-muted"><th>Device</th><th>SNMP Version</th></tr></thead><tbody>';
                snmp.forEach(d => {
                    html += `<tr><td>${devLink(d.device_id, d.hostname)}</td><td><span class="oh-badge oh-b-warn">${esc(d.snmpver)}</span></td></tr>`;
                });
                html += '</tbody></table>';
            }
            return html + '</div></div>';
        }

        if (sec === 'contacts') {
            const contacts = data.snmp_contacts || [];
            const svcs = data.application_services || [];
            let html = '<h5 style="font-weight:700;margin:0 0 8px">Local / SNMP Contacts</h5>';
            html += contacts.length
                ? '<div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px">' + contacts.map(c => `<span class="oh-badge oh-b-info"><i class="fa fa-user"></i> ${esc(c)}</span>`).join('') + '</div>'
                : '<div class="oh-sub oh-muted" style="margin-bottom:14px">No sysContact values found on devices in this site.</div>';
            html += `<h5 style="font-weight:700;margin:0 0 8px">Application / Service Checks (${svcs.length})</h5>`;
            if (!svcs.length) {
                html += '<div class="oh-sub oh-muted">No LibreNMS Nagios/Application service checks configured for this site.</div>';
            } else {
                html += '<div class="table-responsive"><table class="table table-condensed" style="margin:0;font-size:12.5px"><thead><tr class="oh-muted"><th>Device</th><th>Service</th><th>Status</th><th>Message</th></tr></thead><tbody>';
                svcs.forEach(s => {
                    const st = Number(s.service_status);
                    const b = st === 0 ? ['oh-b-ok', 'OK'] : (st === 1 ? ['oh-b-warn', 'Warning'] : ['oh-b-crit', 'Critical']);
                    html += `<tr><td>${devLink(s.device_id, s.hostname)}</td><td><strong>${esc(s.service_type)}</strong> <span class="oh-muted">${esc(s.service_desc || '')}</span></td><td><span class="oh-badge ${b[0]}">${b[1]}</span></td><td class="oh-muted">${esc(s.service_message || '')}</td></tr>`;
                });
                html += '</tbody></table></div>';
            }
            return html;
        }

        return '<div class="oh-muted">No renderer available.</div>';
    }

    function renderMetaBar(sec, meta) {
        if (!asyncMetaBar || !asyncFreshness) return;
        if (!meta) { asyncMetaBar.style.display = 'none'; return; }
        asyncMetaBar.style.display = 'flex';
        const age = Number(meta.age_seconds || 0);
        const ageTxt = age < 5 ? 'just now' : (age < 60 ? (age + 's ago') : (Math.round(age / 60) + 'm ago'));
        const badge = meta.stale
            ? '<span class="oh-badge oh-b-warn">Stale snapshot</span>'
            : (meta.cached ? '<span class="oh-badge oh-b-ok">Shared cache</span>' : '<span class="oh-badge oh-b-info">Live</span>');
        const note = meta.coalesced ? ' · coalesced under concurrent load' : '';
        asyncFreshness.innerHTML = badge + ' <span style="margin-left:6px">Updated ' + esc(ageTxt) + note + '</span>';
    }

    function pumpSectionQueue() {
        while (activeFetches < MAX_CONCURRENT_SECTIONS && sectionQueue.length > 0) {
            const job = sectionQueue.shift();
            activeFetches++;
            const url = '{{ url('/plugin/ops-hub/sites/'.$site['location_id'].'/section') }}/' + encodeURIComponent(job.sec) + (job.force ? '?refresh=1' : '');
            fetch(url, { headers: { 'Accept': 'application/json' } })
                .then(r => r.json().then(data => ({ ok: r.ok, data })))
                .then(({ ok, data }) => {
                    const html = renderSection(job.sec, data);
                    const meta = (data && data._meta) ? data._meta : null;
                    if (ok && data && data.section) {
                        cache[job.sec] = { html, meta };
                    }
                    job.resolve({ html, meta });
                })
                .catch(() => {
                    job.resolve({ html: '<div class="alert alert-danger" style="margin:0">Failed to load section data.</div>', meta: null });
                })
                .finally(() => {
                    activeFetches--;
                    delete inFlight[job.sec];
                    pumpSectionQueue();
                });
        }
    }

    function loadAsyncSection(sec, force) {
        activeAsyncSec = sec;
        if (!force && cache[sec]) {
            renderMetaBar(sec, cache[sec].meta);
            asyncBody.innerHTML = cache[sec].html;
            return;
        }
        if (asyncMetaBar) asyncMetaBar.style.display = 'none';
        asyncBody.innerHTML = '<div class="oh-skel" style="width:60%"></div><div class="oh-skel"></div><div class="oh-skel" style="width:80%"></div>';

        let p = (!force && inFlight[sec]) ? inFlight[sec] : null;
        if (!p) {
            p = new Promise(resolve => {
                sectionQueue.push({ sec, force: !!force, resolve });
                pumpSectionQueue();
            });
            inFlight[sec] = p;
        }
        p.then(({ html, meta }) => {
            if (activeAsyncSec !== sec) return;
            renderMetaBar(sec, meta);
            asyncBody.innerHTML = html;
        });
    }

    asyncPane?.addEventListener('click', function(e) {
        const btn = e.target.closest('[data-oh-async-refresh]');
        if (!btn || !activeAsyncSec) return;
        delete cache[activeAsyncSec];
        loadAsyncSection(activeAsyncSec, true);
    });

    // Event-delegated cockpit drill-down jump links -> activate matching tab and scroll smoothly
    document.getElementById('ohSiteCockpit')?.addEventListener('click', function(e) {
        const jump = e.target.closest('[data-oh-jump-tab]');
        if (!jump) return;
        e.preventDefault();
        const key = jump.dataset.ohJumpTab;
        const targetTab = document.querySelector('#ohSiteTabs a[data-local="' + key + '"], #ohSiteTabs a[data-section="' + key + '"]');
        if (targetTab) {
            targetTab.click();
            document.getElementById('ohSiteDrilldown')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    });

    tabs.forEach(a => a.addEventListener('click', function(e) {
        e.preventDefault();
        tabs.forEach(t => t.parentElement.classList.remove('active'));
        this.parentElement.classList.add('active');
        const localTab = this.dataset.local;
        const sec = this.dataset.section;
        devPane.style.display = 'none';
        if (lanPane) lanPane.style.display = 'none';
        if (redPane) redPane.style.display = 'none';
        if (epPane) epPane.style.display = 'none';
        if (pathPane) pathPane.style.display = 'none';
        if (aiPane) aiPane.style.display = 'none';
        asyncPane.style.display = 'none';
        if (localTab === 'devices' || (!localTab && !sec)) { activeAsyncSec = null; devPane.style.display = ''; return; }
        if (localTab === 'lan' && lanPane) { activeAsyncSec = null; lanPane.style.display = ''; return; }
        if (localTab === 'redundancy' && redPane) { activeAsyncSec = null; redPane.style.display = ''; return; }
        if (localTab === 'endpoints' && epPane) { activeAsyncSec = null; epPane.style.display = ''; return; }
        if (localTab === 'path' && pathPane) { activeAsyncSec = null; pathPane.style.display = ''; return; }
        if (localTab === 'ai' && aiPane) { activeAsyncSec = null; aiPane.style.display = ''; return; }
        asyncPane.style.display = '';
        loadAsyncSection(sec, false);
    }));

    // Topology Evidence Layers Live Toggle (Consistent Visual Language)
    document.getElementById('ohLayerBar')?.addEventListener('click', function(e) {
        const btn = e.target.closest('[data-oh-layer]');
        if (!btn) return;
        const next = btn.dataset.active === '1' ? '0' : '1';
        btn.dataset.active = next;
        btn.classList.toggle('btn-primary', next === '1');
        btn.classList.toggle('btn-default', next !== '1');
        const active = new Set();
        document.querySelectorAll('#ohLayerBar [data-oh-layer][data-active="1"]').forEach(b => active.add(b.dataset.ohLayer));
        const anyLinkLayer = active.has('discovered') || active.has('inferred') || active.has('physical') || active.has('logical');
        document.querySelectorAll('#ohLldpSvg .oh-topo-edge').forEach(g => {
            const ev = g.dataset.evidence || 'discovered';
            const isLog = g.dataset.logical === '1';
            const isSpof = g.dataset.spof === '1';
            const isInc = g.dataset.incident === '1';
            const vis = !anyLinkLayer || active.has(ev) || (isLog && active.has('logical'));
            g.style.display = vis ? '' : 'none';
            let col = '#94a3b8';
            if (active.has('incident') && isInc) col = '#ef4444';
            else if (active.has('operational')) col = g.dataset.opColor || '#16a34a';
            else if (active.has('resilience')) col = isSpof ? '#f97316' : '#16a34a';
            else col = ev === 'physical' ? '#94a3b8' : '#3b82f6';
            if (active.has('resilience') && isSpof && col === '#16a34a') col = '#f97316';
            g.querySelectorAll('.oh-edge-stroke, .oh-edge-pill').forEach(el => el.setAttribute('stroke', col));
        });
        document.querySelectorAll('#ohLldpSvg .oh-topo-node').forEach(g => {
            const rect = g.querySelector('.oh-node-card');
            if (!rect) return;
            let col = g.dataset.defaultStroke || '#334155';
            if (active.has('incident') && g.dataset.incident === '1') col = '#ef4444';
            else if (active.has('change') && g.dataset.changed === '1') col = '#3b82f6';
            rect.setAttribute('stroke', col);
        });
    });

    // Topology Time Travel Compare & Snapshot Capture
    document.getElementById('ohTopoDiffBtn')?.addEventListener('click', function() {
        const val = (document.getElementById('ohTopoTimeSelect')?.value || 'preset:current');
        const box = document.getElementById('ohTopoTimeResult');
        if (!box) return;
        box.innerHTML = '<div class="oh-skel" style="width:70%"></div>';
        let qs = val.startsWith('snap:') ? ('snapshot_id=' + encodeURIComponent(val.slice(5))) : ('preset=' + encodeURIComponent(val.slice(7)));
        fetch('{{ route('ops_hub.sites.topology.time_travel', ['locationId' => $site['location_id']]) }}?' + qs, { headers: { 'Accept': 'application/json' } })
            .then(r => r.json())
            .then(res => {
                if (!res.ok) { box.innerHTML = '<span class="text-danger">' + esc(res.error || 'Failed to load snapshot') + '</span>'; return; }
                if (!res.diff_vs_current) {
                    box.innerHTML = '<span class="oh-badge oh-b-info">Current Live</span> ' + Number(res.current_summary?.nodes || 0) + ' nodes · ' + Number(res.current_summary?.edges || 0) + ' links (select a past snapshot or capture one first to diff).';
                    return;
                }
                const d = res.diff_vs_current;
                const snapLbl = res.selected_snapshot ? (res.selected_snapshot.captured_at + ' · ' + (res.selected_snapshot.label || res.selected_snapshot.trigger_type)) : res.preset;
                if (!d.has_changes) {
                    box.innerHTML = '<span class="oh-badge oh-b-ok">Identical</span> No topology changes since <strong>' + esc(snapLbl) + '</strong>.';
                    return;
                }
                let html = '<div style="margin-bottom:6px"><strong>Diff vs ' + esc(snapLbl) + ':</strong> <span class="oh-badge oh-b-warn">' + Number(d.total_changes) + ' change(s)</span></div><div style="display:flex;gap:5px;flex-wrap:wrap;margin-bottom:6px">';
                if ((d.disappeared_connections || []).length) html += '<span class="oh-badge oh-b-crit">' + d.disappeared_connections.length + ' disappeared</span>';
                if ((d.new_connections || []).length) html += '<span class="oh-badge oh-b-ok">' + d.new_connections.length + ' new</span>';
                if ((d.changed_neighbors || []).length) html += '<span class="oh-badge oh-b-warn">' + d.changed_neighbors.length + ' changed neighbor</span>';
                if ((d.lag_membership_changes || []).length) html += '<span class="oh-badge oh-b-warn">' + d.lag_membership_changes.length + ' LAG change</span>';
                if ((d.unreachable_devices || []).length) html += '<span class="oh-badge oh-b-crit">' + d.unreachable_devices.length + ' unreachable</span>';
                if ((d.changed_endpoint_attachments || []).length) html += '<span class="oh-badge oh-b-info">' + d.changed_endpoint_attachments.length + ' moved endpoint</span>';
                html += '</div><ul style="margin:0;padding-left:16px;font-size:11.5px">';
                (d.unreachable_devices || []).forEach(u => { html += '<li class="text-danger">Unreachable: <strong>' + esc(u.hostname) + '</strong> (' + esc(u.reason) + ')</li>'; });
                (d.disappeared_connections || []).forEach(c => { html += '<li class="text-danger">Disappeared link: ' + esc(c.source_host) + ' &harr; ' + esc(c.target_host) + '</li>'; });
                (d.lag_membership_changes || []).forEach(l => { html += '<li class="text-warning">LAG change: ' + esc(l.summary) + '</li>'; });
                (d.changed_neighbors || []).forEach(n => { html += '<li class="text-warning">Neighbor moved on ' + esc(n.local_host + ':' + n.local_port) + ': ' + esc(n.before_neighbor) + ' &rarr; ' + esc(n.after_neighbor) + '</li>'; });
                (d.new_connections || []).forEach(c => { html += '<li class="text-success">New link: ' + esc(c.source_host) + ' &harr; ' + esc(c.target_host) + '</li>'; });
                (d.changed_endpoint_attachments || []).forEach(m => { html += '<li>Endpoint moved (' + esc(m.hostname) + '): ' + esc(m.before_attachment) + ' &rarr; ' + esc(m.after_attachment) + '</li>'; });
                box.innerHTML = html + '</ul>';
            })
            .catch(() => { box.innerHTML = '<span class="text-danger">Topology time travel request failed.</span>'; });
    });

    document.getElementById('ohTopoSnapBtn')?.addEventListener('click', function() {
        const btn = this;
        const box = document.getElementById('ohTopoTimeResult');
        btn.disabled = true;
        fetch('{{ route('ops_hub.sites.topology.snapshot', ['locationId' => $site['location_id']]) }}', {
            method: 'POST',
            headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
            body: JSON.stringify({ trigger_type: 'before_change', label: 'Manual / Pre-change snapshot' })
        })
            .then(r => r.json())
            .then(res => {
                if (res.ok && box) box.innerHTML = '<span class="oh-badge oh-b-ok">Snapshot captured</span> Saved for time-travel comparison (hash <code>' + esc((res.snapshot?.hash || '').slice(0, 10)) + '</code>).';
            })
            .finally(() => { btn.disabled = false; });
    });

    // Failure Impact Simulation Handler
    document.getElementById('ohFailSimBtn')?.addEventListener('click', function() {
        const raw = (document.getElementById('ohFailTargetSelect')?.value || '');
        const box = document.getElementById('ohFailSimResult');
        if (!raw || !box) return;
        const sep = raw.indexOf(':');
        const tType = raw.slice(0, sep);
        const tId = raw.slice(sep + 1);
        box.innerHTML = '<div class="oh-skel" style="width:75%"></div>';
        const url = '{{ route('ops_hub.sites.topology.simulate', ['locationId' => $site['location_id']]) }}?target_type=' + encodeURIComponent(tType) + '&target_id=' + encodeURIComponent(tId);
        fetch(url, { headers: { 'Accept': 'application/json' } })
            .then(r => r.json())
            .then(res => {
                if (!res.ok) { box.innerHTML = '<span class="text-danger">' + esc(res.error || 'Simulation failed') + '</span>'; return; }
                const sCls = res.severity === 'critical' ? 'oh-b-crit' : (res.severity === 'high' || res.severity === 'medium' ? 'oh-b-warn' : 'oh-b-ok');
                const tc = res.topology_confidence || {};
                const cCls = tc.confidence === 'high' ? 'oh-b-ok' : (tc.confidence === 'medium' ? 'oh-b-warn' : 'oh-b-muted');
                let html = '<div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:6px;margin-bottom:6px"><strong>' + esc(res.target_label) + '</strong><span class="oh-badge ' + sCls + '">' + esc(res.headline) + '</span></div>';
                html += '<div style="font-size:11.5px;margin-bottom:5px"><span class="oh-badge ' + cCls + '" style="font-size:10px">Topology confidence: ' + esc(tc.confidence || 'unknown') + ' (' + Number(tc.completeness_pct || 0) + '% linked)</span>';
                if (res.semaphore_plan?.requires_maintenance_window) html += ' <span class="oh-badge oh-b-info" style="font-size:10px">Semaphore: maintenance window advised</span>';
                html += '</div>';
                if ((res.isolated_devices || []).length) {
                    html += '<div style="font-size:11.5px;margin-bottom:4px"><strong>Potentially isolated:</strong> ' + res.isolated_devices.slice(0, 8).map(d => '<code>' + esc(d.label) + '</code>').join(' ') + (res.isolated_devices.length > 8 ? ' +' + (res.isolated_devices.length - 8) + ' more' : '') + '</div>';
                }
                if ((tc.caveats || []).length) {
                    html += '<div class="oh-muted" style="font-size:11px">' + esc(tc.caveats[0]) + '</div>';
                }
                box.innerHTML = html;
            })
            .catch(() => { box.innerHTML = '<span class="text-danger">Failure simulation request failed.</span>'; });
    });

    // In-Page Site-Locked Universal 9-Source Endpoint Investigation AJAX handler
    document.getElementById('ohSiteEpForm')?.addEventListener('submit', function(e) {
        e.preventDefault();
        const q = (document.getElementById('ohSiteEpQuery')?.value || '').trim();
        const vlan = (document.getElementById('ohSiteEpVlan')?.value || '').trim();
        const vrf = (document.getElementById('ohSiteEpVrf')?.value || '').trim();
        const box = document.getElementById('ohSiteEpResults');
        if (!q || !box) return;
        box.innerHTML = '<div class="oh-skel" style="width:70%"></div><div class="oh-skel"></div>';
        let url = '{{ route('ops_hub.endpoint.investigate') }}?location_id={{ (int) $site['location_id'] }}&q=' + encodeURIComponent(q);
        if (vlan) url += '&vlan=' + encodeURIComponent(vlan);
        if (vrf) url += '&vrf=' + encodeURIComponent(vrf);
        fetch(url, { headers: { 'Accept': 'application/json' } })
            .then(r => r.json())
            .then(res => {
                const rows = res.matches || [];
                const d = res.dossier || null;
                if (!rows.length || !d) {
                    box.innerHTML = '<div class="oh-sub oh-muted">' + esc(res.note || res.error || ('No matching endpoints found for ' + q)) + '</div>';
                    return;
                }
                const sw = d.connected_switch_port || {}, nac = d.authentication || {}, vl = d.assigned_vlan || {}, ipam = d.address_assignment || {}, tr = d.traffic_profile || {}, loc = d.physical_location || {}, hist = d.port_history || {}, conn = d.connectivity_evidence || {}, ai = d.investigation_summary || {};
                let html = '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:8px;margin-bottom:12px">';
                html += `<div class="oh-sub"><div class="oh-muted" style="font-size:10.5px;text-transform:uppercase">Switch &amp; Port · ${esc(sw.source || 'LibreNMS FDB')}</div><div style="margin-top:4px">${sw.device_id ? devLink(sw.device_id, sw.switch) : esc(sw.switch)} · <code>${esc(sw.interface || '—')}</code> <span class="oh-badge ${sw.is_edge_port ? 'oh-b-ok' : 'oh-b-warn'}" style="font-size:10px">${sw.is_edge_port ? 'Edge' : 'Trunk'} ${Number(sw.confidence || 0)}%</span></div><div class="oh-muted" style="font-size:11.5px;margin-top:2px">MAC <code>${esc(sw.mac || '—')}</code> ${esc(sw.vendor || '')} · Port ${esc(sw.oper_status || 'unknown')}</div></div>`;
                html += `<div class="oh-sub"><div class="oh-muted" style="font-size:10.5px;text-transform:uppercase">Authentication · ${esc(nac.source || 'NAC')}</div><div style="margin-top:4px"><span class="oh-badge ${nac.available ? 'oh-b-info' : 'oh-b-muted'}">${esc(nac.status || 'N/A')}</span> ${nac.method ? '<code>'+esc(nac.method)+'</code>' : ''}</div><div class="oh-muted" style="font-size:11.5px;margin-top:2px">${nac.username ? 'User: '+esc(nac.username) : 'No 802.1X username recorded'}</div></div>`;
                html += `<div class="oh-sub"><div class="oh-muted" style="font-size:10.5px;text-transform:uppercase">Assigned VLAN · ${esc(vl.source || 'LibreNMS')}</div><div style="margin-top:4px"><strong>${vl.vlan_id ? 'VLAN ' + Number(vl.vlan_id) : 'Not recorded'}</strong> ${vl.vlan_name ? '<span class="oh-muted">(' + esc(vl.vlan_name) + ')</span>' : ''}</div><div class="oh-muted" style="font-size:11.5px;margin-top:2px">${vl.vrf ? 'VRF: ' + esc(vl.vrf) : 'Default VRF'}</div></div>`;
                html += `<div class="oh-sub"><div class="oh-muted" style="font-size:10.5px;text-transform:uppercase">Address Assignment · ${esc(ipam.source || 'BlueCat')}</div><div style="margin-top:4px"><strong>${esc(ipam.ip || '—')}</strong> ${ipam.hostname ? '<span class="oh-muted">(' + esc(ipam.hostname) + ')</span>' : ''}</div><div class="oh-muted" style="font-size:11.5px;margin-top:2px">${ipam.bluecat_url ? '<a href="' + esc(ipam.bluecat_url) + '" target="_blank" rel="noopener">Open in BlueCat &nearr;</a>' : 'BlueCat not configured (configure in Settings)'}</div></div>`;
                html += `<div class="oh-sub"><div class="oh-muted" style="font-size:10.5px;text-transform:uppercase">Traffic Profile · ${esc(tr.source || 'Akvorado')}</div><div style="margin-top:4px">In ${fmtBps(tr.in_bps)} / Out ${fmtBps(tr.out_bps)} (${Number(tr.util_pct || 0).toFixed(1)}%)</div><div class="oh-muted" style="font-size:11.5px;margin-top:2px">${tr.akvorado_url ? '<a href="' + esc(tr.akvorado_url) + '">Inspect flows in Akvorado &rarr;</a>' : 'Errors/discards: ' + Number(tr.err_discards || 0)}</div></div>`;
                html += `<div class="oh-sub"><div class="oh-muted" style="font-size:10.5px;text-transform:uppercase">Physical Location · ${esc(loc.source || 'Nautobot')}</div><div style="margin-top:4px"><strong>${esc(loc.site_name || '—')}</strong> ${loc.network_zone ? '<span class="oh-badge oh-b-muted" style="font-size:10px">'+esc(loc.network_zone)+'</span>' : ''}</div><div class="oh-muted" style="font-size:11.5px;margin-top:2px">${esc(loc.breadcrumb || '')} ${loc.nautobot_url ? '· <a href="' + esc(loc.nautobot_url) + '">Nautobot &rarr;</a>' : ''}</div></div>`;
                html += `<div class="oh-sub"><div class="oh-muted" style="font-size:10.5px;text-transform:uppercase">Port History · ${esc(hist.source || 'LibreNMS / Graylog')}</div><div style="margin-top:4px"><strong>${Number(hist.recent_events_count || 0)}</strong> event(s) in last 7d</div><div class="oh-muted" style="font-size:11.5px;margin-top:2px">${hist.events && hist.events[0] ? esc(hist.events[0].message) : 'No recent flaps recorded'} ${hist.graylog_url ? '· <a href="' + esc(hist.graylog_url) + '">Graylog &rarr;</a>' : ''}</div></div>`;
                html += `<div class="oh-sub"><div class="oh-muted" style="font-size:10.5px;text-transform:uppercase">Connectivity Evidence · ${esc(conn.source || 'MTR')}</div><div style="margin-top:4px">Port: <span class="oh-badge ${conn.switch_port_status === 'up' ? 'oh-b-ok' : (conn.switch_port_status === 'down' ? 'oh-b-crit' : 'oh-b-muted')}">${esc(conn.switch_port_status || 'unknown')}</span></div><div class="oh-muted" style="font-size:11.5px;margin-top:2px">${conn.mtr_url ? '<a href="' + esc(conn.mtr_url) + '">Run live MTR to ' + esc(conn.target) + ' &rarr;</a>' : 'MTR plugin not enabled'}</div></div>`;
                html += `<div class="oh-sub" style="border-left:3px solid ${ai.status === 'attention' ? '#f59e0b' : '#10b981'}"><div class="oh-muted" style="font-size:10.5px;text-transform:uppercase">Investigation Summary · ${esc(ai.source || 'AI')}</div><div style="margin-top:4px;font-size:12px"><strong>${esc(ai.headline || '')}</strong></div><div class="oh-muted" style="font-size:11.5px;margin-top:3px">Next: ${esc(ai.next_action || '')}${ai.deep_link ? ' · <a href="' + esc(ai.deep_link) + '">Deep AI &rarr;</a>' : ''}</div></div>`;
                html += '</div>';

                if (rows.length > 1) {
                    html += '<div class="table-responsive"><table class="table table-condensed table-hover" style="margin:0;font-size:12px"><thead><tr class="oh-muted"><th>Confidence</th><th>IP / MAC</th><th>Switch &amp; Interface</th><th>VLAN</th><th>Last Seen</th><th>NAC</th></tr></thead><tbody>';
                    rows.forEach(ep => {
                        html += `<tr><td><span class="oh-badge ${ep.is_edge_port ? 'oh-b-ok' : 'oh-b-muted'}">${ep.is_edge_port ? 'Edge' : 'Trunk'}</span> <span class="oh-badge oh-b-info">${Number(ep.confidence || 0)}%</span></td><td><strong>${esc(ep.ip || '—')}</strong> <code>${esc(ep.mac || '')}</code></td><td>${devLink(ep.device_id, ep.switch)} · <code>${esc(ep.interface || '')}</code></td><td class="oh-muted">${esc(ep.vlan || '—')}</td><td class="oh-muted">${esc(ep.last_seen_human || 'unknown')}</td><td class="oh-muted">${esc(ep.nac_status || 'N/A')}</td></tr>`;
                    });
                    html += '</tbody></table></div>';
                }
                box.innerHTML = html;
            })
            .catch(() => { box.innerHTML = '<div class="alert alert-danger" style="margin:0">Universal endpoint investigation failed.</div>'; });
    });

    // In-Page Site-Locked LAN Path Explorer AJAX handler
    document.getElementById('ohSitePathForm')?.addEventListener('submit', function(e) {
        e.preventDefault();
        const src = (document.getElementById('ohSitePathSrc')?.value || '').trim();
        const dst = (document.getElementById('ohSitePathDst')?.value || '').trim();
        const box = document.getElementById('ohSitePathResults');
        if (!src || !dst || !box) return;
        box.innerHTML = '<div class="oh-skel" style="width:65%"></div><div class="oh-skel"></div><div class="oh-skel" style="width:80%"></div>';
        const url = '{{ route('ops_hub.operations.lan_path') }}?location_id={{ (int) $site['location_id'] }}&src=' + encodeURIComponent(src) + '&dst=' + encodeURIComponent(dst);
        fetch(url, { headers: { 'Accept': 'application/json' } })
            .then(r => r.json())
            .then(res => {
                if (!res.ok) { box.innerHTML = '<div class="alert alert-warning" style="margin:0">' + esc(res.error || 'Path could not be reconstructed.') + '</div>'; return; }
                const vCls = res.verification === 'validated_l2' ? 'oh-b-ok' : (res.verification === 'cross_vlan_l3' ? 'oh-b-info' : (res.verification === 'inferred_lldp' ? 'oh-b-warn' : 'oh-b-crit'));
                let html = '<div class="oh-sub"><div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:12px"><div><strong>' + esc(res.source?.label || src) + '</strong> &harr; <strong>' + esc(res.destination?.label || dst) + '</strong></div><span class="oh-badge ' + vCls + '">' + esc(res.verification_label || '') + '</span></div>';
                (res.hops || []).forEach((h, i) => {
                    const last = i === (res.hops.length - 1);
                    const dotCol = h.status === 'critical' ? '#ef4444' : (h.status === 'degraded' ? '#f59e0b' : '#1e3a5f');
                    const bCls = h.status === 'critical' ? 'oh-b-crit' : (h.status === 'degraded' ? 'oh-b-warn' : 'oh-b-ok');
                    const titleHtml = h.device_id ? devLink(h.device_id, h.title) : ('<strong>' + esc(h.title) + '</strong>');
                    html += `<div style="display:flex;gap:10px"><div style="display:flex;flex-direction:column;align-items:center;width:22px"><div style="width:20px;height:20px;border-radius:50%;background:${dotCol};color:#fff;font-size:11px;font-weight:700;display:flex;align-items:center;justify-content:center">${Number(h.step)}</div>${last ? '' : '<div style="width:2px;flex:1;min-height:18px;background:var(--oh-border,#334155);margin:2px 0"></div>'}</div><div style="flex:1;padding-bottom:${last ? '2px' : '10px'}">${titleHtml} <span class="oh-badge ${bCls}">${esc(h.status_label || '')}</span>${h.subtitle ? '<div class="oh-muted" style="font-size:12px;margin-top:2px">' + esc(h.subtitle) + '</div>' : ''}</div></div>`;
                });
                (res.bottlenecks || []).forEach(b => {
                    const col = b.severity === 'critical' ? '#ef4444' : (b.severity === 'info' ? '#3b82f6' : '#f59e0b');
                    html += `<div style="margin-top:8px;padding:8px 10px;border-radius:7px;border:1px solid ${col}"><strong style="color:${col}">${esc(b.title)}</strong><div style="font-size:12px">${esc(b.detail)}</div></div>`;
                });
                box.innerHTML = html + '</div>';
            })
            .catch(() => { box.innerHTML = '<div class="alert alert-danger" style="margin:0">Path trace request failed.</div>'; });
    });
})();
</script>
@endsection

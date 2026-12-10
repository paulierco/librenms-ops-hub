@extends('ops-hub::layouts.hub')

@section('ops_hub_content')
<div class="row">
    {{-- External Tools & Launchpad Manager --}}
    <div class="col-md-7" id="tools">
        <div class="oh-card">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:14px">
                <div>
                    <h4 style="margin:0;font-weight:700"><i class="fa fa-rocket"></i> Add External Tool / Bookmark Card</h4>
                    <div class="oh-muted" style="font-size:12px">Upload a logo/picture (PNG/JPG/WebP/SVG, max 2 MB) or pick an icon + color</div>
                </div>
                <a href="{{ route('ops_hub.tools.export') }}" class="btn btn-default btn-xs"><i class="fa fa-download"></i> Export JSON</a>
            </div>

            <form method="POST" action="{{ route('ops_hub.tools.store') }}" enctype="multipart/form-data">
                @csrf
                <div class="row">
                    <div class="col-sm-6 form-group">
                        <label>Tool Name *</label>
                        <input type="text" name="name" class="form-control input-sm" placeholder="e.g. FortiManager, ServiceNow, Grafana" required>
                    </div>
                    <div class="col-sm-6 form-group">
                        <label>Category</label>
                        <select name="category" class="form-control input-sm">
                            @foreach($categories as $c)
                                <option value="{{ $c }}">{{ $c }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>

                <div class="form-group">
                    <label>URL *</label>
                    <input type="url" name="url" class="form-control input-sm" placeholder="https://tool.example.com" required>
                </div>

                <div class="row">
                    <div class="col-sm-6 form-group">
                        <label>Subtitle / Description</label>
                        <input type="text" name="subtitle" class="form-control input-sm" placeholder="Firewall fleet management">
                    </div>
                    <div class="col-sm-6 form-group">
                        <label>Site Deep-Link Template (Optional)</label>
                        <input type="text" name="site_url_template" class="form-control input-sm" placeholder="https://tool.corp/site/@{{site}}">
                        <small class="oh-muted">Placeholders: <code>@{{site}}</code>, <code>@{{site_code}}</code>, <code>@{{location_id}}</code></small>
                    </div>
                </div>

                <div class="row">
                    <div class="col-sm-5 form-group">
                        <label>Logo / Picture Upload</label>
                        <input type="file" name="logo" accept=".png,.jpg,.jpeg,.webp,.gif,.svg" class="form-control input-sm">
                    </div>
                    <div class="col-sm-4 form-group">
                        <label>Fallback Icon (FontAwesome)</label>
                        <input type="text" name="icon" class="form-control input-sm" value="fa-external-link">
                    </div>
                    <div class="col-sm-3 form-group">
                        <label>Accent Color</label>
                        <input type="color" name="accent_color" class="form-control input-sm" value="#3b82f6">
                    </div>
                </div>

                <div class="row">
                    <div class="col-sm-4 form-group">
                        <label>Visibility (RBAC)</label>
                        <select name="required_role" class="form-control input-sm">
                            <option value="">All LibreNMS users</option>
                            <option value="admin">Admins only</option>
                        </select>
                    </div>
                    <div class="col-sm-4 form-group">
                        <label>Live Health Probe URL</label>
                        <input type="url" name="probe_url" class="form-control input-sm" placeholder="Defaults to main URL">
                    </div>
                    <div class="col-sm-4 form-group" style="padding-top:22px">
                        <label style="margin-right:10px"><input type="checkbox" name="probe_enabled" value="1"> Live status dot</label>
                        <label><input type="checkbox" name="show_on_site" value="1"> Show on Sites</label>
                    </div>
                </div>

                <button type="submit" class="btn btn-primary btn-sm"><i class="fa fa-plus"></i> Add to Launchpad</button>
            </form>

            <hr>
            <h5 style="font-weight:700">Configured Team Tools ({{ count($tools) }})</h5>
            @if(count($tools) === 0)
                <div class="oh-muted">No team tools configured yet.</div>
            @else
                <table class="table table-condensed" style="margin:0">
                    <thead><tr class="oh-muted"><th>Tool</th><th>Category</th><th>Probe</th><th></th></tr></thead>
                    <tbody>
                        @foreach($tools as $t)
                            <tr>
                                <td>
                                    <strong>{{ $t['name'] }}</strong>
                                    <div class="oh-muted" style="font-size:11px">{{ $t['url'] }}</div>
                                </td>
                                <td>{{ $t['category'] }}</td>
                                <td>{{ !empty($t['probe_enabled']) ? 'Enabled' : 'Off' }}</td>
                                <td style="text-align:right">
                                    <form method="POST" action="{{ route('ops_hub.tools.destroy', ['slug' => $t['slug']]) }}" style="margin:0" onsubmit="return confirm('Remove this tool?')">
                                        @csrf @method('DELETE')
                                        <button type="submit" class="btn btn-xs btn-danger">Delete</button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </div>
    </div>

    {{-- Platform & Authoritative Source-of-Truth Settings --}}
    <div class="col-md-5">
        <div class="oh-card">
            <h4 style="margin:0 0 12px;font-weight:700"><i class="fa fa-sliders"></i> Platform &amp; Scale Settings</h4>
            <div class="oh-sub" style="margin-bottom:14px;font-size:12px">
                Active storage driver: <strong>{{ $storageDriver }}</strong>
                @if(!$hasDbTables)
                    <div class="text-warning" style="margin-top:4px">Database snapshot tables not migrated yet (using file fallback). Run <code>php artisan migrate</code> for multi-node HA MySQL snapshots.</div>
                @endif
            </div>

            <form method="POST" action="{{ route('ops_hub.settings.save') }}">
                @csrf
                <div class="checkbox" style="margin-top:0">
                    <label><input type="checkbox" name="schedule_enabled" value="1" {{ !empty($settings['schedule_enabled']) ? 'checked' : '' }}> Enable background snapshot refresh</label>
                </div>
                <div class="checkbox">
                    <label><input type="checkbox" name="auto_sync_custom_maps" value="1" {{ !empty($settings['auto_sync_custom_maps']) ? 'checked' : '' }}> Auto-sync LibreNMS Custom Maps daily (03:15)</label>
                </div>
                <div class="checkbox">
                    <label><input type="checkbox" name="probe_verify_ssl" value="1" {{ !empty($settings['probe_verify_ssl']) ? 'checked' : '' }}> Verify TLS certificates on probes</label>
                </div>

                <details style="margin:12px 0;padding:10px 12px;border-radius:8px;background:var(--oh-sub);border:1px solid var(--oh-border)">
                    <summary style="cursor:pointer;font-size:12.5px;font-weight:600">Advanced settings</summary>
                    <div style="margin-top:12px">
                        <div class="form-group">
                            <label>Authoritative Compliance Source</label>
                            <select name="sot_compliance" class="form-control input-sm">
                                <option value="nautobot" {{ ($settings['sot_compliance'] ?? '') === 'nautobot' ? 'selected' : '' }}>Nautobot Golden Config</option>
                                <option value="semaphore" {{ ($settings['sot_compliance'] ?? '') === 'semaphore' ? 'selected' : '' }}>Semaphore Compliance</option>
                                <option value="oxidized" {{ ($settings['sot_compliance'] ?? '') === 'oxidized' ? 'selected' : '' }}>Oxidized Baseline</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>Authoritative Firmware Lifecycle Source</label>
                            <select name="sot_firmware" class="form-control input-sm">
                                <option value="nautobot" {{ ($settings['sot_firmware'] ?? '') === 'nautobot' ? 'selected' : '' }}>Nautobot Device Lifecycle Mgmt</option>
                                <option value="semaphore" {{ ($settings['sot_firmware'] ?? '') === 'semaphore' ? 'selected' : '' }}>Semaphore Firmware Matrix</option>
                            </select>
                        </div>
                        <div class="row">
                            <div class="col-sm-4 form-group">
                                <label>Map Theme</label>
                                <select name="custom_map_theme" class="form-control input-sm">
                                    <option value="light" {{ ($settings['custom_map_theme'] ?? 'light') === 'light' ? 'selected' : '' }}>Light</option>
                                    <option value="dark" {{ ($settings['custom_map_theme'] ?? 'light') === 'dark' ? 'selected' : '' }}>Dark NOC</option>
                                </select>
                            </div>
                            <div class="col-sm-4 form-group">
                                <label>LACP Cables</label>
                                <select name="custom_map_lacp_mode" class="form-control input-sm">
                                    <option value="physical" {{ ($settings['custom_map_lacp_mode'] ?? 'physical') === 'physical' ? 'selected' : '' }}>Physical (Per-Link)</option>
                                    <option value="logical" {{ ($settings['custom_map_lacp_mode'] ?? 'physical') === 'logical' ? 'selected' : '' }}>Logical (1 LAG)</option>
                                </select>
                            </div>
                            <div class="col-sm-4 form-group">
                                <label>Map Template</label>
                                <select name="custom_map_template" class="form-control input-sm">
                                    <option value="auto" {{ ($settings['custom_map_template'] ?? 'auto') === 'auto' ? 'selected' : '' }}>Auto (IT/OT Split)</option>
                                    <option value="ot-purdue" {{ ($settings['custom_map_template'] ?? 'auto') === 'ot-purdue' ? 'selected' : '' }}>OT Purdue Model</option>
                                </select>
                            </div>
                        </div>
                        <div class="checkbox" style="margin-top:0;margin-bottom:10px">
                            <label><input type="checkbox" name="custom_map_fdb_fallback" value="1" {{ !empty($settings['custom_map_fdb_fallback']) ? 'checked' : '' }}> Link non-LLDP devices via Switch MAC (FDB) &amp; ARP tables</label>
                        </div>
                        <div class="row">
                            <div class="col-sm-6 form-group">
                                <label>Site Snapshot TTL (s)</label>
                                <input type="number" name="site_snapshot_ttl" class="form-control input-sm" value="{{ (int) ($settings['site_snapshot_ttl'] ?? 180) }}">
                            </div>
                            <div class="col-sm-6 form-group">
                                <label>Refresh Interval (min)</label>
                                <input type="number" name="schedule_interval_minutes" class="form-control input-sm" value="{{ (int) ($settings['schedule_interval_minutes'] ?? 5) }}">
                            </div>
                        </div>
                        <div class="row">
                            <div class="col-sm-6 form-group">
                                <label>Cred Rotation Policy (days)</label>
                                <input type="number" name="credential_rotation_days" class="form-control input-sm" value="{{ (int) ($settings['credential_rotation_days'] ?? 90) }}">
                            </div>
                            <div class="col-sm-6 form-group">
                                <label>Probe Timeout (s)</label>
                                <input type="number" name="probe_timeout_seconds" class="form-control input-sm" value="{{ (int) ($settings['probe_timeout_seconds'] ?? 3) }}">
                            </div>
                        </div>
                        <div class="form-group">
                            <label>Local LLM Health URL (optional override)</label>
                            <input type="url" name="local_llm_url" class="form-control input-sm" value="{{ $settings['local_llm_url'] ?? '' }}" placeholder="http://127.0.0.1:11434/api/tags">
                        </div>
                        <div class="form-group">
                            <label>MCP Gateway URL (optional override)</label>
                            <input type="url" name="mcp_gateway_url" class="form-control input-sm" value="{{ $settings['mcp_gateway_url'] ?? '' }}" placeholder="http://127.0.0.1:8220/health">
                        </div>
                        <div class="form-group" style="margin-bottom:0">
                            <label>Oxidized API URL (optional)</label>
                            <input type="url" name="oxidized_url" class="form-control input-sm" value="{{ $settings['oxidized_url'] ?? '' }}" placeholder="http://127.0.0.1:8888/nodes.json">
                        </div>
                    </div>
                </details>

                <div style="display:flex;gap:8px;margin-top:12px">
                    <button type="submit" class="btn btn-primary btn-sm">Save Settings</button>
                </div>
            </form>

            <form method="POST" action="{{ route('ops_hub.settings.reset') }}" style="margin-top:10px" onsubmit="return confirm('Reset all settings to .env defaults?')">
                @csrf
                <button type="submit" class="btn btn-default btn-xs">Reset to .env Defaults</button>
            </form>
        </div>
    </div>
</div>
@endsection

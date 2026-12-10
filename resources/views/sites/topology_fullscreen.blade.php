<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $site['location_name'] }} — Topology Fullscreen · Ops Hub</title>
    <style>
        * { box-sizing: border-box; }
        @php $isDarkFs = ($mapTheme ?? 'light') === 'dark'; @endphp
        html, body { margin: 0; padding: 0; width: 100%; height: 100%; overflow: hidden; font-family: system-ui, -apple-system, Segoe UI, Roboto, Arial, sans-serif; background: {{ $isDarkFs ? '#0b1220' : '#f8fafc' }}; color: {{ $isDarkFs ? '#f1f5f9' : '#0f172a' }}; }
        .oh-fs-bar { height: 46px; padding: 0 14px; background: #0f2238; color: #f8fafc; display: flex; align-items: center; justify-content: space-between; gap: 10px; border-bottom: 1px solid #1e3a5f; }
        .oh-fs-left, .oh-fs-right { display: flex; align-items: center; gap: 8px; flex-wrap: nowrap; min-width: 0; }
        .oh-fs-title { font-weight: 700; font-size: 14px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .oh-fs-sub { font-size: 11.5px; color: #94a3b8; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .oh-fs-btn { display: inline-flex; align-items: center; gap: 5px; padding: 5px 10px; font-size: 12px; font-weight: 600; border-radius: 6px; border: 1px solid rgba(255,255,255,.18); background: rgba(255,255,255,.08); color: #f8fafc; text-decoration: none; cursor: pointer; white-space: nowrap; }
        .oh-fs-btn:hover { background: rgba(255,255,255,.18); color: #ffffff; }
        .oh-fs-btn-primary { background: #2563eb; border-color: #3b82f6; color: #ffffff; }
        .oh-fs-btn-primary:hover { background: #1d4ed8; }
        .oh-fs-btn-active { background: #0284c7; border-color: #38bdf8; }
        .oh-fs-stage { width: 100%; height: calc(100vh - 46px); position: relative; background: {{ $isDarkFs ? '#0b1220' : '#f8fafc' }}; }
        .oh-fs-stage iframe { width: 100%; height: 100%; border: 0; display: block; background: {{ $isDarkFs ? '#0b1220' : '#ffffff' }}; }
        .oh-fs-empty { display: flex; align-items: center; justify-content: center; height: 100%; color: #64748b; font-size: 14px; }
    </style>
</head>
<body>
    <div class="oh-fs-bar">
        <div class="oh-fs-left">
            <a href="{{ route('ops_hub.sites.show', ['locationId' => $site['location_id']]) }}" class="oh-fs-btn">&larr; Site 360&deg;</a>
            <span class="oh-fs-title">{{ $site['location_name'] }} — Network Topology</span>
            @if(!empty($siteSubtitle))
                <span class="oh-fs-sub">· {{ $siteSubtitle }}</span>
            @endif
            @if(count($customMaps) > 1)
                @foreach($customMaps as $cm)
                    @php $isSel = $selectedMap && (int) ($selectedMap['id'] ?? 0) === (int) ($cm['id'] ?? 0); @endphp
                    <button type="button"
                            class="oh-fs-btn {{ $isSel ? 'oh-fs-btn-active' : '' }} oh-fs-map-btn"
                            data-embed="{{ $cm['embed_url'] ?? ($cm['view_url'].'?bare=yes') }}"
                            data-edit="{{ $cm['edit_url'] }}"
                            data-view="{{ $cm['view_url'] }}">
                        {{ $cm['name'] }}
                    </button>
                @endforeach
            @endif
        </div>
        <div class="oh-fs-right">
            <button type="button" class="oh-fs-btn oh-fs-btn-primary" id="ohFsPngBtn" onclick="ohFsExport('png')">PNG</button>
            <button type="button" class="oh-fs-btn oh-fs-btn-primary" id="ohFsPdfBtn" onclick="ohFsExport('pdf')">PDF</button>
            @if($isAdmin)
                <form method="POST" action="{{ route('ops_hub.sites.custom_map.generate', ['locationId' => $site['location_id']]) }}" style="margin:0" onsubmit="return confirm('Recompute clean hierarchical layout and refresh blueprint background?')">
                    @csrf
                    <input type="hidden" name="reset_layout" value="1">
                    <button type="submit" class="oh-fs-btn">Re-Layout</button>
                </form>
            @endif
            @if($selectedMap)
                <a href="{{ $selectedMap['edit_url'] }}" target="_blank" class="oh-fs-btn" id="ohFsEditBtn">Edit in LibreNMS</a>
                <a href="{{ $selectedMap['view_url'] }}" target="_blank" class="oh-fs-btn" id="ohFsRawBtn">Native Map &nearr;</a>
            @endif
        </div>
    </div>

    <div class="oh-fs-stage">
        @if($selectedMap)
            <iframe id="ohFsFrame" src="{{ $selectedMap['embed_url'] ?? ($selectedMap['view_url'].'?bare=yes') }}"></iframe>
        @else
            <div class="oh-fs-empty">No LibreNMS Custom Map linked to {{ $site['location_name'] }} yet.</div>
        @endif
    </div>

    <script>
    (function() {
        const siteName = @json((string) ($site['location_name'] ?? 'Site'));
        const siteSlug = siteName.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '') || 'site';
        const adjacencies = @json(array_values($lldpGraph['adjacencies'] ?? []));

        document.querySelectorAll('.oh-fs-map-btn').forEach(btn => btn.addEventListener('click', function() {
            document.querySelectorAll('.oh-fs-map-btn').forEach(b => b.classList.remove('oh-fs-btn-active'));
            this.classList.add('oh-fs-btn-active');
            const frame = document.getElementById('ohFsFrame');
            if (frame) frame.src = this.dataset.embed;
            const editBtn = document.getElementById('ohFsEditBtn');
            if (editBtn) editBtn.href = this.dataset.edit;
            const rawBtn = document.getElementById('ohFsRawBtn');
            if (rawBtn) rawBtn.href = this.dataset.view;
        }));

        function cropCanvasWhitespace(srcCanvas, pad) {
            const w = srcCanvas.width, h = srcCanvas.height;
            const bgFill = @json(($mapTheme ?? 'light') === 'dark' ? '#0b1220' : '#ffffff');
            const tmp = document.createElement('canvas');
            tmp.width = w; tmp.height = h;
            const tctx = tmp.getContext('2d', { willReadFrequently: true });
            tctx.fillStyle = bgFill;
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
            octx.fillStyle = bgFill;
            octx.fillRect(0, 0, out.width, out.height);
            octx.drawImage(tmp, sx, sy, sw, sh, pad, pad, sw, sh);
            return out;
        }

        function escHtml(v) {
            return String(v ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
        }

        function buildAdjacencyHtml() {
            if (!adjacencies.length) return '';
            let html = '<div class="adj"><h3>Discovered Links &amp; Ports (' + adjacencies.length + ')</h3><table><thead><tr><th>Local Device : Port</th><th>Remote Neighbor : Port</th><th>Proto</th><th>Speed / Util</th><th>Status</th></tr></thead><tbody>';
            adjacencies.forEach(a => {
                const spd = (a.speed_label || '—') + (Number(a.util_pct) > 0 ? ' · ' + a.util_pct + '%' : '');
                html += '<tr><td>' + escHtml(a.local_host) + ' : <code>' + escHtml(a.local_port) + '</code></td><td>' + escHtml(a.remote_host) + (a.remote_port ? ' : <code>' + escHtml(a.remote_port) + '</code>' : '') + '</td><td>' + escHtml(a.protocol) + '</td><td>' + escHtml(spd) + '</td><td>' + escHtml(a.status) + '</td></tr>';
            });
            return html + '</tbody></table></div>';
        }

        window.ohFsExport = function(format) {
            const frame = document.getElementById('ohFsFrame');
            if (!frame) return;
            try {
                const srcCanvas = frame.contentDocument && frame.contentDocument.querySelector('canvas');
                if (!srcCanvas || !srcCanvas.width || !srcCanvas.height) {
                    alert('Map is still loading — please wait a second and try again.');
                    return;
                }
                const cropped = cropCanvasWhitespace(srcCanvas, 18);
                const dataUrl = cropped.toDataURL('image/png');
                if (format === 'png') {
                    const a = document.createElement('a');
                    a.href = dataUrl;
                    a.download = siteSlug + '-topology.png';
                    document.body.appendChild(a);
                    a.click();
                    a.remove();
                    return;
                }
                const w = window.open('', '_blank', 'width=1280,height=860');
                if (!w) {
                    alert('Please allow popups for this LibreNMS site to export PDF.');
                    return;
                }
                const stamp = new Date().toISOString().replace('T', ' ').slice(0, 19) + ' UTC';
                w.document.open();
                w.document.write(`<!doctype html><html><head><meta charset="utf-8"><base href="${window.location.origin}/"><title>${escHtml(siteName)} — Network Topology</title><style>
                    @page { size: landscape; margin: 8mm; }
                    body { font-family: system-ui, -apple-system, Segoe UI, Roboto, Arial, sans-serif; color: #0f172a; margin: 0; padding: 10px; background: #fff; }
                    .canvas-box { text-align: center; }
                    .canvas-box img { max-width: 100%; max-height: 88vh; height: auto; }
                    .meta { text-align: right; font-size: 10px; color: #64748b; margin-top: 4px; }
                    .adj { margin-top: 16px; page-break-before: always; break-before: page; }
                    .adj h3 { font-size: 13px; margin: 0 0 6px; }
                    table { width: 100%; border-collapse: collapse; font-size: 10.5px; }
                    tr { break-inside: avoid; page-break-inside: avoid; }
                    th, td { text-align: left; padding: 4px 7px; border-bottom: 1px solid #e2e8f0; }
                    th { background: #f8fafc; color: #475569; font-weight: 600; }
                    @media print { body { padding: 0; } }
                </style></head><body>
                    <div class="canvas-box"><img src="${dataUrl}" alt="${escHtml(siteName)} Network Topology"></div>
                    <div class="meta">Exported ${stamp}</div>
                    ${buildAdjacencyHtml()}
                </body></html>`);
                w.document.close();
                setTimeout(() => { try { w.focus(); w.print(); } catch (e) {} }, 250);
            } catch (err) {
                alert('Unable to capture Custom Map canvas from iframe.');
            }
        };
    })();
    </script>
</body>
</html>

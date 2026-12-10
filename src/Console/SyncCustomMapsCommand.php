<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use LibreNMS\Plugins\OpsHub\Services\NautobotSiteMetadataService;
use LibreNMS\Plugins\OpsHub\Services\SettingsStore;
use LibreNMS\Plugins\OpsHub\Services\SiteLldpTopologyService;
use LibreNMS\Plugins\OpsHub\Services\SnapshotStore;
use Throwable;

/**
 * Daily automated builder/updater for LibreNMS Custom Maps per site from LLDP/CDP topology.
 *
 * Preserves manually dragged node positions by default (`--reset-layout` overrides),
 * adds new switches, updates changed LLDP links, organizes maps into regional menu groups,
 * and optionally creates nested Global -> Region -> Site linked navigation maps (`--build-hierarchy`).
 */
final class SyncCustomMapsCommand extends Command
{
    protected $signature = 'ops-hub:sync-custom-maps
        {--site= : Only sync a single LibreNMS location_id}
        {--min-links=1 : Minimum active LLDP/CDP links required to create a map (default: 1)}
        {--reset-layout : Recalculate all node (x, y) coordinates instead of preserving manual positions}
        {--theme= : Blueprint theme: light or dark (defaults to Settings -> custom_map_theme)}
        {--lacp-mode= : LACP display mode: physical or logical (defaults to Settings -> custom_map_lacp_mode)}
        {--template= : Layout template: auto or ot-purdue (defaults to Settings -> custom_map_template)}
        {--no-fdb-fallback : Disable Switch MAC (FDB) & ARP fallback linking for devices without LLDP/CDP}
        {--build-hierarchy : Also generate Global -> Region -> Site linked Custom Maps for 600-site navigation}
        {--dry-run : Preview sites that would be synced without writing to custom_maps}';

    protected $description = 'Automatically create or update per-site LibreNMS Custom Maps from LLDP/CDP topology';

    public function handle(
        SiteLldpTopologyService $lldp,
        SnapshotStore $store,
        NautobotSiteMetadataService $metadataService,
    ): int {
        $settings = SettingsStore::all();
        $onlySite = (int) ($this->option('site') ?? 0);
        $minLinks = max(0, (int) ($this->option('min-links') ?? 1));
        $preserve = ! (bool) $this->option('reset-layout');
        $dryRun = (bool) $this->option('dry-run');
        $buildHierarchy = (bool) $this->option('build-hierarchy');

        $rawTheme = strtolower(trim((string) ($this->option('theme') ?: ($settings['custom_map_theme'] ?? 'light'))));
        $theme = $rawTheme === 'dark' ? 'dark' : 'light';
        $rawLacp = strtolower(trim((string) ($this->option('lacp-mode') ?: ($settings['custom_map_lacp_mode'] ?? 'physical'))));
        $lacpMode = $rawLacp === 'logical' ? 'logical' : 'physical';
        $rawTemplate = strtolower(trim((string) ($this->option('template') ?: ($settings['custom_map_template'] ?? 'auto'))));
        $template = $rawTemplate === 'ot-purdue' ? 'ot-purdue' : 'auto';
        $fdbFallback = ! (bool) $this->option('no-fdb-fallback') && (bool) ($settings['custom_map_fdb_fallback'] ?? true);

        $lock = null;
        if (! $dryRun && class_exists(Cache::class)) {
            try {
                $lock = Cache::lock('ops_hub:sync_custom_maps', 1800);
                if (! $lock->get()) {
                    $this->warn('Another ops-hub:sync-custom-maps process holds the distributed lock; skipping.');

                    return self::SUCCESS;
                }
            } catch (Throwable) {
                $lock = null;
            }
        }

        try {
            $locQuery = DB::table('locations')->orderBy('location');
            if ($onlySite > 0) {
                $locQuery->where('id', $onlySite);
            }
            $locations = $locQuery->get(['id', 'location']);

            $created = 0;
            $updated = 0;
            $skipped = 0;
            $syncedSites = [];

            foreach ($locations as $loc) {
                $locId = (int) $loc->id;
                $locName = trim((string) ($loc->location ?? ''));
                if ($locName === '') {
                    continue;
                }

                $devices = DB::table('devices')
                    ->where('location_id', $locId)
                    ->where('disabled', 0)
                    ->where('ignore', 0)
                    ->get(['device_id', 'hostname', 'sysName', 'status', 'disabled', 'ignore', 'type', 'os', 'hardware'])
                    ->map(static fn ($r): array => (array) $r)
                    ->all();

                if ($devices === []) {
                    $skipped++;
                    continue;
                }

                $siteMeta = $metadataService->metadataForSite($locName);
                $menuGroup = SiteLldpTopologyService::resolveMenuGroupForSite($siteMeta);

                if ($dryRun) {
                    $graph = $lldp->buildForSite($devices, null, [
                        'lacp_mode' => $lacpMode,
                        'template' => $template,
                        'fdb_fallback' => $fdbFallback,
                    ]);
                    if (count($graph['edges']) >= $minLinks && count($graph['nodes']) > 0) {
                        $this->line("[DRY-RUN] {$locName} (id={$locId}, group=\"{$menuGroup}\", theme={$theme}, lacp={$lacpMode}, tpl={$template}): ".count($graph['nodes']).' nodes, '.count($graph['edges']).' links');
                        $updated++;
                    } else {
                        $skipped++;
                    }
                    continue;
                }

                $res = $lldp->syncLibreNmsCustomMap($locId, $locName, $devices, $preserve, $minLinks, 7, [
                    'theme' => $theme,
                    'lacp_mode' => $lacpMode,
                    'template' => $template,
                    'fdb_fallback' => $fdbFallback,
                    'site_meta' => $siteMeta,
                ]);
                if ($res['action'] === 'created') {
                    $created++;
                    $this->info("Created map #{$res['map_id']} for {$locName} [{$menuGroup}] ({$res['nodes']} nodes, {$res['edges']} links)");
                } elseif ($res['action'] === 'updated') {
                    $updated++;
                    $this->line("Updated map #{$res['map_id']} for {$locName} [{$menuGroup}] ({$res['nodes']} nodes, {$res['edges']} links)");
                } else {
                    $skipped++;
                }

                if ($res['map_id'] !== null) {
                    $syncedSites[] = [
                        'location_id' => $locId,
                        'location_name' => $locName,
                        'map_id' => (int) $res['map_id'],
                        'region' => (string) ($siteMeta['region'] ?? 'Unassigned'),
                        'country' => (string) ($siteMeta['country'] ?? 'Unassigned'),
                        'menu_group' => (string) ($res['menu_group'] ?? $menuGroup),
                    ];
                }
            }

            $hierNote = '';
            if ($buildHierarchy && ! $dryRun && $syncedSites !== []) {
                $hier = $lldp->syncHierarchyNavigationMaps($syncedSites, $theme);
                if ($hier['global_map_id'] !== null) {
                    $regCount = count($hier['regional_map_ids']);
                    $hierNote = ", hierarchy_global=#{$hier['global_map_id']} ({$regCount} region maps)";
                    $this->info("Synced Global LAN Overview map #{$hier['global_map_id']} with {$regCount} regional drill-down map(s).");
                }
            }

            $summary = "created={$created}, updated={$updated}, skipped={$skipped}, theme={$theme}, lacp={$lacpMode}, template={$template}{$hierNote}";
            if (! $dryRun) {
                $store->recordJobHeartbeat('ops-hub:sync-custom-maps', 'ok', $summary);
            }
            $this->info("Custom Maps sync complete: {$summary}.");

            return self::SUCCESS;
        } catch (Throwable $e) {
            if (! $dryRun) {
                $store->recordJobHeartbeat('ops-hub:sync-custom-maps', 'error', mb_substr($e->getMessage(), 0, 180));
            }
            $this->error('Custom Maps sync failed: '.$e->getMessage());

            return self::FAILURE;
        } finally {
            try {
                $lock?->release();
            } catch (Throwable) {
                // Ignore
            }
        }
    }
}

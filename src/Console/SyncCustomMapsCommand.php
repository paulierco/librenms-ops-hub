<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use LibreNMS\Plugins\OpsHub\Services\SiteLldpTopologyService;
use LibreNMS\Plugins\OpsHub\Services\SnapshotStore;
use Throwable;

/**
 * Daily automated builder/updater for LibreNMS Custom Maps per site from LLDP/CDP topology.
 *
 * Preserves manually dragged node positions by default (`--reset-layout` overrides),
 * adds new switches, updates changed LLDP links, and skips sites without LLDP links.
 */
final class SyncCustomMapsCommand extends Command
{
    protected $signature = 'ops-hub:sync-custom-maps
        {--site= : Only sync a single LibreNMS location_id}
        {--min-links=1 : Minimum active LLDP/CDP links required to create a map (default: 1)}
        {--reset-layout : Recalculate all node (x, y) coordinates instead of preserving manual positions}
        {--dry-run : Preview sites that would be synced without writing to custom_maps}';

    protected $description = 'Automatically create or update per-site LibreNMS Custom Maps from LLDP/CDP topology';

    public function handle(SiteLldpTopologyService $lldp, SnapshotStore $store): int
    {
        $onlySite = (int) ($this->option('site') ?? 0);
        $minLinks = max(0, (int) ($this->option('min-links') ?? 1));
        $preserve = ! (bool) $this->option('reset-layout');
        $dryRun = (bool) $this->option('dry-run');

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

                if ($dryRun) {
                    $graph = $lldp->buildForSite($devices);
                    if (count($graph['edges']) >= $minLinks && count($graph['nodes']) > 0) {
                        $this->line("[DRY-RUN] {$locName} (id={$locId}): ".count($graph['nodes']).' nodes, '.count($graph['edges']).' links');
                        $updated++;
                    } else {
                        $skipped++;
                    }
                    continue;
                }

                $res = $lldp->syncLibreNmsCustomMap($locId, $locName, $devices, $preserve, $minLinks);
                if ($res['action'] === 'created') {
                    $created++;
                    $this->info("Created map #{$res['map_id']} for {$locName} ({$res['nodes']} nodes, {$res['edges']} links)");
                } elseif ($res['action'] === 'updated') {
                    $updated++;
                    $this->line("Updated map #{$res['map_id']} for {$locName} ({$res['nodes']} nodes, {$res['edges']} links)");
                } else {
                    $skipped++;
                }
            }

            $summary = "created={$created}, updated={$updated}, skipped={$skipped}";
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

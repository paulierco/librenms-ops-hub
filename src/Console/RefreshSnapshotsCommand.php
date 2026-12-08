<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use LibreNMS\Plugins\OpsHub\Services\IncidentHandoverService;
use LibreNMS\Plugins\OpsHub\Services\IntegrationHealthService;
use LibreNMS\Plugins\OpsHub\Services\LanOperationsService;
use LibreNMS\Plugins\OpsHub\Services\ProactiveLanHealthService;
use LibreNMS\Plugins\OpsHub\Services\SiteAggregatorService;
use LibreNMS\Plugins\OpsHub\Services\SnapshotStore;
use Throwable;

/**
 * Background snapshot refresher designed for 10,000+ devices / 600+ sites.
 * Uses a distributed cache lock for multi-web-node HA safety.
 */
final class RefreshSnapshotsCommand extends Command
{
    protected $signature = 'ops-hub:refresh
        {--sites : Refresh site health snapshots only}
        {--health : Refresh integration health probes only}
        {--force : Bypass distributed overlap lock}';

    protected $description = 'Refresh Ops Hub site snapshots and integration health checks';

    public function handle(
        SiteAggregatorService $sites,
        IntegrationHealthService $health,
        SnapshotStore $store,
        ProactiveLanHealthService $proactive,
        LanOperationsService $lan,
        IncidentHandoverService $incidents,
    ): int {
        $onlySites = (bool) $this->option('sites');
        $onlyHealth = (bool) $this->option('health');
        $runSites = $onlySites || ! $onlyHealth;
        $runHealth = $onlyHealth || ! $onlySites;
        $force = (bool) $this->option('force');

        $lock = null;
        if (! $force && class_exists(Cache::class)) {
            try {
                $lock = Cache::lock('ops_hub:refresh_lock', 240);
                if (! $lock->get()) {
                    $this->warn('Another ops-hub:refresh worker holds the distributed lock; skipping.');

                    return self::SUCCESS;
                }
            } catch (Throwable) {
                $lock = null;
            }
        }

        try {
            if ($runSites) {
                $res = $sites->refreshAllSiteSnapshots();
                $sampleRes = $proactive->captureDailySamples();
                // 4.4 & 4.5: Canonical incident correlation, persistence & safe recovery reconciliation in background
                $incRes = $incidents->syncCanonicalIncidentsInBackground(10, ($res['sites_refreshed'] ?? 0) > 0);
                // Pre-warm global LAN operational health cache in the background (avoids request-time full-network scans)
                $lan->getLanHealth(null, true);
                $store->recordJobHeartbeat(
                    'ops-hub:refresh-sites',
                    'ok',
                    "{$res['sites_refreshed']} sites in {$res['duration_ms']}ms · {$incRes['synced']} incidents ({$incRes['auto_resolved']} auto-resolved) · {$sampleRes['samples_written']} proactive samples"
                );
                $this->info("Refreshed {$res['sites_refreshed']} site snapshot(s) in {$res['duration_ms']} ms ({$incRes['synced']} incidents synced, {$incRes['moved_to_recovery']} entering recovery, {$incRes['auto_resolved']} auto-resolved, {$sampleRes['samples_written']} proactive samples + LAN cache warmed).");
            }

            if ($runHealth) {
                $res = $health->refreshAll();
                $s = $res['summary'];
                $msg = "{$s['connected']} connected, {$s['degraded']} degraded, {$s['down']} down";
                $store->recordJobHeartbeat('ops-hub:refresh-health', $s['down'] > 0 ? 'warning' : 'ok', $msg);
                $this->info("Integration health refreshed: {$msg}.");
            }

            return self::SUCCESS;
        } catch (Throwable $e) {
            $store->recordJobHeartbeat('ops-hub:refresh', 'error', mb_substr($e->getMessage(), 0, 180));
            $this->error('Ops Hub refresh failed: '.$e->getMessage());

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

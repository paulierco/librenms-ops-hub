<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Console;

use Illuminate\Console\Command;
use LibreNMS\Plugins\OpsHub\Services\SnapshotStore;
use LibreNMS\Plugins\OpsHub\Services\TopologyTimeTravelService;
use Throwable;

/**
 * Deterministic scheduled history rollup (hourly & daily) and bounded-chunk cleanup.
 * Replaces probabilistic pruning on individual writes so 600-site deployments stay fast and bounded.
 */
final class PruneAndRollupHistoryCommand extends Command
{
    protected $signature = 'ops-hub:prune-history
        {--raw-hours=48 : Raw 5-minute history retention in hours (default 48)}
        {--hourly-days=30 : Hourly rollup retention in days (default 30)}
        {--daily-days=365 : Daily rollup retention in days (default 365)}';

    protected $description = 'Deterministically roll up site health history (hourly/daily) and prune expired rows';

    public function handle(SnapshotStore $store, TopologyTimeTravelService $timeTravel): int
    {
        $start = microtime(true);
        $rawHours = max(24, (int) $this->option('raw-hours'));
        $hourlyDays = max(7, (int) $this->option('hourly-days'));
        $dailyDays = max(30, (int) $this->option('daily-days'));

        try {
            $res = $store->rollupAndPruneHistory($rawHours, $hourlyDays, $dailyDays);
            $topoPruned = $timeTravel->pruneExpiredSnapshots();
            $ms = (int) round((microtime(true) - $start) * 1000);
            $msg = sprintf(
                'hourly=%d daily=%d pruned(raw=%d,hourly=%d,daily=%d,metrics=%d,topo=%d) in %dms',
                $res['hourly_upserted'],
                $res['daily_upserted'],
                $res['raw_pruned'],
                $res['hourly_pruned'],
                $res['daily_pruned'],
                $res['metrics_pruned'],
                $topoPruned,
                $ms
            );
            $store->recordJobHeartbeat('ops-hub:prune-history', 'ok', $msg);
            $this->info('History rollup & cleanup complete: '.$msg);

            return self::SUCCESS;
        } catch (Throwable $e) {
            $store->recordJobHeartbeat('ops-hub:prune-history', 'error', mb_substr($e->getMessage(), 0, 180));
            $this->error('History rollup & cleanup failed: '.$e->getMessage());

            return self::FAILURE;
        }
    }
}

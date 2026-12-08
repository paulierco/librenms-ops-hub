<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Console;

use Illuminate\Console\Command;
use LibreNMS\Plugins\OpsHub\Services\ScaleBenchmarkService;

/**
 * Artisan CLI wrapper around `ScaleBenchmarkService` for 600-site / 10,000-device synthetic load testing.
 */
final class BenchmarkScaleCommand extends Command
{
    protected $signature = 'ops-hub:benchmark
        {--sites=600 : Number of synthetic sites}
        {--devices=10000 : Number of synthetic devices}
        {--alerts=1200 : Number of simultaneous active alerts}';

    protected $description = 'Run an in-memory synthetic load benchmark (600 sites, 10,000 devices, 1,200+ active alerts)';

    public function handle(): int
    {
        $siteCount = max(10, (int) $this->option('sites'));
        $deviceCount = max(100, (int) $this->option('devices'));
        $alertCount = max(50, (int) $this->option('alerts'));

        $this->info("Running Ops Hub synthetic load benchmark: {$siteCount} sites, {$deviceCount} devices, {$alertCount} active alerts...");

        $result = ScaleBenchmarkService::run($siteCount, $deviceCount, $alertCount);

        $rows = [];
        foreach ($result['stages'] as $st) {
            $rows[] = [
                $st['stage'],
                $st['items'],
                $st['duration_ms'].' ms',
                '<= '.$st['target_ms'].' ms',
                $st['passed'] ? 'PASS' : 'EXCEEDED',
            ];
        }

        $this->table(['Stage', 'Workload', 'Measured', 'Target', 'SLO'], $rows);
        $this->info("Peak memory: {$result['peak_memory_mb']} MB · Total benchmark time: {$result['total_ms']} ms");

        return $result['all_passed'] ? self::SUCCESS : self::FAILURE;
    }
}

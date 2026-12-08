<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Console;

use Illuminate\Console\Command;
use LibreNMS\Plugins\OpsHub\Services\IntegrationHealthService;

/**
 * Aggregated health CLI for external monitoring (Nagios/Icinga/Zabbix/Prometheus/JSON).
 */
final class CheckHealthCommand extends Command
{
    protected $signature = 'ops-hub:check-health
        {--fresh : Run live probes instead of reading cached snapshot}
        {--nagios : Output single-line Nagios status and exit 0/1/2}
        {--prometheus : Output Prometheus text exposition metrics}
        {--json : Output full JSON payload}';

    protected $description = 'Check LibreNMS Ops Hub integration ecosystem health';

    public function handle(IntegrationHealthService $health): int
    {
        $data = $health->getHealth((bool) $this->option('fresh'));
        $s = $data['summary'];

        if ($this->option('prometheus')) {
            $this->line(IntegrationHealthService::toPrometheus($data['items']));

            return self::SUCCESS;
        }

        if ($this->option('json')) {
            $this->line(json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}');

            return $s['down'] > 0 ? 2 : ($s['degraded'] > 0 ? 1 : 0);
        }

        $code = $s['down'] > 0 ? 2 : ($s['degraded'] > 0 ? 1 : 0);
        $state = $code === 2 ? 'CRITICAL' : ($code === 1 ? 'WARNING' : 'OK');

        $line = sprintf(
            'OPS-HUB %s - %d connected, %d degraded, %d down (total=%d) | connected=%d degraded=%d down=%d',
            $state,
            $s['connected'],
            $s['degraded'],
            $s['down'],
            $s['total'],
            $s['connected'],
            $s['degraded'],
            $s['down']
        );

        $this->line($line);

        return $this->option('nagios') ? $code : ($code === 2 ? self::FAILURE : self::SUCCESS);
    }
}

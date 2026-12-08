<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Contracts;

/**
 * Optional contract that any LibreNMS plugin can implement to self-register
 * its live health status, latency, error telemetry, and scheduled-job heartbeats
 * with LibreNMS Ops Hub.
 */
interface HealthCheckable
{
    public function integrationKey(): string;

    public function integrationName(): string;

    /**
     * @return array{
     *   status: 'connected'|'degraded'|'down'|'unconfigured',
     *   summary: string,
     *   latency_ms?: ?int,
     *   p95_latency_ms?: ?int,
     *   last_success_at?: ?string,
     *   error_count_1h?: int,
     *   version?: ?string,
     *   credential_rotated_at?: ?string,
     *   scheduled_jobs?: array<int, array{name:string, last_run_at:?string, status:string}>,
     *   details?: array<string, mixed>
     * }
     */
    public function checkHealth(): array;
}

<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Services;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Per-integration circuit breaker preventing cascading PHP-FPM timeouts
 * when an upstream service (Nautobot, Akvorado, Semaphore, MTR, Graylog, LLM) is down.
 */
final class CircuitBreaker
{
    /** @var array<string, array{failures:int, opened_at:?int, last_error:?string}> */
    private static array $memory = [];

    public function __construct(
        private readonly int $failureThreshold = 3,
        private readonly int $cooldownSeconds = 60,
        private readonly bool $useCache = true,
    ) {
    }

    public function isOpen(string $key, ?int $now = null): bool
    {
        $state = $this->readState($key);
        if ($state['opened_at'] === null) {
            return false;
        }

        $ts = $now ?? time();
        if (($ts - $state['opened_at']) >= $this->cooldownSeconds) {
            // Cooldown elapsed: half-open (allow one probe)
            return false;
        }

        return true;
    }

    public function recordSuccess(string $key): void
    {
        $this->writeState($key, [
            'failures' => 0,
            'opened_at' => null,
            'last_error' => null,
        ]);
    }

    public function recordFailure(string $key, string $error = '', ?int $now = null): void
    {
        $state = $this->readState($key);
        $failures = $state['failures'] + 1;
        $openedAt = $state['opened_at'];

        if ($failures >= $this->failureThreshold) {
            $openedAt = $now ?? time();
        }

        $this->writeState($key, [
            'failures' => $failures,
            'opened_at' => $openedAt,
            'last_error' => $error !== '' ? mb_substr($error, 0, 240) : $state['last_error'],
        ]);
    }

    /**
     * @return array{open:bool, failures:int, opened_at:?int, retry_in_seconds:int, last_error:?string}
     */
    public function status(string $key, ?int $now = null): array
    {
        $state = $this->readState($key);
        $ts = $now ?? time();
        $open = $this->isOpen($key, $ts);
        $retryIn = 0;

        if ($open && $state['opened_at'] !== null) {
            $retryIn = max(0, $this->cooldownSeconds - ($ts - $state['opened_at']));
        }

        return [
            'open' => $open,
            'failures' => $state['failures'],
            'opened_at' => $state['opened_at'],
            'retry_in_seconds' => $retryIn,
            'last_error' => $state['last_error'],
        ];
    }

    public static function resetMemory(): void
    {
        self::$memory = [];
    }

    /** @return array{failures:int, opened_at:?int, last_error:?string} */
    private function readState(string $key): array
    {
        $cacheKey = 'ops_hub:cb:'.$key;
        if ($this->useCache && class_exists(Cache::class)) {
            try {
                $val = Cache::get($cacheKey);
                if (is_array($val)) {
                    return [
                        'failures' => (int) ($val['failures'] ?? 0),
                        'opened_at' => isset($val['opened_at']) ? (int) $val['opened_at'] : null,
                        'last_error' => isset($val['last_error']) ? (string) $val['last_error'] : null,
                    ];
                }
            } catch (Throwable) {
                // Fallback to memory
            }
        }

        return self::$memory[$key] ?? ['failures' => 0, 'opened_at' => null, 'last_error' => null];
    }

    /** @param array{failures:int, opened_at:?int, last_error:?string} $state */
    private function writeState(string $key, array $state): void
    {
        self::$memory[$key] = $state;

        if ($this->useCache && class_exists(Cache::class)) {
            try {
                Cache::put('ops_hub:cb:'.$key, $state, max(300, $this->cooldownSeconds * 5));
            } catch (Throwable) {
                // Non-fatal
            }
        }
    }
}

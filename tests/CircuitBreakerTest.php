<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Tests;

use LibreNMS\Plugins\OpsHub\Services\CircuitBreaker;
use PHPUnit\Framework\TestCase;

final class CircuitBreakerTest extends TestCase
{
    protected function setUp(): void
    {
        CircuitBreaker::resetMemory();
    }

    public function testOpensAfterThresholdAndClosesAfterCooldownOrSuccess(): void
    {
        $cb = new CircuitBreaker(failureThreshold: 3, cooldownSeconds: 60, useCache: false);

        self::assertFalse($cb->isOpen('nautobot', 1000));
        $cb->recordFailure('nautobot', 'timeout', 1000);
        $cb->recordFailure('nautobot', 'timeout', 1005);
        self::assertFalse($cb->isOpen('nautobot', 1005));

        $cb->recordFailure('nautobot', 'timeout', 1010);
        self::assertTrue($cb->isOpen('nautobot', 1020));
        self::assertSame(50, $cb->status('nautobot', 1020)['retry_in_seconds']);

        // Half-open after cooldown
        self::assertFalse($cb->isOpen('nautobot', 1071));

        // Reset on success
        $cb->recordSuccess('nautobot');
        self::assertSame(0, $cb->status('nautobot', 1072)['failures']);
    }
}

<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\CircuitBreaker;

use Crustum\Queue\CircuitBreaker\CircuitBreaker;
use Crustum\Queue\CircuitBreaker\Strategy\SingleProbeStrategy;
use RuntimeException;

/**
 * Probe gate whose admission always fails.
 */
class ThrowingProbeGateStrategy extends SingleProbeStrategy
{
    /**
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
     * @return bool
     */
    public function allowsAttempt(CircuitBreaker $breaker): bool
    {
        throw new RuntimeException('probe lock unavailable');
    }
}

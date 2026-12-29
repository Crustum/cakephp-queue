<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\CircuitBreaker;

use Crustum\Queue\CircuitBreaker\CircuitBreaker;
use Crustum\Queue\CircuitBreaker\Contract\ProbeAwareRecoveryStrategyInterface;
use Crustum\Queue\CircuitBreaker\Strategy\SingleProbeStrategy;
use RuntimeException;

/**
 * Probe-aware strategy that releases its slot and then throws from
 * `releaseProbe()`, proving the breaker still dispatches the
 * transition event for the state it already wrote.
 */
class ThrowingReleaseProbeStrategy implements ProbeAwareRecoveryStrategyInterface
{
    /**
     * @var \Crustum\Queue\CircuitBreaker\Strategy\SingleProbeStrategy
     */
    protected SingleProbeStrategy $inner;

    public function __construct()
    {
        $this->inner = new SingleProbeStrategy();
    }

    /**
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
     * @return bool
     */
    public function allowsAttempt(CircuitBreaker $breaker): bool
    {
        return $this->inner->allowsAttempt($breaker);
    }

    /**
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
     * @return bool
     */
    public function recordSuccess(CircuitBreaker $breaker): bool
    {
        return $this->inner->recordSuccess($breaker);
    }

    /**
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
     * @return bool
     */
    public function recordFailure(CircuitBreaker $breaker): bool
    {
        return $this->inner->recordFailure($breaker);
    }

    /**
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
     * @return bool
     */
    public function ownsProbe(CircuitBreaker $breaker): bool
    {
        return $this->inner->ownsProbe($breaker);
    }

    /**
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
     * @return bool
     */
    public function releaseProbe(CircuitBreaker $breaker): bool
    {
        $this->inner->releaseProbe($breaker);

        throw new RuntimeException('release boom');
    }
}

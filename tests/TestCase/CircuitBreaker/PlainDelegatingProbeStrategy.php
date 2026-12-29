<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\CircuitBreaker;

use Crustum\Queue\CircuitBreaker\CircuitBreaker;
use Crustum\Queue\CircuitBreaker\Contract\RecoveryStrategyInterface;
use Crustum\Queue\CircuitBreaker\Strategy\SingleProbeStrategy;

/**
 * Plain (non-probe-aware) strategy delegating to the single-probe
 * strategy, reproducing a custom `RecoveryStrategyInterface` setup.
 */
class PlainDelegatingProbeStrategy implements RecoveryStrategyInterface
{
    /**
     * @var \Crustum\Queue\CircuitBreaker\Strategy\SingleProbeStrategy
     */
    protected SingleProbeStrategy $inner;

    /**
     * @param \Crustum\Queue\CircuitBreaker\Strategy\SingleProbeStrategy|null $inner Inner strategy
     */
    public function __construct(?SingleProbeStrategy $inner = null)
    {
        $this->inner = $inner ?? new SingleProbeStrategy();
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
}

<?php
declare(strict_types=1);

namespace Crustum\Queue\CircuitBreaker\Contract;

use Crustum\Queue\CircuitBreaker\CircuitBreaker;

/**
 * Probe Aware Recovery Strategy
 *
 * Split finish: report ownership without releasing, then release.
 * The breaker writes the transition between the two, under the
 * transition lock. Built-in admission takes that lock, so no
 * built-in contender slips in between release and transition;
 * a custom admission must take the lock itself to join in.
 */
interface ProbeAwareRecoveryStrategyInterface extends RecoveryStrategyInterface
{
    /**
     * Check whether this caller still owns the probe slot, without releasing or dropping anything.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker
     * @return bool True when the finish owns the probe
     */
    public function ownsProbe(CircuitBreaker $breaker): bool;

    /**
     * A stale holder drops its handle without releasing the slot.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker
     * @return bool True when this caller owned the probe finish
     */
    public function releaseProbe(CircuitBreaker $breaker): bool;
}

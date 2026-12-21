<?php
declare(strict_types=1);

namespace Crustum\Queue\CircuitBreaker\Contract;

use Crustum\Queue\CircuitBreaker\CircuitBreaker;

/**
 * Recovery Strategy
 *
 * Half-open probing: admit one probe, close on success, reopen on
 * counted failure. `allowsAttempt()` must take the breaker's
 * transition lock (`CircuitBreaker::getKey('transition')`), or the
 * strategy must implement `ProbeAwareRecoveryStrategyInterface`.
 * Without that serialization a successor can be admitted between
 * the owner's slot release and the state write, as a second probe.
 * Delegating admission to `SingleProbeStrategy` satisfies this.
 */
interface RecoveryStrategyInterface
{
    /**
     * Check whether a probe may run right now.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker
     * @return bool
     */
    public function allowsAttempt(CircuitBreaker $breaker): bool;

    /**
     * Record a half-open success.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
     * @return bool True closes the circuit, false stays half-open
     */
    public function recordSuccess(CircuitBreaker $breaker): bool;

    /**
     * Every counted half-open finish counts one attempt; an owned
     * finish also counts one failure. The return reports ownership.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker
     * @return bool True when owned (may reopen), false when a successor took over
     */
    public function recordFailure(CircuitBreaker $breaker): bool;
}

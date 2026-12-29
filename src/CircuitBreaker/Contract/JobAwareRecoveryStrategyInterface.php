<?php
declare(strict_types=1);

namespace Crustum\Queue\CircuitBreaker\Contract;

use Crustum\Queue\CircuitBreaker\CircuitBreaker;
use Crustum\Queue\CircuitBreaker\HeldJob;

/**
 * Job Aware Recovery Strategy
 *
 * A recovery strategy that can tell jobs apart. The middleware prefers
 * these methods whenever it can identify the job, and falls back to the
 * plain strategy methods when identity is unavailable.
 */
interface JobAwareRecoveryStrategyInterface extends RecoveryStrategyInterface
{
    /**
     * Observe a job turned away while open or half-open.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
     * @param \Crustum\Queue\CircuitBreaker\HeldJob $job Held job
     * @return void
     */
    public function observeHeldJob(CircuitBreaker $breaker, HeldJob $job): void;

    /**
     * Check whether this specific job may probe right now.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
     * @param \Crustum\Queue\CircuitBreaker\HeldJob $job Held job
     * @return bool
     */
    public function allowsAttemptFor(CircuitBreaker $breaker, HeldJob $job): bool;

    /**
     * Get the currently elected probe job, if any.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
     * @return array{uuid: string, created_at: int, name: string}|null
     */
    public function candidate(CircuitBreaker $breaker): ?array;

    /**
     * Drop the elected job, if any, so the next held job can be elected.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
     * @return void
     */
    public function forgetCandidate(CircuitBreaker $breaker): void;
}

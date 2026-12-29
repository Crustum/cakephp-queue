<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\CircuitBreaker;

use Crustum\Queue\CircuitBreaker\CircuitBreaker;
use Crustum\Queue\CircuitBreaker\Contract\JobAwareRecoveryStrategyInterface;
use Crustum\Queue\CircuitBreaker\HeldJob;

/**
 * Job-aware strategy recording the breaker state seen at cleanup time.
 */
class RecordingCleanupStrategy implements JobAwareRecoveryStrategyInterface
{
    /**
     * @var list<\Crustum\Queue\CircuitBreaker\CircuitStateEnum>
     */
    public array $states = [];

    /**
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
     * @param \Crustum\Queue\CircuitBreaker\HeldJob $job Held job
     * @return void
     */
    public function observeHeldJob(CircuitBreaker $breaker, HeldJob $job): void
    {
    }

    /**
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
     * @param \Crustum\Queue\CircuitBreaker\HeldJob $job Held job
     * @return bool
     */
    public function allowsAttemptFor(CircuitBreaker $breaker, HeldJob $job): bool
    {
        return true;
    }

    /**
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
     * @return array{uuid: string, created_at: int, name: string}|null
     */
    public function candidate(CircuitBreaker $breaker): ?array
    {
        return null;
    }

    /**
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
     * @return void
     */
    public function forgetCandidate(CircuitBreaker $breaker): void
    {
        $this->states[] = $breaker->getState();
    }

    /**
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
     * @return bool
     */
    public function allowsAttempt(CircuitBreaker $breaker): bool
    {
        return true;
    }

    /**
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
     * @return bool
     */
    public function recordSuccess(CircuitBreaker $breaker): bool
    {
        return true;
    }

    /**
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
     * @return void
     */
    public function recordFailure(CircuitBreaker $breaker): bool
    {
        return true;
    }
}

<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\CircuitBreaker;

use Crustum\Queue\CircuitBreaker\CircuitBreaker;
use Crustum\Queue\CircuitBreaker\Contract\JobAwareRecoveryStrategyInterface;
use Crustum\Queue\CircuitBreaker\Contract\ProbeAwareRecoveryStrategyInterface;
use Crustum\Queue\CircuitBreaker\HeldJob;
use Crustum\Queue\CircuitBreaker\Strategy\SingleProbeStrategy;

/**
 * Job-aware spy strategy: counts observation/admission hooks and
 * always denies admission, delegating finishes to the single-probe
 * strategy so slot bookkeeping stays realistic.
 */
class SpyJobAwareRecoveryStrategy implements JobAwareRecoveryStrategyInterface, ProbeAwareRecoveryStrategyInterface
{
    /**
     * @var int
     */
    public int $observeCalls = 0;

    /**
     * @var int
     */
    public int $allowsForCalls = 0;

    /**
     * @var int
     */
    public int $allowsCalls = 0;

    /**
     * @var int
     */
    public int $forgetCalls = 0;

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
        $this->allowsCalls++;

        return false;
    }

    /**
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
     * @param \Crustum\Queue\CircuitBreaker\HeldJob $job Held job
     * @return bool
     */
    public function allowsAttemptFor(CircuitBreaker $breaker, HeldJob $job): bool
    {
        $this->allowsForCalls++;

        return false;
    }

    /**
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
     * @param \Crustum\Queue\CircuitBreaker\HeldJob $job Held job
     * @return void
     */
    public function observeHeldJob(CircuitBreaker $breaker, HeldJob $job): void
    {
        $this->observeCalls++;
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
        $this->forgetCalls++;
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
        return $this->inner->releaseProbe($breaker);
    }
}

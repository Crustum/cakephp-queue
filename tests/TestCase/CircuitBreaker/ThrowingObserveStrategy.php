<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\CircuitBreaker;

use Crustum\Queue\CircuitBreaker\CircuitBreaker;
use Crustum\Queue\CircuitBreaker\HeldJob;
use Crustum\Queue\CircuitBreaker\Strategy\OldestJobProbeStrategy;
use RuntimeException;

/**
 * Oldest-job strategy whose candidate store always fails.
 */
class ThrowingObserveStrategy extends OldestJobProbeStrategy
{
    /**
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
     * @param \Crustum\Queue\CircuitBreaker\HeldJob $job Held job
     * @return void
     */
    public function observeHeldJob(CircuitBreaker $breaker, HeldJob $job): void
    {
        throw new RuntimeException('candidate store down');
    }
}

<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\CircuitBreaker;

use Crustum\Queue\CircuitBreaker\CircuitBreaker;
use Crustum\Queue\CircuitBreaker\Contract\RecoveryStrategyInterface;

/**
 * Strategy recording the attempt count seen at success time.
 */
class CountingSuccessStrategy implements RecoveryStrategyInterface
{
    /**
     * @var int|null
     */
    public ?int $attemptsSeen = null;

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
        $this->attemptsSeen = $breaker->getStats()['attempts'];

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

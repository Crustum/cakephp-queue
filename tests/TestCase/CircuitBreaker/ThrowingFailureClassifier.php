<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\CircuitBreaker;

use Crustum\Queue\CircuitBreaker\Contract\FailureClassifierInterface;
use RuntimeException;
use Throwable;

/**
 * Failure classifier that always throws, proving a throwing
 * classifier cannot strand the probe slot.
 */
class ThrowingFailureClassifier implements FailureClassifierInterface
{
    /**
     * @param \Throwable $exception Caught error
     * @return bool
     */
    public function shouldCount(Throwable $exception): bool
    {
        throw new RuntimeException('classifier boom');
    }
}

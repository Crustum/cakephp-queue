<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\CircuitBreaker;

use Crustum\Queue\CircuitBreaker\Contract\FailureClassifierInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * Classifier requiring a container-built dependency, for resolution tests.
 */
class ClassifierWithDependency implements FailureClassifierInterface
{
    /**
     * @param \Psr\Log\NullLogger $logger Injected logger
     */
    public function __construct(
        public readonly NullLogger $logger,
    ) {
    }

    /**
     * @param \Throwable $exception Caught error
     * @return bool
     */
    public function shouldCount(Throwable $exception): bool
    {
        return true;
    }
}

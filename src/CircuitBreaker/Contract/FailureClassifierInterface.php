<?php
declare(strict_types=1);

namespace Crustum\Queue\CircuitBreaker\Contract;

use Throwable;

/**
 * Failure Classifier
 *
 * Decides whether a caught error counts toward the breaker budget.
 * Returning false leaves counters untouched apart from the attempt tally.
 */
interface FailureClassifierInterface
{
    /**
     * Check whether the error counts as a breaker failure.
     *
     * @param \Throwable $exception Caught error
     * @return bool
     */
    public function shouldCount(Throwable $exception): bool;
}

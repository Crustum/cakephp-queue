<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\CircuitBreaker;

use Closure;
use Crustum\Queue\CircuitBreaker\CircuitBreaker;

/**
 * Plain (non-probe-aware) delegating strategy with a one-shot hook
 * fired after the inner slot release, inside the owner's finish.
 * Admission delegates to the single-probe strategy, which takes
 * the breaker transition lock, so a successor attempted from the
 * hook must be denied while the owner finish is in flight.
 */
class HookedPlainProbeStrategy extends PlainDelegatingProbeStrategy
{
    /**
     * @var \Closure|null One-shot hook invoked after inner release
     */
    public static ?Closure $afterReleaseHook = null;

    /**
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
     * @return bool
     */
    public function recordFailure(CircuitBreaker $breaker): bool
    {
        $owned = parent::recordFailure($breaker);
        $hook = static::$afterReleaseHook;
        if ($hook instanceof Closure) {
            static::$afterReleaseHook = null;
            $hook();
        }

        return $owned;
    }
}

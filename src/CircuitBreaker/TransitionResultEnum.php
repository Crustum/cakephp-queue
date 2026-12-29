<?php
declare(strict_types=1);

namespace Crustum\Queue\CircuitBreaker;

/**
 * Transition Result
 *
 * Outcome of a state transition attempted under the transition lock:
 * the state changed, it already matched the target, or the lock could
 * not be acquired and nothing was written.
 */
enum TransitionResultEnum: string
{
    case Changed = 'changed';
    case Unchanged = 'unchanged';
    case LockUnavailable = 'lock_unavailable';
}

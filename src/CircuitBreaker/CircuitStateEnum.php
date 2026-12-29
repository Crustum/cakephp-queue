<?php
declare(strict_types=1);

namespace Crustum\Queue\CircuitBreaker;

/**
 * Circuit State
 *
 * Three breaker positions. Closed runs jobs, open holds jobs without
 * running them, half-open admits a single probe to test recovery.
 */
enum CircuitStateEnum: string
{
    case Closed = 'closed';
    case Open = 'open';
    case HalfOpen = 'half_open';
}

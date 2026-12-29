<?php
declare(strict_types=1);

namespace Crustum\Queue\CircuitBreaker\Event;

use Cake\Event\Event;
use Crustum\Queue\CircuitBreaker\CircuitBreaker;

/**
 * Circuit Breaker Opened Event
 *
 * Fired on transition to open. Emit-only: hosts wire listeners.
 *
 * @extends \Cake\Event\Event<\Crustum\Queue\CircuitBreaker\CircuitBreaker>
 */
class CircuitBreakerOpenedEvent extends Event
{
    /**
     * @var string
     */
    public readonly string $service;

    /**
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
     * @param float $failureRate Failure rate that tripped the circuit
     * @param int $attempts Attempts in the window
     * @param int $failures Failures in the window
     */
    public function __construct(
        CircuitBreaker $breaker,
        public readonly float $failureRate = 0,
        public readonly int $attempts = 0,
        public readonly int $failures = 0,
    ) {
        $this->service = $breaker->getServiceName();
        parent::__construct('Crustum/Queue.CircuitBreaker.opened', $breaker, [
            'service' => $this->service,
            'failure_rate' => $failureRate,
            'attempts' => $attempts,
            'failures' => $failures,
        ]);
    }
}

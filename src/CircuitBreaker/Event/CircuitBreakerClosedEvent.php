<?php
declare(strict_types=1);

namespace Crustum\Queue\CircuitBreaker\Event;

use Cake\Event\Event;
use Crustum\Queue\CircuitBreaker\CircuitBreaker;

/**
 * Circuit Breaker Closed Event
 *
 * Fired on transition to closed.
 *
 * @extends \Cake\Event\Event<\Crustum\Queue\CircuitBreaker\CircuitBreaker>
 */
class CircuitBreakerClosedEvent extends Event
{
    /**
     * @var string
     */
    public readonly string $service;

    /**
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
     */
    public function __construct(CircuitBreaker $breaker)
    {
        $this->service = $breaker->getServiceName();
        parent::__construct('Crustum/Queue.CircuitBreaker.closed', $breaker, [
            'service' => $this->service,
        ]);
    }
}

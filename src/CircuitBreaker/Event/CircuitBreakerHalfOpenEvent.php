<?php
declare(strict_types=1);

namespace Crustum\Queue\CircuitBreaker\Event;

use Cake\Event\Event;
use Crustum\Queue\CircuitBreaker\CircuitBreaker;

/**
 * Circuit Breaker Half Open Event
 *
 * Fired on transition to half-open.
 *
 * @extends \Cake\Event\Event<\Crustum\Queue\CircuitBreaker\CircuitBreaker>
 */
class CircuitBreakerHalfOpenEvent extends Event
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
        parent::__construct('Crustum/Queue.CircuitBreaker.half_open', $breaker, [
            'service' => $this->service,
        ]);
    }
}

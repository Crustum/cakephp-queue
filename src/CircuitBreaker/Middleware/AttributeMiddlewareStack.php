<?php
declare(strict_types=1);

namespace Crustum\Queue\CircuitBreaker\Middleware;

use Cake\Queue\Bus\BusMiddlewareInterface;
use Cake\Queue\Bus\BusStackInterface;
use Cake\Queue\Bus\Envelope;
use Closure;

/**
 * Attribute Middleware Stack
 *
 * Bus stack walking the remaining attribute-declared breaker
 * middlewares of one job, then falling through to the terminal
 * callback (the queue-level middleware) with the real stack.
 */
class AttributeMiddlewareStack implements BusStackInterface
{
    /**
     * @var int Next middleware index to hand out
     */
    protected int $position = 0;

    /**
     * @param list<\Cake\Queue\Bus\BusMiddlewareInterface> $middlewares Remaining attribute middlewares, outermost first
     * @param \Closure(\Cake\Queue\Bus\Envelope, \Cake\Queue\Bus\BusStackInterface): \Cake\Queue\Bus\Envelope $terminal Queue-level handling continuation
     * @param \Cake\Queue\Bus\BusStackInterface $realStack Real consume stack behind the terminal
     */
    public function __construct(
        protected array $middlewares,
        protected Closure $terminal,
        protected BusStackInterface $realStack,
    ) {
    }

    /**
     * @return \Cake\Queue\Bus\BusMiddlewareInterface
     */
    public function next(): BusMiddlewareInterface
    {
        if ($this->position < count($this->middlewares)) {
            return $this->middlewares[$this->position++];
        }

        $terminal = $this->terminal;
        $realStack = $this->realStack;

        return new readonly class ($terminal, $realStack) implements BusMiddlewareInterface {
            /**
             * @param \Closure(\Cake\Queue\Bus\Envelope, \Cake\Queue\Bus\BusStackInterface): \Cake\Queue\Bus\Envelope $terminal Queue-level handling continuation
             * @param \Cake\Queue\Bus\BusStackInterface $realStack Real consume stack behind the terminal
             */
            public function __construct(
                private Closure $terminal,
                private BusStackInterface $realStack,
            ) {
            }

            /**
             * @param \Cake\Queue\Bus\Envelope $envelope Envelope
             * @param \Cake\Queue\Bus\BusStackInterface $stack Stack
             * @return \Cake\Queue\Bus\Envelope
             */
            public function handle(Envelope $envelope, BusStackInterface $stack): Envelope
            {
                return ($this->terminal)($envelope, $this->realStack);
            }
        };
    }
}

<?php
declare(strict_types=1);

namespace Crustum\Queue\Bus\Middleware;

use Cake\Queue\Bus\BusMiddlewareInterface;
use Cake\Queue\Bus\BusStackInterface;
use Cake\Queue\Bus\Envelope;
use Cake\Queue\Bus\Stamp\JobMessageStamp;
use Cake\Queue\Job\Message;
use Closure;
use Crustum\Queue\Bus\EnvelopeOutcomeTrait;

/**
 * Activation Middleware
 *
 * Gates a wrapped consume middleware behind a predicate over the
 * envelope and its job message: when the predicate activates, the
 * inner middleware handles the envelope, otherwise the envelope
 * passes to the next middleware in the stack. Envelopes without a
 * job message, and poison (invalid-target) envelopes, pass through
 * without invoking the predicate. A throwing predicate propagates
 * (the worker requeues until attempts are exhausted).
 */
class ActivationMiddleware implements BusMiddlewareInterface
{
    use EnvelopeOutcomeTrait;

    /**
     * @param \Cake\Queue\Bus\BusMiddlewareInterface $inner Wrapped middleware
     * @param \Closure(\Cake\Queue\Bus\Envelope, \Cake\Queue\Job\Message): bool $activated Activation predicate
     */
    public function __construct(
        private BusMiddlewareInterface $inner,
        private Closure $activated,
    ) {
    }

    /**
     * Handle the envelope.
     *
     * @param \Cake\Queue\Bus\Envelope $envelope Envelope to handle
     * @param \Cake\Queue\Bus\BusStackInterface $stack Stack to resolve the next middleware
     * @return \Cake\Queue\Bus\Envelope
     */
    public function handle(Envelope $envelope, BusStackInterface $stack): Envelope
    {
        $message = $envelope->getLastStamp(JobMessageStamp::class)?->getMessage();

        if (
            $message instanceof Message
            && $this->validTarget($message) !== null
            && (bool)($this->activated)($envelope, $message)
        ) {
            return $this->inner->handle($envelope, $stack);
        }

        return $stack->next()->handle($envelope, $stack);
    }
}

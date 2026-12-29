<?php
declare(strict_types=1);

namespace Crustum\Queue\Bus\Middleware;

use Cake\Queue\Bus\BusMiddlewareInterface;
use Cake\Queue\Bus\BusStackInterface;
use Cake\Queue\Bus\Envelope;
use Cake\Queue\Bus\Stamp\HandledStamp;
use Cake\Queue\Bus\Stamp\JobMessageStamp;
use Cake\Queue\Job\Message;
use Closure;
use Crustum\Queue\Bus\EnvelopeOutcomeTrait;
use Interop\Queue\Processor as InteropProcessor;

/**
 * Skip Middleware
 *
 * Consume guard: when the condition matches, the envelope is
 * acknowledged without calling next. Sync-safe. A throwing
 * condition propagates; invalid-target poison passes to the
 * terminal without invoking the condition.
 */
class SkipMiddleware implements BusMiddlewareInterface
{
    use EnvelopeOutcomeTrait;

    /**
     * @param \Closure(\Cake\Queue\Bus\Envelope, \Cake\Queue\Job\Message): bool|bool $condition Skip when truthy
     */
    public function __construct(
        protected bool|Closure $condition,
    ) {
    }

    /**
     * @param \Closure(\Cake\Queue\Bus\Envelope, \Cake\Queue\Job\Message): bool|bool $condition Condition
     * @return static
     */
    public static function when(bool|Closure $condition): static
    {
        return new static($condition);
    }

    /**
     * @param \Closure(\Cake\Queue\Bus\Envelope, \Cake\Queue\Job\Message): bool|bool $condition Condition
     * @return static
     */
    public static function unless(bool|Closure $condition): static
    {
        if ($condition instanceof Closure) {
            return new static(
                static fn(Envelope $envelope, Message $message): bool => !$condition($envelope, $message),
            );
        }

        return new static(!$condition);
    }

    /**
     * @param \Cake\Queue\Bus\Envelope $envelope Envelope to handle
     * @param \Cake\Queue\Bus\BusStackInterface $stack Stack to resolve the next middleware
     * @return \Cake\Queue\Bus\Envelope
     */
    public function handle(Envelope $envelope, BusStackInterface $stack): Envelope
    {
        $message = $envelope->getLastStamp(JobMessageStamp::class)?->getMessage();
        if (!$message instanceof Message) {
            return $stack->next()->handle($envelope, $stack);
        }

        if ($this->validTarget($message) === null) {
            return $stack->next()->handle($envelope, $stack);
        }

        $shouldSkip = $this->condition instanceof Closure
            ? (bool)($this->condition)($envelope, $message)
            : $this->condition;

        if ($shouldSkip) {
            return $envelope->withStamp(new HandledStamp(InteropProcessor::ACK));
        }

        return $stack->next()->handle($envelope, $stack);
    }
}

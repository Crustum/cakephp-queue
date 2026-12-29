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
use Crustum\Queue\Job\JobReleaser;
use Interop\Queue\Processor as InteropProcessor;

/**
 * Release Middleware
 *
 * Consume guard: when the condition matches, release a delayed copy
 * through `JobReleaser` and acknowledge the current envelope without
 * calling next. In sync mode the releaser guard throws instead of releasing.
 * A throwing condition propagates; invalid-target poison passes to
 * the terminal without invoking the condition.
 */
class ReleaseMiddleware implements BusMiddlewareInterface
{
    use EnvelopeOutcomeTrait;

    /**
     * @param \Closure(\Cake\Queue\Bus\Envelope, \Cake\Queue\Job\Message): bool|bool $condition Release when truthy
     * @param int $releaseAfter Seconds before the copy becomes available
     * @param \Crustum\Queue\Job\JobReleaser|null $releaser Job releaser, created lazily when omitted
     */
    public function __construct(
        protected bool|Closure $condition,
        protected int $releaseAfter = 0,
        protected ?JobReleaser $releaser = null,
    ) {
    }

    /**
     * @param \Closure(\Cake\Queue\Bus\Envelope, \Cake\Queue\Job\Message): bool|bool $condition Condition
     * @param int $releaseAfter Seconds before the copy becomes available
     * @return static
     */
    public static function when(bool|Closure $condition, int $releaseAfter = 0): static
    {
        return new static($condition, $releaseAfter);
    }

    /**
     * @param \Closure(\Cake\Queue\Bus\Envelope, \Cake\Queue\Job\Message): bool|bool $condition Condition
     * @param int $releaseAfter Seconds before the copy becomes available
     * @return static
     */
    public static function unless(bool|Closure $condition, int $releaseAfter = 0): static
    {
        if ($condition instanceof Closure) {
            return new static(
                static fn(Envelope $envelope, Message $message): bool => !$condition($envelope, $message),
                $releaseAfter,
            );
        }

        return new static(!$condition, $releaseAfter);
    }

    /**
     * @param \Cake\Queue\Bus\Envelope $envelope Envelope to handle
     * @param \Cake\Queue\Bus\BusStackInterface $stack Stack to resolve the next middleware
     * @return \Cake\Queue\Bus\Envelope
     * @throws \RuntimeException On sync release or failed re-push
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

        $shouldRelease = $this->condition instanceof Closure
            ? (bool)($this->condition)($envelope, $message)
            : $this->condition;

        if ($shouldRelease) {
            $this->releaser()->release($envelope, $this->releaseAfter);

            return $envelope->withStamp(new HandledStamp(InteropProcessor::ACK));
        }

        return $stack->next()->handle($envelope, $stack);
    }

    /**
     * @return \Crustum\Queue\Job\JobReleaser
     */
    protected function releaser(): JobReleaser
    {
        return $this->releaser ??= new JobReleaser();
    }
}

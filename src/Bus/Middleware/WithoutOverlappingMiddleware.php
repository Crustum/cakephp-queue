<?php
declare(strict_types=1);

namespace Crustum\Queue\Bus\Middleware;

use Cake\Lock\AcquiredLock;
use Cake\Queue\Bus\BusMiddlewareInterface;
use Cake\Queue\Bus\BusStackInterface;
use Cake\Queue\Bus\Envelope;
use Cake\Queue\Bus\Stamp\HandledStamp;
use Cake\Queue\Bus\Stamp\JobMessageStamp;
use Cake\Queue\Job\Message;
use Crustum\Queue\Bus\EnvelopeOutcomeTrait;
use Crustum\Queue\Job\JobReleaser;
use Crustum\Queue\Limiter\OverlappingLockTrait;
use Crustum\Queue\Limiter\Time;
use DateInterval;
use DateTimeInterface;
use Interop\Queue\Processor as InteropProcessor;

/**
 * Without Overlapping Middleware
 *
 * Execution-time mutex as consume bus middleware: the first holder
 * runs downstream, contention releases a delayed copy or drops by
 * policy. Deferral throws in sync mode through `JobReleaser`.
 *
 * Lock key uses the target class-string, not the resolved instance
 * (diverges from legacy under container substitution). Pre-terminal
 * lock failures propagate (BusProcessor requeues, throwable recorded).
 */
class WithoutOverlappingMiddleware implements BusMiddlewareInterface
{
    use EnvelopeOutcomeTrait;
    use OverlappingLockTrait;

    /**
     * @param string $key Overlap key
     * @param \DateTimeInterface|\DateInterval|int|null $releaseAfter Deferral on contention (`null` drops)
     * @param \DateTimeInterface|\DateInterval|int $expiresAfter Lock TTL
     * @param string $lockConfig Cake lock config name
     * @param \Crustum\Queue\Job\JobReleaser|null $releaser Job releaser, created lazily when omitted
     */
    public function __construct(
        string $key = '',
        DateTimeInterface|DateInterval|int|null $releaseAfter = 0,
        DateTimeInterface|DateInterval|int $expiresAfter = 0,
        string $lockConfig = 'default',
        protected ?JobReleaser $releaser = null,
    ) {
        $this->key = $key;
        $this->releaseAfter = $releaseAfter === null ? null : Time::secondsUntil($releaseAfter);
        $this->expiresAfter = Time::secondsUntil($expiresAfter);
        $this->lockConfig = $lockConfig;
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

        $target = $this->validTarget($message);
        if ($target === null) {
            return $stack->next()->handle($envelope, $stack);
        }
        [$class] = $target;

        $lock = $this->acquireLock($this->buildLockKey($class));

        if ($lock instanceof AcquiredLock) {
            try {
                return $stack->next()->handle($envelope, $stack);
            } finally {
                $lock->release();
            }
        }

        if ($this->releaseAfter !== null) {
            $this->releaser()->release($envelope, $this->releaseAfter);
        }

        return $envelope->withStamp(new HandledStamp(InteropProcessor::ACK));
    }

    /**
     * Get the lock key for a job class.
     *
     * @param class-string $class Job class
     * @return string
     */
    public function lockKeyFor(string $class): string
    {
        return $this->buildLockKey($class);
    }

    /**
     * @return \Crustum\Queue\Job\JobReleaser
     */
    protected function releaser(): JobReleaser
    {
        return $this->releaser ??= new JobReleaser();
    }
}

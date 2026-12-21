<?php
declare(strict_types=1);

namespace Crustum\Queue\Middleware;

use Cake\Lock\AcquiredLock;
use Cake\Queue\Job\Message;
use Crustum\Queue\Contract\MiddlewareInterface;
use Crustum\Queue\Limiter\OverlappingLockTrait;
use Crustum\Queue\Limiter\Time;
use DateInterval;
use DateTimeInterface;
use Interop\Queue\Processor;

/**
 * Without Overlapping Middleware
 *
 * Execution-time mutex: first holder runs, contention re-pushes with delay.
 *
 * Locking runs on Cake Lock (`Lock::acquire()`, owner-verified release).
 * Configure a non-file backend (Redis, Memcached) for distributed workers;
 * the File engine is single-server and has no TTL expiry. Lock keys reuse the
 * `QueueManager::getUniqueId()` spirit: `md5` of the job class (xxh128
 * is not guaranteed across PHP builds).
 */
class WithoutOverlapping implements MiddlewareInterface
{
    use OverlappingLockTrait;
    use ReleasesJobsTrait;

    /**
     * @param string $key Overlap key
     * @param \DateTimeInterface|\DateInterval|int|null $releaseAfter Deferral on contention (`null` drops)
     * @param \DateTimeInterface|\DateInterval|int $expiresAfter Lock TTL
     * @param string $lockConfig Cake lock config name
     */
    public function __construct(
        string $key = '',
        DateTimeInterface|DateInterval|int|null $releaseAfter = 0,
        DateTimeInterface|DateInterval|int $expiresAfter = 0,
        string $lockConfig = 'default',
    ) {
        $this->key = $key;
        $this->releaseAfter = $releaseAfter === null ? null : Time::secondsUntil($releaseAfter);
        $this->expiresAfter = Time::secondsUntil($expiresAfter);
        $this->lockConfig = $lockConfig;
    }

    /**
     * @param object $job Job instance
     * @param \Cake\Queue\Job\Message $message Job message
     * @param callable(object, \Cake\Queue\Job\Message): mixed $next Next middleware / core invocation
     * @return mixed
     */
    public function handle(object $job, Message $message, callable $next): mixed
    {
        $lock = $this->acquireLock($this->getLockKey($job));

        if ($lock instanceof AcquiredLock) {
            try {
                return $next($job, $message);
            } finally {
                $lock->release();
            }
        }

        if ($this->releaseAfter !== null) {
            return $this->release($job, $message, $this->releaseAfter);
        }

        return Processor::ACK;
    }

    /**
     * Get the lock key for the job.
     *
     * @param object $job Job instance
     * @return string
     */
    public function getLockKey(object $job): string
    {
        return $this->buildLockKey($job::class);
    }
}

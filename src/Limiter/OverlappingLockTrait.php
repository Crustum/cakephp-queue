<?php
declare(strict_types=1);

namespace Crustum\Queue\Limiter;

use Cake\Lock\AcquiredLock;
use Cake\Lock\Lock;
use DateInterval;
use DateTimeInterface;

/**
 * Overlapping Lock Trait
 *
 * Shared lock configuration and key derivation for overlapping
 * execution guards, used by `WithoutOverlapping` and
 * `WithoutOverlappingMiddleware`.
 */
trait OverlappingLockTrait
{
    /**
     * @var string Overlap key (empty scopes per job class unless shared)
     */
    protected string $key = '';

    /**
     * @var int|null Seconds to defer on contention (`null` drops instead)
     */
    protected ?int $releaseAfter = 0;

    /**
     * @var int Lock TTL in seconds (`0` uses the engine default)
     */
    protected int $expiresAfter = 0;

    /**
     * @var string Lock key prefix
     */
    protected string $prefix = 'crustum-queue-overlap:';

    /**
     * @var bool Share the key across job classes
     */
    protected bool $shared = false;

    /**
     * @var string Cake lock config name
     */
    protected string $lockConfig = 'default';

    /**
     * @param \DateTimeInterface|\DateInterval|int $releaseAfter Deferral on contention
     * @return static
     */
    public function setReleaseAfter(DateTimeInterface|DateInterval|int $releaseAfter): static
    {
        $this->releaseAfter = Time::secondsUntil($releaseAfter);

        return $this;
    }

    /**
     * Drop the job on contention instead of deferring it.
     *
     * @return static
     */
    public function disableRelease(): static
    {
        $this->releaseAfter = null;

        return $this;
    }

    /**
     * @param \DateTimeInterface|\DateInterval|int $expiresAfter Lock TTL
     * @return static
     */
    public function setExpireAfter(DateTimeInterface|DateInterval|int $expiresAfter): static
    {
        $this->expiresAfter = Time::secondsUntil($expiresAfter);

        return $this;
    }

    /**
     * @param string $prefix Prefix
     * @return static
     */
    public function setPrefix(string $prefix): static
    {
        $this->prefix = $prefix;

        return $this;
    }

    /**
     * @param bool $shared Share the key
     * @return static
     */
    public function setShared(bool $shared = true): static
    {
        $this->shared = $shared;

        return $this;
    }

    /**
     * Build the lock key for a job class.
     *
     * @param class-string $class Job class
     * @return string
     */
    protected function buildLockKey(string $class): string
    {
        if ($this->shared) {
            return $this->prefix . $this->key;
        }

        return $this->prefix . md5($class) . ':' . $this->key;
    }

    /**
     * Acquire the configured lock for a key.
     *
     * @param string $lockKey Lock key
     * @return \Cake\Lock\AcquiredLock|null Acquired lock, or null on contention
     */
    protected function acquireLock(string $lockKey): ?AcquiredLock
    {
        $lock = Lock::acquire(
            $lockKey,
            $this->expiresAfter > 0 ? $this->expiresAfter : null,
            $this->lockConfig,
        );

        return $lock instanceof AcquiredLock ? $lock : null;
    }
}

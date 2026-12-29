<?php
declare(strict_types=1);

namespace Crustum\Queue\CircuitBreaker\Strategy;

use Cake\Cache\Cache;
use Cake\Lock\AcquiredLock;
use Cake\Lock\Lock;
use Crustum\Queue\CircuitBreaker\CircuitBreaker;
use Crustum\Queue\CircuitBreaker\Contract\JobAwareRecoveryStrategyInterface;
use Crustum\Queue\CircuitBreaker\Contract\ProbeAwareRecoveryStrategyInterface;
use Crustum\Queue\CircuitBreaker\HeldJob;
use Crustum\Queue\CircuitBreaker\ThresholdCalculator;
use Crustum\Queue\Limiter\Time;
use Throwable;

/**
 * Oldest Job Probe Strategy
 *
 * Elects the oldest held job as the probe and sticks with it until it
 * succeeds or fails for good. While open, every held job passes through
 * once per release interval, so over one interval the strategy sees the
 * whole backlog and keeps the oldest dispatch time. In half-open only the
 * elected job runs, everyone else is held.
 */
class OldestJobProbeStrategy implements JobAwareRecoveryStrategyInterface, ProbeAwareRecoveryStrategyInterface
{
    /**
     * @var string Candidate key suffix
     */
    protected const CANDIDATE_SUFFIX = 'probe-candidate';

    /**
     * @var \Crustum\Queue\CircuitBreaker\Strategy\SingleProbeStrategy
     */
    protected SingleProbeStrategy $fallback;

    /**
     * Constructor
     */
    public function __construct()
    {
        $this->fallback = new SingleProbeStrategy();
    }

    /**
     * Check whether a probe may run without job identity.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
     * @return bool
     */
    public function allowsAttempt(CircuitBreaker $breaker): bool
    {
        return $this->fallback->allowsAttempt($breaker);
    }

    /**
     * Check whether this specific job is the elected probe.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
     * @param \Crustum\Queue\CircuitBreaker\HeldJob $job Held job
     * @return bool
     */
    public function allowsAttemptFor(CircuitBreaker $breaker, HeldJob $job): bool
    {
        $candidate = $this->elect($breaker, $job);

        return $candidate !== null
            && $candidate['uuid'] === $job->uuid
            && $this->fallback->allowsAttempt($breaker);
    }

    /**
     * Observe a held job for candidate election.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
     * @param \Crustum\Queue\CircuitBreaker\HeldJob $job Held job
     * @return void
     */
    public function observeHeldJob(CircuitBreaker $breaker, HeldJob $job): void
    {
        $this->elect($breaker, $job);
    }

    /**
     * Record a half-open success.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
     * @return bool
     */
    public function recordSuccess(CircuitBreaker $breaker): bool
    {
        return $this->fallback->recordSuccess($breaker);
    }

    /**
     * Record a half-open counted failure.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker
     * @return bool True when this caller still owns the probe
     */
    public function recordFailure(CircuitBreaker $breaker): bool
    {
        return $this->fallback->recordFailure($breaker);
    }

    /**
     * Check probe ownership without releasing anything.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker
     * @return bool
     */
    public function ownsProbe(CircuitBreaker $breaker): bool
    {
        return $this->fallback->ownsProbe($breaker);
    }

    /**
     * Release the held probe slot for a two-phase breaker finish.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker
     * @return bool
     */
    public function releaseProbe(CircuitBreaker $breaker): bool
    {
        return $this->fallback->releaseProbe($breaker);
    }

    /**
     * Get the currently elected probe job, if any.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
     * @return array{uuid: string, created_at: int, name: string}|null
     */
    public function candidate(CircuitBreaker $breaker): ?array
    {
        return static::read($breaker->getKey(static::CANDIDATE_SUFFIX), $breaker->getCacheConfig());
    }

    /**
     * Drop the elected job, if any.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
     * @return void
     */
    public function forgetCandidate(CircuitBreaker $breaker): void
    {
        try {
            $candidate = $this->candidate($breaker);
        } catch (Throwable) {
            return;
        }

        if ($candidate !== null) {
            static::forget(
                static::prefixForKey($breaker->getKey(static::CANDIDATE_SUFFIX), $breaker->getServiceName()),
                $breaker->getServiceName(),
                $candidate['uuid'],
                $breaker->getCacheConfig(),
                $breaker->getLockConfig(),
            );
        }
    }

    /**
     * Drop the candidate for a service, with its reverse lookup.
     *
     * @param string $prefix Cache key prefix
     * @param string $service Service name
     * @param string $uuid Job uuid
     * @param string $cacheConfig Cake cache config name
     * @param string $lockConfig Cake lock config name
     * @return void
     */
    public static function forget(
        string $prefix,
        string $service,
        string $uuid,
        string $cacheConfig = 'default',
        string $lockConfig = 'default',
    ): void {
        $candidateKey = "{$prefix}:{$service}:" . static::CANDIDATE_SUFFIX;
        $lockKey = "{$prefix}:{$service}:probe-candidate-lock";

        $lock = static::acquireLock($lockKey, $lockConfig);
        if (!$lock instanceof AcquiredLock) {
            return;
        }

        try {
            $candidate = static::read($candidateKey, $cacheConfig);
            if ($candidate !== null && $candidate['uuid'] === $uuid) {
                Cache::delete($candidateKey, $cacheConfig);
            }
        } catch (Throwable) {
        } finally {
            $lock->release();
        }

        if (static::serviceForJob($prefix, $uuid, $cacheConfig, $lockConfig) === $service) {
            static::deleteReverseIfOwned($prefix, $uuid, $service, $cacheConfig, $lockConfig);
        }
    }

    /**
     * Re-checked under the uuid-keyed election lock. Reads the raw
     * reverse value under the lock, avoiding `serviceForJob()`'s
     * re-entrant cleanup lock.
     *
     * @param string $prefix
     * @param string $uuid
     * @param string $service
     * @param string $cacheConfig
     * @param string $lockConfig
     * @return void
     */
    protected static function deleteReverseIfOwned(
        string $prefix,
        string $uuid,
        string $service,
        string $cacheConfig,
        string $lockConfig,
    ): void {
        $lock = static::acquireLock(static::reverseKey($prefix, $uuid) . ':lock', $lockConfig);
        if (!$lock instanceof AcquiredLock) {
            return;
        }

        try {
            $value = static::readReverseValue($prefix, $uuid, $cacheConfig);
            $currentService = static::serviceFromReverseValue($value);
            $expiredForService = $currentService === null
                && is_array($value)
                && ($value['service'] ?? null) === $service
                && static::isExpiredReverseValue($value);
            if ($currentService === $service || $expiredForService) {
                Cache::delete(static::reverseKey($prefix, $uuid), $cacheConfig);
            }
        } catch (Throwable) {
        } finally {
            $lock->release();
        }
    }

    /**
     * Cake `acquire()` TTL is not a wait: 30s TTL plus blocking wait.
     *
     * @param string $key
     * @param string $lockConfig
     * @return \Cake\Lock\AcquiredLock|null
     */
    protected static function acquireLock(string $key, string $lockConfig): ?AcquiredLock
    {
        return Lock::acquireBlocking($key, 30, 1, 50, $lockConfig);
    }

    /**
     * Expired entries delete only under the uuid lock, re-read as
     * still expired; a fresh election for the uuid survives.
     *
     * @param string $prefix
     * @param string $uuid
     * @param string $cacheConfig
     * @param string $lockConfig
     * @return string|null
     */
    public static function serviceForJob(
        string $prefix,
        string $uuid,
        string $cacheConfig = 'default',
        string $lockConfig = 'default',
    ): ?string {
        $value = static::readReverseValue($prefix, $uuid, $cacheConfig);

        if (is_string($value)) {
            return $value;
        }

        if (!is_array($value) || !is_string($value['service'] ?? null)) {
            return null;
        }

        if (!static::isExpiredReverseValue($value)) {
            return $value['service'];
        }

        return static::deleteExpiredReverse($prefix, $uuid, $cacheConfig, $lockConfig, $value);
    }

    /**
     * Value comparison guards the delete even without the lock;
     * a fresh entry on re-read is returned, not deleted.
     *
     * @param string $prefix
     * @param string $uuid
     * @param string $cacheConfig
     * @param string $lockConfig
     * @param mixed $expected
     * @return string|null
     */
    protected static function deleteExpiredReverse(
        string $prefix,
        string $uuid,
        string $cacheConfig,
        string $lockConfig,
        mixed $expected,
    ): ?string {
        $lock = null;
        try {
            $lock = static::acquireLock(static::reverseKey($prefix, $uuid) . ':lock', $lockConfig);
        } catch (Throwable) {
            $lock = null;
        }

        if (!$lock instanceof AcquiredLock) {
            try {
                $current = static::readReverseValue($prefix, $uuid, $cacheConfig);
                if ($current === $expected) {
                    Cache::delete(static::reverseKey($prefix, $uuid), $cacheConfig);

                    return null;
                }

                return static::serviceFromReverseValue($current);
            } catch (Throwable) {
                return null;
            }
        }

        try {
            $current = static::readReverseValue($prefix, $uuid, $cacheConfig);
            if ($current === $expected) {
                Cache::delete(static::reverseKey($prefix, $uuid), $cacheConfig);

                return null;
            }

            return static::serviceFromReverseValue($current);
        } catch (Throwable) {
            return null;
        } finally {
            $lock->release();
        }
    }

    /**
     * Read the raw reverse lookup value, if any.
     *
     * @param string $prefix
     * @param string $uuid
     * @param string $cacheConfig
     * @return mixed
     */
    protected static function readReverseValue(string $prefix, string $uuid, string $cacheConfig): mixed
    {
        try {
            return Cache::read(static::reverseKey($prefix, $uuid), $cacheConfig);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Expired entries read as no service; never deletes.
     *
     * @param mixed $value
     * @return string|null
     */
    protected static function serviceFromReverseValue(mixed $value): ?string
    {
        if (is_string($value)) {
            return $value;
        }

        if (!is_array($value) || !is_string($value['service'] ?? null)) {
            return null;
        }

        if (static::isExpiredReverseValue($value)) {
            return null;
        }

        return $value['service'];
    }

    /**
     * Whether a raw reverse lookup value carries a past expiry.
     *
     * @param mixed $value
     * @return bool
     */
    protected static function isExpiredReverseValue(mixed $value): bool
    {
        return is_array($value)
            && isset($value['expires_at'])
            && (int)$value['expires_at'] <= Time::now();
    }

    /**
     * Compare this job against the candidate and keep the older of the two.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
     * @param \Crustum\Queue\CircuitBreaker\HeldJob $job Held job
     * @return array{uuid: string, created_at: int, name: string}|null
     */
    protected function elect(CircuitBreaker $breaker, HeldJob $job): ?array
    {
        $key = $breaker->getKey(static::CANDIDATE_SUFFIX);
        $prefix = static::prefixForKey($key, $breaker->getServiceName());
        $service = $breaker->getServiceName();
        $cacheConfig = $breaker->getCacheConfig();
        $ttl = $this->ttl($breaker);

        $lock = static::acquireLock($breaker->getKey('probe-candidate-lock'), $breaker->getLockConfig());
        if (!$lock instanceof AcquiredLock) {
            return static::read($key, $cacheConfig);
        }

        try {
            if ($breaker->isClosed()) {
                return null;
            }

            $current = static::read($key, $cacheConfig);
            if ($current !== null) {
                if ($current['uuid'] === $job->uuid) {
                    static::writeCandidate($key, $current, $cacheConfig, $ttl);
                    static::writeReverse($prefix, $job->uuid, $service, $cacheConfig, $ttl, $breaker->getLockConfig());

                    return $current;
                }

                if ($current['created_at'] <= $job->createdAt) {
                    return $current;
                }

                static::deleteReverseIfOwned(
                    $prefix,
                    $current['uuid'],
                    $service,
                    $cacheConfig,
                    $breaker->getLockConfig(),
                );
            }

            $candidate = [
                'uuid' => $job->uuid,
                'created_at' => $job->createdAt,
                'name' => $job->name,
            ];

            static::writeCandidate($key, $candidate, $cacheConfig, $ttl);
            static::writeReverse($prefix, $job->uuid, $service, $cacheConfig, $ttl, $breaker->getLockConfig());

            return $candidate;
        } finally {
            $lock->release();
        }
    }

    /**
     * Get the candidate TTL in seconds.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker
     * @return int
     */
    protected function ttl(CircuitBreaker $breaker): int
    {
        $timeout = ThresholdCalculator::getConfig($breaker->getServiceName())['timeout'];

        return $timeout + 3 * $breaker->getReleaseDelay();
    }

    /**
     * Write the candidate row with its expiry.
     *
     * @param string $key
     * @param array{uuid: string, created_at: int, name: string} $candidate
     * @param string $cacheConfig
     * @param int $ttl
     * @return void
     */
    protected static function writeCandidate(string $key, array $candidate, string $cacheConfig, int $ttl): void
    {
        Cache::write($key, $candidate + ['expires_at' => Time::now() + $ttl], $cacheConfig);
    }

    /**
     * Under the uuid lock `forget()` deletes under; skipped without
     * it (candidate already elected, next pass rewrites).
     *
     * @param string $prefix
     * @param string $uuid
     * @param string $service
     * @param string $cacheConfig
     * @param int $ttl
     * @param string $lockConfig
     * @return void
     */
    protected static function writeReverse(
        string $prefix,
        string $uuid,
        string $service,
        string $cacheConfig,
        int $ttl,
        string $lockConfig,
    ): void {
        $lock = static::acquireLock(static::reverseKey($prefix, $uuid) . ':lock', $lockConfig);
        if (!$lock instanceof AcquiredLock) {
            return;
        }

        try {
            $value = ['service' => $service, 'expires_at' => Time::now() + $ttl];
            Cache::write(static::reverseKey($prefix, $uuid), $value, $cacheConfig);
        } finally {
            $lock->release();
        }
    }

    /**
     * Derive the cache prefix from a breaker candidate key.
     *
     * @param string $key
     * @param string $service
     * @return string
     */
    protected static function prefixForKey(string $key, string $service): string
    {
        $suffix = ":{$service}:" . static::CANDIDATE_SUFFIX;

        return str_ends_with($key, $suffix) ? substr($key, 0, -strlen($suffix)) : $key;
    }

    /**
     * Pure read, never deletes: it runs unlocked, so deleting could
     * erase a fresh election. Expiry is handled under the candidate
     * lock in `elect()`/`forget()`.
     *
     * @param string $key
     * @param string $cacheConfig
     * @return array{uuid: string, created_at: int, name: string}|null
     */
    protected static function read(string $key, string $cacheConfig): ?array
    {
        $value = Cache::read($key, $cacheConfig);
        if (!is_array($value) || !is_string($value['uuid'] ?? null)) {
            return null;
        }

        if (isset($value['expires_at']) && (int)$value['expires_at'] <= Time::now()) {
            return null;
        }

        return [
            'uuid' => $value['uuid'],
            'created_at' => (int)($value['created_at'] ?? 0),
            'name' => (string)($value['name'] ?? 'unknown'),
        ];
    }

    /**
     * Get the reverse lookup key for a job uuid.
     *
     * @param string $prefix Cache key prefix
     * @param string $uuid Job uuid
     * @return string
     */
    protected static function reverseKey(string $prefix, string $uuid): string
    {
        return "{$prefix}:" . static::CANDIDATE_SUFFIX . ":{$uuid}";
    }
}

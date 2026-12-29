<?php
declare(strict_types=1);

namespace Crustum\Queue\CircuitBreaker\Strategy;

use Cake\Cache\Cache;
use Cake\Event\Event;
use Cake\Event\EventManager;
use Cake\Lock\AcquiredLock;
use Cake\Lock\Lock;
use Cake\Log\Log;
use Crustum\Queue\CircuitBreaker\CircuitBreaker;
use Crustum\Queue\CircuitBreaker\Contract\ProbeAwareRecoveryStrategyInterface;
use Crustum\Queue\CircuitBreaker\ThresholdCalculator;
use Crustum\Queue\Limiter\Time;
use ReflectionProperty;
use RuntimeException;
use Throwable;

/**
 * Single Probe Strategy
 *
 * One half-open holder via the Cake Lock probe slot, under the
 * transition lock. TTL is emulated with a cached acquisition token:
 * past it, one contender claims takeover and force-releases. A
 * replaced/cleared record marks the holder stale. Multi-process
 * takeover needs shared locks; FileLock works in-process only.
 */
class SingleProbeStrategy implements ProbeAwareRecoveryStrategyInterface
{
    /**
     * @var string Cache key suffix recording when the probe slot was taken
     */
    protected const ACQUIRED_AT_SUFFIX = 'probe-acquired-at';

    /**
     * @var string Cache key suffix for the single-winner takeover claim
     */
    protected const TAKEOVER_SUFFIX = 'probe-takeover';

    /**
     * @var array<string, \Cake\Lock\AcquiredLock>
     */
    protected array $held = [];

    /**
     * @var array<string, string> Ownership tokens matching `held`.
     *  `timestamp:unique` distinguishes same-second successors.
     */
    protected array $heldTokens = [];

    /**
     * @var array<string, string> Takeover claim values owned by this instance
     */
    protected array $claims = [];

    /**
     * @var array<string, \Cake\Lock\AcquiredLock> Stale handles kept
     *  alive when neutralization failed, keeping destructors away.
     */
    protected array $dropped = [];

    /**
     * Admission runs under the transition lock, so no contender is
     * admitted between a finisher's peek and its state write.
     * No transition lock within the wait: no probe.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker
     * @return bool True when the probe slot was acquired
     */
    public function allowsAttempt(CircuitBreaker $breaker): bool
    {
        $transitionLock = Lock::acquireBlocking(
            $breaker->getKey('transition'),
            30,
            1,
            50,
            $breaker->getLockConfig(),
        );
        if (!$transitionLock instanceof AcquiredLock) {
            return false;
        }

        try {
            return $this->allowsAttemptLocked($breaker);
        } finally {
            $transitionLock->release();
        }
    }

    /**
     * Admission body, run under the transition lock by `allowsAttempt()`.
     * A held handle whose token record was evicted enforces the probe
     * TTL from its own token time. Admission fails closed when the
     * token record cannot be written: without it, takeover timing
     * and finish attribution are impossible.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker
     * @return bool True when the probe slot was acquired
     */
    protected function allowsAttemptLocked(CircuitBreaker $breaker): bool
    {
        $key = $breaker->getKey('probe');
        $existing = $this->held[$key] ?? null;
        if ($existing instanceof AcquiredLock && !$existing->isReleased()) {
            $recordedToken = $this->readAcquiredToken($breaker);
            $recordedAt = $this->readAcquiredAt($breaker);
            $heldToken = $this->heldTokens[$key] ?? null;
            if ($recordedToken !== null && $recordedToken !== $heldToken) {
                unset($this->held[$key], $this->heldTokens[$key]);
                $this->dropStaleHandle($existing);
            } elseif ($recordedToken === $heldToken) {
                if ($recordedAt !== null && Time::now() - $recordedAt < $breaker->getProbeLockTtl()) {
                    return false;
                }
                $this->releaseHeld($breaker);
            } else {
                $ownAt = $heldToken !== null && is_numeric(explode(':', $heldToken, 2)[0])
                    ? (int)explode(':', $heldToken, 2)[0]
                    : null;
                if ($ownAt !== null && Time::now() - $ownAt < $breaker->getProbeLockTtl()) {
                    return false;
                }
                $this->releaseHeld($breaker);
            }
        } elseif ($existing instanceof AcquiredLock) {
            unset($this->held[$key], $this->heldTokens[$key]);
        }

        $lock = Lock::acquire(
            $key,
            $breaker->getProbeLockTtl(),
            $breaker->getLockConfig(),
        );
        if (!$lock instanceof AcquiredLock) {
            $lock = $this->takeOverExpiredSlot($breaker, $key);
            if (!$lock instanceof AcquiredLock) {
                return false;
            }
        }

        $token = Time::now() . ':' . uniqid('', true);
        $this->held[$key] = $lock;
        $this->heldTokens[$key] = $token;
        if (!$this->writeAcquiredAt($breaker, $token)) {
            $this->releaseHeld($breaker);

            return false;
        }
        $this->clearClaim($breaker, $key);

        try {
            $halfOpen = $breaker->isHalfOpen();
        } catch (Throwable $throwable) {
            $this->releaseHeld($breaker);

            throw $throwable;
        }

        if (!$halfOpen) {
            $this->releaseHeld($breaker);
        }

        return $halfOpen;
    }

    /**
     * Past-TTL slots are force-released and re-acquired. A missing
     * record claims only once even the earliest possible admission
     * (`opened_at + timeout`) is a full probe TTL old. Cross-process
     * takeover needs shared locks; see the class docblock.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker
     * @param string $key
     * @return \Cake\Lock\AcquiredLock|null
     */
    protected function takeOverExpiredSlot(CircuitBreaker $breaker, string $key): ?AcquiredLock
    {
        $recordedAt = $this->readAcquiredAt($breaker);
        if ($recordedAt !== null && Time::now() - $recordedAt < $breaker->getProbeLockTtl()) {
            return null;
        }

        if ($recordedAt === null) {
            $openedAt = Cache::read($breaker->getKey('opened_at'), $breaker->getCacheConfig());
            $timeout = ThresholdCalculator::getConfig($breaker->getServiceName())['timeout'];
            $earliestClaimAt = is_numeric($openedAt)
                ? (int)$openedAt + $timeout + $breaker->getProbeLockTtl()
                : null;
            if ($earliestClaimAt === null || Time::now() < $earliestClaimAt) {
                return null;
            }
        }

        $claimValue = $this->claimTakeover($breaker, $key);
        if ($claimValue === null) {
            return null;
        }
        $this->claims[$key] = $claimValue;

        try {
            Lock::forceRelease($key, $breaker->getLockConfig());
        } catch (Throwable) {
            $this->clearClaim($breaker, $key);

            return null;
        }

        $lock = Lock::acquire(
            $key,
            $breaker->getProbeLockTtl(),
            $breaker->getLockConfig(),
        );
        if (!$lock instanceof AcquiredLock) {
            $this->clearClaim($breaker, $key);

            return null;
        }

        return $lock;
    }

    /**
     * One atomic add wins; a claim older than the probe TTL (owner
     * died mid-takeover) may be stolen. Stealing is serialized under
     * the takeover lock because it is read-check-write: two
     * contenders must not both take over.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker
     * @param string $key
     * @return string|null Claim value, or null when another contender claimed it
     */
    protected function claimTakeover(CircuitBreaker $breaker, string $key): ?string
    {
        $claimKey = $breaker->getKey(static::TAKEOVER_SUFFIX);
        $now = Time::now();
        $value = $now . ':' . uniqid('', true);

        try {
            if (Cache::add($claimKey, $value, $breaker->getCacheConfig())) {
                return $value;
            }
        } catch (Throwable) {
            return null;
        }

        $stealLock = Lock::acquireBlocking(
            $breaker->getKey('probe-takeover-lock'),
            30,
            1,
            50,
            $breaker->getLockConfig(),
        );
        if (!$stealLock instanceof AcquiredLock) {
            return null;
        }

        $stolen = false;
        try {
            $existing = Cache::read($claimKey, $breaker->getCacheConfig());
            $claimedAt = is_string($existing) ? (int)explode(':', $existing, 2)[0] : 0;
            if ($existing === null) {
                $stolen = Cache::add($claimKey, $value, $breaker->getCacheConfig());
            } elseif ($claimedAt === 0 || $now - $claimedAt >= $breaker->getProbeLockTtl()) {
                Cache::write($claimKey, $value, $breaker->getCacheConfig());
                $stolen = true;
            }
        } catch (Throwable) {
            $stolen = false;
        } finally {
            $stealLock->release();
        }

        return $stolen ? $value : null;
    }

    /**
     * Releases only this instance's claim, after the acquisition
     * record is written, covering the force-release window.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker
     * @param string $key
     * @return void
     */
    protected function clearClaim(CircuitBreaker $breaker, string $key): void
    {
        $value = $this->claims[$key] ?? null;
        if ($value === null) {
            return;
        }
        unset($this->claims[$key]);

        try {
            $claimKey = $breaker->getKey(static::TAKEOVER_SUFFIX);
            if (Cache::read($claimKey, $breaker->getCacheConfig()) === $value) {
                Cache::delete($claimKey, $breaker->getCacheConfig());
            }
        } catch (Throwable) {
        }
    }

    /**
     * Accepts `timestamp:unique` tokens and bare numeric timestamps.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker
     * @return int|null
     */
    protected function readAcquiredAt(CircuitBreaker $breaker): ?int
    {
        $token = $this->readAcquiredToken($breaker);
        if ($token === null) {
            return null;
        }

        $timestamp = explode(':', $token, 2)[0];

        return is_numeric($timestamp) ? (int)$timestamp : null;
    }

    /**
     * Read the recorded probe ownership token, if any.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker
     * @return string|null
     */
    protected function readAcquiredToken(CircuitBreaker $breaker): ?string
    {
        try {
            $value = Cache::read($breaker->getKey(static::ACQUIRED_AT_SUFFIX), $breaker->getCacheConfig());
        } catch (Throwable) {
            return null;
        }

        return is_scalar($value) ? (string)$value : null;
    }

    /**
     * Record the probe ownership token for TTL takeover checks.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker
     * @param string $token
     * @return bool True when the token was recorded
     */
    protected function writeAcquiredAt(CircuitBreaker $breaker, string $token): bool
    {
        try {
            $written = Cache::write(
                $breaker->getKey(static::ACQUIRED_AT_SUFFIX),
                $token,
                $breaker->getCacheConfig(),
            );
        } catch (Throwable $throwable) {
            $this->reportWithoutThrowing($breaker, $throwable);

            return false;
        }

        if (!$written) {
            $this->reportWithoutThrowing($breaker, new RuntimeException(sprintf(
                'Circuit breaker `%s` probe ownership token could not be recorded.',
                $breaker->getServiceName(),
            )));

            return false;
        }

        return true;
    }

    /**
     * Report a strategy bookkeeping failure without interrupting the caller.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker
     * @param \Throwable $throwable
     * @return void
     */
    protected function reportWithoutThrowing(CircuitBreaker $breaker, Throwable $throwable): void
    {
        try {
            EventManager::instance()->dispatch(
                new Event('Crustum/Queue.CircuitBreaker.error', $breaker, ['exception' => $throwable]),
            );
        } catch (Throwable) {
        }

        try {
            Log::error($throwable->getMessage(), ['exception' => $throwable]);
        } catch (Throwable) {
        }
    }

    /**
     * Clear the recorded probe ownership token when it is still ours.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker
     * @param string|null $heldToken
     * @return void
     */
    protected function clearAcquiredAt(CircuitBreaker $breaker, ?string $heldToken): void
    {
        try {
            if ($heldToken === null || $this->readAcquiredToken($breaker) === $heldToken) {
                Cache::delete(
                    $breaker->getKey(static::ACQUIRED_AT_SUFFIX),
                    $breaker->getCacheConfig(),
                );
            }
        } catch (Throwable) {
        }
    }

    /**
     * Record a half-open success.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker
     * @return bool True when owned (closes), false when a successor took over
     */
    public function recordSuccess(CircuitBreaker $breaker): bool
    {
        return $this->releaseHeld($breaker);
    }

    /**
     * Record a half-open counted failure.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker
     * @return bool True when owned (may reopen), false when a successor took over
     */
    public function recordFailure(CircuitBreaker $breaker): bool
    {
        return $this->releaseHeld($breaker);
    }

    /**
     * Owned while the recorded token matches ours or is missing
     * (evicted mid-probe: built-in admission is lock-serialized and
     * fail-closed, so no unrecorded successor can exist). A different
     * record is a successor's; the finish is stale.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker
     * @return bool True when this caller still owns the probe
     */
    public function ownsProbe(CircuitBreaker $breaker): bool
    {
        $key = $breaker->getKey('probe');
        $held = $this->held[$key] ?? null;
        if ($held instanceof AcquiredLock && !$held->isReleased()) {
            $heldToken = $this->heldTokens[$key] ?? null;
            if ($heldToken === null) {
                return false;
            }

            $recordedToken = $this->readAcquiredToken($breaker);

            return $recordedToken === null || $recordedToken === $heldToken;
        }

        return $this->readAcquiredToken($breaker) === null;
    }

    /**
     * Release the held probe slot for a two-phase breaker finish.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker
     * @return bool True when this caller owned the probe finish
     */
    public function releaseProbe(CircuitBreaker $breaker): bool
    {
        return $this->releaseHeld($breaker);
    }

    /**
     * Only an owned finish may transition. A stale holder drops its
     * handle without releasing: the recorded slot is a successor's,
     * and releasing/moving state would admit a third probe. Missing
     * record counts as owned (see `ownsProbe()`); with no held
     * handle, ownership follows the record (none = owned).
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker
     * @return bool True when this caller owns the probe finish
     */
    protected function releaseHeld(CircuitBreaker $breaker): bool
    {
        $key = $breaker->getKey('probe');
        $held = $this->held[$key] ?? null;
        $heldToken = $this->heldTokens[$key] ?? null;
        unset($this->held[$key], $this->heldTokens[$key]);
        $this->clearClaim($breaker, $key);

        if (!$held instanceof AcquiredLock) {
            return $this->readAcquiredToken($breaker) === null;
        }

        $recordedToken = $this->readAcquiredToken($breaker);
        if ($heldToken === null || ($recordedToken !== null && $recordedToken !== $heldToken)) {
            $this->dropStaleHandle($held);

            return false;
        }

        try {
            $held->release();
        } catch (Throwable) {
        }

        $this->clearAcquiredAt($breaker, $heldToken);

        return true;
    }

    /**
     * Never `release()` a stale handle: the File engine would close
     * the successor's registered handle (or unlink its file), and the
     * destructor would too. Mark released instead. Only for a
     * present-but-different successor record (see `ownsProbe()`).
     *
     * @param \Cake\Lock\AcquiredLock $held
     * @return void
     */
    protected function dropStaleHandle(AcquiredLock $held): void
    {
        try {
            (new ReflectionProperty(AcquiredLock::class, 'released'))->setValue($held, true);
        } catch (Throwable) {
            $this->dropped[$held->getResource() . ':' . $held->getToken()] = $held;
        }
    }
}

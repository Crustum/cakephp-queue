<?php
declare(strict_types=1);

namespace Crustum\Queue\CircuitBreaker;

use Cake\Cache\Cache;
use Cake\Core\Configure;
use Cake\Core\ContainerInterface;
use Cake\Event\Event;
use Cake\Event\EventManager;
use Cake\Lock\AcquiredLock;
use Cake\Lock\Lock;
use Cake\Log\Log;
use Crustum\Queue\CircuitBreaker\Classifier\DefaultFailureClassifier;
use Crustum\Queue\CircuitBreaker\Contract\FailureClassifierInterface;
use Crustum\Queue\CircuitBreaker\Contract\JobAwareRecoveryStrategyInterface;
use Crustum\Queue\CircuitBreaker\Contract\ProbeAwareRecoveryStrategyInterface;
use Crustum\Queue\CircuitBreaker\Contract\RecoveryStrategyInterface;
use Crustum\Queue\CircuitBreaker\Event\CircuitBreakerClosedEvent;
use Crustum\Queue\CircuitBreaker\Event\CircuitBreakerHalfOpenEvent;
use Crustum\Queue\CircuitBreaker\Event\CircuitBreakerOpenedEvent;
use Crustum\Queue\CircuitBreaker\Strategy\SingleProbeStrategy;
use Crustum\Queue\ContainerRegistry;
use Crustum\Queue\Limiter\Time;
use InvalidArgumentException;
use LogicException;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use RuntimeException;
use Throwable;
use ValueError;

/**
 * Circuit Breaker
 *
 * Closed counts window failures, open holds, half-open admits one
 * probe. State/counters use separate cache configs (no per-key
 * TTL): reads never rewrite to refresh expiry (stale overwrite).
 * `'default'` state/lock constructor args mean unspecified; an
 * explicit `'default'` counters config stays literal. Empty names
 * and non-numeric timeout/probe TTL/release are rejected.
 */
class CircuitBreaker
{
    /**
     * @var string
     */
    public const CACHE_CONFIG = 'circuit_breaker';

    /**
     * @var string
     */
    public const COUNTERS_CACHE_CONFIG = 'circuit_breaker_counters';

    /**
     * @var string Plugin-registered lock config used when a service
     *  sets no `lock_config`; Cake's `'default'` is never touched.
     */
    public const LOCK_CONFIG = 'crustum_circuit_breaker_lock';

    /**
     * @var int Failure rate percentage that trips the circuit
     */
    protected readonly int $failureThreshold;

    /**
     * @var int Seconds before an open circuit admits a probe
     */
    protected readonly int $timeout;

    /**
     * @var int Minimum attempts before the rate is evaluated
     */
    protected readonly int $minRequests;

    /**
     * @var int Tumbling window length in seconds
     */
    protected readonly int $windowSeconds;

    /**
     * @var int Seconds to defer a held job
     */
    protected readonly int $releaseDelay;

    /**
     * @var int Probe lock TTL in seconds
     */
    protected readonly int $probeLockTtl;

    /**
     * @var string Cache key prefix
     */
    protected readonly string $cachePrefix;

    /**
     * @var \Crustum\Queue\CircuitBreaker\Contract\FailureClassifierInterface
     */
    protected readonly FailureClassifierInterface $failureClassifier;

    /**
     * @var \Crustum\Queue\CircuitBreaker\Contract\RecoveryStrategyInterface
     */
    protected readonly RecoveryStrategyInterface $recoveryStrategy;

    /**
     * @var string Service name
     */
    protected readonly string $serviceName;

    /**
     * @var string Cake cache config backing the breaker state
     */
    protected readonly string $cacheConfig;

    /**
     * @var string Cake cache config backing the window counters
     */
    protected readonly string $countersCacheConfig;

    /**
     * @var string Cake lock config backing the probe and transition locks
     */
    protected readonly string $lockConfig;

    /**
     * @param string $serviceName Service name
     * @param int|null $window Tumbling window in seconds
     * @param int|null $release Hold delay in seconds
     * @param int|null $jobTimeout Job timeout, raises the probe lock TTL
     * @param string $cacheConfig Cake cache config name backing the breaker state
     * @param string $lockConfig Cake lock config name
     * @param string|null $countersCacheConfig Cake cache config name backing the window counters
     */
    public function __construct(
        string $serviceName,
        ?int $window = null,
        ?int $release = null,
        ?int $jobTimeout = null,
        string $cacheConfig = 'default',
        string $lockConfig = 'default',
        ?string $countersCacheConfig = null,
    ) {
        $this->serviceName = $serviceName;

        $serviceConfig = static::serviceConfig($serviceName);
        $resolved = ThresholdCalculator::getConfig($serviceName);

        $this->failureThreshold = (int)$resolved['threshold'];
        $timeoutRaw = $serviceConfig['timeout']
            ?? Configure::read('CrustumQueue.CircuitBreaker.default_timeout', 60)
            ?? 60;
        $this->timeout = static::effectiveInt($timeoutRaw, 'timeout', $serviceName);
        $this->minRequests = (int)($serviceConfig['min_requests'] ?? $resolved['min_requests']);
        $this->windowSeconds = max(1, (int)(
            $window
            ?? $serviceConfig['window']
            ?? Configure::read('CrustumQueue.CircuitBreaker.default_window', 60)
        ));
        $releaseRaw = $release
            ?? $serviceConfig['release']
            ?? Configure::read('CrustumQueue.CircuitBreaker.default_release', 10)
            ?? 10;
        $this->releaseDelay = max(0, static::effectiveInt($releaseRaw, 'release', $serviceName));

        $probeLockTtlRaw = $serviceConfig['probe_lock_ttl']
            ?? Configure::read('CrustumQueue.CircuitBreaker.default_probe_lock_ttl', 65)
            ?? 65;
        $configuredProbeLockTtl = max(1, static::effectiveInt($probeLockTtlRaw, 'probe_lock_ttl', $serviceName));
        $this->probeLockTtl = $jobTimeout !== null && $jobTimeout > 0
            ? max($configuredProbeLockTtl, $jobTimeout + 5)
            : $configuredProbeLockTtl;

        $this->cachePrefix = (string)Configure::read(
            'CrustumQueue.CircuitBreaker.cache.prefix',
            'circuit-breaker',
        );

        $serviceCacheConfig = $serviceConfig['cache_config'] ?? null;
        $this->cacheConfig = $cacheConfig !== 'default'
            ? $cacheConfig
            : (is_string($serviceCacheConfig) ? $serviceCacheConfig : self::CACHE_CONFIG);

        $serviceCountersCacheConfig = $serviceConfig['counters_cache_config'] ?? null;
        $this->countersCacheConfig = $countersCacheConfig
            ?? (is_string($serviceCountersCacheConfig) ? $serviceCountersCacheConfig : self::COUNTERS_CACHE_CONFIG);

        $serviceLockConfig = $serviceConfig['lock_config'] ?? null;
        $this->lockConfig = $lockConfig !== 'default'
            ? $lockConfig
            : (is_string($serviceLockConfig) ? $serviceLockConfig : self::LOCK_CONFIG);

        foreach (
            [
                'cache_config' => $this->cacheConfig,
                'counters_cache_config' => $this->countersCacheConfig,
                'lock_config' => $this->lockConfig,
            ] as $setting => $configName
        ) {
            if ($configName === '') {
                throw new InvalidArgumentException(sprintf(
                    'Circuit breaker `%s` setting `%s` must not be empty.',
                    $serviceName,
                    $setting,
                ));
            }
        }

        $this->failureClassifier = static::resolveFailureClassifier($serviceConfig);
        $this->recoveryStrategy = static::resolveRecoveryStrategy($serviceConfig);
    }

    /**
     * Get the service name.
     *
     * @return string
     */
    public function getServiceName(): string
    {
        return $this->serviceName;
    }

    /**
     * Get the hold delay.
     *
     * @return int
     */
    public function getReleaseDelay(): int
    {
        return $this->releaseDelay;
    }

    /**
     * Get the probe lock TTL.
     *
     * @return int
     */
    public function getProbeLockTtl(): int
    {
        return $this->probeLockTtl;
    }

    /**
     * Get the cache config name.
     *
     * @return string
     */
    public function getCacheConfig(): string
    {
        return $this->cacheConfig;
    }

    /**
     * Get the counters cache config name.
     *
     * @return string
     */
    public function getCountersCacheConfig(): string
    {
        return $this->countersCacheConfig;
    }

    /**
     * Get the lock config name.
     *
     * @return string
     */
    public function getLockConfig(): string
    {
        return $this->lockConfig;
    }

    /**
     * Get the recovery strategy.
     *
     * @return \Crustum\Queue\CircuitBreaker\Contract\RecoveryStrategyInterface
     */
    public function getRecoveryStrategy(): RecoveryStrategyInterface
    {
        return $this->recoveryStrategy;
    }

    /**
     * Check whether the circuit is open.
     *
     * @return bool
     */
    public function isOpen(): bool
    {
        if ($this->getState() !== CircuitStateEnum::Open) {
            return false;
        }

        if ($this->timedOut(CircuitStateEnum::Open)) {
            $this->transitionTo(CircuitStateEnum::HalfOpen);

            return !$this->isHalfOpen();
        }

        return true;
    }

    /**
     * Check whether the circuit is half-open.
     *
     * @return bool
     */
    public function isHalfOpen(): bool
    {
        return $this->getState() === CircuitStateEnum::HalfOpen;
    }

    /**
     * Check whether the circuit is closed.
     *
     * @return bool
     */
    public function isClosed(): bool
    {
        return $this->getState() === CircuitStateEnum::Closed;
    }

    /**
     * The strategy is always notified, in every state, so a holder
     * finishing after takeover/force-close drops its handle safely.
     * Only an owned half-open finish transitions; it counts one
     * attempt and never a failure.
     *
     * @return void
     */
    public function recordSuccess(): void
    {
        $countingError = null;

        try {
            $this->incrementAttempts();
        } catch (Throwable $throwable) {
            $countingError = $throwable;
        }

        $this->finishProbe(CircuitStateEnum::Closed, true);

        if ($countingError instanceof Throwable) {
            throw $countingError;
        }
    }

    /**
     * Strategy always notified; only an owned half-open finish
     * reopens. Counting: every half-open finish one attempt, owned
     * counted also one failure, stale/exempt attempt only. A throwing
     * classifier is reported and counts (fail-closed), so the probe
     * finish runs and frees the slot. A counting error propagates
     * after the probe finish frees the slot.
     *
     * @param \Throwable|null $exception
     * @return void
     */
    public function recordFailure(?Throwable $exception = null): void
    {
        $counted = true;
        if ($exception instanceof Throwable) {
            try {
                $counted = $this->failureClassifier->shouldCount($exception);
            } catch (Throwable $throwable) {
                $this->reportWithoutThrowing($throwable);
                $counted = true;
            }
        }

        if (!$counted) {
            $countingError = null;

            try {
                $this->incrementAttempts();
            } catch (Throwable $throwable) {
                $countingError = $throwable;
            }

            $this->finishProbe(CircuitStateEnum::Open, false);

            if ($countingError instanceof Throwable) {
                throw $countingError;
            }

            return;
        }

        if ($this->getState() === CircuitStateEnum::HalfOpen) {
            $owned = $this->finishProbe(CircuitStateEnum::Open, true, 100, 1, 1);
            $this->incrementAttempts();
            if ($owned) {
                $this->incrementCounter(
                    $this->getKey("failures:{$this->getCurrentWindow()}"),
                    $this->countersCacheConfig,
                );
            }

            return;
        }

        $this->finishProbe(CircuitStateEnum::Open, false);

        $window = $this->getCurrentWindow();
        $attemptsKey = $this->getKey("attempts:{$window}");
        $failuresKey = $this->getKey("failures:{$window}");

        $attempts = $this->incrementCounter($attemptsKey, $this->countersCacheConfig);
        $failures = $this->incrementCounter($failuresKey, $this->countersCacheConfig);

        $failureRate = $attempts > 0 ? $failures / $attempts * 100 : 0;

        if ($attempts >= $this->minRequests && $failureRate >= $this->failureThreshold) {
            $this->transitionTo(CircuitStateEnum::Open, $failureRate, $attempts, $failures);
        }
    }

    /**
     * Get the current state.
     *
     * @return \Crustum\Queue\CircuitBreaker\CircuitStateEnum
     * @throws \ValueError When the stored state value is not a known state
     */
    public function getState(): CircuitStateEnum
    {
        $state = Cache::read($this->getKey('state'), $this->cacheConfig);

        if ($state === null) {
            return CircuitStateEnum::Closed;
        }

        if (!is_string($state)) {
            throw new ValueError(sprintf('Stored circuit state for `%s` is not a string.', $this->serviceName));
        }

        return CircuitStateEnum::from($state);
    }

    /**
     * Get breaker statistics for the current window.
     *
     * @return array{state: string, attempts: int, failures: int, failure_rate: float, opened_at: int|null, recovery_at: int|null, timeout: int, threshold: int, min_requests: int, window: int, probe_candidate: array{uuid: string, created_at: int, name: string}|null}
     */
    public function getStats(): array
    {
        $window = $this->getCurrentWindow();
        $attempts = (int)Cache::read($this->getKey("attempts:{$window}"), $this->countersCacheConfig);
        $failures = (int)Cache::read($this->getKey("failures:{$window}"), $this->countersCacheConfig);
        $openedAt = Cache::read($this->getKey('opened_at'), $this->cacheConfig);
        $openedAt = $openedAt === null ? null : (int)$openedAt;

        $state = $this->getState();

        $candidate = null;
        if ($state !== CircuitStateEnum::Closed && $this->recoveryStrategy instanceof JobAwareRecoveryStrategyInterface) {
            $candidate = $this->recoveryStrategy->candidate($this);
        }

        return [
            'state' => $state->value,
            'attempts' => $attempts,
            'failures' => $failures,
            'failure_rate' => $attempts > 0 ? round($failures / $attempts * 100, 1) : 0,
            'opened_at' => $openedAt,
            'recovery_at' => $openedAt !== null ? $openedAt + $this->timeout : null,
            'timeout' => $this->timeout,
            'threshold' => $this->failureThreshold,
            'min_requests' => $this->minRequests,
            'window' => $this->windowSeconds,
            'probe_candidate' => $candidate,
        ];
    }

    /**
     * Runs under the transition lock: without it a concurrent
     * transition could overwrite the reset with its stale state.
     * The transition lock is acquired, never force-released.
     *
     * @return void
     * @throws \RuntimeException When the transition lock cannot be acquired
     */
    public function reset(): void
    {
        $lock = $this->acquireTransitionLock();
        if (!$lock instanceof AcquiredLock) {
            throw new RuntimeException(sprintf(
                'Circuit breaker `%s` could not be reset: a state transition is in progress.',
                $this->serviceName,
            ));
        }

        try {
            $window = $this->getCurrentWindow();

            Cache::delete($this->getKey('state'), $this->cacheConfig);
            Cache::delete($this->getKey('opened_at'), $this->cacheConfig);
            Cache::delete($this->getKey('probe-acquired-at'), $this->cacheConfig);
            Cache::delete($this->getKey("attempts:{$window}"), $this->countersCacheConfig);
            Cache::delete($this->getKey("failures:{$window}"), $this->countersCacheConfig);
            Lock::forceRelease($this->getKey('probe'), $this->lockConfig);

            if ($this->recoveryStrategy instanceof JobAwareRecoveryStrategyInterface) {
                $this->recoveryStrategy->forgetCandidate($this);
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Force the circuit open.
     *
     * @return bool True when the state changed
     */
    public function forceOpen(): bool
    {
        return $this->transitionManually(CircuitStateEnum::Open) === TransitionResultEnum::Changed;
    }

    /**
     * Force the circuit closed.
     *
     * @return bool True when the state changed
     */
    public function forceClose(): bool
    {
        return $this->transitionManually(CircuitStateEnum::Closed) === TransitionResultEnum::Changed;
    }

    /**
     * Reports already-matching (for `Closed`, also repairs a stale
     * probe candidate) versus lock-unavailable, so callers need no
     * unlocked state recheck.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitStateEnum $newState
     * @return \Crustum\Queue\CircuitBreaker\TransitionResultEnum
     */
    public function transitionManually(CircuitStateEnum $newState): TransitionResultEnum
    {
        $result = $this->transitionToDetailed($newState);

        if ($result === TransitionResultEnum::Unchanged && $newState === CircuitStateEnum::Closed) {
            $this->forgetCandidate();
        }

        return $result;
    }

    /**
     * Get the namespaced cache key for a suffix.
     *
     * @param string $suffix Key suffix
     * @return string
     */
    public function getKey(string $suffix): string
    {
        return "{$this->cachePrefix}:{$this->serviceName}:{$suffix}";
    }

    /**
     * Transition to a new state under the transition lock.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitStateEnum $newState
     * @param float $failureRate Failure rate for the opened event
     * @param int $attempts Attempts for the opened event
     * @param int $failures Failures for the opened event
     * @return bool True when the state changed
     */
    protected function transitionTo(
        CircuitStateEnum $newState,
        float $failureRate = 0,
        int $attempts = 0,
        int $failures = 0,
    ): bool {
        return $this->transitionToDetailed($newState, $failureRate, $attempts, $failures)
            === TransitionResultEnum::Changed;
    }

    /**
     * Transition to a new state under the transition lock, reporting whether the state changed or the lock was unavailable.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitStateEnum $newState
     * @param float $failureRate Failure rate for the opened event
     * @param int $attempts Attempts for the opened event
     * @param int $failures Failures for the opened event
     * @return \Crustum\Queue\CircuitBreaker\TransitionResultEnum
     */
    protected function transitionToDetailed(
        CircuitStateEnum $newState,
        float $failureRate = 0,
        int $attempts = 0,
        int $failures = 0,
    ): TransitionResultEnum {
        $lock = $this->acquireTransitionLock();
        if (!$lock instanceof AcquiredLock) {
            return TransitionResultEnum::LockUnavailable;
        }

        try {
            $changed = $this->writeTransitionLocked($newState);
        } finally {
            $lock->release();
        }

        if (!$changed) {
            return TransitionResultEnum::Unchanged;
        }

        $this->dispatchTransitionEvent($newState, $failureRate, $attempts, $failures);

        return TransitionResultEnum::Changed;
    }

    /**
     * Caller must hold the transition lock; never acquires it, so
     * serialized sections can compose it without self-deadlock.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitStateEnum $newState
     * @return bool True when the state changed
     */
    protected function writeTransitionLocked(CircuitStateEnum $newState): bool
    {
        $currentState = $this->getState();
        if ($currentState === $newState) {
            return false;
        }

        if ($newState === CircuitStateEnum::HalfOpen && !$this->timedOut($currentState)) {
            return false;
        }

        if ($currentState === CircuitStateEnum::Closed && $newState === CircuitStateEnum::Open) {
            $this->forgetCandidate();
        }

        Cache::write($this->getKey('state'), $newState->value, $this->cacheConfig);

        if ($newState === CircuitStateEnum::Open) {
            Cache::write($this->getKey('opened_at'), Time::now(), $this->cacheConfig);
        }

        if ($newState === CircuitStateEnum::Closed) {
            Cache::delete($this->getKey('opened_at'), $this->cacheConfig);
            $this->forgetCandidate();
        }

        return true;
    }

    /**
     * Failures are reported, never interrupting the caller.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitStateEnum $newState
     * @param float $failureRate
     * @param int $attempts
     * @param int $failures
     * @return void
     */
    protected function dispatchTransitionEvent(
        CircuitStateEnum $newState,
        float $failureRate = 0,
        int $attempts = 0,
        int $failures = 0,
    ): void {
        try {
            EventManager::instance()->dispatch(match ($newState) {
                CircuitStateEnum::Open => new CircuitBreakerOpenedEvent(
                    $this,
                    $failureRate,
                    $attempts,
                    $failures,
                ),
                CircuitStateEnum::HalfOpen => new CircuitBreakerHalfOpenEvent($this),
                CircuitStateEnum::Closed => new CircuitBreakerClosedEvent($this),
            });
        } catch (Throwable $throwable) {
            $this->reportWithoutThrowing($throwable);
        }
    }

    /**
     * Cake `Lock::acquire()` TTL is not a wait and can expire
     * mid-section; use a 30s TTL with a short blocking wait.
     *
     * @return \Cake\Lock\AcquiredLock|null
     */
    protected function acquireTransitionLock(): ?AcquiredLock
    {
        return Lock::acquireBlocking($this->getKey('transition'), 30, 1, 50, $this->lockConfig);
    }

    /**
     * For finishes without outcome evidence (REJECT/acknowledged):
     * frees the slot token-safely; state and counters untouched.
     *
     * @return void
     */
    public function discardProbe(): void
    {
        $this->finishProbe(CircuitStateEnum::Open, false);
    }

    /**
     * Probe-aware: peek ownership, write transition, release, all
     * under the transition lock (release in `finally`). Plain
     * strategies: single call under the lock, bool gates the write.
     * Built-in admission takes the same lock, so no contender slips
     * between peek/release and the write. Without the lock, an owned
     * finish is reported dropped; a throwing `releaseProbe()` is
     * captured/reported and never skips the already-written event.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitStateEnum $targetState
     * @param bool $transition
     * @param float $failureRate
     * @param int $attempts
     * @param int $failures
     * @return bool True when this caller owned the probe finish
     */
    protected function finishProbe(
        CircuitStateEnum $targetState,
        bool $transition,
        float $failureRate = 0,
        int $attempts = 0,
        int $failures = 0,
    ): bool {
        $strategy = $this->recoveryStrategy;

        if ($strategy instanceof ProbeAwareRecoveryStrategyInterface) {
            if (!$transition) {
                try {
                    return $strategy->releaseProbe($this);
                } catch (Throwable $throwable) {
                    $this->reportWithoutThrowing($throwable);

                    return false;
                }
            }

            $lock = $this->acquireTransitionLock();
            if (!$lock instanceof AcquiredLock) {
                try {
                    $owned = $strategy->releaseProbe($this);
                } catch (Throwable $throwable) {
                    $this->reportWithoutThrowing($throwable);

                    return false;
                }
                if ($owned) {
                    $this->reportDroppedProbeFinish($targetState);
                }

                return $owned;
            }

            $changed = false;
            $owned = false;
            $failure = null;
            try {
                try {
                    if ($this->getState() === CircuitStateEnum::HalfOpen && $strategy->ownsProbe($this)) {
                        $owned = true;
                        $changed = $this->writeTransitionLocked($targetState);
                    }
                } catch (Throwable $throwable) {
                    $failure = $throwable;
                }

                try {
                    $strategy->releaseProbe($this);
                } catch (Throwable $throwable) {
                    $this->reportWithoutThrowing($throwable);
                }
            } finally {
                $lock->release();
            }

            if ($changed) {
                $this->dispatchTransitionEvent($targetState, $failureRate, $attempts, $failures);
            }

            if ($failure instanceof Throwable) {
                throw $failure;
            }

            return $owned;
        }

        if (!$transition) {
            return $targetState === CircuitStateEnum::Closed
                ? $strategy->recordSuccess($this)
                : $strategy->recordFailure($this);
        }

        $lock = $this->acquireTransitionLock();
        if (!$lock instanceof AcquiredLock) {
            $owned = $targetState === CircuitStateEnum::Closed
                ? $strategy->recordSuccess($this)
                : $strategy->recordFailure($this);
            if ($owned) {
                $this->reportDroppedProbeFinish($targetState);
            }

            return $owned;
        }

        $changed = false;
        $owned = false;
        try {
            $owned = $targetState === CircuitStateEnum::Closed
                ? $strategy->recordSuccess($this)
                : $strategy->recordFailure($this);

            if ($owned && $this->getState() === CircuitStateEnum::HalfOpen) {
                $changed = $this->writeTransitionLocked($targetState);
            }
        } finally {
            $lock->release();
        }

        if ($changed) {
            $this->dispatchTransitionEvent($targetState, $failureRate, $attempts, $failures);
        }

        return $owned;
    }

    /**
     * Report a probe finish whose transition was dropped because the transition lock was unavailable within the blocking wait.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitStateEnum $targetState
     * @return void
     */
    protected function reportDroppedProbeFinish(CircuitStateEnum $targetState): void
    {
        $this->reportWithoutThrowing(new RuntimeException(sprintf(
            'Circuit breaker `%s` probe finish to `%s` was dropped: '
            . 'the transition lock could not be acquired within the blocking wait.',
            $this->serviceName,
            $targetState->value,
        )));
    }

    /**
     * Whether an open circuit has been open for its timeout.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitStateEnum $state
     * @return bool
     */
    protected function timedOut(CircuitStateEnum $state): bool
    {
        if ($state !== CircuitStateEnum::Open) {
            return false;
        }

        $openedAt = Cache::read($this->getKey('opened_at'), $this->cacheConfig);

        return $openedAt !== null && (Time::now() - (int)$openedAt) >= $this->timeout;
    }

    /**
     * Report without interrupting the transition.
     *
     * @param \Throwable $throwable Reporting error
     * @return void
     */
    protected function reportWithoutThrowing(Throwable $throwable): void
    {
        try {
            EventManager::instance()->dispatch(
                new Event('Crustum/Queue.CircuitBreaker.error', $this, ['exception' => $throwable]),
            );
        } catch (Throwable) {
        }

        try {
            Log::error($throwable->getMessage(), ['exception' => $throwable]);
        } catch (Throwable) {
        }
    }

    /**
     * Forget the probe candidate, if the strategy tracks one.
     *
     * @return void
     */
    protected function forgetCandidate(): void
    {
        if (!$this->recoveryStrategy instanceof JobAwareRecoveryStrategyInterface) {
            return;
        }

        try {
            $this->recoveryStrategy->forgetCandidate($this);
        } catch (Throwable $throwable) {
            $this->reportWithoutThrowing($throwable);
        }
    }

    /**
     * Count one attempt in the current window.
     *
     * @return void
     */
    protected function incrementAttempts(): void
    {
        $this->incrementCounter($this->getKey("attempts:{$this->getCurrentWindow()}"), $this->countersCacheConfig);
    }

    /**
     * Buckets expire with the counters config duration (longer than
     * any window); no pruning pass runs here. Engines without atomic
     * increment (File) throw `LogicException`: fall through to a
     * per-key locked read-add-write, counting unlocked only when the
     * lock wait expires.
     *
     * @param string $key
     * @param string $config
     * @return int Count after the increment
     */
    protected function incrementCounter(string $key, string $config): int
    {
        try {
            Cache::add($key, 0, $config);
            $hits = Cache::increment($key, 1, $config);
            if ($hits !== false) {
                return $hits;
            }
        } catch (LogicException) {
        }

        $lock = Lock::acquireBlocking($key . ':lock', 30, 5, 100, $this->lockConfig);
        if (!$lock instanceof AcquiredLock) {
            $hits = (int)Cache::read($key, $config) + 1;
            Cache::write($key, $hits, $config);

            return $hits;
        }

        try {
            $hits = (int)Cache::read($key, $config) + 1;
            Cache::write($key, $hits, $config);
        } finally {
            $lock->release();
        }

        return $hits;
    }

    /**
     * Get the current tumbling window bucket.
     *
     * @return string
     */
    protected function getCurrentWindow(): string
    {
        return (string)intdiv(Time::now(), $this->windowSeconds);
    }

    /**
     * Numeric strings cast; anything else is a config error, not a
     * silent `(int)` cast to 0.
     *
     * @param mixed $raw
     * @param string $setting
     * @param string $service
     * @return int
     * @throws \InvalidArgumentException When the value is not numeric
     */
    protected static function effectiveInt(mixed $raw, string $setting, string $service): int
    {
        if (!is_numeric($raw)) {
            throw new InvalidArgumentException(sprintf(
                'Circuit breaker `%s` setting `%s` must be numeric, got %s.',
                $service,
                $setting,
                var_export($raw, true),
            ));
        }

        return (int)$raw;
    }

    /**
     * Read the service block from config.
     *
     * @param string $service Service name
     * @return array<string, mixed>
     */
    protected static function serviceConfig(string $service): array
    {
        $services = Configure::read('CrustumQueue.CircuitBreaker.services', []);
        if (!is_array($services)) {
            return [];
        }

        $config = $services[$service] ?? [];

        return is_array($config) ? $config : [];
    }

    /**
     * Resolve the failure classifier from config.
     *
     * @param array<string, mixed> $config Service config
     * @return \Crustum\Queue\CircuitBreaker\Contract\FailureClassifierInterface
     */
    protected static function resolveFailureClassifier(array $config): FailureClassifierInterface
    {
        if (!isset($config['failure_classifier'])) {
            return new DefaultFailureClassifier();
        }

        $classifier = static::instantiateConfigured($config['failure_classifier']);

        if (!$classifier instanceof FailureClassifierInterface) {
            throw new InvalidArgumentException(
                sprintf('Configured failure_classifier must implement %s', FailureClassifierInterface::class),
            );
        }

        return $classifier;
    }

    /**
     * Objects pass through. Strings: container id as-is, or class
     * built via container (deps recursive); without a container,
     * no-arg construction only.
     *
     * @param mixed $configured
     * @return object|null
     * @throws \InvalidArgumentException When a configured class cannot be built
     */
    protected static function instantiateConfigured(mixed $configured): ?object
    {
        if (is_object($configured)) {
            return $configured;
        }

        if (!is_string($configured) || $configured === '') {
            return null;
        }

        $container = ContainerRegistry::getInstance();
        if ($container instanceof ContainerInterface) {
            if ($container->has($configured)) {
                try {
                    $resolved = $container->get($configured);
                } catch (Throwable $throwable) {
                    throw new InvalidArgumentException(
                        sprintf(
                            'Configured class `%s` could not be resolved: %s',
                            $configured,
                            $throwable->getMessage(),
                        ),
                        0,
                        $throwable,
                    );
                }

                return is_object($resolved) ? $resolved : null;
            }

            if (class_exists($configured)) {
                try {
                    $resolved = $container->get($configured);
                    if (is_object($resolved)) {
                        return $resolved;
                    }
                } catch (Throwable) {
                }

                try {
                    return static::buildFromContainer($configured, $container);
                } catch (InvalidArgumentException $invalidArgumentException) {
                    throw $invalidArgumentException;
                } catch (Throwable $throwable) {
                    throw new InvalidArgumentException(
                        sprintf(
                            'Configured class `%s` could not be resolved: %s',
                            $configured,
                            $throwable->getMessage(),
                        ),
                        0,
                        $throwable,
                    );
                }
            }

            return null;
        }

        if (!class_exists($configured)) {
            return null;
        }

        try {
            return new $configured();
        } catch (Throwable $throwable) {
            throw new InvalidArgumentException(
                sprintf('Configured class `%s` could not be resolved: %s', $configured, $throwable->getMessage()),
                0,
                $throwable,
            );
        }
    }

    /**
     * Build an unregistered class through the container, resolving class-typed constructor dependencies recursively.
     *
     * @param class-string $class
     * @param \Cake\Core\ContainerInterface $container
     * @return object
     * @throws \InvalidArgumentException When the class cannot be built
     */
    protected static function buildFromContainer(string $class, ContainerInterface $container): object
    {
        $reflection = new ReflectionClass($class);
        if (!$reflection->isInstantiable()) {
            throw new InvalidArgumentException(sprintf('Configured class `%s` is not instantiable.', $class));
        }

        $constructor = $reflection->getConstructor();
        if (!$constructor instanceof ReflectionMethod) {
            return $reflection->newInstance();
        }

        $args = [];
        foreach ($constructor->getParameters() as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
                $dependency = $type->getName();
                $resolved = null;
                if ($container->has($dependency)) {
                    try {
                        $candidate = $container->get($dependency);
                        $resolved = is_object($candidate) ? $candidate : null;
                    } catch (Throwable) {
                    }
                }
                if ($resolved === null && class_exists($dependency)) {
                    try {
                        $resolved = static::buildFromContainer($dependency, $container);
                    } catch (InvalidArgumentException) {
                    }
                }
                if ($resolved !== null) {
                    $args[] = $resolved;
                    continue;
                }
            }

            if ($parameter->isDefaultValueAvailable()) {
                $args[] = $parameter->getDefaultValue();
            } elseif ($parameter->allowsNull()) {
                $args[] = null;
            } else {
                throw new InvalidArgumentException(sprintf(
                    'Configured class `%s` could not be resolved: unresolvable constructor parameter `$%s`.',
                    $class,
                    $parameter->getName(),
                ));
            }
        }

        return $reflection->newInstanceArgs($args);
    }

    /**
     * Resolve the recovery strategy from config.
     *
     * @param array<string, mixed> $config Service config
     * @return \Crustum\Queue\CircuitBreaker\Contract\RecoveryStrategyInterface
     */
    protected static function resolveRecoveryStrategy(array $config): RecoveryStrategyInterface
    {
        if (!isset($config['recovery_strategy'])) {
            return new SingleProbeStrategy();
        }

        $strategy = static::instantiateConfigured($config['recovery_strategy']);

        if (!$strategy instanceof RecoveryStrategyInterface) {
            throw new InvalidArgumentException(
                sprintf('Configured recovery_strategy must implement %s', RecoveryStrategyInterface::class),
            );
        }

        return $strategy;
    }
}

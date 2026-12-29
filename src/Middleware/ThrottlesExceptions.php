<?php
declare(strict_types=1);

namespace Crustum\Queue\Middleware;

use Cake\Log\Log;
use Cake\Queue\Job\Message;
use Closure;
use Crustum\Queue\Contract\MiddlewareInterface;
use Crustum\Queue\Contract\RetryDelayAwareInterface;
use Crustum\Queue\Job\FailFastMarker;
use Crustum\Queue\Limiter\RateLimiter;
use Crustum\Queue\Limiter\ThrottlesPolicyTrait;
use Interop\Queue\Processor;
use Throwable;

/**
 * Throttles Exceptions Middleware
 *
 * Cross-message failure counting with decay and backoff.
 *
 * Flow: over budget defers; success clears the counter; an exception
 * optionally reports, delete-fasts (`REJECT`, no failed row), fail-fasts
 * (through `FailFastMarker`, as in `FailOnException`), otherwise hits
 * the counter and defers with backoff. Deferral throws in sync mode
 * (see `ReleasesJobsTrait`). An exception-requested delay
 * (`RetryDelayAwareInterface`, in seconds) wins over the backoff
 * minutes. Predicate, report-log, mark, backoff, and success-clear
 * failures cannot mask the job outcome: predicate/mark/backoff
 * failures keep the original exception propagating, and a failing
 * clear keeps the successful result.
 *
 * Key deviation: `useJobKey()` keys by `QueueManager::getUniqueId()` (Cake
 * messages carry no UUID).
 */
class ThrottlesExceptions implements MiddlewareInterface
{
    use ReleasesJobsTrait;
    use ThrottlesPolicyTrait;

    /**
     * @var \Closure(\Throwable): int|int  Backoff in minutes
     */
    protected int|Closure $backoff = 0;

    /**
     * @var string|null Explicit throttle key
     */
    protected ?string $key = null;

    /**
     * @var bool Key by job message identity instead of job class
     */
    protected bool $keyByJob = false;

    /**
     * @var string Throttle key prefix
     */
    protected string $prefix = 'crustum-throttles-exceptions:';

    /**
     * @var \Crustum\Queue\Limiter\RateLimiter|null Injected limiter (tests, DI)
     */
    protected ?RateLimiter $limiter = null;

    /**
     * @param int $maxAttempts Failures before throttling applies
     * @param int $decaySeconds Failure window length
     * @param string $cacheConfig Cake cache config backing the counter
     */
    public function __construct(
        protected int $maxAttempts = 10,
        protected int $decaySeconds = 600,
        protected string $cacheConfig = 'default',
    ) {
    }

    /**
     * Inject the limiter (tests, DI).
     *
     * @param \Crustum\Queue\Limiter\RateLimiter $limiter Limiter
     * @return $this
     */
    public function setLimiter(RateLimiter $limiter): static
    {
        $this->limiter = $limiter;

        return $this;
    }

    /**
     * Set the backoff before retry, in minutes.
     *
     * @param \Closure(\Throwable): int|int $backoff Minutes or per-exception resolver
     * @return $this
     */
    public function setBackoff(int|Closure $backoff): static
    {
        $this->backoff = $backoff;

        return $this;
    }

    /**
     * @param object $job Job instance
     * @param \Cake\Queue\Job\Message $message Job message
     * @param callable(object, \Cake\Queue\Job\Message): mixed $next Next middleware / core invocation
     * @return mixed
     * @throws \Throwable Unmatched exceptions propagate
     */
    public function handle(object $job, Message $message, callable $next): mixed
    {
        $limiter = $this->limiter();
        $throttleKey = $this->getKey($job, $message);

        if ($limiter->isLimited($throttleKey, $this->maxAttempts)) {
            return $this->release($job, $message, $limiter->getAvailableIn($throttleKey) + 3);
        }

        try {
            $result = $next($job, $message);
        } catch (Throwable $throwable) {
            try {
                if (!$this->passesWhen($throwable, $limiter)) {
                    throw $throwable;
                }

                if ($this->shouldReport($throwable, $limiter)) {
                    $this->logThrowableSafely($throwable);
                }

                if ($this->shouldDelete($throwable)) {
                    return Processor::REJECT;
                }

                if ($this->shouldFail($throwable)) {
                    FailFastMarker::mark($message);

                    throw $throwable;
                }
            } catch (Throwable $predicateThrowable) {
                if ($predicateThrowable === $throwable) {
                    throw $throwable;
                }
                $this->logThrowableSafely($predicateThrowable);

                throw $throwable;
            }

            $limiter->hit($throttleKey, $this->decaySeconds);

            try {
                $delay = $this->getRetryDelay($throwable);
            } catch (Throwable) {
                throw $throwable;
            }

            return $this->release($job, $message, $delay);
        }

        try {
            $limiter->clear($throttleKey);
        } catch (Throwable $clearThrowable) {
            $this->logThrowableSafely($clearThrowable);
        }

        return $result;
    }

    /**
     * @return \Crustum\Queue\Limiter\RateLimiter
     */
    protected function limiter(): RateLimiter
    {
        return $this->limiter ??= new RateLimiter($this->cacheConfig);
    }

    /**
     * Get the retry delay in seconds for the exception.
     *
     * An exception-requested delay wins over the configured
     * backoff minutes.
     *
     * @param \Throwable $throwable Caught exception
     * @return int
     */
    protected function getRetryDelay(Throwable $throwable): int
    {
        if ($throwable instanceof RetryDelayAwareInterface) {
            $retryDelay = $throwable->retryDelay();
            if ($retryDelay !== null) {
                return max(0, $retryDelay);
            }
        }

        $backoff = $this->backoff instanceof Closure
            ? ($this->backoff)($throwable)
            : $this->backoff;

        return $backoff * 60;
    }

    /**
     * Log a throwable without ever letting the log engine escape.
     *
     * @param \Throwable $throwable Throwable to log
     * @return void
     */
    protected function logThrowableSafely(Throwable $throwable): void
    {
        try {
            Log::error($throwable->getMessage(), ['exception' => $throwable]);
        } catch (Throwable) {
        }
    }

    /**
     * Get the throttle key for the job.
     *
     * @param object $job Job instance
     * @param \Cake\Queue\Job\Message $message Job message
     * @return string
     */
    protected function getKey(object $job, Message $message): string
    {
        return $this->buildThrottleKey($job::class, $message);
    }
}

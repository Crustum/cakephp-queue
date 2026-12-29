<?php
declare(strict_types=1);

namespace Crustum\Queue\Limiter;

use Cake\Queue\Job\Message;
use Cake\Queue\QueueManager;
use Closure;
use Throwable;

/**
 * Throttles Policy Trait
 *
 * Shared exception policy for throttling middleware: when and report
 * gates, delete-fast and fail-fast predicates, and throttle key
 * derivation. Used by `ThrottlesExceptions` and
 * `ThrottlesExceptionsMiddleware` so policy semantics cannot drift.
 */
trait ThrottlesPolicyTrait
{
    /**
     * @var list<\Closure(\Throwable): bool> Delete-fast predicates
     */
    protected array $deleteWhenCallbacks = [];

    /**
     * @var list<\Closure(\Throwable): bool> Fail-fast predicates
     */
    protected array $failWhenCallbacks = [];

    /**
     * @var \Closure(\Throwable, \Crustum\Queue\Limiter\RateLimiter): bool|null Throttle gate
     */
    protected ?Closure $whenCallback = null;

    /**
     * @var \Closure(\Throwable, \Crustum\Queue\Limiter\RateLimiter): bool|null Report gate
     */
    protected ?Closure $reportCallback = null;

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
     * Only throttle when the predicate matches the exception.
     *
     * @param \Closure(\Throwable, \Crustum\Queue\Limiter\RateLimiter): bool $callback Gate
     * @return static
     */
    public function setWhen(Closure $callback): static
    {
        $this->whenCallback = $callback;

        return $this;
    }

    /**
     * Delete-fast (drop, no failed row) on matching exceptions.
     *
     * @param \Closure(\Throwable): bool|string $callback Predicate or exception class
     * @return static
     */
    public function addDeleteWhen(Closure|string $callback): static
    {
        $this->deleteWhenCallbacks[] = is_string($callback)
            ? static fn(Throwable $throwable): bool => $throwable instanceof $callback
            : $callback;

        return $this;
    }

    /**
     * Fail-fast (same mark as `FailOnException`) on matching exceptions.
     *
     * @param \Closure(\Throwable): bool|string $callback Predicate or exception class
     * @return static
     */
    public function addFailWhen(Closure|string $callback): static
    {
        $this->failWhenCallbacks[] = is_string($callback)
            ? static fn(Throwable $throwable): bool => $throwable instanceof $callback
            : $callback;

        return $this;
    }

    /**
     * Log matching exceptions before throttling.
     *
     * @param \Closure(\Throwable, \Crustum\Queue\Limiter\RateLimiter): bool|null $callback Gate, logs everything when null
     * @return static
     */
    public function setReport(?Closure $callback = null): static
    {
        $this->reportCallback = $callback ?? static fn(): bool => true;

        return $this;
    }

    /**
     * Key the throttle by an explicit value.
     *
     * @param string $key Throttle key
     * @return static
     */
    public function setKey(string $key): static
    {
        $this->key = $key;

        return $this;
    }

    /**
     * Key the throttle by job message identity instead of job class.
     *
     * @return static
     */
    public function useJobKey(): static
    {
        $this->keyByJob = true;

        return $this;
    }

    /**
     * Set the throttle key prefix.
     *
     * @param string $prefix Prefix
     * @return static
     */
    public function setPrefix(string $prefix): static
    {
        $this->prefix = $prefix;

        return $this;
    }

    /**
     * Check whether the when gate allows throttling this exception.
     *
     * @param \Throwable $throwable Caught error
     * @param \Crustum\Queue\Limiter\RateLimiter $limiter Limiter
     * @return bool
     */
    protected function passesWhen(Throwable $throwable, RateLimiter $limiter): bool
    {
        return $this->whenCallback === null || (bool)($this->whenCallback)($throwable, $limiter);
    }

    /**
     * Check whether the report gate matches this exception.
     *
     * @param \Throwable $throwable Caught error
     * @param \Crustum\Queue\Limiter\RateLimiter $limiter Limiter
     * @return bool
     */
    protected function shouldReport(Throwable $throwable, RateLimiter $limiter): bool
    {
        return $this->reportCallback !== null && (bool)($this->reportCallback)($throwable, $limiter);
    }

    /**
     * Check whether the exception matches delete-fast.
     *
     * @param \Throwable $throwable Caught error
     * @return bool
     */
    protected function shouldDelete(Throwable $throwable): bool
    {
        return array_any(
            $this->deleteWhenCallbacks,
            static fn(Closure $callback): bool => (bool)$callback($throwable),
        );
    }

    /**
     * Check whether the exception matches fail-fast.
     *
     * @param \Throwable $throwable Caught error
     * @return bool
     */
    protected function shouldFail(Throwable $throwable): bool
    {
        return array_any(
            $this->failWhenCallbacks,
            static fn(Closure $callback): bool => (bool)$callback($throwable),
        );
    }

    /**
     * Build the throttle key for a job class and message.
     *
     * @param class-string $class Job class
     * @param \Cake\Queue\Job\Message $message Job message
     * @return string
     */
    protected function buildThrottleKey(string $class, Message $message): string
    {
        if ($this->key !== null) {
            return $this->prefix . $this->key;
        }

        if ($this->keyByJob) {
            [$targetClass, $method] = $message->getTarget();

            return $this->prefix . QueueManager::getUniqueId(
                $targetClass,
                $method,
                (array)$message->getArgument(),
                $message->getDtoClass(),
            );
        }

        return $this->prefix . md5($class);
    }
}

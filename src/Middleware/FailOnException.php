<?php
declare(strict_types=1);

namespace Crustum\Queue\Middleware;

use Cake\Log\Log;
use Cake\Queue\Job\Message;
use Closure;
use Crustum\Queue\Contract\MiddlewareInterface;
use Crustum\Queue\Job\FailFastMarker;
use InvalidArgumentException;
use Throwable;

/**
 * Fail On Exception Middleware
 *
 * Failure policy: exceptions matching the callback fail immediately
 * instead of burning the remaining retry budget.
 *
 * Fail-fast uses `FailFastMarker`: the message `attempts` are jumped
 * to the job `static::$maxAttempts`, so `LimitAttemptsExtension` converts
 * the requeue into a reject and emits the regular `failed` event, and
 * the row lands in the same `failed_jobs` table. Without a declared
 * `$maxAttempts` the exception rethrows untouched and retries to the
 * worker-level budget.
 *
 * In sync mode the bump is inert in-process, so the caller sees the
 * original exception via `SyncJobRunner`.
 *
 * Callback and mark failures are contained (logged); the original
 * exception still propagates instead of the containment throwable.
 *
 * Exception lists must be non-empty `Throwable` class-strings.
 */
class FailOnException implements MiddlewareInterface
{
    /**
     * @var \Closure(\Throwable, object): bool Truth test for fail-fast
     */
    protected Closure $callback;

    /**
     * @param \Closure(\Throwable, object): bool|list<class-string<\Throwable>> $callback Truth test or exception list
     * @throws \InvalidArgumentException When the exception list is empty or holds a non-Throwable entry
     */
    public function __construct(Closure|array $callback)
    {
        if (is_array($callback)) {
            $this->assertValidExceptionList($callback);
            $exceptions = $callback;
            $callback = static fn(Throwable $throwable): bool => array_any(
                $exceptions,
                static fn(string $exception): bool => $throwable instanceof $exception,
            );
        }

        $this->callback = $callback;
    }

    /**
     * Validate an exception-list callback at wiring time.
     *
     * @param array<mixed> $exceptions Candidate exception list
     * @return void
     * @throws \InvalidArgumentException When the list is empty or holds a non-Throwable entry
     */
    protected function assertValidExceptionList(array $exceptions): void
    {
        if ($exceptions === []) {
            throw new InvalidArgumentException(
                'FailOnException exception list must not be empty.',
            );
        }

        foreach ($exceptions as $exception) {
            if (
                !is_string($exception)
                || ($exception !== Throwable::class && !is_subclass_of($exception, Throwable::class))
            ) {
                throw new InvalidArgumentException(sprintf(
                    'FailOnException exception list entries must be Throwable class-strings; got `%s`.',
                    get_debug_type($exception),
                ));
            }
        }
    }

    /**
     * @param object $job Job instance
     * @param \Cake\Queue\Job\Message $message Job message
     * @param callable(object, \Cake\Queue\Job\Message): mixed $next Next middleware / core invocation
     * @return mixed
     * @throws \Throwable Unmatched exceptions and matched ones (after the fail-fast mark) propagate
     */
    public function handle(object $job, Message $message, callable $next): mixed
    {
        try {
            return $next($job, $message);
        } catch (Throwable $throwable) {
            $matched = false;
            try {
                $matched = (bool)($this->callback)($throwable, $job);
            } catch (Throwable $callbackThrowable) {
                $this->logThrowableSafely($callbackThrowable);
            }

            if ($matched) {
                try {
                    FailFastMarker::mark($message);
                } catch (Throwable $markThrowable) {
                    $this->logThrowableSafely($markThrowable);
                }
            }

            throw $throwable;
        }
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
}

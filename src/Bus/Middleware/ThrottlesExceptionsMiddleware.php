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
use Crustum\Queue\Contract\RetryDelayAwareInterface;
use Crustum\Queue\Job\JobReleaser;
use Crustum\Queue\Limiter\RateLimiter;
use Crustum\Queue\Limiter\ThrottlesPolicyTrait;
use Enqueue\Consumption\Result;
use Interop\Queue\Processor as InteropProcessor;
use Throwable;

/**
 * Throttles Exceptions Middleware
 *
 * Failure-count throttle as consume bus middleware. Over budget
 * defers, success clears, failures report, delete-fast, fail-fast,
 * or hit and release with backoff. Pre-terminal deferral throws in
 * sync mode through `JobReleaser`; post-terminal park failures are
 * contained (original throwable kept).
 *
 * `ACK`/`ALREADY_ACKNOWLEDGED` clear; `REJECT` neither clears nor
 * hits (legacy clears on reject); `REQUEUE` without a recorded
 * exception passes through. Backoff is in seconds; a
 * `RetryDelayAwareInterface` delay wins. Post-terminal
 * hit/backoff/predicate/park/clear/mark/log failures are contained;
 * pre-terminal limiter/release failures propagate (BusProcessor
 * requeues, throwable recorded). Class-derived keys use the target
 * class-string, not the resolved instance (diverges from legacy).
 */
class ThrottlesExceptionsMiddleware implements BusMiddlewareInterface
{
    use EnvelopeOutcomeTrait;

    use ThrottlesPolicyTrait;

    /**
     * @var \Closure(\Throwable, \Cake\Queue\Bus\Envelope): int|int Backoff in seconds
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
     * @param \Crustum\Queue\Job\JobReleaser|null $releaser Job releaser, created lazily when omitted
     */
    public function __construct(
        protected int $maxAttempts = 10,
        protected int $decaySeconds = 600,
        protected string $cacheConfig = 'default',
        protected ?JobReleaser $releaser = null,
    ) {
    }

    /**
     * Inject the limiter (tests, DI).
     *
     * @param \Crustum\Queue\Limiter\RateLimiter $limiter Limiter
     * @return static
     */
    public function setLimiter(RateLimiter $limiter): static
    {
        $this->limiter = $limiter;

        return $this;
    }

    /**
     * Set the backoff before retry, in seconds.
     *
     * Bus semantics differ from the `ThrottlesExceptions` middleware,
     * whose backoff is expressed in minutes: here an int
     * backoff is a delay in seconds, and a closure backoff resolves
     * the delay in seconds per exception and envelope.
     *
     * @param \Closure(\Throwable, \Cake\Queue\Bus\Envelope): int|int $callback Seconds or per-exception resolver
     * @return static
     */
    public function setBackoff(int|Closure $callback): static
    {
        $this->backoff = $callback;

        return $this;
    }

    /**
     * Handle the envelope.
     *
     * @param \Cake\Queue\Bus\Envelope $envelope Envelope to handle
     * @param \Cake\Queue\Bus\BusStackInterface $stack Stack to resolve the next middleware
     * @return \Cake\Queue\Bus\Envelope
     * @throws \Throwable Unmatched thrown exceptions propagate
     */
    public function handle(Envelope $envelope, BusStackInterface $stack): Envelope
    {
        $message = $this->messageFromEnvelope($envelope);
        if (!$message instanceof Message) {
            return $stack->next()->handle($envelope, $stack);
        }

        $limiter = $this->limiter();

        if ($this->validTarget($message) === null) {
            return $stack->next()->handle($envelope, $stack);
        }
        $key = $this->getKey($message);

        if ($limiter->isLimited($key, $this->maxAttempts)) {
            $delay = $limiter->getAvailableIn($key) + 3;
            $this->releaser()->release($envelope, $delay);

            return $envelope->withStamp(new HandledStamp(InteropProcessor::ACK));
        }

        try {
            $finished = $stack->next()->handle($envelope, $stack);
        } catch (Throwable $throwable) {
            try {
                $predicates = $this->evaluatePredicates($throwable, $limiter);
            } catch (Throwable $predicateThrowable) {
                $this->logErrorThrowable($predicateThrowable);
                $this->recordJobExceptionSafely($message, $throwable);

                return $envelope->withStamp(
                    new HandledStamp(Result::requeue('Exception occurred while processing message')),
                );
            }

            if (!$predicates['passesWhen']) {
                throw $throwable;
            }

            if ($predicates['shouldReport']) {
                $this->logErrorThrowable($throwable);
            }

            if ($predicates['shouldDelete']) {
                return $envelope->withStamp(new HandledStamp(InteropProcessor::REJECT));
            }

            if ($predicates['shouldFail']) {
                $this->markFailFast($message);
                $this->recordJobExceptionSafely($message, $throwable);

                return $envelope->withStamp(
                    new HandledStamp(Result::requeue('Exception occurred while processing message')),
                );
            }

            try {
                $limiter->hit($key, $this->decaySeconds);
                $delay = $this->resolveDelay($throwable, $envelope);
                $this->releaser()->release($envelope, $delay);
            } catch (Throwable $parkThrowable) {
                $this->logErrorThrowable($parkThrowable);
                $this->recordJobExceptionSafely($message, $throwable);

                return $envelope->withStamp(
                    new HandledStamp(Result::requeue('Exception occurred while processing message')),
                );
            }

            return $envelope->withStamp(new HandledStamp(InteropProcessor::ACK));
        }

        $status = $this->normalizeStatus($finished);

        if ($this->isSuccessStatus($status)) {
            try {
                $limiter->clear($key);
            } catch (Throwable $clearThrowable) {
                $this->logErrorThrowable($clearThrowable);
            }

            return $finished;
        }

        if ($status === InteropProcessor::REJECT) {
            return $finished;
        }

        if ($this->isFailureStatus($status)) {
            $throwable = $this->jobException($message);
            if (!$throwable instanceof Throwable) {
                return $finished;
            }

            try {
                $predicates = $this->evaluatePredicates($throwable, $limiter);
            } catch (Throwable $predicateThrowable) {
                $this->logErrorThrowable($predicateThrowable);
                $this->recordJobExceptionSafely($message, $throwable);

                return $finished->withStamp(
                    new HandledStamp(Result::requeue('Exception occurred while processing message')),
                );
            }

            if (!$predicates['passesWhen']) {
                return $finished;
            }

            if ($predicates['shouldReport']) {
                $this->logErrorThrowable($throwable);
            }

            if ($predicates['shouldDelete']) {
                return $finished->withStamp(new HandledStamp(InteropProcessor::REJECT));
            }

            if ($predicates['shouldFail']) {
                $this->markFailFast($message);

                return $finished;
            }

            try {
                $limiter->hit($key, $this->decaySeconds);
                $delay = $this->resolveDelay($throwable, $finished);
                $this->releaser()->release($finished, $delay);
            } catch (Throwable $parkThrowable) {
                $this->logErrorThrowable($parkThrowable);
                $this->recordJobExceptionSafely($message, $throwable);

                return $finished->withStamp(
                    new HandledStamp(Result::requeue('Exception occurred while processing message')),
                );
            }

            return $finished->withStamp(new HandledStamp(InteropProcessor::ACK));
        }

        return $finished;
    }

    /**
     * @return \Crustum\Queue\Limiter\RateLimiter
     */
    protected function limiter(): RateLimiter
    {
        return $this->limiter ??= new RateLimiter($this->cacheConfig);
    }

    /**
     * @return \Crustum\Queue\Job\JobReleaser
     */
    protected function releaser(): JobReleaser
    {
        return $this->releaser ??= new JobReleaser();
    }

    /**
     * @param \Cake\Queue\Bus\Envelope $envelope Envelope to read
     * @return \Cake\Queue\Job\Message|null
     */
    protected function messageFromEnvelope(Envelope $envelope): ?Message
    {
        return $envelope->getLastStamp(JobMessageStamp::class)?->getMessage();
    }

    /**
     * Get the throttle key for the job message.
     *
     * @param \Cake\Queue\Job\Message $message Job message
     * @return string
     */
    protected function getKey(Message $message): string
    {
        [$class] = $message->getTarget();

        return $this->buildThrottleKey($class, $message);
    }

    /**
     * @param string|null $status Normalized status
     * @return bool
     */
    protected function isSuccessStatus(?string $status): bool
    {
        return $status === InteropProcessor::ACK || $status === Result::ALREADY_ACKNOWLEDGED;
    }

    /**
     * @param string|null $status Normalized status
     * @return bool
     */
    protected function isFailureStatus(?string $status): bool
    {
        return $status === InteropProcessor::REQUEUE;
    }

    /**
     * Mark the message to fail on this attempt, contained.
     *
     * Skipped for invalid targets; throwing marks are logged/ignored.
     *
     * @param \Cake\Queue\Job\Message $message Job message
     * @return void
     */
    protected function markFailFast(Message $message): void
    {
        $this->markFailFastSafely($message);
    }

    /**
     * Evaluate the policy predicates for an exception in order.
     *
     * Later predicates run only when the when gate passes (fail-fast
     * only when delete-fast did not match); throws propagate to containment.
     *
     * @param \Throwable $throwable Caught exception
     * @param \Crustum\Queue\Limiter\RateLimiter $limiter Limiter
     * @return array{passesWhen: bool, shouldReport: bool, shouldDelete: bool, shouldFail: bool}
     */
    protected function evaluatePredicates(Throwable $throwable, RateLimiter $limiter): array
    {
        if (!$this->passesWhen($throwable, $limiter)) {
            return [
                'passesWhen' => false,
                'shouldReport' => false,
                'shouldDelete' => false,
                'shouldFail' => false,
            ];
        }

        $shouldReport = $this->shouldReport($throwable, $limiter);
        $shouldDelete = $this->shouldDelete($throwable);

        return [
            'passesWhen' => true,
            'shouldReport' => $shouldReport,
            'shouldDelete' => $shouldDelete,
            'shouldFail' => !$shouldDelete && $this->shouldFail($throwable),
        ];
    }

    /**
     * Resolve the release delay for an exception.
     *
     * An exception-requested delay wins over the configured backoff;
     * a closure backoff resolves per exception and envelope.
     *
     * @param \Throwable $throwable Caught exception
     * @param \Cake\Queue\Bus\Envelope $envelope Envelope being handled
     * @return int
     */
    protected function resolveDelay(Throwable $throwable, Envelope $envelope): int
    {
        if ($throwable instanceof RetryDelayAwareInterface) {
            $retryDelay = $throwable->retryDelay();
            if ($retryDelay !== null) {
                return max(0, $retryDelay);
            }
        }

        if ($this->backoff instanceof Closure) {
            return max(0, (int)($this->backoff)($throwable, $envelope));
        }

        return max(0, $this->backoff);
    }
}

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
use Enqueue\Consumption\Result;
use Interop\Queue\Processor as InteropProcessor;
use InvalidArgumentException;
use Throwable;

/**
 * Fail On Exception Middleware
 *
 * Outcome policy: matching failures jump the transport attempts to
 * the job max through the shared `FailFastMarker`, so attempt
 * limiting converts them to the regular failed path.
 * Unmatched exceptions and outcomes pass through unchanged.
 *
 * Matched terminal throws convert to requeue (original recorded),
 * never a bare rethrow. Callback/mark failures are contained
 * (logged; handled passes unchanged, thrown is a plain requeue).
 * Lists must be non-empty `Throwable` class-strings.
 */
class FailOnExceptionMiddleware implements BusMiddlewareInterface
{
    use EnvelopeOutcomeTrait;

    /**
     * @var \Closure(\Throwable, \Cake\Queue\Bus\Envelope, \Cake\Queue\Job\Message): bool Truth test for fail-fast
     */
    protected Closure $callback;

    /**
     * @param \Closure(\Throwable, \Cake\Queue\Bus\Envelope, \Cake\Queue\Job\Message): bool|list<class-string<\Throwable>> $callback Truth test or exception list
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
                'FailOnExceptionMiddleware exception list must not be empty.',
            );
        }

        foreach ($exceptions as $exception) {
            if (
                !is_string($exception)
                || ($exception !== Throwable::class && !is_subclass_of($exception, Throwable::class))
            ) {
                throw new InvalidArgumentException(sprintf(
                    'FailOnExceptionMiddleware exception list entries must be Throwable class-strings; got `%s`.',
                    get_debug_type($exception),
                ));
            }
        }
    }

    /**
     * @param \Cake\Queue\Bus\Envelope $envelope Envelope to handle
     * @param \Cake\Queue\Bus\BusStackInterface $stack Stack to resolve the next middleware
     * @return \Cake\Queue\Bus\Envelope
     * @throws \Throwable Unmatched thrown exceptions propagate
     */
    public function handle(Envelope $envelope, BusStackInterface $stack): Envelope
    {
        $message = $envelope->getLastStamp(JobMessageStamp::class)?->getMessage();
        if (!$message instanceof Message) {
            return $stack->next()->handle($envelope, $stack);
        }

        try {
            $finished = $stack->next()->handle($envelope, $stack);
        } catch (Throwable $throwable) {
            try {
                $matched = (bool)($this->callback)($throwable, $envelope, $message);
            } catch (Throwable $callbackThrowable) {
                $this->logErrorThrowable($callbackThrowable);
                $this->recordJobExceptionSafely($message, $throwable);

                return $envelope->withStamp(
                    new HandledStamp(Result::requeue('Exception occurred while processing message')),
                );
            }

            if (!$matched) {
                throw $throwable;
            }

            $this->markFailFastSafely($message);
            $this->recordJobExceptionSafely($message, $throwable);

            return $envelope->withStamp(
                new HandledStamp(Result::requeue('Exception occurred while processing message')),
            );
        }

        if ($this->normalizeStatus($finished) !== InteropProcessor::REQUEUE) {
            return $finished;
        }

        $throwable = $this->jobException($message);
        if ($throwable instanceof Throwable) {
            try {
                $matched = (bool)($this->callback)($throwable, $finished, $message);
            } catch (Throwable $callbackThrowable) {
                $this->logErrorThrowable($callbackThrowable);

                return $finished;
            }

            if ($matched) {
                $this->markFailFastSafely($message);
            }
        }

        return $finished;
    }
}

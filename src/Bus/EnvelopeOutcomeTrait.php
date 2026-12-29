<?php
declare(strict_types=1);

namespace Crustum\Queue\Bus;

use Cake\Log\Log;
use Cake\Queue\Bus\Envelope;
use Cake\Queue\Bus\Stamp\HandledStamp;
use Cake\Queue\Job\Message;
use Crustum\Queue\Job\FailFastMarker;
use Enqueue\Consumption\Result;
use ReflectionClass;
use Throwable;

/**
 * Envelope Outcome Trait
 *
 * Shared outcome reading for consume bus outcome middleware: last
 * handled status normalized from string or `Result` form, plus the
 * job exception recorded on the transport message.
 */
trait EnvelopeOutcomeTrait
{
    /**
     * @param \Cake\Queue\Bus\Envelope $finished Finished envelope
     * @return string|null Normalized handled status
     */
    protected function normalizeStatus(Envelope $finished): ?string
    {
        $result = $finished->getLastStamp(HandledStamp::class)?->getResult();
        if ($result instanceof Result) {
            return $result->getStatus();
        }

        return is_string($result) ? $result : null;
    }

    /**
     * Log a throwable without ever letting the log engine escape.
     *
     * @param \Throwable $throwable Throwable to log
     * @return void
     */
    protected function logErrorThrowable(Throwable $throwable): void
    {
        try {
            Log::error($throwable->getMessage(), ['exception' => $throwable]);
        } catch (Throwable) {
        }
    }

    /**
     * Mark a message fail-fast when its target is safely markable.
     *
     * Skipped for invalid targets; failures logged and ignored.
     *
     * @param \Cake\Queue\Job\Message $message Job message
     * @return void
     */
    protected function markFailFastSafely(Message $message): void
    {
        if ($this->validTarget($message) === null) {
            return;
        }

        try {
            FailFastMarker::mark($message);
        } catch (Throwable $markThrowable) {
            $this->logErrorThrowable($markThrowable);
        }
    }

    /**
     * Record the job exception on the transport message, contained.
     *
     * A failing record is logged and ignored, so containment
     * outcomes keep returning their requeue result instead of the
     * record throwable escaping the bus.
     *
     * @param \Cake\Queue\Job\Message $message Job message
     * @param \Throwable $throwable Job exception to record
     * @return void
     */
    protected function recordJobExceptionSafely(Message $message, Throwable $throwable): void
    {
        try {
            $message->getOriginalMessage()->setProperty('jobException', $throwable);
        } catch (Throwable $recordThrowable) {
            $this->logErrorThrowable($recordThrowable);
        }
    }

    /**
     * Valid executable `[class, method]` target pair, or null for poison.
     *
     * Cake `Message::getTarget()` validates only the pair count, not
     * element types: a body like `class:[123,456]` passes the shape
     * check and later blows up typed key derivation with a
     * `TypeError`. Poison must reach the terminal (which rejects it)
     * instead of throwing pre-terminal into a requeue loop.
     *
     * Validity: string pair under keys `0`/`1`, existing non-abstract
     * class (not interface/trait/enum), public non-abstract method or
     * a public `__call` handling it (a declared non-public method
     * counts when a public `__call` handles it, matching the
     * terminal's callable resolution); constructor arguments not
     * required (container jobs may have them). Autoloading failures
     * count as invalid instead of escaping pre-terminal.
     *
     * @param \Cake\Queue\Job\Message $message Job message
     * @return array{class-string, string}|null
     */
    protected function validTarget(Message $message): ?array
    {
        try {
            $target = $message->getTarget();
        } catch (Throwable) {
            return null;
        }

        $keys = array_keys($target);
        sort($keys);
        if ($keys !== [0, 1]) {
            return null;
        }

        return $this->stringTargetPair($target[0], $target[1]);
    }

    /**
     * @param mixed $class Target class candidate
     * @param mixed $method Target method candidate
     * @return array{class-string, string}|null
     */
    protected function stringTargetPair(mixed $class, mixed $method): ?array
    {
        if (
            !is_string($class) || !is_string($method)
            || $class === '' || $method === ''
        ) {
            return null;
        }

        try {
            if (
                !class_exists($class)
                || interface_exists($class) || trait_exists($class) || enum_exists($class)
            ) {
                return null;
            }

            $classReflection = new ReflectionClass($class);
            if (
                $classReflection->isAbstract() || $classReflection->isInterface()
                || $classReflection->isTrait() || $classReflection->isEnum()
            ) {
                return null;
            }
            if ($classReflection->hasMethod($method)) {
                $methodReflection = $classReflection->getMethod($method);
                if (
                    $methodReflection->isPublic() && !$methodReflection->isAbstract()
                ) {
                    return [$class, $method];
                }
            }
            if (
                $classReflection->hasMethod('__call')
                && $classReflection->getMethod('__call')->isPublic()
                && !$classReflection->getMethod('__call')->isAbstract()
                && !$classReflection->getMethod('__call')->isStatic()
            ) {
                return [$class, $method];
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    /**
     * @param \Cake\Queue\Job\Message $message Job message
     * @return \Throwable|null Recorded job exception, if any
     */
    protected function jobException(Message $message): ?Throwable
    {
        try {
            $exception = $message->getOriginalMessage()->getProperty('jobException');
        } catch (Throwable) {
            return null;
        }

        return $exception instanceof Throwable ? $exception : null;
    }
}

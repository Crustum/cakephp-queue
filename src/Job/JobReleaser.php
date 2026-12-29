<?php
declare(strict_types=1);

namespace Crustum\Queue\Job;

use Cake\Cache\Cache;
use Cake\Log\Log;
use Cake\Queue\Bus\BusFactory;
use Cake\Queue\Bus\Dispatch;
use Cake\Queue\Bus\Envelope;
use Cake\Queue\Bus\NonSendableStampInterface;
use Cake\Queue\Bus\Stamp\JobMessageStamp;
use Cake\Queue\Job\Message;
use Cake\Queue\QueueManager;
use RuntimeException;
use Throwable;

/**
 * Job Releaser
 *
 * Single delayed re-push core shared by consume bus middleware, the
 * circuit breaker, and `ReleasesJobsTrait`. Callers own
 * acknowledgement of the current copy. The `cqReleased` transport
 * property marks the consumed message for the unique restore
 * extension; the legacy `breakerParked` name is still accepted there.
 */
class JobReleaser
{
    /**
     * Release the envelope job back into the queue with a delay.
     *
     * @param \Cake\Queue\Bus\Envelope $envelope Envelope to release
     * @param int $delay Seconds before the copy becomes available
     * @return void
     * @throws \RuntimeException Without a job message, in sync mode, for a malformed target/push failure, or when skipped
     */
    public function release(Envelope $envelope, int $delay): void
    {
        $message = $envelope->getLastStamp(JobMessageStamp::class)?->getMessage();
        if (!$message instanceof Message) {
            throw new RuntimeException(
                'JobReleaser cannot release an envelope without a JobMessageStamp.',
            );
        }

        if (!$this->releaseMessage($message, $delay, $envelope)) {
            $exception = new RuntimeException(
                'Released copy was skipped as a duplicate unique job.',
            );
            $this->logErrorSafely($exception);

            throw $exception;
        }
    }

    /**
     * Release a job message back into the queue with a delay.
     *
     * Shared core for bus envelopes and processor messages.
     * Metadata overrides merge over the consumed metadata.
     *
     * @param \Cake\Queue\Job\Message $message Job message to release
     * @param int $delay Seconds before the copy becomes available
     * @param \Cake\Queue\Bus\Envelope|null $envelope Consume envelope when available
     * @param array<string, mixed> $metadataOverrides Metadata merged over consumed metadata
     * @param int|null $expiresOverride Remaining expires in seconds, overrides transport expire
     * @return bool True when the delayed copy was accepted, false when push skipped it as a duplicate
     * @throws \RuntimeException In sync mode, with a malformed target, or when the push fails
     */
    public function releaseMessage(
        Message $message,
        int $delay,
        ?Envelope $envelope = null,
        array $metadataOverrides = [],
        ?int $expiresOverride = null,
    ): bool {
        $this->assertNotSync($message);

        [$class, $method] = $this->validatedTargetPair($message->getTarget());
        $data = (array)($message->getArgument() ?? []);
        $dtoClass = $message->getDtoClass();
        $metadata = $message->getMetadata();
        $wireStamps = $metadata['stamps'] ?? null;
        unset($metadata['stamps']);
        $metadata = array_merge($metadata, $metadataOverrides);

        $dispatch = $envelope?->getMessage();
        if ($dispatch instanceof Dispatch) {
            $configName = $dispatch->getConfigName();
            $queue = $dispatch->getQueue();
            $priority = $dispatch->getPriority();
        } else {
            $requeue = $message->getParsedBody()['requeueOptions'] ?? [];
            $configName = is_string($requeue['config'] ?? null) ? $requeue['config'] : 'default';
            $queue = is_string($requeue['queue'] ?? null) ? $requeue['queue'] : 'default';
            $priority = $requeue['priority'] ?? null;
        }

        $stamps = $envelope instanceof Envelope
            ? $this->sendableStamps($envelope)
            : $this->stampsFromWireMetadata($wireStamps, $configName);

        $options = [
            'config' => $configName,
            'queue' => $queue,
            'priority' => $priority,
            'delay' => max(0, $delay),
        ];

        $expires = $expiresOverride;
        if ($expires === null) {
            try {
                $expire = $message->getOriginalMessage()->getProperty('enqueue.expire');
            } catch (Throwable) {
                $expire = null;
            }
            if (is_numeric($expire) && (int)$expire > 0) {
                $expires = (int)$expire;
            }
        }
        if ($expires !== null) {
            $options['expires'] = max(0, $expires);
        }

        if ($dtoClass !== null) {
            $options['dtoClass'] = $dtoClass;
        }

        $options['metadata'] = $metadata;

        if ($stamps !== []) {
            $options['stamps'] = $stamps;
        }

        $this->freeUniqueEntry($class, $method, $data, $dtoClass, $configName);

        try {
            $result = QueueManager::push([$class, $method], $data, $options);
        } catch (Throwable $pushThrowable) {
            throw new RuntimeException(
                'JobReleaser could not push the released copy.',
                0,
                $pushThrowable,
            );
        }

        $accepted = !$result->isSkipped();
        if ($accepted) {
            try {
                $message->getOriginalMessage()->setProperty('cqReleased', true);
            } catch (Throwable) {
            }
        }

        return $accepted;
    }

    /**
     * Validate a raw target pair before destructuring.
     *
     * `getTarget()` checks only pair count; validate keys/types here
     * so malformed targets throw without warnings or a `TypeError`.
     * Autoloading failures count as malformed instead of escaping
     * as the autoload throwable.
     *
     * @param array<mixed> $target Raw target from the message
     * @return array{class-string, string}
     * @throws \RuntimeException With a malformed target
     */
    protected function validatedTargetPair(array $target): array
    {
        $keys = array_keys($target);
        sort($keys);
        if ($keys !== [0, 1]) {
            throw new RuntimeException(
                'JobReleaser cannot release a job with a malformed target.',
            );
        }

        [$class, $method] = $target;
        if (is_string($class) && is_string($method)) {
            try {
                if (class_exists($class)) {
                    return [$class, $method];
                }
            } catch (Throwable) {
            }
        }

        throw new RuntimeException(
            'JobReleaser cannot release a job with a malformed target.',
        );
    }

    /**
     * Guard against releasing inside sync (in-process) execution.
     *
     * @param \Cake\Queue\Job\Message $message Job message
     * @return void
     * @throws \RuntimeException In sync mode
     */
    public function assertNotSync(Message $message): void
    {
        if ($message->getOriginalMessage()->getProperty('sync') === true) {
            throw new RuntimeException(
                'Cannot release a job with delay in sync mode: there is no later in-process. ' .
                'Use a guard/skip/fail middleware, or run the worker path.',
            );
        }
    }

    /**
     * Free the unique-cache entry of a unique job before its released re-push.
     *
     * @param class-string $class Job class
     * @param string $method Job method
     * @param array<string, mixed> $data Job data
     * @param class-string|null $dtoClass DTO class recorded on the message
     * @param string $configName Queue config name
     * @return void
     */
    public function freeUniqueEntry(
        string $class,
        string $method,
        array $data,
        ?string $dtoClass,
        string $configName,
    ): void {
        if (!$this->isUniqueJob($class)) {
            return;
        }

        $cacheConfig = UniqueJobIdentity::cacheKey($configName);
        if ($cacheConfig === null) {
            return;
        }

        try {
            Cache::delete(
                UniqueJobIdentity::id($class, $method, $data, $dtoClass),
                $cacheConfig,
            );
        } catch (Throwable $throwable) {
            $this->logErrorSafely($throwable);
        }
    }

    /**
     * Collect the sendable stamps from a consume envelope.
     *
     * @param \Cake\Queue\Bus\Envelope $envelope Consume envelope
     * @return list<\Cake\Queue\Bus\StampInterface>
     */
    protected function sendableStamps(Envelope $envelope): array
    {
        $stamps = [];
        foreach ($envelope->getStamps() as $list) {
            foreach ($list as $stamp) {
                if (!$stamp instanceof NonSendableStampInterface) {
                    $stamps[] = $stamp;
                }
            }
        }

        return $stamps;
    }

    /**
     * Restore sendable stamps from wire metadata rows.
     *
     * Used on the processor path, where no consume envelope is
     * available and stamps only exist as serialized metadata rows.
     * Unknown or corrupt rows degrade to no stamps, matching
     * `Envelope::fromTransportBody()` tolerant parsing.
     *
     * @param mixed $wireStamps Serialized stamp rows from wire metadata
     * @param string $configName Queue config name for custom stamp types
     * @return list<\Cake\Queue\Bus\StampInterface>
     */
    protected function stampsFromWireMetadata(mixed $wireStamps, string $configName): array
    {
        if (!is_array($wireStamps) || $wireStamps === []) {
            return [];
        }

        try {
            $stampTypes = BusFactory::stampTypes($configName);
        } catch (Throwable) {
            return [];
        }

        $restored = Envelope::fromTransportBody(
            ['data' => [], 'metadata' => ['stamps' => $wireStamps]],
            $stampTypes,
        );

        $stamps = [];
        foreach ($restored->getStamps() as $list) {
            foreach ($list as $stamp) {
                if (!$stamp instanceof NonSendableStampInterface) {
                    $stamps[] = $stamp;
                }
            }
        }

        return $stamps;
    }

    /**
     * Check whether the job class is unique.
     *
     * Uniqueness uses the legacy static `$shouldBeUnique` property,
     * the same check the unique dispatch middleware and the circuit
     * breaker release use.
     *
     * @param class-string $class Job class
     * @return bool
     */
    protected function isUniqueJob(string $class): bool
    {
        return UniqueJobIdentity::isUnique($class);
    }

    /**
     * Log a throwable without ever letting the log engine escape.
     *
     * @param \Throwable $throwable Throwable to log
     * @return void
     */
    protected function logErrorSafely(Throwable $throwable): void
    {
        try {
            Log::error($throwable->getMessage(), ['exception' => $throwable]);
        } catch (Throwable) {
        }
    }
}

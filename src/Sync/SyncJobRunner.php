<?php
declare(strict_types=1);

namespace Crustum\Queue\Sync;

use Cake\Cache\Cache;
use Cake\Core\App;
use Cake\Core\ContainerInterface;
use Cake\Event\EventListenerInterface;
use Cake\Event\EventManager;
use Cake\Event\EventManagerInterface;
use Cake\Log\Log;
use Cake\Queue\Bus\BusFactory;
use Cake\Queue\Bus\BusProcessor;
use Cake\Queue\Bus\Dispatch;
use Cake\Queue\Bus\Envelope;
use Cake\Queue\Bus\NonSendableStampInterface;
use Cake\Queue\Bus\Stamp\ReceivedStamp;
use Cake\Queue\Bus\StampInterface;
use Cake\Queue\QueueManager;
use Closure;
use Crustum\Queue\ContainerRegistry;
use Crustum\Queue\Job\UniqueJobIdentity;
use Enqueue\Consumption\Result;
use Enqueue\Null\NullContext;
use Enqueue\Null\NullMessage;
use Interop\Queue\Processor as InteropProcessor;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Stringable;
use Throwable;
use WeakMap;

/**
 * Runs a job in-process through the consume bus (DI and processor events).
 *
 * No broker, retry, or delay: the caller is the worker and job failures
 * propagate. Duplicate unique dispatches return silently, without
 * invoking `$onAccepted`. Configuration is validated before `pushed`
 * and execution. Marking at `PHP_INT_MIN` ensures `Processor.message.*`
 * handlers observe `sync === true`; without a processor event manager
 * only global handlers are marked. Listeners attached during the run
 * are detached afterwards. Unique claims are bounded by the
 * `uniqueCache` engine duration (`Cache::add()` has no per-key TTL).
 */
class SyncJobRunner
{
    /**
     * Processor.message.* event names annotated with the sync flag.
     *
     * @var list<string>
     */
    protected const SYNC_EVENTS = [
        'Processor.message.seen',
        'Processor.message.start',
        'Processor.message.success',
        'Processor.message.reject',
        'Processor.message.failure',
        'Processor.message.exception',
        'Processor.message.invalid',
    ];

    /**
     * Handler listeners currently attached to shared processor managers,
     * with nesting depth, keyed by manager (weak keys: managers are
     * released with their processors).
     *
     * @var \WeakMap<\Cake\Event\EventManagerInterface, array{listener: \Cake\Event\EventListenerInterface, depth: int}>|null
     */
    private static ?WeakMap $activeListeners = null;

    /**
     * Trait-path entry point only; eligibility is resolved before this
     * call, and a direct call bypasses that resolution. Options,
     * stamps, listener, processor, and consume-bus configuration
     * validate before the unique claim and `pushed`, so a duplicate
     * cannot mask configuration errors; a negative `int`
     * delay/expires still reaches `Dispatch` and fails there. When
     * the processor has no event manager, marking
     * attaches to the global manager for the run. The handler
     * listener is detached after processing so shared managers do
     * not accumulate listeners; nested dispatches on the same
     * shared manager reuse the already-attached listener.
     *
     * @internal Trait-path entry point; not a general sync API.
     * @param class-string $jobClass Job class
     * @param array<string, mixed> $data Job payload
     * @param array<string, mixed> $config Dispatch configuration
     * @param \Cake\Core\ContainerInterface|null $container Optional container override
     * @param \Closure|null $onAccepted Invoked after acceptance (unique claim when applicable), before execution
     * @return void
     * @throws \InvalidArgumentException On a mistyped `delay`/`expires`/`priority`/`dtoClass` option, a positive `delay`, a missing queue config, a missing `uniqueCache`, or a non-existent dtoClass
     * @throws \Throwable When the job fails, rejects, or would requeue
     */
    public static function run(
        string $jobClass,
        array $data,
        array $config = [],
        ?ContainerInterface $container = null,
        ?Closure $onAccepted = null,
    ): void {
        $name = is_string($config['config'] ?? null) ? $config['config'] : 'default';
        $queueConfig = QueueManager::getConfig($name);
        if ($queueConfig === null) {
            throw new InvalidArgumentException(sprintf(
                'Queue config `%s` not found.',
                $name,
            ));
        }
        $queue = is_string($config['queue'] ?? null)
            ? $config['queue']
            : (is_string($queueConfig['queue'] ?? null) ? $queueConfig['queue'] : 'default');
        $resolvedClass = App::className($jobClass, 'Job', 'Job') ?? $jobClass;

        $dtoClass = self::strictDtoClass($config['dtoClass'] ?? null);
        $delay = self::strictIntOrNull($config['delay'] ?? null, 'delay');
        if ($delay !== null && $delay > 0) {
            throw new InvalidArgumentException(sprintf(
                '`delay` (%d) is not supported by SyncJobRunner: delayed dispatches stay async.',
                $delay,
            ));
        }
        $expires = self::strictIntOrNull($config['expires'] ?? null, 'expires');
        $priority = self::strictPriority($config['priority'] ?? null);

        $stamps = self::validatedStamps($config['stamps'] ?? []);
        $metadata = is_array($config['metadata'] ?? null) ? $config['metadata'] : [];
        $dispatch = new Dispatch(
            $resolvedClass,
            'execute',
            $data,
            $dtoClass,
            $queue,
            $name,
            $delay,
            $expires,
            $priority,
            $metadata,
        );
        $envelope = new Envelope($dispatch, $stamps);

        $body = $dispatch->toBody();
        $bodyMetadata = $dispatch->getMetadata();
        $envelopeMetadata = $envelope->toMetadataArray();
        if (isset($envelopeMetadata['stamps'])) {
            $bodyMetadata['stamps'] = $envelopeMetadata['stamps'];
        }
        if ($bodyMetadata !== []) {
            $body['metadata'] = $bodyMetadata;
        }

        $message = new NullMessage(json_encode($body, JSON_THROW_ON_ERROR));
        $message->setProperty('sync', true);
        $message->setProperty('attempts', 1);
        if ($dispatch->getExpires() !== null) {
            $message->setProperty('enqueue.expire', $dispatch->getExpires());
        }

        $context = new NullContext();
        $container ??= ContainerRegistry::getInstance();
        $logger = self::resolveLogger($name);

        $claim = null;
        $listener = null;
        $processorManager = null;
        $globalMarkingListener = null;
        $reusedAttached = false;
        try {
            $listener = self::resolveListener($name, $container);
            $customProcessor = self::resolveCustomProcessor($name, $logger, $container);
            $processorManager = self::processorEventManager($customProcessor);
            if ($processorManager instanceof EventManagerInterface) {
                self::$activeListeners ??= new WeakMap();
                $active = self::$activeListeners[$processorManager] ?? null;
                if ($active !== null) {
                    $reusedAttached = true;
                    self::$activeListeners[$processorManager] = [
                        'listener' => $active['listener'],
                        'depth' => $active['depth'] + 1,
                    ];
                } else {
                    self::$activeListeners[$processorManager] = ['listener' => $listener, 'depth' => 1];
                }
            }
            $processor = self::createProcessor(
                $name,
                $logger,
                $container,
                $reusedAttached ? new SyncMarkingListener([]) : $listener,
                $customProcessor,
            );

            $dispatchClass = $dispatch->getClass();
            if (UniqueJobIdentity::isUnique($dispatchClass)) {
                $uniqueCacheKey = UniqueJobIdentity::cacheKey($name);
                if (empty($queueConfig['uniqueCache']) || $uniqueCacheKey === null) {
                    throw new InvalidArgumentException(
                        $dispatchClass . '::$shouldBeUnique is set to `true` but `uniqueCache` configuration is missing.',
                    );
                }

                $uniqueId = UniqueJobIdentity::id(
                    $dispatchClass,
                    $dispatch->getMethod(),
                    $dispatch->getData(),
                    $dispatch->getDtoClass(),
                );

                $claimToken = bin2hex(random_bytes(16));
                if (!Cache::add($uniqueId, $claimToken, $uniqueCacheKey)) {
                    $logger->debug(sprintf(
                        'An identical instance of %s already exists on the queue. This push will be ignored.',
                        $dispatchClass,
                    ));

                    return;
                }

                $claim = [$uniqueId, $uniqueCacheKey, $claimToken];
            }

            if ($onAccepted instanceof Closure) {
                $onAccepted();
            }

            if ($customProcessor instanceof InteropProcessor && !$processorManager instanceof EventManagerInterface) {
                $globalMarkingListener = self::syncMarkingListener();
                EventManager::instance()->on($globalMarkingListener);
            }

            $result = $processor->process($message, $context);
            self::assertSuccessful($result, $message);
        } finally {
            if (
                $processorManager instanceof EventManagerInterface
                && self::$activeListeners instanceof WeakMap
                && isset(self::$activeListeners[$processorManager])
            ) {
                $active = self::$activeListeners[$processorManager];
                $depth = $active['depth'] - 1;
                if ($depth > 0) {
                    self::$activeListeners[$processorManager] = ['listener' => $active['listener'], 'depth' => $depth];
                } else {
                    unset(self::$activeListeners[$processorManager]);
                    try {
                        $processorManager->off($active['listener']);
                    } catch (Throwable $throwable) {
                        $logger->error($throwable->getMessage(), ['exception' => $throwable]);
                    }
                }
            }
            if ($globalMarkingListener instanceof EventListenerInterface) {
                try {
                    EventManager::instance()->off($globalMarkingListener);
                } catch (Throwable $throwable) {
                    $logger->error($throwable->getMessage(), ['exception' => $throwable]);
                }
            }
            if ($claim !== null) {
                self::releaseUniqueClaim($claim[0], $claim[1], $claim[2], $logger);
            }
        }
    }

    /**
     * Validate the `stamps` dispatch option like `QueueManager::push()`.
     *
     * @param mixed $stamps Stamps option value
     * @return list<\Cake\Queue\Bus\StampInterface>
     * @throws \InvalidArgumentException On a non-list, non-stamp, received, or non-sendable value
     */
    protected static function validatedStamps(mixed $stamps): array
    {
        if (!is_array($stamps)) {
            throw new InvalidArgumentException('The `stamps` option must be a list of `StampInterface`.');
        }

        $validated = [];
        foreach ($stamps as $stamp) {
            if (!$stamp instanceof StampInterface) {
                throw new InvalidArgumentException(sprintf(
                    'The `stamps` option must be a list of `StampInterface`, `%s` given.',
                    get_debug_type($stamp),
                ));
            }

            if ($stamp instanceof ReceivedStamp) {
                throw new InvalidArgumentException(
                    'The `stamps` option must not contain `ReceivedStamp`: it marks consumed envelopes.',
                );
            }

            if ($stamp instanceof NonSendableStampInterface) {
                throw new InvalidArgumentException(sprintf(
                    'The `stamps` option must not contain `%s`: it never leaves the process.',
                    $stamp::class,
                ));
            }

            $validated[] = $stamp;
        }

        return $validated;
    }

    /**
     * Delete only while the token is still ours; failures are logged.
     * Accepted race: read-compare-delete is not atomic (no Cake Cache
     * compare-and-delete), so a successor reclaiming in between can
     * lose its claim.
     *
     * @param string $uniqueId Unique identity
     * @param string $uniqueCacheKey Cake cache config name
     * @param string $claimToken Owner token stored by `Cache::add()`
     * @param \Psr\Log\LoggerInterface $logger Logger
     * @return void
     */
    protected static function releaseUniqueClaim(
        string $uniqueId,
        string $uniqueCacheKey,
        string $claimToken,
        LoggerInterface $logger,
    ): void {
        try {
            if (Cache::read($uniqueId, $uniqueCacheKey) === $claimToken) {
                Cache::delete($uniqueId, $uniqueCacheKey);
            }
        } catch (Throwable $throwable) {
            $logger->error($throwable->getMessage(), ['exception' => $throwable]);
        }
    }

    /**
     * Validate the `dtoClass` option as an existing class-string or null.
     *
     * @param mixed $value Value to validate
     * @return class-string|null
     * @throws \InvalidArgumentException On a non-string or non-existent dtoClass
     */
    protected static function strictDtoClass(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (!is_string($value)) {
            throw new InvalidArgumentException(sprintf(
                'Dispatch `dtoClass` `%s` does not exist.',
                get_debug_type($value),
            ));
        }

        if (!class_exists($value)) {
            throw new InvalidArgumentException(sprintf(
                'Dispatch `dtoClass` `%s` does not exist.',
                $value,
            ));
        }

        return $value;
    }

    /**
     * Validate an int-or-null dispatch option (`delay` or `expires`).
     *
     * @param mixed $value Value to validate
     * @param string $name Option name (`delay` or `expires`)
     * @return int|null
     * @throws \InvalidArgumentException On a non-int value
     */
    protected static function strictIntOrNull(mixed $value, string $name): ?int
    {
        if ($value === null) {
            return null;
        }

        if (!is_int($value)) {
            throw new InvalidArgumentException(sprintf(
                'Dispatch `%s` must be null or a non-negative integer.',
                $name,
            ));
        }

        return $value;
    }

    /**
     * Validate the `priority` option as a non-empty string or null.
     *
     * @param mixed $value Value to validate
     * @return string|null
     * @throws \InvalidArgumentException On a non-string or empty value
     */
    protected static function strictPriority(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (!is_string($value) || $value === '') {
            throw new InvalidArgumentException(
                'Dispatch `priority` must be null or a non-empty string.',
            );
        }

        return $value;
    }

    /**
     * Resolve a custom processor's event manager, if it exposes a usable one.
     *
     * @param \Interop\Queue\Processor|null $processor Custom processor, if any
     * @return \Cake\Event\EventManagerInterface|null Null when the processor has no (usable) manager
     */
    protected static function processorEventManager(?InteropProcessor $processor): ?EventManagerInterface
    {
        if (!$processor instanceof InteropProcessor || !is_callable([$processor, 'getEventManager'])) {
            return null;
        }

        try {
            $manager = $processor->getEventManager();
        } catch (Throwable) {
            return null;
        }

        return $manager instanceof EventManagerInterface ? $manager : null;
    }

    /**
     * Stamp types resolve before the consume bus and its listener
     * attach, so broken `stampTypes` config fails before any attach.
     *
     * @param string $configName Queue config name
     * @param \Psr\Log\LoggerInterface $logger Logger
     * @param \Cake\Core\ContainerInterface|null $container DI container
     * @param \Cake\Event\EventListenerInterface $listener Sync handler listener
     * @param \Interop\Queue\Processor|null $processor Resolved custom processor, null for the default handler
     * @return \Cake\Queue\Bus\BusProcessor
     */
    protected static function createProcessor(
        string $configName,
        LoggerInterface $logger,
        ?ContainerInterface $container,
        EventListenerInterface $listener,
        ?InteropProcessor $processor,
    ): BusProcessor {
        $stampTypes = BusFactory::stampTypes($configName);
        $bus = BusFactory::consumeBus($configName, [
            'logger' => $logger,
            'processor' => $processor,
            'listener' => $listener,
        ]);

        return new BusProcessor($bus, $container, $configName, $stampTypes, $logger);
    }

    /**
     * Resolve the configured custom processor, if any.
     *
     * @param string $configName Queue config name
     * @param \Psr\Log\LoggerInterface $logger Logger
     * @param \Cake\Core\ContainerInterface|null $container DI container
     * @return \Interop\Queue\Processor|null Null uses the default handler terminal
     * @throws \RuntimeException When a configured processor cannot be resolved
     */
    protected static function resolveCustomProcessor(
        string $configName,
        LoggerInterface $logger,
        ?ContainerInterface $container,
    ): ?InteropProcessor {
        $queueConfig = QueueManager::getConfig($configName) ?? [];
        $processorClass = $queueConfig['processor'] ?? null;
        if ($processorClass === null) {
            return null;
        }

        if (is_object($processorClass)) {
            throw new RuntimeException(sprintf(
                'Processor must be a class-string implementing %s; got an instance of %s. '
                . 'Register instances in the container instead.',
                InteropProcessor::class,
                $processorClass::class,
            ));
        }

        if (!is_string($processorClass) || !is_a($processorClass, InteropProcessor::class, true)) {
            throw new RuntimeException(sprintf(
                'Processor class %s must implement %s.',
                is_string($processorClass) ? $processorClass : get_debug_type($processorClass),
                InteropProcessor::class,
            ));
        }

        try {
            if ($container instanceof ContainerInterface && $container->has($processorClass)) {
                $processor = $container->get($processorClass);
            } else {
                $processor = new $processorClass($logger, $container);
            }
        } catch (Throwable $throwable) {
            throw new RuntimeException(sprintf(
                'Processor class %s could not be resolved: %s',
                $processorClass,
                $throwable->getMessage(),
            ), 0, $throwable);
        }

        if (!$processor instanceof InteropProcessor) {
            throw new RuntimeException(sprintf(
                'Processor class %s must implement %s.',
                $processorClass,
                InteropProcessor::class,
            ));
        }

        return $processor;
    }

    /**
     * Validation is unconditional: the configured listener is attached
     * to a fresh manager here, so malformed handlers fail before
     * `pushed`, even with no processor event manager to attach to.
     * Handler entries are snapshotted from that manager via
     * `matchingListeners('')`, which matches every key without a
     * second `implementedEvents()` call.
     *
     * @param string $configName Queue config name
     * @param \Cake\Core\ContainerInterface|null $container DI container
     * @return \Cake\Event\EventListenerInterface
     * @throws \InvalidArgumentException On a malformed configured handler entry
     */
    protected static function resolveListener(
        string $configName,
        ?ContainerInterface $container,
    ): EventListenerInterface {
        $configured = self::configuredListener($configName, $container);
        if (!$configured instanceof EventListenerInterface) {
            return self::syncMarkingListener();
        }

        $manager = new EventManager();
        try {
            $manager->on($configured);
        } catch (Throwable $throwable) {
            throw new InvalidArgumentException(sprintf(
                'Invalid event handlers on listener `%s`: %s',
                $configured::class,
                $throwable->getMessage(),
            ), 0, $throwable);
        }

        /** @var array<string, list<array{callable: mixed, priority: int|string}>> $configuredEntriesByEvent */
        $configuredEntriesByEvent = [];
        foreach ($manager->matchingListeners('') as $eventName => $buckets) {
            if (!is_string($eventName) || !is_array($buckets)) {
                continue;
            }
            $entries = [];
            foreach ($buckets as $priority => $bucket) {
                if (!is_array($bucket)) {
                    continue;
                }
                foreach ($bucket as $entry) {
                    if (is_array($entry) && array_key_exists('callable', $entry)) {
                        $entries[] = [
                            'callable' => $entry['callable'],
                            'priority' => $priority,
                        ];
                    }
                }
            }
            $configuredEntriesByEvent[$eventName] = $entries;
        }

        return new SyncConfiguredListener($configuredEntriesByEvent, static::SYNC_EVENTS);
    }

    /**
     * Resolve the configured `Queue.listener`, if any.
     *
     * @param string $configName Queue config name
     * @param \Cake\Core\ContainerInterface|null $container DI container
     * @return \Cake\Event\EventListenerInterface|null
     * @throws \RuntimeException When a configured listener cannot be resolved
     */
    protected static function configuredListener(
        string $configName,
        ?ContainerInterface $container,
    ): ?EventListenerInterface {
        $queueConfig = QueueManager::getConfig($configName) ?? [];
        $listener = $queueConfig['listener'] ?? null;

        if ($listener instanceof EventListenerInterface) {
            return $listener;
        }

        if ($listener === null) {
            return null;
        }

        if (!is_string($listener) || !class_exists($listener)) {
            throw new RuntimeException(sprintf(
                'Listener class %s not found.',
                is_string($listener) ? $listener : get_debug_type($listener),
            ));
        }

        try {
            if ($container instanceof ContainerInterface && $container->has($listener)) {
                $resolved = $container->get($listener);
            } else {
                $resolved = new $listener();
            }
        } catch (Throwable $throwable) {
            throw new RuntimeException(sprintf(
                'Listener class %s could not be resolved: %s',
                $listener,
                $throwable->getMessage(),
            ), 0, $throwable);
        }

        if (!$resolved instanceof EventListenerInterface) {
            throw new RuntimeException(sprintf(
                'Listener class %s must implement %s.',
                $listener,
                EventListenerInterface::class,
            ));
        }

        return $resolved;
    }

    /**
     * Used when no listener is configured, or attached to the global
     * manager for processors without an event manager.
     *
     * @return \Cake\Event\EventListenerInterface
     */
    protected static function syncMarkingListener(): EventListenerInterface
    {
        return new SyncMarkingListener(static::SYNC_EVENTS);
    }

    /**
     * @param string $configName Queue config name
     * @return \Psr\Log\LoggerInterface
     */
    protected static function resolveLogger(string $configName): LoggerInterface
    {
        $queueConfig = QueueManager::getConfig($configName);
        $loggerName = $queueConfig['logger'] ?? null;
        if (is_string($loggerName) && $loggerName !== '') {
            $engine = Log::engine($loggerName);
            if ($engine instanceof LoggerInterface) {
                return $engine;
            }
        }

        return new NullLogger();
    }

    /**
     * Accept `ACK`/`ALREADY_ACKNOWLEDGED`; rethrow a recorded job
     * exception, otherwise throw for reject/requeue/other statuses.
     *
     * @param object|string $result Processor result
     * @param \Enqueue\Null\NullMessage $message Queue message
     * @return void
     * @throws \Throwable
     */
    protected static function assertSuccessful(object|string $result, NullMessage $message): void
    {
        if ($result instanceof Result) {
            $status = $result->getStatus();
        } elseif ($result instanceof Stringable) {
            $status = $result->__toString();
        } elseif (is_string($result)) {
            $status = $result;
        } else {
            $status = '';
        }

        if ($status === InteropProcessor::ACK || $status === Result::ALREADY_ACKNOWLEDGED) {
            return;
        }

        $exception = $message->getProperty('jobException');
        if ($exception instanceof Throwable) {
            throw $exception;
        }

        $reason = $result instanceof Result ? $result->getReason() : '';
        $reasonSuffix = $reason !== '' ? sprintf(' Reason: %s.', $reason) : '';
        $statusLabel = $status !== '' ? $status : get_debug_type($result);
        if ($status === InteropProcessor::REJECT) {
            throw new RuntimeException(sprintf(
                'Sync job was rejected (status: %s). Reject is not auto-retried in sync mode.%s',
                $statusLabel,
                $reasonSuffix,
            ));
        }
        if ($status === InteropProcessor::REQUEUE) {
            throw new RuntimeException(sprintf(
                'Sync job would requeue (status: %s). Requeue is not auto-retried in sync mode.%s',
                $statusLabel,
                $reasonSuffix,
            ));
        }

        throw new RuntimeException(sprintf(
            'Sync job did not acknowledge (status: %s). Reject/requeue are not auto-retried in sync mode.%s',
            $statusLabel,
            $reasonSuffix,
        ));
    }
}

<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\Sync;

use Cake\Cache\Cache;
use Cake\Container\Container;
use Cake\Core\Configure;
use Cake\Event\EventInterface;
use Cake\Event\EventListenerInterface;
use Cake\Event\EventManager;
use Cake\Lock\Engine\FileLockEngine;
use Cake\Lock\Lock;
use Cake\Lock\LockRegistry;
use Cake\Queue\Bus\DispatchResult;
use Cake\Queue\Bus\Envelope;
use Cake\Queue\Bus\Stamp\ReceivedStamp;
use Cake\Queue\Bus\StampInterface;
use Cake\Queue\Job\Message;
use Cake\Queue\QueueManager;
use Cake\Queue\TestSuite\QueueTrait;
use Cake\TestSuite\TestCase;
use Closure;
use Crustum\Queue\Bus\Middleware\ActivationMiddleware;
use Crustum\Queue\Bus\Middleware\FailOnExceptionMiddleware;
use Crustum\Queue\Bus\Middleware\RateLimitedMiddleware;
use Crustum\Queue\Bus\Middleware\ReleaseMiddleware;
use Crustum\Queue\Bus\Middleware\SkipMiddleware;
use Crustum\Queue\Bus\Middleware\ThrottlesExceptionsMiddleware;
use Crustum\Queue\Bus\Middleware\WithoutOverlappingMiddleware;
use Crustum\Queue\CircuitBreaker\CircuitBreaker;
use Crustum\Queue\CircuitBreaker\Middleware\CircuitBreakerMiddleware;
use Crustum\Queue\ContainerRegistry;
use Crustum\Queue\Event\JobDispatchEmitterInterface;
use Crustum\Queue\Event\JobDispatchEmitters;
use Crustum\Queue\Limiter\Limit;
use Crustum\Queue\Processor\CallbackProcessor;
use Crustum\Queue\Processor\MiddlewareProcessor;
use Crustum\Queue\QueuePlugin;
use Crustum\Queue\Sync\SyncDispatchListener;
use Crustum\Queue\Sync\SyncJobRunner;
use Crustum\Queue\Sync\SyncModeResolver;
use Crustum\Queue\Test\TestCase\CircuitBreaker\TestStamp;
use Crustum\Queue\Test\TestCase\Job\ExampleCallbackSerializerJob;
use Crustum\Queue\Test\TestCase\Job\ExampleDispatchableJob;
use Crustum\Queue\Test\TestCase\Job\ExampleDiSyncJob;
use Crustum\Queue\Test\TestCase\Job\ExampleFailingJob;
use Crustum\Queue\Test\TestCase\Job\ExampleSelfRedispatchSyncJob;
use Crustum\Queue\Test\TestCase\Job\ExampleSyncJob;
use Crustum\Queue\Test\TestCase\Job\ExampleSyncSuppressJob;
use Crustum\Queue\Test\TestCase\Job\ExampleThrowingSuppressSyncJob;
use Crustum\Queue\Test\TestCase\Job\ExampleUniqueSyncJob;
use Enqueue\Consumption\Result;
use Error;
use Interop\Queue\Processor;
use InvalidArgumentException;
use LogicException;
use ReflectionFunction;
use RuntimeException;
use stdClass;
use Throwable;
use TypeError;

/**
 * Sync dispatch mode feature tests.
 */
class SyncDispatchTest extends TestCase
{
    use QueueTrait;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        Configure::write('CrustumQueue.sync', false);
        Configure::write('CrustumQueue.syncOnly', []);
        ExampleSyncJob::$executed = [];
        ExampleSyncJob::$behavior = null;
        ExampleSyncJob::$throwable = null;
        ExampleSyncSuppressJob::$executed = [];
        ExampleDiSyncJob::$tokens = [];
        ExampleFailingJob::$executed = [];
        ExampleFailingJob::$behavior = null;
        ExampleUniqueSyncJob::$executed = [];
        ExampleUniqueSyncJob::$behavior = null;
        ExampleUniqueSyncJob::$redispatchOnce = false;
        ExampleUniqueSyncJob::$executeHook = null;
        ExampleUniqueSyncJob::$lastMetadata = null;
        ExampleUniqueSyncJob::$lastDtoClass = null;
        ExampleUniqueSyncJob::$lastExpire = null;
        ExampleThrowingSuppressSyncJob::$executed = [];
        ExampleSelfRedispatchSyncJob::$depths = [];
        ExampleSelfRedispatchSyncJob::$maxDepth = 0;
        ExampleCallbackSerializerJob::$executed = [];
        ExampleCallbackSerializerJob::$behavior = null;
        ExampleCallbackSerializerJob::$thenCalls = [];
        ExampleCallbackSerializerJob::$catchCalls = [];
        ExampleCallbackSerializerJob::$failedCalls = [];
        NoArgRecordingProcessor::$calls = 0;
        ReclaimOnDeleteCacheEngine::$successorToken = null;
        RecordingProcessorListener::reset();
        ArrayFormProcessorListener::reset();
        ListenerContractProcessorListener::reset();
        InstanceThrowingProcessor::$toThrow = null;
        StubResultProcessor::$resultToReturn = Processor::ACK;
        ContainerRegistry::clear();
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        Configure::write('CrustumQueue.sync', false);
        Configure::write('CrustumQueue.syncOnly', []);
        JobDispatchEmitters::clear();
        ContainerRegistry::clear();
        EventManager::instance()->off('Crustum/Queue.Job.pending');
        EventManager::instance()->off('Crustum/Queue.Job.pushed');
        $uniqueCacheKey = 'Cake/Queue.queueUnique.default';
        if (in_array($uniqueCacheKey, Cache::configured(), true)) {
            Cache::drop($uniqueCacheKey);
        }
        $this->restoreDefaultQueueConfig();
        parent::tearDown();
    }

    /**
     * Enable global sync and attach SyncDispatchListener for this test.
     *
     * @return void
     */
    protected function enableSync(): void
    {
        Configure::write('CrustumQueue.sync', true);
        QueuePlugin::registerSyncListener();
    }

    /**
     * @return void
     */
    protected function restoreDefaultQueueConfig(): void
    {
        if (in_array('default', QueueManager::configured(), true)) {
            QueueManager::drop('default');
        }

        QueueManager::setConfig('default', [
            'url' => 'null:',
            'queue' => 'default',
        ]);
    }

    /**
     * Reconfigure the default queue with extra config keys.
     *
     * @param array<string, mixed> $config Extra queue config keys
     * @return void
     */
    protected function configureQueueWith(array $config): void
    {
        if (in_array('default', QueueManager::configured(), true)) {
            QueueManager::drop('default');
        }

        QueueManager::setConfig('default', array_merge([
            'url' => 'null:',
            'queue' => 'default',
        ], $config));
    }

    /**
     * Configure the default queue with an array unique cache.
     *
     * @return void
     */
    protected function configureUniqueQueue(): void
    {
        $this->configureQueueWith([
            'url' => 'test:',
            'uniqueCache' => [
                'className' => 'Array',
                'prefix' => 'test_sync_unique_',
            ],
        ]);
    }

    /**
     * Count `Crustum/Queue.Job.pushed` emissions into a variable.
     *
     * @param int $pushed Counter incremented per emission
     * @return void
     */
    protected function countPushed(int &$pushed): void
    {
        EventManager::instance()->on(
            'Crustum/Queue.Job.pushed',
            function () use (&$pushed): void {
                $pushed++;
            },
        );
    }

    /**
     * Build a listener returning the given `implementedEvents()` map.
     *
     * @param array<string, mixed> $events Implemented events map
     * @return \Cake\Event\EventListenerInterface
     */
    protected function listenerWithEvents(array $events): EventListenerInterface
    {
        return new class ($events) implements EventListenerInterface {
            /**
             * @param array<string, mixed> $events Implemented events map
             */
            public function __construct(
                private array $events,
            ) {
            }

            /**
             * @return array<string, mixed>
             */
            public function implementedEvents(): array
            {
                return $this->events;
            }

            /**
             * @param \Cake\Event\EventInterface<object> $event Event
             * @return void
             */
            public function record(EventInterface $event): void
            {
            }
        };
    }

    /**
     * @return void
     */
    public function testAsyncByDefault(): void
    {
        ExampleSyncJob::dispatch(['id' => 1]);

        $this->assertJobQueued(ExampleSyncJob::class);
        $this->assertSame([], ExampleSyncJob::$executed);
    }

    /**
     * @return void
     */
    public function testPendingDecoratorListenersWorkWhenSyncOff(): void
    {
        $order = [];
        EventManager::instance()->on('Crustum/Queue.Job.pending', function () use (&$order): void {
            $order[] = 'decorator-pending';
        });
        EventManager::instance()->on('Crustum/Queue.Job.pushed', function () use (&$order): void {
            $order[] = 'decorator-pushed';
        });

        ExampleSyncJob::dispatch(['id' => 2]);

        $this->assertSame(['decorator-pending', 'decorator-pushed'], $order);
        $this->assertJobQueued(ExampleSyncJob::class);
        $this->assertSame([], ExampleSyncJob::$executed);
    }

    /**
     * @return void
     */
    public function testGlobalSyncRunsInProcessAndSkipsPush(): void
    {
        $this->enableSync();
        $order = [];
        $pushedSync = null;

        EventManager::instance()->on('Crustum/Queue.Job.pending', function () use (&$order): void {
            $order[] = 'pending';
        });
        EventManager::instance()->on(
            'Crustum/Queue.Job.pushed',
            function (EventInterface $event) use (&$order, &$pushedSync): void {
                $order[] = 'pushed';
                $pushedSync = $event->getData('options')['sync'] ?? null;
            },
        );

        ExampleSyncJob::dispatch(['id' => 99]);

        $this->assertCount(1, ExampleSyncJob::$executed);
        $this->assertSame(99, ExampleSyncJob::$executed[0]['id']);
        $this->assertTrue($pushedSync);
        $this->assertSame(['pending', 'pushed'], $order);
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleSyncJob::class));
    }

    /**
     * @return void
     */
    public function testSuppressKeepsAsyncWhenGlobalSyncOn(): void
    {
        $this->enableSync();

        ExampleSyncSuppressJob::dispatch(['id' => 3]);

        $this->assertJobQueued(ExampleSyncSuppressJob::class);
        $this->assertSame([], ExampleSyncSuppressJob::$executed);
    }

    /**
     * @return void
     */
    public function testSyncOnlyAllowList(): void
    {
        $this->enableSync();
        Configure::write('CrustumQueue.syncOnly', [ExampleSyncJob::class]);

        ExampleSyncJob::dispatch(['id' => 6]);
        ExampleDispatchableJob::dispatch(['id' => 7]);

        $this->assertCount(1, ExampleSyncJob::$executed);
        $this->assertJobQueued(ExampleDispatchableJob::class);
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleSyncJob::class));
    }

    /**
     * @return void
     */
    public function testDispatchLaterStaysAsyncWhenGlobalSyncOn(): void
    {
        $this->enableSync();

        ExampleSyncJob::dispatchLater(['id' => 8], 15);

        $this->assertJobQueuedWithDelay(ExampleSyncJob::class, 15);
        $this->assertSame([], ExampleSyncJob::$executed);
        $this->assertFalse(SyncModeResolver::resolve(
            ExampleSyncJob::class,
            ['id' => 8],
            ['delay' => 15, 'config' => 'default', 'queue' => 'default'],
        )['sync']);
    }

    /**
     * @return void
     */
    public function testDiContainerResolvesJob(): void
    {
        $this->enableSync();
        $container = new Container();
        $container->add(ExampleDiSyncJob::class)->addArgument('from-di');
        ContainerRegistry::setInstance($container);

        ExampleDiSyncJob::dispatch(['id' => 9]);

        $this->assertSame(['from-di'], ExampleDiSyncJob::$tokens);
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleDiSyncJob::class));
    }

    /**
     * @return void
     */
    public function testFailureAfterPushedPropagates(): void
    {
        $this->enableSync();
        ExampleSyncJob::$behavior = 'throw';
        $pushed = false;
        EventManager::instance()->on('Crustum/Queue.Job.pushed', function () use (&$pushed): void {
            $pushed = true;
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('sync job boom');

        try {
            ExampleSyncJob::dispatch(['id' => 10]);
        } finally {
            $this->assertTrue($pushed);
            $this->assertSame([], $this->getQueuedJobsByClass(ExampleSyncJob::class));
        }
    }

    /**
     * @return void
     */
    public function testRejectSurfacesToCaller(): void
    {
        $this->enableSync();
        ExampleSyncJob::$behavior = Processor::REJECT;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Sync job was rejected (status: enqueue.reject)');

        ExampleSyncJob::dispatch(['id' => 11]);
    }

    /**
     * @return void
     */
    public function testApplicationPendingEmitterStillRunsOnSync(): void
    {
        $this->enableSync();
        $order = [];

        JobDispatchEmitters::set(new class ($order) implements JobDispatchEmitterInterface {
            /**
             * @param array<int, string> $order Call log
             */
            public function __construct(protected array &$order)
            {
            }

            public function emitPending(string $jobClass, array $data, array $config): void
            {
                $this->order[] = 'application-pending';
            }

            public function emitPushed(string $jobClass, array $data, array $config): void
            {
                $this->order[] = 'application-pushed';
                $this->order[] = empty($config['sync']) ? 'application-pushed-async' : 'application-pushed-sync';
            }

            public function buildPayload(string $jobClass, array $data, array $config = []): array
            {
                return [];
            }
        });

        EventManager::instance()->on('Crustum/Queue.Job.pending', function () use (&$order): void {
            $order[] = 'plugin-pending';
        });
        EventManager::instance()->on('Crustum/Queue.Job.pushed', function () use (&$order): void {
            $order[] = 'plugin-pushed';
        });

        ExampleSyncJob::dispatch(['id' => 12]);

        $this->assertSame(
            [
                'plugin-pending',
                'application-pending',
                'plugin-pushed',
                'application-pushed',
                'application-pushed-sync',
            ],
            $order,
        );
        $this->assertCount(1, ExampleSyncJob::$executed);
    }

    /**
     * @return void
     */
    public function testProcessorEventsIncludeSyncFlag(): void
    {
        $this->enableSync();
        QueueManager::drop('default');
        QueueManager::setConfig('default', [
            'url' => 'null:',
            'queue' => 'default',
            'listener' => RecordingProcessorListener::class,
        ]);

        ExampleSyncJob::dispatch(['id' => 14]);

        $names = array_column(RecordingProcessorListener::$events, 'name');
        $this->assertContains('Processor.message.seen', $names);
        $this->assertContains('Processor.message.start', $names);
        $this->assertContains('Processor.message.success', $names);
        foreach (RecordingProcessorListener::$events as $event) {
            $this->assertTrue($event['sync']);
        }
    }

    /**
     * @return void
     */
    public function testSyncCircuitBreakerHoldDropsSilently(): void
    {
        $this->enableSync();
        Cache::setConfig('test_sync_breaker', [
            'className' => 'Array',
            'prefix' => 'test_sync_breaker_',
        ]);
        Lock::setConfig('test_sync_breaker_lock', [
            'className' => FileLockEngine::class,
            'path' => TMP . 'locks_sync_breaker_test' . DS,
            'prefix' => 'sync_breaker_',
        ]);

        Configure::write('CrustumQueue.CircuitBreaker.services', [
            'sync-stripe' => [
                'threshold' => 50,
                'timeout' => 60,
                'min_requests' => 2,
                'window' => 60,
                'release' => 20,
                'cache_config' => 'test_sync_breaker', 'counters_cache_config' => 'test_sync_breaker',
                'lock_config' => 'test_sync_breaker_lock',
            ],
        ]);

        $breaker = new CircuitBreaker('sync-stripe');
        for ($i = 0; $i < 2; $i++) {
            $breaker->recordFailure(new RuntimeException('boom'));
        }
        $this->assertTrue($breaker->isOpen());

        QueueManager::drop('default');
        QueueManager::setConfig('default', [
            'url' => 'null:',
            'queue' => 'default',
            'consumeMiddleware' => [
                new CircuitBreakerMiddleware(
                    'sync-stripe',
                    cacheConfig: 'test_sync_breaker',
                    lockConfig: 'test_sync_breaker_lock',
                ),
            ],
        ]);

        try {
            ExampleSyncJob::dispatch(['id' => 77]);
        } finally {
            Cache::drop('test_sync_breaker');
            Lock::drop('test_sync_breaker_lock');
            Lock::setRegistry(new LockRegistry());
        }

        $this->assertSame([], ExampleSyncJob::$executed);
    }

    /**
     * Sync jobs always report one transport attempt, like a sync job
     * that was popped exactly once.
     *
     * @return void
     */
    public function testSyncAttemptsPropertyIsOne(): void
    {
        $this->enableSync();

        ExampleSyncJob::dispatch(['id' => 78]);

        $this->assertSame(1, ExampleSyncJob::$lastAttempts);
    }

    /**
     * @return void
     */
    public function testSyncRunsMiddlewareProcessorThroughBus(): void
    {
        $this->enableSync();
        QueueManager::drop('default');
        QueueManager::setConfig('default', [
            'url' => 'null:',
            'queue' => 'default',
            'processor' => MiddlewareProcessor::class,
        ]);

        ExampleFailingJob::dispatch(['id' => 21]);

        $this->assertCount(1, ExampleFailingJob::$executed);
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleFailingJob::class));
    }

    /**
     * @return void
     */
    public function testSyncRunsCallbackProcessorThroughBus(): void
    {
        $this->enableSync();
        QueueManager::drop('default');
        QueueManager::setConfig('default', [
            'url' => 'null:',
            'queue' => 'default',
            'processor' => CallbackProcessor::class,
        ]);

        ExampleFailingJob::dispatch(['id' => 22]);
        $this->assertCount(1, ExampleFailingJob::$executed);

        ExampleFailingJob::$behavior = 'throw';
        try {
            ExampleFailingJob::dispatch(['id' => 23]);
            $this->fail('Expected RuntimeException.');
        } catch (RuntimeException $runtimeException) {
            $this->assertSame('job boom', $runtimeException->getMessage());
        }
    }

    /**
     * Sync is the dev path: a custom processor that cannot be constructed
     * must fail loudly at dispatch, never silently fall back to the
     * default handler (the worker path aborts the same way).
     *
     * @return void
     */
    public function testSyncProcessorConstructionFailureThrows(): void
    {
        $this->enableSync();
        QueueManager::drop('default');
        QueueManager::setConfig('default', [
            'url' => 'null:',
            'queue' => 'default',
            'processor' => ThrowingProcessor::class,
        ]);

        try {
            ExampleFailingJob::dispatch(['id' => 24]);
            $this->fail('Expected RuntimeException for the broken processor.');
        } catch (RuntimeException $runtimeException) {
            $this->assertStringContainsString(ThrowingProcessor::class, $runtimeException->getMessage());
            $this->assertStringContainsString('processor ctor down', $runtimeException->getMessage());
            $this->assertNotNull($runtimeException->getPrevious());
        }

        $this->assertSame([], ExampleFailingJob::$executed);
    }

    /**
     * @return void
     */
    public function testSyncRunsNoArgInteropProcessor(): void
    {
        $this->enableSync();
        QueueManager::drop('default');
        QueueManager::setConfig('default', [
            'url' => 'null:',
            'queue' => 'default',
            'processor' => NoArgRecordingProcessor::class,
        ]);

        ExampleFailingJob::dispatch(['id' => 31]);

        $this->assertSame(1, NoArgRecordingProcessor::$calls);
        $this->assertCount(1, ExampleFailingJob::$executed);
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleFailingJob::class));
    }

    /**
     * @return void
     */
    public function testSyncUsesContainerRegisteredProcessorInstance(): void
    {
        $this->enableSync();
        $instance = new NoArgRecordingProcessor();
        $container = new Container();
        $container->add(
            NoArgRecordingProcessor::class,
            static fn(): NoArgRecordingProcessor => $instance,
        );
        ContainerRegistry::setInstance($container);

        QueueManager::drop('default');
        QueueManager::setConfig('default', [
            'url' => 'null:',
            'queue' => 'default',
            'processor' => NoArgRecordingProcessor::class,
        ]);

        ExampleFailingJob::dispatch(['id' => 32]);

        $this->assertSame(1, $instance->instanceCalls);
        $this->assertCount(1, ExampleFailingJob::$executed);
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleFailingJob::class));
    }

    /**
     * @return void
     */
    public function testSyncNonInteropProcessorThrows(): void
    {
        $this->enableSync();
        QueueManager::drop('default');
        QueueManager::setConfig('default', [
            'url' => 'null:',
            'queue' => 'default',
            'processor' => stdClass::class,
        ]);

        try {
            ExampleFailingJob::dispatch(['id' => 33]);
            $this->fail('Expected RuntimeException for the non Interop processor.');
        } catch (RuntimeException $runtimeException) {
            $this->assertStringContainsString('stdClass', $runtimeException->getMessage());
            $this->assertStringContainsString(Processor::class, $runtimeException->getMessage());
        }

        $this->assertSame([], ExampleFailingJob::$executed);
    }

    /**
     * @return void
     */
    public function testSyncMarkingReachesCustomProcessorListeners(): void
    {
        $this->enableSync();
        QueueManager::drop('default');
        QueueManager::setConfig('default', [
            'url' => 'null:',
            'queue' => 'default',
            'processor' => MiddlewareProcessor::class,
            'listener' => RecordingProcessorListener::class,
        ]);

        ExampleFailingJob::dispatch(['id' => 34]);

        $names = array_column(RecordingProcessorListener::$events, 'name');
        $this->assertContains('Processor.message.seen', $names);
        $this->assertContains('Processor.message.start', $names);
        $this->assertContains('Processor.message.success', $names);
        foreach (RecordingProcessorListener::$events as $event) {
            $this->assertTrue($event['sync']);
        }
    }

    /**
     * @return void
     */
    public function testSyncMarkingReachesCallbackProcessorListeners(): void
    {
        $this->enableSync();
        QueueManager::drop('default');
        QueueManager::setConfig('default', [
            'url' => 'null:',
            'queue' => 'default',
            'processor' => CallbackProcessor::class,
            'listener' => RecordingProcessorListener::class,
        ]);

        ExampleFailingJob::dispatch(['id' => 35]);

        $names = array_column(RecordingProcessorListener::$events, 'name');
        $this->assertContains('Processor.message.seen', $names);
        $this->assertContains('Processor.message.start', $names);
        $this->assertContains('Processor.message.success', $names);
        foreach (RecordingProcessorListener::$events as $event) {
            $this->assertTrue($event['sync']);
        }
    }

    /**
     * @return void
     */
    public function testSyncUniqueMissingCacheThrowsBeforePushed(): void
    {
        $this->enableSync();
        $this->configureQueueWith([]);
        $pushed = 0;
        $this->countPushed($pushed);

        try {
            ExampleUniqueSyncJob::dispatch(['id' => 1]);
            $this->fail('Expected InvalidArgumentException for missing uniqueCache.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString(
                ExampleUniqueSyncJob::class . '::$shouldBeUnique is set to `true`',
                $exception->getMessage(),
            );
            $this->assertStringContainsString(
                '`uniqueCache` configuration is missing',
                $exception->getMessage(),
            );
        }

        $this->assertSame([], ExampleUniqueSyncJob::$executed);
        $this->assertSame(0, $pushed);
    }

    /**
     * @return void
     */
    public function testSyncUniqueDuplicateDuringExecutionSkippedAndRunsAfterCompletion(): void
    {
        $this->enableSync();
        $this->configureUniqueQueue();
        $pushed = 0;
        $this->countPushed($pushed);
        ExampleUniqueSyncJob::$redispatchOnce = true;

        ExampleUniqueSyncJob::dispatch(['id' => 1]);

        $this->assertCount(1, ExampleUniqueSyncJob::$executed);
        $this->assertSame(1, $pushed);

        ExampleUniqueSyncJob::dispatch(['id' => 1]);

        $this->assertCount(2, ExampleUniqueSyncJob::$executed);
        $this->assertSame(2, $pushed);
    }

    /**
     * @return void
     */
    public function testSyncUniqueClaimReleasedAfterHandlerThrows(): void
    {
        $this->enableSync();
        $this->configureUniqueQueue();
        ExampleUniqueSyncJob::$behavior = 'throw';

        try {
            ExampleUniqueSyncJob::dispatch(['id' => 2]);
            $this->fail('Expected the handler exception to surface.');
        } catch (RuntimeException $exception) {
            $this->assertSame('unique sync job boom', $exception->getMessage());
        }

        $this->assertCount(1, ExampleUniqueSyncJob::$executed);

        ExampleUniqueSyncJob::$behavior = null;
        ExampleUniqueSyncJob::dispatch(['id' => 2]);

        $this->assertCount(2, ExampleUniqueSyncJob::$executed);
    }

    /**
     * @return void
     */
    public function testSyncUniqueAsyncEntryBlocksSyncDispatch(): void
    {
        $this->enableSync();
        $this->configureUniqueQueue();
        $pushed = 0;
        $this->countPushed($pushed);
        Cache::write(
            QueueManager::getUniqueId(ExampleUniqueSyncJob::class, 'execute', ['id' => 3], null),
            true,
            'Cake/Queue.queueUnique.default',
        );

        ExampleUniqueSyncJob::dispatch(['id' => 3]);

        $this->assertSame([], ExampleUniqueSyncJob::$executed);
        $this->assertSame(0, $pushed);
    }

    /**
     * @return void
     */
    public function testSyncUniqueClaimBlocksAsyncPushDuringExecution(): void
    {
        $this->enableSync();
        $this->configureUniqueQueue();
        $result = null;
        ExampleUniqueSyncJob::$executeHook = function () use (&$result): void {
            $result = QueueManager::push(ExampleUniqueSyncJob::class, ['id' => 4]);
        };

        try {
            ExampleUniqueSyncJob::dispatch(['id' => 4]);
        } finally {
            ExampleUniqueSyncJob::$executeHook = null;
        }

        $this->assertInstanceOf(DispatchResult::class, $result);
        $this->assertTrue($result->isSkipped());
        $this->assertCount(1, ExampleUniqueSyncJob::$executed);
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleUniqueSyncJob::class));
    }

    /**
     * @return void
     */
    public function testAsyncUniqueDuplicateDoesNotEmitPushed(): void
    {
        $this->configureUniqueQueue();
        $pushed = 0;
        $this->countPushed($pushed);

        ExampleUniqueSyncJob::dispatch(['id' => 5]);
        $this->assertJobQueued(ExampleUniqueSyncJob::class);

        ExampleUniqueSyncJob::dispatch(['id' => 5]);

        $this->assertSame(1, $pushed);
        $this->assertCount(1, $this->getQueuedJobsByClass(ExampleUniqueSyncJob::class));
        $this->assertSame([], ExampleUniqueSyncJob::$executed);
    }

    /**
     * @return void
     */
    public function testSyncRoundTripStampsReachConsumeMiddleware(): void
    {
        $this->enableSync();
        $activation = new ActivationMiddleware(
            new SkipMiddleware(true),
            static function (Envelope $envelope, Message $message): bool {
                return $envelope->getLastStamp(TestStamp::class) instanceof StampInterface;
            },
        );
        $this->configureQueueWith([
            'stampTypes' => ['TestStamp' => TestStamp::class],
            'consumeMiddleware' => [$activation],
        ]);

        ExampleSyncJob::dispatch(['id' => 21], ['stamps' => [new TestStamp('gate')]]);

        $this->assertSame([], ExampleSyncJob::$executed);

        ExampleSyncJob::dispatch(['id' => 22]);

        $this->assertCount(1, ExampleSyncJob::$executed);
        $this->assertSame(22, ExampleSyncJob::$executed[0]['id']);
    }

    /**
     * @return void
     */
    public function testSyncRoundTripUnknownStampSkipped(): void
    {
        $this->enableSync();
        $activation = new ActivationMiddleware(
            new SkipMiddleware(true),
            static function (Envelope $envelope, Message $message): bool {
                return $envelope->getLastStamp(TestStamp::class) instanceof StampInterface;
            },
        );
        $this->configureQueueWith([
            'consumeMiddleware' => [$activation],
        ]);

        ExampleSyncJob::dispatch(['id' => 23], ['stamps' => [new TestStamp('gate')]]);

        $this->assertCount(1, ExampleSyncJob::$executed);
        $this->assertSame(23, ExampleSyncJob::$executed[0]['id']);
    }

    /**
     * @return void
     */
    public function testSyncRoundTripMetadataTagsExpiresAndDtoClassReachHandler(): void
    {
        $this->enableSync();
        $this->configureUniqueQueue();

        ExampleUniqueSyncJob::dispatch(
            ['id' => 9, 'tags' => ['alpha']],
            [
                'metadata' => ['custom' => 'v'],
                'expires' => 120,
                'dtoClass' => stdClass::class,
            ],
        );

        $this->assertSame([['id' => 9]], ExampleUniqueSyncJob::$executed);
        $metadata = ExampleUniqueSyncJob::$lastMetadata ?? [];
        $this->assertSame('v', $metadata['custom'] ?? null);
        $tags = is_array($metadata['tags'] ?? null) ? $metadata['tags'] : [];
        $this->assertContains('alpha', $tags);
        $this->assertContains(ExampleUniqueSyncJob::class, $tags);
        $this->assertSame(120, ExampleUniqueSyncJob::$lastExpire);
        $this->assertSame(stdClass::class, ExampleUniqueSyncJob::$lastDtoClass);
    }

    /**
     * @return void
     */
    public function testSyncMetadataStampsKeyRejectedLikePush(): void
    {
        $this->enableSync();
        $pushed = 0;
        $this->countPushed($pushed);

        try {
            ExampleSyncJob::dispatch(['id' => 10], ['metadata' => ['stamps' => []]]);
            $this->fail('Expected InvalidArgumentException for reserved metadata key.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString(
                'must not contain a `stamps` key',
                $exception->getMessage(),
            );
        }

        $this->assertSame([], ExampleSyncJob::$executed);
        $this->assertSame(0, $pushed);
    }

    /**
     * @return void
     */
    public function testSyncSkipMiddlewareDropsSilently(): void
    {
        $this->enableSync();
        $this->configureQueueWith([
            'consumeMiddleware' => [new SkipMiddleware(true)],
        ]);

        ExampleSyncJob::dispatch(['id' => 11]);

        $this->assertSame([], ExampleSyncJob::$executed);
    }

    /**
     * @return void
     */
    public function testSyncReleaseMiddlewareThrowsSyncGuard(): void
    {
        $this->enableSync();
        $this->configureQueueWith([
            'consumeMiddleware' => [new ReleaseMiddleware(true, 30)],
        ]);

        try {
            ExampleSyncJob::dispatch(['id' => 12]);
            $this->fail('Expected the sync release guard to throw.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('sync mode', $exception->getMessage());
        }

        $this->assertSame([], ExampleSyncJob::$executed);
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleSyncJob::class));
    }

    /**
     * @return void
     */
    public function testSyncFailOnExceptionSurfacesOriginalException(): void
    {
        $this->enableSync();
        $this->configureQueueWith([
            'consumeMiddleware' => [new FailOnExceptionMiddleware([RuntimeException::class])],
        ]);
        ExampleSyncJob::$behavior = 'throw';

        try {
            ExampleSyncJob::dispatch(['id' => 13]);
            $this->fail('Expected the original handler exception.');
        } catch (RuntimeException $exception) {
            $this->assertSame('sync job boom', $exception->getMessage());
        }

        $this->assertCount(1, ExampleSyncJob::$executed);
    }

    /**
     * @return void
     */
    public function testSyncRateLimitedDropPolicyDropsSilently(): void
    {
        $this->enableSync();
        Cache::setConfig('test_sync_rate', [
            'className' => 'Array',
            'prefix' => 'test_sync_rate_',
        ]);

        try {
            $middleware = (new RateLimitedMiddleware('sync-api', 'test_sync_rate'))
                ->setLimiter(
                    'sync-api',
                    static fn(Envelope $envelope, Message $message): Limit => new Limit('sync-key', 1, 60),
                )
                ->disableRelease();
            $this->configureQueueWith([
                'consumeMiddleware' => [$middleware],
            ]);

            ExampleSyncJob::dispatch(['id' => 14]);
            ExampleSyncJob::dispatch(['id' => 15]);

            $this->assertCount(1, ExampleSyncJob::$executed);
            $this->assertSame(14, ExampleSyncJob::$executed[0]['id']);
        } finally {
            Cache::drop('test_sync_rate');
        }
    }

    /**
     * @return void
     */
    public function testSyncWithoutOverlappingContentionThrowsAndDropPolicyDrops(): void
    {
        $this->enableSync();
        Lock::setConfig('test_sync_overlap', [
            'className' => FileLockEngine::class,
            'path' => TMP . 'locks_sync_overlap_test' . DS,
            'prefix' => 'sync_overlap_test_',
        ]);
        $middleware = new WithoutOverlappingMiddleware('email', 30, 60, 'test_sync_overlap');
        $held = Lock::acquire(
            $middleware->lockKeyFor(ExampleSyncJob::class),
            60,
            'test_sync_overlap',
        );
        $this->assertNotNull($held);

        try {
            $this->configureQueueWith([
                'consumeMiddleware' => [$middleware],
            ]);

            try {
                ExampleSyncJob::dispatch(['id' => 16]);
                $this->fail('Expected the sync release guard to throw.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('sync mode', $exception->getMessage());
            }

            $this->assertSame([], ExampleSyncJob::$executed);

            $dropMiddleware = (new WithoutOverlappingMiddleware('email', 30, 60, 'test_sync_overlap'))
                ->disableRelease();
            $this->configureQueueWith([
                'consumeMiddleware' => [$dropMiddleware],
            ]);

            ExampleSyncJob::dispatch(['id' => 17]);

            $this->assertSame([], ExampleSyncJob::$executed);
        } finally {
            $held->release();
            Lock::drop('test_sync_overlap');
            Lock::setRegistry(new LockRegistry());
        }
    }

    /**
     * @return void
     */
    public function testSyncThrottlesThrownFailureSurfacesOriginalException(): void
    {
        $this->enableSync();
        Cache::setConfig('test_sync_throttle', [
            'className' => 'Array',
            'prefix' => 'test_sync_throttle_',
        ]);

        try {
            $this->configureQueueWith([
                'consumeMiddleware' => [new ThrottlesExceptionsMiddleware(10, 600, 'test_sync_throttle')],
            ]);
            ExampleSyncJob::$behavior = 'throw';

            // The park's sync guard is contained by the bus middleware
            // (logged, converted to a requeue outcome preserving the
            // original failure), so the caller sees the job's own
            // exception, not the guard's.
            try {
                ExampleSyncJob::dispatch(['id' => 18]);
                $this->fail('Expected the job exception to surface.');
            } catch (RuntimeException $exception) {
                $this->assertSame('sync job boom', $exception->getMessage());
            }

            $this->assertCount(1, ExampleSyncJob::$executed);
        } finally {
            Cache::drop('test_sync_throttle');
        }
    }

    /**
     * Configured listeners using Cake's array handler forms (config with
     * `callable`/`priority`, array callable, bare Closure) must be invoked
     * in sync mode exactly like on the worker path, with `sync => true`
     * already marked even when their priority beats the Cake default.
     *
     * @return void
     */
    public function testSyncArrayFormListenerRecordsSyncEvents(): void
    {
        $this->enableSync();
        QueueManager::drop('default');
        QueueManager::setConfig('default', [
            'url' => 'null:',
            'queue' => 'default',
            'listener' => ArrayFormProcessorListener::class,
        ]);

        ExampleSyncJob::dispatch(['id' => 41]);

        $names = array_column(ArrayFormProcessorListener::$events, 'name');
        $this->assertContains('Processor.message.seen', $names);
        $this->assertContains('Processor.message.start', $names);
        $this->assertContains('Processor.message.success', $names);
        foreach (ArrayFormProcessorListener::$events as $event) {
            $this->assertTrue($event['sync']);
        }

        $this->assertCount(1, ExampleSyncJob::$executed);
    }

    /**
     * Global (static instance) `Processor.message.*` listeners fire
     * exactly once per event in sync mode, even with a configured
     * listener present: the delegate invokes only the configured
     * listener's local handlers, globals stay owned by the outer bus
     * dispatch.
     *
     * @return void
     */
    public function testSyncGlobalListenersFireOnceWithConfiguredListener(): void
    {
        $this->enableSync();
        $this->configureQueueWith(['listener' => ArrayFormProcessorListener::class]);

        $globalStarts = 0;
        $onGlobal = static function () use (&$globalStarts): void {
            $globalStarts++;
        };
        EventManager::instance()->on('Processor.message.start', $onGlobal);

        try {
            ExampleSyncJob::dispatch(['id' => 59]);
        } finally {
            EventManager::instance()->off('Processor.message.start', $onGlobal);
        }

        $this->assertSame(1, $globalStarts);
        $this->assertCount(1, ExampleSyncJob::$executed);
        $this->assertNotSame([], ArrayFormProcessorListener::$events);
    }

    /**
     * A stale holder whose claim expired and was reclaimed must not delete
     * the successor's claim when it finishes.
     *
     * @return void
     */
    public function testSyncUniqueClaimSurvivesStaleHolderFinish(): void
    {
        $this->enableSync();
        $this->configureUniqueQueue();
        $pushed = 0;
        $this->countPushed($pushed);
        $uniqueId = QueueManager::getUniqueId(ExampleUniqueSyncJob::class, 'execute', ['id' => 42], null);
        $uniqueCacheKey = 'Cake/Queue.queueUnique.default';
        ExampleUniqueSyncJob::$executeHook = static function () use ($uniqueId, $uniqueCacheKey): void {
            Cache::delete($uniqueId, $uniqueCacheKey);
            Cache::add($uniqueId, 'successor-holder', $uniqueCacheKey);
        };

        try {
            ExampleUniqueSyncJob::dispatch(['id' => 42]);
        } finally {
            ExampleUniqueSyncJob::$executeHook = null;
        }

        $this->assertCount(1, ExampleUniqueSyncJob::$executed);
        $this->assertSame('successor-holder', Cache::read($uniqueId, $uniqueCacheKey));

        ExampleUniqueSyncJob::dispatch(['id' => 42]);

        $this->assertCount(1, ExampleUniqueSyncJob::$executed);
        $this->assertSame(1, $pushed);
    }

    /**
     * Payload `then`/`catch` callbacks and the `failed()` hook run in sync
     * mode through `CallbackProcessor`, and the original exception reaches
     * the caller.
     *
     * @return void
     */
    public function testSyncCallbackThenCatchAndFailedHook(): void
    {
        $this->enableSync();
        QueueManager::drop('default');
        QueueManager::setConfig('default', [
            'url' => 'null:',
            'queue' => 'default',
            'processor' => CallbackProcessor::class,
        ]);

        ExampleCallbackSerializerJob::dispatch([
            'id' => 43,
            'then' => ['then-packed'],
            'catch' => ['catch-packed'],
        ]);

        $this->assertSame(['serializer-job-response'], ExampleCallbackSerializerJob::$thenCalls);
        $this->assertSame([], ExampleCallbackSerializerJob::$catchCalls);
        $this->assertSame([], ExampleCallbackSerializerJob::$failedCalls);

        ExampleCallbackSerializerJob::$behavior = 'throw';
        try {
            ExampleCallbackSerializerJob::dispatch([
                'id' => 44,
                'then' => ['then-packed'],
                'catch' => ['catch-packed'],
            ]);
            $this->fail('Expected the original handler exception.');
        } catch (RuntimeException $exception) {
            $this->assertSame('serializer job boom', $exception->getMessage());
        }

        $this->assertCount(1, ExampleCallbackSerializerJob::$catchCalls);
        $this->assertCount(1, ExampleCallbackSerializerJob::$failedCalls);
        $this->assertSame(
            ExampleCallbackSerializerJob::$failedCalls[0]['exception'],
            ExampleCallbackSerializerJob::$catchCalls[0],
        );
    }

    /**
     * An `Error` (not just an `Exception`) reaches the caller unchanged and
     * the unique claim is still released.
     *
     * @return void
     */
    public function testSyncUniqueClaimReleasedAfterTypeError(): void
    {
        $this->enableSync();
        $this->configureUniqueQueue();
        ExampleUniqueSyncJob::$behavior = 'type-error';

        try {
            ExampleUniqueSyncJob::dispatch(['id' => 45]);
            $this->fail('Expected the handler TypeError to surface.');
        } catch (TypeError $error) {
            $this->assertSame('unique sync job type boom', $error->getMessage());
        }

        $this->assertCount(1, ExampleUniqueSyncJob::$executed);

        ExampleUniqueSyncJob::$behavior = null;
        ExampleUniqueSyncJob::dispatch(['id' => 45]);

        $this->assertCount(2, ExampleUniqueSyncJob::$executed);
    }

    /**
     * Unique identity follows `QueueManager::getUniqueId()`: payload key
     * order does not matter (a reversed-order nested dispatch is a
     * duplicate), but `1` and `'1'` are distinct identities.
     *
     * @return void
     */
    public function testSyncUniqueIdentityKeyOrderAndTypes(): void
    {
        $this->enableSync();
        $this->configureUniqueQueue();
        $fired = false;
        ExampleUniqueSyncJob::$executeHook = static function () use (&$fired): void {
            if ($fired) {
                return;
            }
            $fired = true;
            ExampleUniqueSyncJob::dispatch(['b' => 2, 'a' => 1]);
        };

        try {
            ExampleUniqueSyncJob::dispatch(['a' => 1, 'b' => 2]);
        } finally {
            ExampleUniqueSyncJob::$executeHook = null;
        }

        $this->assertCount(1, ExampleUniqueSyncJob::$executed);

        ExampleUniqueSyncJob::dispatch(['a' => '1', 'b' => 2]);

        $this->assertCount(2, ExampleUniqueSyncJob::$executed);

        ExampleUniqueSyncJob::dispatch(['a' => 1, 'b' => 2]);

        $this->assertCount(3, ExampleUniqueSyncJob::$executed);
    }

    /**
     * With the listener attached while sync was on and sync then toggled
     * off at runtime, a throwing `suppressSync()` must not break the
     * now-async dispatch.
     *
     * @return void
     */
    public function testThrowingSuppressDoesNotBreakAsyncWhenGlobalOffAtRuntime(): void
    {
        $this->enableSync();
        Configure::write('CrustumQueue.sync', false);

        ExampleThrowingSuppressSyncJob::dispatch(['id' => 46]);

        $this->assertJobQueued(ExampleThrowingSuppressSyncJob::class);
        $this->assertSame([], ExampleThrowingSuppressSyncJob::$executed);
    }

    /**
     * Enabling sync at runtime after bootstrap attaches the listener
     * lazily on dispatch instead of silently staying async.
     *
     * @return void
     */
    public function testRuntimeSyncEnableAttachesLazilyOnDispatch(): void
    {
        EventManager::instance()->off('Crustum/Queue.Job.pending');
        Configure::write('CrustumQueue.sync', true);

        ExampleSyncJob::dispatch(['id' => 47]);

        $this->assertCount(1, ExampleSyncJob::$executed);
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleSyncJob::class));
    }

    /**
     * A non-unique job re-dispatching itself from `execute()` runs the
     * nested copies in-process in sync mode (recursion), depth-capped by
     * the job itself; nothing is enqueued.
     *
     * @return void
     */
    public function testSyncSelfRedispatchRunsNested(): void
    {
        $this->enableSync();
        ExampleSelfRedispatchSyncJob::$maxDepth = 3;

        ExampleSelfRedispatchSyncJob::dispatch(['depth' => 0]);

        $this->assertSame([0, 1, 2, 3], ExampleSelfRedispatchSyncJob::$depths);
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleSelfRedispatchSyncJob::class));
    }

    /**
     * A throwing `Job.pushed` listener prevents sync execution (unlike
     * async, where the job is already queued), but the unique claim is
     * released so a later dispatch runs.
     *
     * @return void
     */
    public function testSyncPushedListenerThrowPreventsExecutionAndReleasesClaim(): void
    {
        $this->enableSync();
        $this->configureUniqueQueue();
        $shouldThrow = true;
        EventManager::instance()->on(
            'Crustum/Queue.Job.pushed',
            static function () use (&$shouldThrow): void {
                if ($shouldThrow) {
                    throw new RuntimeException('pushed listener boom');
                }
            },
        );

        try {
            ExampleUniqueSyncJob::dispatch(['id' => 48]);
            $this->fail('Expected the pushed listener exception to surface.');
        } catch (RuntimeException $exception) {
            $this->assertSame('pushed listener boom', $exception->getMessage());
        }

        $this->assertSame([], ExampleUniqueSyncJob::$executed);
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleUniqueSyncJob::class));

        $shouldThrow = false;
        ExampleUniqueSyncJob::dispatch(['id' => 48]);

        $this->assertCount(1, ExampleUniqueSyncJob::$executed);
    }

    /**
     * Malformed handler entries fail loudly in sync mode, like
     * Cake's attach path on the worker, instead of being silently
     * dropped while the job executes.
     *
     * @return void
     */
    public function testSyncInvalidListenerFormsFailLoudly(): void
    {
        $this->enableSync();
        $forms = [
            'config without callable' => ['priority' => 5],
            'non-callable config value' => ['callable' => 12345],
            'unknown class callable' => ['callable' => ['NoSuchClassXYZ', 'meth']],
            'null callable' => ['callable' => null],
            'invalid list entry' => [12345, 'record'],
            'non-callable object list entry' => [new stdClass(), 'record'],
        ];

        foreach ($forms as $label => $form) {
            ExampleSyncJob::$executed = [];
            $listener = new class ($form) implements EventListenerInterface {
                /**
                 * @param mixed $form Handler definition under test
                 */
                public function __construct(
                    private mixed $form,
                ) {
                }

                /**
                 * @return array<string, mixed>
                 */
                public function implementedEvents(): array
                {
                    return ['Processor.message.start' => $this->form];
                }

                /**
                 * @param \Cake\Event\EventInterface<object> $event Event
                 * @return void
                 */
                public function record(EventInterface $event): void
                {
                }
            };
            $this->configureQueueWith(['listener' => $listener]);

            try {
                ExampleSyncJob::dispatch(['id' => 50]);
                $this->fail("Expected InvalidArgumentException for {$label}.");
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString($listener::class, $exception->getMessage(), $label);
            }

            $this->assertSame([], ExampleSyncJob::$executed, $label);
        }
    }

    /**
     * The composite delegate dispatches through a real Cake
     * `EventManager`: `stopPropagation()` and `setResult(false)`
     * stop later handlers, exactly like on the worker.
     *
     * @return void
     */
    public function testSyncListenerStopPropagationAndFalseResultStopLaterHandlers(): void
    {
        $this->enableSync();

        foreach ([false, true] as $useSetResult) {
            ExampleSyncJob::$executed = [];
            $listener = new class ($useSetResult) implements EventListenerInterface {
                /**
                 * @var list<string>
                 */
                public array $labels = [];

                /**
                 * @param bool $useSetResult Whether `stopper` sets result false instead of stopping explicitly
                 */
                public function __construct(
                    private bool $useSetResult,
                ) {
                }

                /**
                 * @return array<string, mixed>
                 */
                public function implementedEvents(): array
                {
                    return ['Processor.message.start' => ['stopper', 'after']];
                }

                /**
                 * @param \Cake\Event\EventInterface<object> $event Event
                 * @return mixed
                 */
                public function stopper(EventInterface $event): mixed
                {
                    $this->labels[] = 'stopper';
                    if ($this->useSetResult) {
                        $event->setResult(false);

                        return null;
                    }
                    $event->stopPropagation();

                    return null;
                }

                /**
                 * @param \Cake\Event\EventInterface<object> $event Event
                 * @return void
                 */
                public function after(EventInterface $event): void
                {
                    $this->labels[] = 'after';
                }
            };
            $this->configureQueueWith(['listener' => $listener]);

            ExampleSyncJob::dispatch(['id' => 51]);

            $this->assertSame(['stopper'], $listener->labels, $useSetResult ? 'setResult(false)' : 'stopPropagation');
            $this->assertCount(1, ExampleSyncJob::$executed);
        }
    }

    /**
     * Handlers receive the spread event data after the event, like
     * `EventManager::_callListener()` on the worker: the message and
     * the `sync` flag both arrive as extra arguments.
     *
     * @return void
     */
    public function testSyncListenerReceivesSpreadEventData(): void
    {
        $this->enableSync();
        $listener = new class implements EventListenerInterface {
            /**
             * @var list<mixed>
             */
            public array $args = [];

            /**
             * @return array<string, mixed>
             */
            public function implementedEvents(): array
            {
                return ['Processor.message.start' => 'record'];
            }

            /**
             * @param \Cake\Event\EventInterface<object> $event Event
             * @param mixed ...$args Spread event data values
             * @return void
             */
            public function record(EventInterface $event, mixed ...$args): void
            {
                $this->args = $args;
            }
        };
        $this->configureQueueWith(['listener' => $listener]);

        ExampleSyncJob::dispatch(['id' => 52]);

        $this->assertCount(1, ExampleSyncJob::$executed);
        $this->assertNotSame([], $listener->args);
        $this->assertTrue(in_array(true, $listener->args, true));
        $this->assertTrue(
            array_any($listener->args, static fn(mixed $arg): bool => $arg instanceof Message),
        );
    }

    /**
     * Priority order is exact (not just presence), bare single
     * Closure entries and handler lists run in order, and instance
     * listeners are accepted — all with `sync => true` already marked.
     *
     * @return void
     */
    public function testSyncListenerPriorityOrderBareFormsAndInstance(): void
    {
        $this->enableSync();
        $this->configureQueueWith(['listener' => ListenerContractProcessorListener::class]);

        ExampleSyncJob::dispatch(['id' => 53]);

        $byEvent = static fn(string $name): array => array_values(array_map(
            static fn(array $row): string => $row['label'],
            array_filter(ListenerContractProcessorListener::$events, static fn(array $row): bool => $row['name'] === $name),
        ));
        $this->assertSame(['p1', 'p10', 'p20'], $byEvent('Processor.message.start'));
        $this->assertSame(['bare-closure'], $byEvent('Processor.message.seen'));
        $this->assertSame(['closure', 'record'], $byEvent('Processor.message.success'));
        foreach (ListenerContractProcessorListener::$events as $row) {
            $this->assertTrue($row['sync']);
        }

        ListenerContractProcessorListener::reset();
        $this->configureQueueWith(['listener' => new ListenerContractProcessorListener()]);

        ExampleSyncJob::dispatch(['id' => 54]);

        $this->assertNotSame([], ListenerContractProcessorListener::$events);
        foreach (ListenerContractProcessorListener::$events as $row) {
            $this->assertTrue($row['sync']);
        }
        $this->assertCount(2, ExampleSyncJob::$executed);
    }

    /**
     * The exact throwables thrown by the job (Exception and Error)
     * and by a custom processor's `process()` reach the sync caller
     * as the same instances.
     *
     * @return void
     */
    public function testSyncExceptionIdentityIsPreserved(): void
    {
        $this->enableSync();
        ExampleSyncJob::$behavior = 'throw';

        $stored = new RuntimeException('stored boom');
        ExampleSyncJob::$throwable = $stored;
        try {
            ExampleSyncJob::dispatch(['id' => 55]);
            $this->fail('Expected the stored exception to surface.');
        } catch (RuntimeException $caught) {
            $this->assertSame($stored, $caught);
        }

        $storedError = new TypeError('stored type boom');
        ExampleSyncJob::$throwable = $storedError;
        try {
            ExampleSyncJob::dispatch(['id' => 56]);
            $this->fail('Expected the stored TypeError to surface.');
        } catch (TypeError $caught) {
            $this->assertSame($storedError, $caught);
        }

        ExampleSyncJob::$throwable = null;
        ExampleSyncJob::$behavior = null;
        $storedProcessor = new RuntimeException('processor boom');
        InstanceThrowingProcessor::$toThrow = $storedProcessor;
        $this->configureQueueWith(['processor' => InstanceThrowingProcessor::class]);
        ExampleSyncJob::$executed = [];

        try {
            ExampleSyncJob::dispatch(['id' => 57]);
            $this->fail('Expected the processor exception to surface.');
        } catch (RuntimeException $caught) {
            $this->assertSame($storedProcessor, $caught);
        }

        $this->assertSame([], ExampleSyncJob::$executed);
    }

    /**
     * A processor configured as an instance fails with a message that
     * says a class-string is required, not the misleading
     * must-implement wording.
     *
     * @return void
     */
    public function testSyncProcessorInstanceConfigMessageNamesClassStringRequirement(): void
    {
        $this->enableSync();
        $this->configureQueueWith(['processor' => new NoArgRecordingProcessor()]);

        try {
            ExampleSyncJob::dispatch(['id' => 58]);
            $this->fail('Expected the processor instance config to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('must be a class-string', $exception->getMessage());
        }

        $this->assertSame([], ExampleSyncJob::$executed);
    }

    /**
     * The `stamps` dispatch option is validated like async push,
     * before `pushed` and before execution.
     *
     * @return void
     */
    public function testSyncStampsOptionValidation(): void
    {
        $this->enableSync();
        $pushed = 0;
        $this->countPushed($pushed);

        $cases = [
            ['stamps' => [new stdClass()]],
            ['stamps' => 'nope'],
            ['stamps' => [new ReceivedStamp('test')]],
        ];

        foreach ($cases as $index => $overrides) {
            try {
                ExampleSyncJob::dispatch(['id' => 60 + $index], $overrides);
                $this->fail('Expected InvalidArgumentException for stamps case ' . $index);
            } catch (InvalidArgumentException) {
                $this->assertSame([], ExampleSyncJob::$executed);
            }
        }

        $this->assertSame(0, $pushed);
    }

    /**
     * Lazy lifecycle edges: runtime enable attaches exactly once on
     * trait dispatch, toggling off afterwards stays async with the
     * listener attached, `dispatchLater(..., 0)` runs sync, and a
     * direct `QueueManager::push()` after runtime enable stays queued.
     *
     * @return void
     */
    public function testSyncLazyLifecycleEdges(): void
    {
        $syncListenerCount = static function (): int {
            $count = 0;
            foreach (EventManager::instance()->listeners('Crustum/Queue.Job.pending') as $entry) {
                $callable = $entry['callable'] ?? null;
                if (is_array($callable) && ($callable[0] ?? null) instanceof SyncDispatchListener) {
                    $count++;
                } elseif ($callable instanceof Closure) {
                    $reflection = new ReflectionFunction($callable);
                    if ($reflection->getClosureScopeClass()?->name === SyncDispatchListener::class) {
                        $count++;
                    }
                }
            }

            return $count;
        };

        EventManager::instance()->off('Crustum/Queue.Job.pending');
        Configure::write('CrustumQueue.sync', true);
        $this->assertSame(0, $syncListenerCount());

        ExampleSyncJob::dispatch(['id' => 61]);
        ExampleSyncJob::dispatch(['id' => 62]);
        $this->assertCount(2, ExampleSyncJob::$executed);
        $this->assertSame(1, $syncListenerCount());

        Configure::write('CrustumQueue.sync', false);
        ExampleSyncJob::dispatch(['id' => 63]);
        $this->assertCount(2, ExampleSyncJob::$executed);
        $this->assertJobQueued(ExampleSyncJob::class);
        $this->assertSame(1, $syncListenerCount());

        Configure::write('CrustumQueue.sync', true);
        ExampleSyncJob::dispatchLater(['id' => 64], 0);
        $this->assertCount(3, ExampleSyncJob::$executed);

        EventManager::instance()->off('Crustum/Queue.Job.pending');
        QueueManager::push([ExampleSyncJob::class, 'execute'], ['id' => 65]);
        $this->assertCount(3, ExampleSyncJob::$executed);
        $this->assertSame(0, $syncListenerCount());
    }

    /**
     * An explicit top-level `null` handler is malformed, unlike a
     * missing event key: it fails loudly before `pushed` and execution.
     *
     * @return void
     */
    public function testSyncExplicitNullHandlerFailsBeforePushedAndExecution(): void
    {
        $this->enableSync();
        $pushed = 0;
        $this->countPushed($pushed);
        $listener = $this->listenerWithEvents(['Processor.message.start' => null]);
        $this->configureQueueWith(['listener' => $listener]);

        try {
            ExampleSyncJob::dispatch(['id' => 70]);
            $this->fail('Expected InvalidArgumentException for an explicit null handler.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString($listener::class, $exception->getMessage());
        }

        $this->assertSame(0, $pushed);
        $this->assertSame([], ExampleSyncJob::$executed);
        $this->assertJobNotQueued(ExampleSyncJob::class);
    }

    /**
     * Malformed entries on events that never fire for a successful job
     * are validated at attach, before `pushed` and execution.
     *
     * @return void
     */
    public function testSyncMalformedUnfiredHandlersFailBeforePushedAndExecution(): void
    {
        $this->enableSync();
        $pushed = 0;
        $this->countPushed($pushed);
        $listener = $this->listenerWithEvents([
            'Processor.message.failure' => 12345,
            'Custom.never.dispatched' => ['callable' => 12345],
        ]);
        $this->configureQueueWith(['listener' => $listener]);

        try {
            ExampleSyncJob::dispatch(['id' => 71]);
            $this->fail('Expected InvalidArgumentException for a malformed failure handler.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString($listener::class, $exception->getMessage());
        }

        $this->assertSame(0, $pushed);
        $this->assertSame([], ExampleSyncJob::$executed);
        $this->assertJobNotQueued(ExampleSyncJob::class);
    }

    /**
     * A malformed `Processor.message.success` handler fails before
     * execution, not after the job already ran.
     *
     * @return void
     */
    public function testSyncMalformedSuccessHandlerFailsBeforePushedAndExecution(): void
    {
        $this->enableSync();
        $pushed = 0;
        $this->countPushed($pushed);
        $listener = $this->listenerWithEvents(['Processor.message.success' => 12345]);
        $this->configureQueueWith(['listener' => $listener]);

        try {
            ExampleSyncJob::dispatch(['id' => 72]);
            $this->fail('Expected InvalidArgumentException for a malformed success handler.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString($listener::class, $exception->getMessage());
        }

        $this->assertSame(0, $pushed);
        $this->assertSame([], ExampleSyncJob::$executed);
        $this->assertJobNotQueued(ExampleSyncJob::class);
    }

    /**
     * A malformed `Processor.message.exception` handler surfaces as a
     * configuration error before execution, so it cannot mask the
     * job's own exception (the job never runs).
     *
     * @return void
     */
    public function testSyncMalformedExceptionHandlerFailsBeforeExecutionWithoutMaskingJobException(): void
    {
        $this->enableSync();
        $pushed = 0;
        $this->countPushed($pushed);
        ExampleSyncJob::$behavior = 'throw';
        $stored = new RuntimeException('job boom should not run');
        ExampleSyncJob::$throwable = $stored;
        $listener = $this->listenerWithEvents(['Processor.message.exception' => 12345]);
        $this->configureQueueWith(['listener' => $listener]);

        try {
            ExampleSyncJob::dispatch(['id' => 73]);
            $this->fail('Expected InvalidArgumentException for a malformed exception handler.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString($listener::class, $exception->getMessage());
            $this->assertStringNotContainsString('job boom should not run', $exception->getMessage());
            $this->assertNotSame($stored, $exception);
        }

        ExampleSyncJob::$behavior = null;
        ExampleSyncJob::$throwable = null;
        $this->assertSame(0, $pushed);
        $this->assertSame([], ExampleSyncJob::$executed);
    }

    /**
     * A self-referencing malformed handler fails loudly at Cake attach
     * without any rendering warning (Cake never exports the handler).
     *
     * @return void
     */
    public function testSyncSelfReferencingMalformedHandlerFailsWithoutWarning(): void
    {
        $this->enableSync();
        $listener = new class implements EventListenerInterface {
            /**
             * @var mixed
             */
            public mixed $form = null;

            /**
             * @return array<string, mixed>
             */
            public function implementedEvents(): array
            {
                return ['Processor.message.start' => $this->form];
            }

            /**
             * @param \Cake\Event\EventInterface<object> $event Event
             * @return void
             */
            public function record(EventInterface $event): void
            {
            }
        };
        $listener->form = [$listener, 'record'];
        $this->configureQueueWith(['listener' => $listener]);

        $warnings = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$warnings): bool {
            $warnings[] = $errstr;

            return true;
        });
        try {
            ExampleSyncJob::dispatch(['id' => 74]);
            $this->fail('Expected InvalidArgumentException for a self-referencing handler.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString($listener::class, $exception->getMessage());
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $warnings);
        $this->assertSame([], ExampleSyncJob::$executed);
    }

    /**
     * A handler calling `$event->setResult(false)` stops later
     * handlers, exactly like a `false` return.
     *
     * @return void
     */
    public function testSyncListenerSetResultFalseStopsLaterHandlers(): void
    {
        $this->enableSync();
        $listener = new class implements EventListenerInterface {
            /**
             * @var list<string>
             */
            public array $labels = [];

            /**
             * @return array<string, mixed>
             */
            public function implementedEvents(): array
            {
                return ['Processor.message.start' => ['stopper', 'after']];
            }

            /**
             * @param \Cake\Event\EventInterface<object> $event Event
             * @return mixed
             */
            public function stopper(EventInterface $event): mixed
            {
                $this->labels[] = 'stopper';
                $event->setResult(false);

                return null;
            }

            /**
             * @param \Cake\Event\EventInterface<object> $event Event
             * @return void
             */
            public function after(EventInterface $event): void
            {
                $this->labels[] = 'after';
            }
        };
        $this->configureQueueWith(['listener' => $listener]);

        ExampleSyncJob::dispatch(['id' => 75]);

        $this->assertSame(['stopper'], $listener->labels);
        $this->assertCount(1, ExampleSyncJob::$executed);
    }

    /**
     * Equal-priority handlers keep declaration order (stable sort):
     * `a`(p10), `b`(default), `c`(p1), `d`(p10) run as `c,a,b,d`.
     *
     * @return void
     */
    public function testSyncListenerEqualPriorityHandlersKeepDeclarationOrder(): void
    {
        $this->enableSync();
        $listener = new class implements EventListenerInterface {
            /**
             * @var list<string>
             */
            public array $labels = [];

            /**
             * @return array<string, mixed>
             */
            public function implementedEvents(): array
            {
                return [
                    'Processor.message.start' => [
                        ['callable' => 'recordA', 'priority' => 10],
                        'recordB',
                        ['callable' => 'recordC', 'priority' => 1],
                        ['callable' => 'recordD', 'priority' => 10],
                    ],
                ];
            }

            /**
             * @param \Cake\Event\EventInterface<object> $event Event
             * @return void
             */
            public function recordA(EventInterface $event): void
            {
                $this->labels[] = 'a';
            }

            /**
             * @param \Cake\Event\EventInterface<object> $event Event
             * @return void
             */
            public function recordB(EventInterface $event): void
            {
                $this->labels[] = 'b';
            }

            /**
             * @param \Cake\Event\EventInterface<object> $event Event
             * @return void
             */
            public function recordC(EventInterface $event): void
            {
                $this->labels[] = 'c';
            }

            /**
             * @param \Cake\Event\EventInterface<object> $event Event
             * @return void
             */
            public function recordD(EventInterface $event): void
            {
                $this->labels[] = 'd';
            }
        };
        $this->configureQueueWith(['listener' => $listener]);

        ExampleSyncJob::dispatch(['id' => 76]);

        $this->assertSame(['c', 'a', 'b', 'd'], $listener->labels);
        $this->assertCount(1, ExampleSyncJob::$executed);
    }

    /**
     * Handlers on `Processor.message.exception` receive the spread
     * data in exact Cake order `(Message, Throwable, int, bool)`,
     * satisfying required typed parameters.
     *
     * @return void
     */
    public function testSyncExceptionListenerReceivesExactSpreadOrder(): void
    {
        $this->enableSync();
        ExampleSyncJob::$behavior = 'throw';
        $stored = new RuntimeException('spread job boom');
        ExampleSyncJob::$throwable = $stored;
        $listener = new class implements EventListenerInterface {
            /**
             * @var list<mixed>
             */
            public array $args = [];

            /**
             * @return array<string, mixed>
             */
            public function implementedEvents(): array
            {
                return ['Processor.message.exception' => 'recordException'];
            }

            /**
             * @param \Cake\Event\EventInterface<object> $event Event
             * @param \Cake\Queue\Job\Message $message Job message
             * @param \Throwable $exception Job exception
             * @param int $duration Duration in milliseconds
             * @param bool $sync Sync marker
             * @return void
             */
            public function recordException(
                EventInterface $event,
                Message $message,
                Throwable $exception,
                int $duration,
                bool $sync,
            ): void {
                $this->args = [$message, $exception, $duration, $sync];
            }
        };
        $this->configureQueueWith(['listener' => $listener]);

        try {
            ExampleSyncJob::dispatch(['id' => 77]);
            $this->fail('Expected the stored job exception to surface.');
        } catch (RuntimeException $caught) {
            $this->assertSame($stored, $caught);
        }

        ExampleSyncJob::$behavior = null;
        ExampleSyncJob::$throwable = null;
        $this->assertCount(1, ExampleSyncJob::$executed);
        $this->assertCount(4, $listener->args);
        $this->assertInstanceOf(Message::class, $listener->args[0]);
        $this->assertSame($stored, $listener->args[1]);
        $this->assertIsInt($listener->args[2]);
        $this->assertTrue($listener->args[3]);
    }

    /**
     * A non-numeric priority follows Cake exactly: Cake accepts string
     * priorities and its priority sort places `'high'` after the
     * numeric priorities (p5, then default 10, then `'high'`).
     *
     * @return void
     */
    public function testSyncListenerNonNumericPriorityMatchesCakeOrdering(): void
    {
        $this->enableSync();
        $listener = new class implements EventListenerInterface {
            /**
             * @var list<string>
             */
            public array $labels = [];

            /**
             * @return array<string, mixed>
             */
            public function implementedEvents(): array
            {
                return [
                    'Processor.message.start' => [
                        ['callable' => 'recordHigh', 'priority' => 'high'],
                        ['callable' => 'recordP5', 'priority' => 5],
                        'recordDefault',
                    ],
                ];
            }

            /**
             * @param \Cake\Event\EventInterface<object> $event Event
             * @return void
             */
            public function recordHigh(EventInterface $event): void
            {
                $this->labels[] = 'high';
            }

            /**
             * @param \Cake\Event\EventInterface<object> $event Event
             * @return void
             */
            public function recordP5(EventInterface $event): void
            {
                $this->labels[] = 'p5';
            }

            /**
             * @param \Cake\Event\EventInterface<object> $event Event
             * @return void
             */
            public function recordDefault(EventInterface $event): void
            {
                $this->labels[] = 'default';
            }
        };
        $this->configureQueueWith(['listener' => $listener]);

        ExampleSyncJob::dispatch(['id' => 80]);

        $this->assertSame(['p5', 'default', 'high'], $listener->labels);
        $this->assertCount(1, ExampleSyncJob::$executed);
    }

    /**
     * Negative delay downstream-rejects in both modes: the resolver
     * treats it as sync-eligible, then `Dispatch` validation throws
     * before execution and before anything is queued.
     *
     * @return void
     */
    public function testDispatchLaterNegativeDelayThrowsInBothModes(): void
    {
        $this->enableSync();

        try {
            ExampleSyncJob::dispatchLater(['id' => 81], -5);
            $this->fail('Expected InvalidArgumentException for negative delay in sync mode.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString(
                'Dispatch `delay` must be null or a non-negative integer.',
                $exception->getMessage(),
            );
        }

        $this->assertSame([], ExampleSyncJob::$executed);
        $this->assertJobNotQueued(ExampleSyncJob::class);

        Configure::write('CrustumQueue.sync', false);

        try {
            ExampleSyncJob::dispatchLater(['id' => 82], -5);
            $this->fail('Expected InvalidArgumentException for negative delay in async mode.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString(
                'Dispatch `delay` must be null or a non-negative integer.',
                $exception->getMessage(),
            );
        }

        $this->assertSame([], ExampleSyncJob::$executed);
        $this->assertJobNotQueued(ExampleSyncJob::class);
    }

    /**
     * A stateful `implementedEvents()` map is consulted once, at the
     * fresh-manager attach: the composite derives its event names
     * from that snapshot, so a second-call map naming
     * `Processor.message.success` never takes effect.
     *
     * @return void
     */
    public function testSyncStatefulImplementedEventsMapIsReadOnceAtAttachForProcessorEvent(): void
    {
        $this->enableSync();
        $listener = new class implements EventListenerInterface {
            public int $calls = 0;
            /**
             * @var list<string>
             */
            public array $labels = [];

            /**
             * @return array<string, string>
             */
            public function implementedEvents(): array
            {
                $this->calls++;
                if ($this->calls === 1) {
                    return ['Processor.message.start' => 'recordStart'];
                }

                return ['Processor.message.success' => 'recordSuccess'];
            }

            /**
             * @param \Cake\Event\EventInterface<object> $event Event
             * @return void
             */
            public function recordStart(EventInterface $event): void
            {
                $this->labels[] = 'start';
            }

            /**
             * @param \Cake\Event\EventInterface<object> $event Event
             * @return void
             */
            public function recordSuccess(EventInterface $event): void
            {
                $this->labels[] = 'success';
            }
        };
        $this->configureQueueWith(['listener' => $listener]);

        ExampleSyncJob::dispatch(['id' => 83]);

        $this->assertSame(['start'], $listener->labels);
        $this->assertSame(1, $listener->calls);
        $this->assertCount(1, ExampleSyncJob::$executed);
    }

    /**
     * The attach snapshot also covers custom processor-dispatched
     * events outside `Processor.message.*`: a stateful map whose
     * second call omits the custom event still fires its handler.
     *
     * @return void
     */
    public function testSyncStatefulImplementedEventsCustomEventUsesAttachSnapshot(): void
    {
        $this->enableSync();
        $listener = new class implements EventListenerInterface {
            public int $calls = 0;
            /**
             * @var list<string>
             */
            public array $labels = [];

            /**
             * @return array<string, string>
             */
            public function implementedEvents(): array
            {
                $this->calls++;
                if ($this->calls === 1) {
                    return ['Custom.sync.event' => 'recordCustom'];
                }

                return [];
            }

            /**
             * @param \Cake\Event\EventInterface<object> $event Event
             * @return void
             */
            public function recordCustom(EventInterface $event): void
            {
                $this->labels[] = 'custom';
            }
        };
        $this->configureQueueWith([
            'processor' => CustomEventDispatchingProcessor::class,
            'listener' => $listener,
        ]);

        ExampleSyncJob::dispatch(['id' => 84]);

        $this->assertSame(['custom'], $listener->labels);
        $this->assertSame(1, $listener->calls);
        $this->assertCount(1, ExampleSyncJob::$executed);
    }

    /**
     * A throwable from the configured listener's own
     * `implementedEvents()` map is wrapped as an
     * `InvalidArgumentException` naming the listener, with the
     * original throwable preserved as previous, before `pushed`
     * and before execution.
     *
     * @return void
     */
    public function testSyncThrowingImplementedEventsIsWrappedBeforePushedAndExecution(): void
    {
        $this->enableSync();
        $pushed = 0;
        $this->countPushed($pushed);
        $stored = new LogicException('boom-map');
        $listener = new class implements EventListenerInterface {
            public LogicException $toThrow;

            /**
             * @return array<string, string>
             * @throws \LogicException Always
             */
            public function implementedEvents(): array
            {
                throw $this->toThrow;
            }
        };
        $listener->toThrow = $stored;
        $this->configureQueueWith(['listener' => $listener]);

        try {
            ExampleSyncJob::dispatch(['id' => 85]);
            $this->fail('Expected InvalidArgumentException for a throwing implementedEvents() map.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString($listener::class, $exception->getMessage());
            $this->assertStringContainsString('boom-map', $exception->getMessage());
            $this->assertSame($stored, $exception->getPrevious());
        }

        $this->assertSame(0, $pushed);
        $this->assertSame([], ExampleSyncJob::$executed);
        $this->assertJobNotQueued(ExampleSyncJob::class);
    }

    /**
     * Listener validation is unconditional in sync mode: even for a
     * plain Interop processor without `getEventManager()` — where
     * the worker path would never attach, and therefore never
     * validate, the listener — a malformed listener is rejected
     * before `pushed` and execution.
     *
     * @return void
     */
    public function testSyncMalformedListenerWithNoManagerProcessorFailsBeforePushed(): void
    {
        $this->enableSync();
        $pushed = 0;
        $this->countPushed($pushed);
        $listener = $this->listenerWithEvents(['Processor.message.start' => null]);
        $this->configureQueueWith([
            'processor' => NoArgRecordingProcessor::class,
            'listener' => $listener,
        ]);

        try {
            ExampleSyncJob::dispatch(['id' => 86]);
            $this->fail('Expected InvalidArgumentException for a malformed listener on a no-manager processor.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString($listener::class, $exception->getMessage());
        }

        $this->assertSame(0, $pushed);
        $this->assertSame([], ExampleSyncJob::$executed);
        $this->assertJobNotQueued(ExampleSyncJob::class);
    }

    /**
     * With a valid listener and a no-manager processor, sync runs
     * the job and the configured listener records nothing: it is
     * never attached to that processor's bus.
     *
     * @return void
     */
    public function testSyncValidListenerWithNoManagerProcessorRecordsNothing(): void
    {
        $this->enableSync();
        $this->configureQueueWith([
            'processor' => NoArgRecordingProcessor::class,
            'listener' => RecordingProcessorListener::class,
        ]);

        ExampleSyncJob::dispatch(['id' => 87]);

        $this->assertSame(1, NoArgRecordingProcessor::$calls);
        $this->assertCount(1, ExampleSyncJob::$executed);
        $this->assertSame([], RecordingProcessorListener::$events);
    }

    /**
     * A throwing `Processor.message.start` handler surfaces the
     * same throwable instance to the caller and the job never runs.
     *
     * @return void
     */
    public function testSyncThrowingStartHandlerSurfacesSameInstanceWithoutExecuting(): void
    {
        $this->enableSync();
        $stored = new RuntimeException('start listener boom');
        $listener = new class implements EventListenerInterface {
            public RuntimeException $toThrow;

            /**
             * @return array<string, string>
             */
            public function implementedEvents(): array
            {
                return ['Processor.message.start' => 'record'];
            }

            /**
             * @param \Cake\Event\EventInterface<object> $event Event
             * @return void
             * @throws \RuntimeException Always
             */
            public function record(EventInterface $event): void
            {
                throw $this->toThrow;
            }
        };
        $listener->toThrow = $stored;
        $this->configureQueueWith(['listener' => $listener]);

        try {
            ExampleSyncJob::dispatch(['id' => 88]);
            $this->fail('Expected the start handler throwable to surface.');
        } catch (RuntimeException $exception) {
            $this->assertSame($stored, $exception);
        }

        $this->assertSame([], ExampleSyncJob::$executed);
    }

    /**
     * A throwing `Processor.message.success` handler surfaces the
     * same throwable instance to the caller after the job ran
     * exactly once.
     *
     * @return void
     */
    public function testSyncThrowingSuccessHandlerSurfacesSameInstanceAfterExecution(): void
    {
        $this->enableSync();
        $stored = new RuntimeException('success listener boom');
        $listener = new class implements EventListenerInterface {
            public RuntimeException $toThrow;

            /**
             * @return array<string, string>
             */
            public function implementedEvents(): array
            {
                return ['Processor.message.success' => 'record'];
            }

            /**
             * @param \Cake\Event\EventInterface<object> $event Event
             * @return void
             * @throws \RuntimeException Always
             */
            public function record(EventInterface $event): void
            {
                throw $this->toThrow;
            }
        };
        $listener->toThrow = $stored;
        $this->configureQueueWith(['listener' => $listener]);

        try {
            ExampleSyncJob::dispatch(['id' => 89]);
            $this->fail('Expected the success handler throwable to surface.');
        } catch (RuntimeException $exception) {
            $this->assertSame($stored, $exception);
        }

        $this->assertCount(1, ExampleSyncJob::$executed);
    }

    /**
     * Two successful sync dispatches with one configured listener
     * invoke its handlers exactly once per dispatch per event. The
     * marking handler at the floor priority runs ahead of global
     * listeners merged by Cake, so a global listener at an earlier
     * priority still observes `sync === true`.
     *
     * @return void
     */
    public function testSyncTwoDispatchesInvokeConfiguredOncePerDispatchAndGlobalSeesSync(): void
    {
        $this->enableSync();
        $this->configureQueueWith(['listener' => RecordingProcessorListener::class]);

        $globalSyncValues = [];
        $onGlobal = static function (EventInterface $event) use (&$globalSyncValues): void {
            $globalSyncValues[] = $event->getData('sync');
        };
        EventManager::instance()->on('Processor.message.start', $onGlobal, ['priority' => 1]);

        try {
            ExampleSyncJob::dispatch(['id' => 90]);
            ExampleSyncJob::dispatch(['id' => 91]);
        } finally {
            EventManager::instance()->off('Processor.message.start', $onGlobal);
        }

        $this->assertCount(2, ExampleSyncJob::$executed);
        $names = array_column(RecordingProcessorListener::$events, 'name');
        $this->assertSame(2, count(array_filter($names, static fn(string $name): bool => $name === 'Processor.message.seen')));
        $this->assertSame(2, count(array_filter($names, static fn(string $name): bool => $name === 'Processor.message.start')));
        $this->assertSame(2, count(array_filter($names, static fn(string $name): bool => $name === 'Processor.message.success')));
        foreach (RecordingProcessorListener::$events as $recorded) {
            $this->assertTrue($recorded['sync']);
        }
        $this->assertSame([true, true], $globalSyncValues);
    }

    /**
     * A shared (container-resolved) `MiddlewareProcessor` instance
     * must not accumulate the sync handler listener across dispatches:
     * the configured listener fires exactly once per dispatch per
     * event and no local listener is left on the processor's manager
     * afterwards.
     *
     * @return void
     */
    public function testSyncSharedMiddlewareProcessorFiresOncePerDispatchAndDetaches(): void
    {
        $this->enableSync();
        $instance = new MiddlewareProcessor();
        $container = new Container();
        $container->add(
            MiddlewareProcessor::class,
            static fn(): MiddlewareProcessor => $instance,
        );
        ContainerRegistry::setInstance($container);
        $this->configureQueueWith([
            'processor' => MiddlewareProcessor::class,
            'listener' => RecordingProcessorListener::class,
        ]);

        ExampleSyncJob::dispatch(['id' => 101]);
        ExampleSyncJob::dispatch(['id' => 102]);
        ExampleSyncJob::dispatch(['id' => 103]);

        $names = array_column(RecordingProcessorListener::$events, 'name');
        $this->assertSame(3, count(array_filter($names, static fn(string $name): bool => $name === 'Processor.message.start')));
        $this->assertSame(3, count(array_filter($names, static fn(string $name): bool => $name === 'Processor.message.seen')));
        $this->assertSame(3, count(array_filter($names, static fn(string $name): bool => $name === 'Processor.message.success')));
        foreach (RecordingProcessorListener::$events as $recorded) {
            $this->assertTrue($recorded['sync']);
        }
        $this->assertCount(3, ExampleSyncJob::$executed);

        $localCount = 0;
        foreach ($instance->getEventManager()->prioritisedListeners('Processor.message.start') as $bucket) {
            $localCount += count($bucket);
        }
        $this->assertSame(0, $localCount);
    }

    /**
     * A shared (container-resolved) `CallbackProcessor` instance must
     * not accumulate the sync handler listener across dispatches: the
     * configured listener fires exactly once per dispatch per event
     * and no local listener is left on the processor's manager
     * afterwards.
     *
     * @return void
     */
    public function testSyncSharedCallbackProcessorFiresOncePerDispatchAndDetaches(): void
    {
        $this->enableSync();
        $instance = new CallbackProcessor();
        $container = new Container();
        $container->add(
            CallbackProcessor::class,
            static fn(): CallbackProcessor => $instance,
        );
        ContainerRegistry::setInstance($container);
        $this->configureQueueWith([
            'processor' => CallbackProcessor::class,
            'listener' => RecordingProcessorListener::class,
        ]);

        ExampleSyncJob::dispatch(['id' => 104]);
        ExampleSyncJob::dispatch(['id' => 105]);
        ExampleSyncJob::dispatch(['id' => 106]);

        $names = array_column(RecordingProcessorListener::$events, 'name');
        $this->assertSame(3, count(array_filter($names, static fn(string $name): bool => $name === 'Processor.message.start')));
        $this->assertSame(3, count(array_filter($names, static fn(string $name): bool => $name === 'Processor.message.success')));
        $this->assertCount(3, ExampleSyncJob::$executed);

        $localCount = 0;
        foreach ($instance->getEventManager()->prioritisedListeners('Processor.message.start') as $bucket) {
            $localCount += count($bucket);
        }
        $this->assertSame(0, $localCount);
    }

    /**
     * A nested sync dispatch on the same shared processor reuses the
     * already-attached handler listener: configured handlers fire
     * exactly once per dispatch per event at both nesting levels,
     * and the manager holds no local listener afterwards.
     *
     * @return void
     */
    public function testSyncNestedDispatchOnSharedProcessorFiresOncePerEvent(): void
    {
        $this->enableSync();
        $instance = new MiddlewareProcessor();
        $container = new Container();
        $container->add(
            MiddlewareProcessor::class,
            static fn(): MiddlewareProcessor => $instance,
        );
        ContainerRegistry::setInstance($container);
        $this->configureQueueWith([
            'processor' => MiddlewareProcessor::class,
            'listener' => RecordingProcessorListener::class,
        ]);

        ExampleSelfRedispatchSyncJob::$depths = [];
        ExampleSelfRedispatchSyncJob::$maxDepth = 1;
        ExampleSelfRedispatchSyncJob::dispatch(['depth' => 0]);

        $names = array_column(RecordingProcessorListener::$events, 'name');
        $this->assertSame([0, 1], ExampleSelfRedispatchSyncJob::$depths);
        $this->assertSame(2, count(array_filter($names, static fn(string $name): bool => $name === 'Processor.message.start')));
        $this->assertSame(2, count(array_filter($names, static fn(string $name): bool => $name === 'Processor.message.success')));

        $localCount = 0;
        foreach ($instance->getEventManager()->prioritisedListeners('Processor.message.start') as $bucket) {
            $localCount += count($bucket);
        }
        $this->assertSame(0, $localCount);
    }

    /**
     * On the shared-processor path the sync handler listener is
     * detached even when a `Job.pushed` listener throws (the listener
     * is attached before `pushed` fires), so no local listener leaks
     * onto the shared manager and the next dispatch fires once.
     *
     * @return void
     */
    public function testSyncSharedProcessorDetachesWhenPushedListenerThrows(): void
    {
        $this->enableSync();
        $instance = new MiddlewareProcessor();
        $container = new Container();
        $container->add(
            MiddlewareProcessor::class,
            static fn(): MiddlewareProcessor => $instance,
        );
        ContainerRegistry::setInstance($container);
        $this->configureQueueWith([
            'processor' => MiddlewareProcessor::class,
            'listener' => RecordingProcessorListener::class,
        ]);

        $shouldThrow = true;
        EventManager::instance()->on(
            'Crustum/Queue.Job.pushed',
            static function () use (&$shouldThrow): void {
                if ($shouldThrow) {
                    throw new RuntimeException('pushed listener boom');
                }
            },
        );

        try {
            ExampleSyncJob::dispatch(['id' => 128]);
            $this->fail('Expected the pushed listener exception to surface.');
        } catch (RuntimeException $exception) {
            $this->assertSame('pushed listener boom', $exception->getMessage());
        }
        $this->assertSame([], ExampleSyncJob::$executed);

        $localCount = 0;
        foreach ($instance->getEventManager()->prioritisedListeners('Processor.message.start') as $bucket) {
            $localCount += count($bucket);
        }
        $this->assertSame(0, $localCount);

        $shouldThrow = false;
        ExampleSyncJob::dispatch(['id' => 129]);

        $this->assertCount(1, ExampleSyncJob::$executed);
        $recordedStarts = count(array_filter(
            RecordingProcessorListener::$events,
            static fn(array $row): bool => $row['name'] === 'Processor.message.start',
        ));
        $this->assertSame(1, $recordedStarts);
    }

    /**
     * Global and configured `Processor.message.start` handlers
     * interleave by priority exactly like on a fresh Cake manager
     * (`g1, conf5, g10, g20, conf30`), and every handler observes
     * `sync === true` because the marking handler sorts first.
     *
     * @return void
     */
    public function testSyncGlobalAndConfiguredHandlersInterleaveByPriority(): void
    {
        $this->enableSync();
        $order = [];
        $syncValues = [];
        $listener = new class ($order, $syncValues) implements EventListenerInterface {
            /**
             * @param array<int, string> $order Call log
             * @param array<string, mixed> $syncValues Sync values seen per label
             */
            public function __construct(
                protected array &$order,
                protected array &$syncValues,
            ) {
            }

            /**
             * @return array<string, mixed>
             */
            public function implementedEvents(): array
            {
                return ['Processor.message.start' => [
                    ['callable' => 'conf5', 'priority' => 5],
                    ['callable' => 'conf30', 'priority' => 30],
                ]];
            }

            /**
             * @param \Cake\Event\EventInterface<object> $event Event
             * @return void
             */
            public function conf5(EventInterface $event): void
            {
                $this->order[] = 'conf5';
                $this->syncValues['conf5'] = $event->getData('sync');
            }

            /**
             * @param \Cake\Event\EventInterface<object> $event Event
             * @return void
             */
            public function conf30(EventInterface $event): void
            {
                $this->order[] = 'conf30';
                $this->syncValues['conf30'] = $event->getData('sync');
            }
        };
        $this->configureQueueWith(['listener' => $listener]);

        $globals = [];
        foreach ([['g1', 1], ['g10', 10], ['g20', 20]] as [$label, $priority]) {
            $callback = static function (EventInterface $event) use (&$order, &$syncValues, $label): void {
                $order[] = $label;
                $syncValues[$label] = $event->getData('sync');
            };
            $globals[] = $callback;
            EventManager::instance()->on('Processor.message.start', $callback, ['priority' => $priority]);
        }

        try {
            ExampleSyncJob::dispatch(['id' => 107]);
        } finally {
            foreach ($globals as $callback) {
                EventManager::instance()->off('Processor.message.start', $callback);
            }
        }

        $this->assertSame(['g1', 'conf5', 'g10', 'g20', 'conf30'], $order);
        $this->assertSame(
            ['g1' => true, 'conf5' => true, 'g10' => true, 'g20' => true, 'conf30' => true],
            $syncValues,
        );
        $this->assertCount(1, ExampleSyncJob::$executed);
    }

    /**
     * A global handler stopping propagation at priority 20 suppresses
     * the configured handler at priority 30, exactly like on a fresh
     * Cake manager.
     *
     * @return void
     */
    public function testSyncGlobalStopSuppressesLaterConfiguredHandler(): void
    {
        $this->enableSync();
        $order = [];
        $listener = new class ($order) implements EventListenerInterface {
            /**
             * @param array<int, string> $order Call log
             */
            public function __construct(protected array &$order)
            {
            }

            /**
             * @return array<string, mixed>
             */
            public function implementedEvents(): array
            {
                return ['Processor.message.start' => [
                    ['callable' => 'conf5', 'priority' => 5],
                    ['callable' => 'conf30', 'priority' => 30],
                ]];
            }

            /**
             * @param \Cake\Event\EventInterface<object> $event Event
             * @return void
             */
            public function conf5(EventInterface $event): void
            {
                $this->order[] = 'conf5';
            }

            /**
             * @param \Cake\Event\EventInterface<object> $event Event
             * @return void
             */
            public function conf30(EventInterface $event): void
            {
                $this->order[] = 'conf30';
            }
        };
        $this->configureQueueWith(['listener' => $listener]);

        $stopper = static function (EventInterface $event) use (&$order): void {
            $order[] = 'g20-stop';
            $event->stopPropagation();
        };
        EventManager::instance()->on('Processor.message.start', $stopper, ['priority' => 20]);

        try {
            ExampleSyncJob::dispatch(['id' => 108]);
        } finally {
            EventManager::instance()->off('Processor.message.start', $stopper);
        }

        $this->assertSame(['conf5', 'g20-stop'], $order);
        $this->assertCount(1, ExampleSyncJob::$executed);
    }

    /**
     * Pending listeners sorted after the sync decision point still run
     * for a sync dispatch: priority 1000, a string `'high'` priority,
     * and priority 999 registered after the sync listener.
     *
     * @return void
     */
    public function testSyncPendingListenersAfterDecisionStillRun(): void
    {
        $this->enableSync();
        $labels = [];
        EventManager::instance()->on('Crustum/Queue.Job.pending', static function () use (&$labels): void {
            $labels[] = 'late1000';
        }, ['priority' => 1000]);
        EventManager::instance()->on('Crustum/Queue.Job.pending', static function () use (&$labels): void {
            $labels[] = 'high';
        }, ['priority' => 'high']);
        EventManager::instance()->on('Crustum/Queue.Job.pending', static function () use (&$labels): void {
            $labels[] = 'same999';
        }, ['priority' => 999]);

        ExampleSyncJob::dispatch(['id' => 109]);

        $this->assertSame(['same999', 'late1000', 'high'], $labels);
        $this->assertCount(1, ExampleSyncJob::$executed);
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleSyncJob::class));
    }

    /**
     * Stopped-before-decision contract: a pending listener at
     * priority 1 that stops propagation before the sync decision
     * listener runs opts the dispatch out of sync — the job queues
     * asynchronously and `Job.pushed` is emitted exactly once.
     *
     * @return void
     */
    public function testSyncStoppedPendingDispatchQueuesAsync(): void
    {
        $this->enableSync();
        $labels = [];
        $pushed = 0;
        $this->countPushed($pushed);
        EventManager::instance()->on('Crustum/Queue.Job.pending', static function (EventInterface $event) use (&$labels): void {
            $labels[] = 'stopper';
            $event->stopPropagation();
        }, ['priority' => 1]);

        ExampleSyncJob::dispatch(['id' => 110]);

        $this->assertSame(['stopper'], $labels);
        $this->assertSame([], ExampleSyncJob::$executed);
        $this->assertSame(1, $pushed);
        $this->assertJobQueued(ExampleSyncJob::class);
    }

    /**
     * A broken consume-side configuration (throwing processor
     * constructor, malformed `consumeMiddleware`, non-array
     * `stampTypes`) fails before `Job.pushed`: no phantom pushed
     * record, nothing queued, nothing executed.
     *
     * @return void
     */
    public function testSyncBrokenConsumeConfigurationEmitsNoPushed(): void
    {
        $this->enableSync();
        $pushed = 0;
        $this->countPushed($pushed);

        $cases = [
            'processor ctor' => [
                'config' => ['processor' => ThrowingProcessor::class],
                'exception' => RuntimeException::class,
            ],
            'malformed consumeMiddleware' => [
                'config' => ['consumeMiddleware' => [new stdClass()]],
                'exception' => InvalidArgumentException::class,
            ],
            'non-array stampTypes' => [
                'config' => ['stampTypes' => 'nope'],
                'exception' => InvalidArgumentException::class,
            ],
        ];

        foreach ($cases as $label => $case) {
            ExampleSyncJob::$executed = [];
            $this->configureQueueWith($case['config']);

            try {
                ExampleSyncJob::dispatch(['id' => 111]);
                $this->fail("Expected {$case['exception']} for {$label}.");
            } catch (Throwable $throwable) {
                $this->assertInstanceOf($case['exception'], $throwable, $label);
            }

            $this->assertSame([], ExampleSyncJob::$executed, $label);
            $this->assertSame(0, $pushed, $label);
            $this->assertSame([], $this->getQueuedJobsByClass(ExampleSyncJob::class), $label);
        }
    }

    /**
     * Malformed dispatch option types are rejected before claim,
     * `pushed` and execution, like on the push path: mistyped `delay`
     * values are never sync-eligible and fail in the push path,
     * mistyped `priority`/`expires` values fail in the sync runner.
     *
     * @return void
     */
    public function testSyncMalformedDispatchOptionsRejectedBeforeExecution(): void
    {
        $this->enableSync();
        $pushed = 0;
        $this->countPushed($pushed);

        $cases = [
            'delay string' => [['delay' => 'abc'], TypeError::class, ''],
            'delay float' => [['delay' => 0.5], TypeError::class, ''],
            'delay negative float' => [['delay' => -0.5], TypeError::class, ''],
            'priority empty' => [
                ['priority' => ''],
                InvalidArgumentException::class,
                'Dispatch `priority` must be null or a non-empty string.',
            ],
            'priority int' => [
                ['priority' => 123],
                InvalidArgumentException::class,
                'Dispatch `priority` must be null or a non-empty string.',
            ],
            'priority array' => [
                ['priority' => ['high']],
                InvalidArgumentException::class,
                'Dispatch `priority` must be null or a non-empty string.',
            ],
            'expires string' => [
                ['expires' => 'abc'],
                InvalidArgumentException::class,
                'Dispatch `expires` must be null or a non-negative integer.',
            ],
        ];

        foreach ($cases as $label => [$overrides, $exceptionClass, $message]) {
            ExampleSyncJob::$executed = [];

            try {
                ExampleSyncJob::dispatch(['id' => 112], $overrides);
                $this->fail("Expected {$exceptionClass} for {$label}.");
            } catch (Throwable $throwable) {
                $this->assertInstanceOf($exceptionClass, $throwable, $label);
                if ($message !== '') {
                    $this->assertStringContainsString($message, $throwable->getMessage(), $label);
                }
            }

            $this->assertSame([], ExampleSyncJob::$executed, $label);
            $this->assertSame(0, $pushed, $label);
        }
    }

    /**
     * Direct `SyncJobRunner::run()` calls cannot silently ignore a
     * positive `delay`, and mistyped options are rejected with the
     * `Dispatch` wording before anything executes.
     *
     * @return void
     */
    public function testSyncDirectRunnerRejectsPositiveAndMistypedDelay(): void
    {
        $this->configureQueueWith([]);

        try {
            SyncJobRunner::run(ExampleSyncJob::class, ['id' => 113], ['delay' => 60]);
            $this->fail('Expected InvalidArgumentException for a positive delay.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('delay', $exception->getMessage());
        }
        $this->assertSame([], ExampleSyncJob::$executed);

        try {
            SyncJobRunner::run(ExampleSyncJob::class, ['id' => 114], ['delay' => 'abc']);
            $this->fail('Expected InvalidArgumentException for a mistyped delay.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString(
                'Dispatch `delay` must be null or a non-negative integer.',
                $exception->getMessage(),
            );
        }
        $this->assertSame([], ExampleSyncJob::$executed);
    }

    /**
     * `ALREADY_ACKNOWLEDGED` is a successful sync outcome in both
     * forms a consume pipeline can produce it: the string status and
     * a `Result` object carrying it.
     *
     * @return void
     */
    public function testSyncAlreadyAcknowledgedOutcomesAreSuccess(): void
    {
        $this->enableSync();
        $this->configureQueueWith(['processor' => StubResultProcessor::class]);

        StubResultProcessor::$resultToReturn = new Result(Result::ALREADY_ACKNOWLEDGED);
        ExampleSyncJob::dispatch(['id' => 115]);

        StubResultProcessor::$resultToReturn = Result::ALREADY_ACKNOWLEDGED;
        ExampleSyncJob::dispatch(['id' => 116]);

        $this->assertSame([], ExampleSyncJob::$executed);
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleSyncJob::class));
    }

    /**
     * A `REQUEUE` behavior surfaces to the sync caller mentioning
     * requeue, with `Job.pushed` emitted once and the job executed
     * once.
     *
     * @return void
     */
    public function testSyncRequeueBehaviorSurfacesWithRequeueWording(): void
    {
        $this->enableSync();
        $pushed = 0;
        $this->countPushed($pushed);
        ExampleSyncJob::$behavior = Processor::REQUEUE;

        try {
            ExampleSyncJob::dispatch(['id' => 117]);
            $this->fail('Expected RuntimeException for the requeue behavior.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('requeue', $exception->getMessage());
            $this->assertStringContainsString('enqueue.requeue', $exception->getMessage());
        } finally {
            ExampleSyncJob::$behavior = null;
        }

        $this->assertSame(1, $pushed);
        $this->assertCount(1, ExampleSyncJob::$executed);
    }

    /**
     * Reject/requeue `Result` outcomes include the processor-provided
     * reason in the surfaced message, distinguished by status.
     *
     * @return void
     */
    public function testSyncRejectAndRequeueResultsIncludeReason(): void
    {
        $this->enableSync();
        $this->configureQueueWith(['processor' => StubResultProcessor::class]);

        StubResultProcessor::$resultToReturn = Result::requeue('database is down');
        try {
            ExampleSyncJob::dispatch(['id' => 118]);
            $this->fail('Expected RuntimeException for the requeue result.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('requeue', $exception->getMessage());
            $this->assertStringContainsString('database is down', $exception->getMessage());
        }

        StubResultProcessor::$resultToReturn = Result::reject('no capacity');
        try {
            ExampleSyncJob::dispatch(['id' => 119]);
            $this->fail('Expected RuntimeException for the reject result.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('rejected', $exception->getMessage());
            $this->assertStringContainsString('no capacity', $exception->getMessage());
        }
    }

    /**
     * Throwing handlers at every lifecycle point surface the same
     * throwable instance: `seen` (job never runs), `exception` (the
     * handler's throwable replaces the job's), `reject` and `failure`.
     *
     * @return void
     */
    public function testSyncThrowingHandlersAtLifecyclePointsSurfaceSameInstance(): void
    {
        $this->enableSync();
        $makeThrower = static fn(string $eventName, Throwable $toThrow): EventListenerInterface => new class ($eventName, $toThrow) implements EventListenerInterface {
            /**
             * @param string $eventName Event name to throw on
             * @param \Throwable $toThrow Throwable to throw
             */
            public function __construct(
                private string $eventName,
                private Throwable $toThrow,
            ) {
            }

            /**
             * @return array<string, string>
             */
            public function implementedEvents(): array
            {
                return [$this->eventName => 'boom'];
            }

            /**
             * @param \Cake\Event\EventInterface<object> $event Event
             * @return void
             * @throws \Throwable Always
             */
            public function boom(EventInterface $event): void
            {
                throw $this->toThrow;
            }
        };

        $cases = [
            'seen' => ['Processor.message.seen', null, 0],
            'exception' => ['Processor.message.exception', 'throw', 1],
            'reject' => ['Processor.message.reject', Processor::REJECT, 1],
            'failure' => ['Processor.message.failure', Processor::REQUEUE, 1],
        ];
        foreach ($cases as $label => [$eventName, $behavior, $expectedExecuted]) {
            ExampleSyncJob::$executed = [];
            ExampleSyncJob::$behavior = $behavior;
            ExampleSyncJob::$throwable = new RuntimeException('job boom for ' . $label);
            $stored = new RuntimeException('handler boom for ' . $label);
            $this->configureQueueWith(['listener' => $makeThrower($eventName, $stored)]);

            try {
                ExampleSyncJob::dispatch(['id' => 120]);
                $this->fail("Expected the handler throwable to surface for {$label}.");
            } catch (RuntimeException $caught) {
                $this->assertSame($stored, $caught, $label);
            } finally {
                ExampleSyncJob::$behavior = null;
                ExampleSyncJob::$throwable = null;
            }

            $this->assertCount($expectedExecuted, ExampleSyncJob::$executed, $label);
        }
    }

    /**
     * Global `Processor.message.start` listeners fire exactly once per
     * event on fresh class-string custom processors, alongside the
     * configured listener.
     *
     * @return void
     */
    public function testSyncGlobalExactlyOnceOnFreshCustomProcessors(): void
    {
        $this->enableSync();

        foreach ([MiddlewareProcessor::class, CallbackProcessor::class] as $processorClass) {
            RecordingProcessorListener::reset();
            ExampleSyncJob::$executed = [];
            $this->configureQueueWith([
                'processor' => $processorClass,
                'listener' => RecordingProcessorListener::class,
            ]);

            $globalStarts = 0;
            $onGlobal = static function () use (&$globalStarts): void {
                $globalStarts++;
            };
            EventManager::instance()->on('Processor.message.start', $onGlobal);

            try {
                ExampleSyncJob::dispatch(['id' => 121]);
                ExampleSyncJob::dispatch(['id' => 122]);
            } finally {
                EventManager::instance()->off('Processor.message.start', $onGlobal);
            }

            $recordedStarts = count(array_filter(
                RecordingProcessorListener::$events,
                static fn(array $row): bool => $row['name'] === 'Processor.message.start',
            ));
            $this->assertSame(2, $globalStarts, $processorClass);
            $this->assertSame(2, $recordedStarts, $processorClass);
            $this->assertCount(2, ExampleSyncJob::$executed, $processorClass);
        }
    }

    /**
     * The unique claim is released after a listener-validation
     * failure, so the same payload runs once the listener is fixed.
     *
     * @return void
     */
    public function testSyncUniqueClaimReleasedAfterListenerValidationFailure(): void
    {
        $this->enableSync();
        $uniqueCache = ['className' => 'Array', 'prefix' => 'test_sync_unique_'];
        $this->configureQueueWith([
            'url' => 'test:',
            'uniqueCache' => $uniqueCache,
            'listener' => $this->listenerWithEvents(['Processor.message.start' => null]),
        ]);
        $pushed = 0;
        $this->countPushed($pushed);

        try {
            ExampleUniqueSyncJob::dispatch(['id' => 77]);
            $this->fail('Expected InvalidArgumentException for the malformed listener.');
        } catch (InvalidArgumentException) {
            $this->assertSame(0, $pushed);
            $this->assertSame([], ExampleUniqueSyncJob::$executed);
        }

        $uniqueCacheKey = 'Cake/Queue.queueUnique.default';
        if (in_array($uniqueCacheKey, Cache::configured(), true)) {
            Cache::drop($uniqueCacheKey);
        }
        $this->configureQueueWith([
            'url' => 'test:',
            'uniqueCache' => $uniqueCache,
        ]);

        ExampleUniqueSyncJob::dispatch(['id' => 77]);

        $this->assertSame([['id' => 77]], ExampleUniqueSyncJob::$executed);
        $this->assertSame(1, $pushed);
    }

    /**
     * The unique claim is released after a broken-processor failure,
     * so the same payload runs once the processor configuration is
     * fixed.
     *
     * @return void
     */
    public function testSyncUniqueClaimReleasedAfterBrokenProcessorFailure(): void
    {
        $this->enableSync();
        $uniqueCache = ['className' => 'Array', 'prefix' => 'test_sync_unique_'];
        $this->configureQueueWith([
            'url' => 'test:',
            'uniqueCache' => $uniqueCache,
            'processor' => ThrowingProcessor::class,
        ]);
        $pushed = 0;
        $this->countPushed($pushed);

        try {
            ExampleUniqueSyncJob::dispatch(['id' => 78]);
            $this->fail('Expected RuntimeException for the broken processor.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString(ThrowingProcessor::class, $exception->getMessage());
            $this->assertSame(0, $pushed);
            $this->assertSame([], ExampleUniqueSyncJob::$executed);
        }

        $uniqueCacheKey = 'Cake/Queue.queueUnique.default';
        if (in_array($uniqueCacheKey, Cache::configured(), true)) {
            Cache::drop($uniqueCacheKey);
        }
        $this->configureQueueWith([
            'url' => 'test:',
            'uniqueCache' => $uniqueCache,
        ]);

        ExampleUniqueSyncJob::dispatch(['id' => 78]);

        $this->assertSame([['id' => 78]], ExampleUniqueSyncJob::$executed);
        $this->assertSame(1, $pushed);
    }

    /**
     * Additional malformed handler forms fail at attach like a fresh
     * manager, wrapped as `InvalidArgumentException` naming the
     * listener with the original `Error` preserved as previous,
     * before `pushed` and execution: undefined method (string and
     * config forms), a private method, `null` inside a handler list,
     * and an array priority.
     *
     * @return void
     */
    public function testSyncAdditionalMalformedHandlerFormsFailAtAttach(): void
    {
        $this->enableSync();
        $pushed = 0;
        $this->countPushed($pushed);

        $forms = [
            'undefined method string' => ['Processor.message.start' => 'noSuchMethodXYZ'],
            'config undefined method' => ['Processor.message.start' => ['callable' => 'noSuchMethodXYZ']],
            'private method' => ['Processor.message.start' => 'secret'],
            'null in list' => ['Processor.message.start' => ['record', null]],
            'array priority' => ['Processor.message.start' => ['callable' => 'record', 'priority' => []]],
        ];

        foreach ($forms as $label => $events) {
            ExampleSyncJob::$executed = [];
            $listener = new class ($events) implements EventListenerInterface {
                /**
                 * @param array<string, mixed> $events Implemented events map
                 */
                public function __construct(
                    private array $events,
                ) {
                }

                /**
                 * @return array<string, mixed>
                 */
                public function implementedEvents(): array
                {
                    return $this->events;
                }

                /**
                 * @param \Cake\Event\EventInterface<object> $event Event
                 * @return void
                 */
                public function record(EventInterface $event): void
                {
                }

                /**
                 * @return void
                 */
                private function secret(): void
                {
                }
            };
            $this->configureQueueWith(['listener' => $listener]);

            try {
                ExampleSyncJob::dispatch(['id' => 123]);
                $this->fail("Expected InvalidArgumentException for {$label}.");
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString($listener::class, $exception->getMessage(), $label);
                $this->assertInstanceOf(Error::class, $exception->getPrevious(), $label);
            }

            $this->assertSame([], ExampleSyncJob::$executed, $label);
            $this->assertSame(0, $pushed, $label);
        }
    }

    /**
     * A stateful `implementedEvents()` map that throws on any call
     * after the first still dispatches successfully: the map is
     * consulted exactly once at attach, including on the shared
     * processor path where detach must not re-consult it either.
     *
     * @return void
     */
    public function testSyncStatefulMapThrowingOnSecondCallStaysSingleCall(): void
    {
        $this->enableSync();
        $instance = new MiddlewareProcessor();
        $container = new Container();
        $container->add(
            MiddlewareProcessor::class,
            static fn(): MiddlewareProcessor => $instance,
        );
        ContainerRegistry::setInstance($container);

        $listener = new class implements EventListenerInterface {
            public int $calls = 0;
            /**
             * @var list<string>
             */
            public array $labels = [];

            /**
             * @return array<string, string>
             * @throws \LogicException On any call after the first
             */
            public function implementedEvents(): array
            {
                $this->calls++;
                if ($this->calls > 1) {
                    throw new LogicException('implementedEvents called again');
                }

                return ['Processor.message.start' => 'recordStart'];
            }

            /**
             * @param \Cake\Event\EventInterface<object> $event Event
             * @return void
             */
            public function recordStart(EventInterface $event): void
            {
                $this->labels[] = 'start';
            }
        };
        $this->configureQueueWith([
            'processor' => MiddlewareProcessor::class,
            'listener' => $listener,
        ]);

        ExampleSyncJob::dispatch(['id' => 124]);

        $this->assertSame(['start'], $listener->labels);
        $this->assertSame(1, $listener->calls);
        $this->assertCount(1, ExampleSyncJob::$executed);

        $localCount = 0;
        foreach ($instance->getEventManager()->prioritisedListeners('Processor.message.start') as $bucket) {
            $localCount += count($bucket);
        }
        $this->assertSame(0, $localCount);
    }

    /**
     * Pending payload mutation parity: a priority-1 pending listener
     * rewriting the payload id does not change what either mode
     * carries — sync executes the trait's original payload and async
     * queues (and emits `pushed` for) the same original payload.
     *
     * @return void
     */
    public function testSyncPendingPayloadMutationParity(): void
    {
        EventManager::instance()->on('Crustum/Queue.Job.pending', static function (EventInterface $event): void {
            $payload = $event->getData('payload');
            if (is_array($payload)) {
                $payload['body']['args'][0]['id'] = 999;
                $event->setData('payload', $payload);
            }
        }, ['priority' => 1]);
        $pushedIds = [];
        EventManager::instance()->on('Crustum/Queue.Job.pushed', static function (EventInterface $event) use (&$pushedIds): void {
            $payload = $event->getData('payload');
            $pushedIds[] = is_array($payload) ? ($payload['body']['args'][0]['id'] ?? null) : null;
        });

        $this->enableSync();
        ExampleSyncJob::dispatch(['id' => 1]);
        $this->assertSame([['id' => 1]], ExampleSyncJob::$executed);
        $this->assertSame([1], $pushedIds);

        Configure::write('CrustumQueue.sync', false);
        ExampleSyncJob::dispatch(['id' => 2]);
        $this->assertSame([['id' => 1]], ExampleSyncJob::$executed);
        $this->assertSame([1, 2], $pushedIds);
        $this->assertJobQueued(ExampleSyncJob::class);
    }

    /**
     * For a processor without an event manager, the marking handler
     * attached to the global event manager during execution makes
     * global `Processor.message.start` handlers observe
     * `sync === true` (the configured listener still records nothing).
     *
     * @return void
     */
    public function testSyncNoManagerGlobalListenerObservesSync(): void
    {
        $this->enableSync();
        $this->configureQueueWith([
            'processor' => NoArgRecordingProcessor::class,
            'listener' => RecordingProcessorListener::class,
        ]);

        $globalSyncValues = [];
        $onGlobal = static function (EventInterface $event) use (&$globalSyncValues): void {
            $globalSyncValues[] = $event->getData('sync');
        };
        EventManager::instance()->on('Processor.message.start', $onGlobal);

        try {
            ExampleSyncJob::dispatch(['id' => 125]);
        } finally {
            EventManager::instance()->off('Processor.message.start', $onGlobal);
        }

        $this->assertSame([true], $globalSyncValues);
        $this->assertSame([], RecordingProcessorListener::$events);
        $this->assertCount(1, ExampleSyncJob::$executed);
    }

    /**
     * A configured handler on a custom processor-dispatched event
     * observes `sync === true` via the marking handler in the
     * per-event handler list.
     *
     * @return void
     */
    public function testSyncCustomEventHandlerObservesSync(): void
    {
        $this->enableSync();
        $listener = new class implements EventListenerInterface {
            /**
             * @var list<mixed>
             */
            public array $syncValues = [];

            /**
             * @return array<string, string>
             */
            public function implementedEvents(): array
            {
                return ['Custom.sync.event' => 'record'];
            }

            /**
             * @param \Cake\Event\EventInterface<object> $event Event
             * @return void
             */
            public function record(EventInterface $event): void
            {
                $this->syncValues[] = $event->getData('sync');
            }
        };
        $this->configureQueueWith([
            'processor' => CustomEventDispatchingProcessor::class,
            'listener' => $listener,
        ]);

        ExampleSyncJob::dispatch(['id' => 126]);

        $this->assertSame([true], $listener->syncValues);
        $this->assertCount(1, ExampleSyncJob::$executed);
    }

    /**
     * When `suppressSync()` throws, the exception surfaces, the host
     * pending emitter still runs (before the throw propagates), and
     * the job is neither queued nor executed.
     *
     * @return void
     */
    public function testSyncHostPendingEmitterRunsWhenSuppressSyncThrows(): void
    {
        $this->enableSync();
        $order = [];
        JobDispatchEmitters::set(new class ($order) implements JobDispatchEmitterInterface {
            /**
             * @param array<int, string> $order Call log
             */
            public function __construct(protected array &$order)
            {
            }

            public function emitPending(string $jobClass, array $data, array $config): void
            {
                $this->order[] = 'host-pending';
            }

            public function emitPushed(string $jobClass, array $data, array $config): void
            {
                $this->order[] = 'host-pushed';
            }

            /**
             * @return array<string, mixed>
             */
            public function buildPayload(string $jobClass, array $data, array $config = []): array
            {
                return [];
            }
        });
        $pushed = 0;
        $this->countPushed($pushed);

        try {
            ExampleThrowingSuppressSyncJob::dispatch(['id' => 127]);
            $this->fail('Expected the suppress hook exception to surface.');
        } catch (RuntimeException $exception) {
            $this->assertSame('suppress boom', $exception->getMessage());
        }

        $this->assertSame(['host-pending'], $order);
        $this->assertSame(0, $pushed);
        $this->assertSame([], ExampleThrowingSuppressSyncJob::$executed);
        $this->assertJobNotQueued(ExampleThrowingSuppressSyncJob::class);
    }

    /**
     * Unique TTL contract: effective uniqueness is bounded by the
     * `uniqueCache` duration, so when the claim expires during
     * execution (simulated here by deleting it from inside the job),
     * a nested dispatch of the same payload runs concurrently instead
     * of being skipped as a duplicate.
     *
     * @return void
     */
    public function testSyncUniqueExpiryDuringExecutionPermitsConcurrentDuplicate(): void
    {
        $this->enableSync();
        $this->configureUniqueQueue();
        $pushed = 0;
        $this->countPushed($pushed);
        $uniqueId = QueueManager::getUniqueId(ExampleUniqueSyncJob::class, 'execute', ['id' => 55], null);
        $uniqueCacheKey = 'Cake/Queue.queueUnique.default';
        $fired = false;
        ExampleUniqueSyncJob::$executeHook = static function () use ($uniqueId, $uniqueCacheKey, &$fired): void {
            if ($fired) {
                return;
            }
            $fired = true;
            Cache::delete($uniqueId, $uniqueCacheKey);
            ExampleUniqueSyncJob::dispatch(['id' => 55]);
        };

        try {
            ExampleUniqueSyncJob::dispatch(['id' => 55]);
        } finally {
            ExampleUniqueSyncJob::$executeHook = null;
        }

        $this->assertCount(2, ExampleUniqueSyncJob::$executed);
        $this->assertSame(2, $pushed);
    }

    /**
     * Known residual race (documented, accepted): `releaseUniqueClaim()`
     * reads the token and then deletes non-atomically (Cake's Cache
     * API has no compare-and-delete), so a successor reclaiming
     * between the release read and delete can lose its claim. The
     * window is the read-to-delete interval, not the whole job run.
     *
     * The scenario below is executable documentation: the reclaim
     * engine writes a successor token inside the first `delete()`,
     * the full dispatch runs, and outcomes are captured. The test
     * then skips before the assertions that document the expected
     * (currently failing) behavior, so un-skipping it once an atomic
     * delete is adopted turns those assertions live.
     *
     * @return void
     */
    public function testSyncUniqueClaimReleaseRaceIsKnownResidual(): void
    {
        $this->enableSync();
        $this->configureQueueWith([
            'url' => 'test:',
            'uniqueCache' => [
                'className' => ReclaimOnDeleteCacheEngine::class,
                'prefix' => 'test_sync_unique_race_',
            ],
        ]);
        $pushed = 0;
        $this->countPushed($pushed);
        $uniqueId = QueueManager::getUniqueId(ExampleUniqueSyncJob::class, 'execute', ['id' => 99], null);
        $uniqueCacheKey = 'Cake/Queue.queueUnique.default';
        ReclaimOnDeleteCacheEngine::$successorToken = 'successor-holder';

        try {
            ExampleUniqueSyncJob::dispatch(['id' => 99]);
            $successorAfterFirst = Cache::read($uniqueId, $uniqueCacheKey);
            $executedAfterFirst = count(ExampleUniqueSyncJob::$executed);

            ExampleUniqueSyncJob::dispatch(['id' => 99]);
            $successorAfterSecond = Cache::read($uniqueId, $uniqueCacheKey);
            $executedAfterSecond = count(ExampleUniqueSyncJob::$executed);
        } finally {
            ReclaimOnDeleteCacheEngine::$successorToken = null;
        }

        $this->markTestSkipped(
            'Known residual TOCTOU race in releaseUniqueClaim(): read-then-delete is not atomic; '
            . 'a successor reclaiming between read and delete loses its claim.',
        );

        // Expected once release is atomic; currently failing.
        $this->assertSame('successor-holder', $successorAfterFirst);
        $this->assertSame(1, $executedAfterFirst);
        $this->assertSame('successor-holder', $successorAfterSecond);
        $this->assertSame(1, $executedAfterSecond);
        $this->assertSame(1, $pushed);
    }

    /**
     * A pending listener ahead of the decision that presets
     * `sync => true` and stops propagation cannot bypass a job's
     * `suppressSync()` opt-out: the job queues async.
     *
     * @return void
     */
    public function testSyncPreDecisionSyncFlagSpoofDoesNotBypassSuppress(): void
    {
        $this->enableSync();
        EventManager::instance()->on('Crustum/Queue.Job.pending', static function (EventInterface $event): void {
            $event->setData('sync', true);
            $event->stopPropagation();
        }, ['priority' => 1]);

        ExampleSyncSuppressJob::dispatch(['id' => 210]);

        $this->assertSame([], ExampleSyncSuppressJob::$executed);
        $this->assertJobQueued(ExampleSyncSuppressJob::class);
    }

    /**
     * A pending listener ahead of the decision that presets
     * `sync => true` cannot turn a delayed dispatch into a sync
     * run: the job queues with its delay.
     *
     * @return void
     */
    public function testSyncPreDecisionSyncFlagSpoofDoesNotBypassDelay(): void
    {
        $this->enableSync();
        EventManager::instance()->on('Crustum/Queue.Job.pending', static function (EventInterface $event): void {
            $event->setData('sync', true);
        }, ['priority' => 1]);

        ExampleSyncJob::dispatchLater(['id' => 211], 15);

        $this->assertSame([], ExampleSyncJob::$executed);
        $this->assertJobQueuedWithDelay(ExampleSyncJob::class, 15);
    }

    /**
     * A pending listener after the decision that clears the `sync`
     * flag cannot undo a recorded sync decision: the job runs
     * in-process.
     *
     * @return void
     */
    public function testSyncPostDecisionSyncFlagClearDoesNotUndoDecision(): void
    {
        $this->enableSync();
        EventManager::instance()->on('Crustum/Queue.Job.pending', static function (EventInterface $event): void {
            $event->setData('sync', false);
        }, ['priority' => 1000]);

        ExampleSyncJob::dispatch(['id' => 212]);

        $this->assertCount(1, ExampleSyncJob::$executed);
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleSyncJob::class));
    }

    /**
     * A pending listener after the decision that sets the `sync`
     * flag cannot bypass `suppressSync()`: the job queues async.
     *
     * @return void
     */
    public function testSyncPostDecisionSyncFlagSpoofDoesNotBypassSuppress(): void
    {
        $this->enableSync();
        EventManager::instance()->on('Crustum/Queue.Job.pending', static function (EventInterface $event): void {
            $event->setData('sync', true);
        }, ['priority' => 1000]);

        ExampleSyncSuppressJob::dispatch(['id' => 213]);

        $this->assertSame([], ExampleSyncSuppressJob::$executed);
        $this->assertJobQueued(ExampleSyncSuppressJob::class);
    }

    /**
     * Stopping propagation after the sync decision does not undo
     * it: later pending listeners are skipped, the job runs
     * in-process, and `Job.pushed` fires exactly once.
     *
     * @return void
     */
    public function testSyncStoppedAfterDecisionStillRunsSync(): void
    {
        $this->enableSync();
        $labels = [];
        $pushed = 0;
        $this->countPushed($pushed);
        EventManager::instance()->on('Crustum/Queue.Job.pending', static function (EventInterface $event) use (&$labels): void {
            $labels[] = 'stopper';
            $event->stopPropagation();
        }, ['priority' => 1000]);
        EventManager::instance()->on('Crustum/Queue.Job.pending', static function () use (&$labels): void {
            $labels[] = 'late';
        }, ['priority' => 1001]);

        ExampleSyncJob::dispatch(['id' => 214]);

        $this->assertSame(['stopper'], $labels);
        $this->assertCount(1, ExampleSyncJob::$executed);
        $this->assertSame(1, $pushed);
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleSyncJob::class));
    }

    /**
     * A `sync => true` dispatch override is ignored in async mode:
     * the pushed event must not signal sync for a queued job.
     *
     * @return void
     */
    public function testAsyncPushedEventDoesNotSignalSyncFromOverride(): void
    {
        $pushedSync = null;
        EventManager::instance()->on('Crustum/Queue.Job.pushed', static function (EventInterface $event) use (&$pushedSync): void {
            $pushedSync = $event->getData('options')['sync'] ?? null;
        });

        ExampleSyncJob::dispatch(['id' => 215], ['sync' => true]);

        $this->assertJobQueued(ExampleSyncJob::class);
        $this->assertSame([], ExampleSyncJob::$executed);
        $this->assertNull($pushedSync);
    }

    /**
     * Empty-ish `dtoClass` option values are ignored exactly like
     * on the async push path instead of failing sync validation.
     *
     * @return void
     */
    public function testSyncEmptyDtoClassValuesAreIgnoredLikeAsyncPush(): void
    {
        $this->enableSync();

        foreach (['', [], false, 0, '0'] as $index => $dtoClass) {
            ExampleSyncJob::$executed = [];
            ExampleSyncJob::dispatch(['id' => 220 + $index], ['dtoClass' => $dtoClass]);
            $this->assertCount(1, ExampleSyncJob::$executed, var_export($dtoClass, true));
        }

        $this->assertSame([], $this->getQueuedJobsByClass(ExampleSyncJob::class));
    }

    /**
     * A configured handler in Cake's empty-string priority bucket
     * still observes `sync === true`: Cake sorts that bucket ahead
     * of the marking floor, so the snapshot raises it to the floor
     * bucket behind the marking entry.
     *
     * @return void
     */
    public function testSyncConfiguredEmptyStringPriorityHandlerObservesSync(): void
    {
        $this->enableSync();
        $listener = new class implements EventListenerInterface {
            /**
             * @var list<mixed>
             */
            public array $syncValues = [];

            /**
             * @return array<string, mixed>
             */
            public function implementedEvents(): array
            {
                return ['Processor.message.start' => ['callable' => 'record', 'priority' => '']];
            }

            /**
             * @param \Cake\Event\EventInterface<object> $event Event
             * @return void
             */
            public function record(EventInterface $event): void
            {
                $this->syncValues[] = $event->getData('sync');
            }
        };
        $this->configureQueueWith(['listener' => $listener]);

        ExampleSyncJob::dispatch(['id' => 216]);

        $this->assertSame([true], $listener->syncValues);
        $this->assertCount(1, ExampleSyncJob::$executed);
    }

    /**
     * When a plugin `Job.pushed` listener throws, the host pushed
     * emitter still runs before the exception surfaces, and the
     * sync job does not execute.
     *
     * @return void
     */
    public function testSyncHostPushedEmitterRunsWhenPluginPushedThrows(): void
    {
        $this->enableSync();
        $order = [];
        JobDispatchEmitters::set(new class ($order) implements JobDispatchEmitterInterface {
            /**
             * @param array<int, string> $order Call log
             */
            public function __construct(protected array &$order)
            {
            }

            public function emitPending(string $jobClass, array $data, array $config): void
            {
            }

            public function emitPushed(string $jobClass, array $data, array $config): void
            {
                $this->order[] = 'host-pushed';
            }

            public function buildPayload(string $jobClass, array $data, array $config = []): array
            {
                return [];
            }
        });
        EventManager::instance()->on('Crustum/Queue.Job.pushed', static function (): never {
            throw new RuntimeException('plugin pushed boom');
        });

        try {
            ExampleSyncJob::dispatch(['id' => 217]);
            $this->fail('Expected the plugin pushed exception to surface.');
        } catch (RuntimeException $exception) {
            $this->assertSame('plugin pushed boom', $exception->getMessage());
        }

        $this->assertSame(['host-pushed'], $order);
        $this->assertSame([], ExampleSyncJob::$executed);
    }

    /**
     * Listener validation runs before the unique claim, so a
     * duplicate dispatch cannot mask a malformed listener behind
     * the silent duplicate return.
     *
     * @return void
     */
    public function testSyncDuplicateUniqueDoesNotMaskMalformedListener(): void
    {
        $this->enableSync();
        $pushed = 0;
        $this->countPushed($pushed);
        $listener = $this->listenerWithEvents(['Processor.message.start' => null]);
        $this->configureQueueWith([
            'url' => 'test:',
            'uniqueCache' => ['className' => 'Array', 'prefix' => 'test_sync_unique_'],
            'listener' => $listener,
        ]);
        $uniqueId = QueueManager::getUniqueId(ExampleUniqueSyncJob::class, 'execute', ['id' => 218], null);
        Cache::write($uniqueId, true, 'Cake/Queue.queueUnique.default');

        try {
            ExampleUniqueSyncJob::dispatch(['id' => 218]);
            $this->fail('Expected InvalidArgumentException for the malformed listener.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString($listener::class, $exception->getMessage());
        }

        $this->assertSame([], ExampleUniqueSyncJob::$executed);
        $this->assertSame(0, $pushed);
    }

    /**
     * On a shared processor, a malformed `consumeMiddleware`
     * config fails after the listener attach inside the consume
     * bus; the sync handler listener is still detached, so the
     * next dispatch fires handlers exactly once.
     *
     * @return void
     */
    public function testSyncSharedProcessorDetachesAfterConsumeConfigFailure(): void
    {
        $this->enableSync();
        $instance = new MiddlewareProcessor();
        $container = new Container();
        $container->add(
            MiddlewareProcessor::class,
            static fn(): MiddlewareProcessor => $instance,
        );
        ContainerRegistry::setInstance($container);
        $this->configureQueueWith([
            'processor' => MiddlewareProcessor::class,
            'listener' => RecordingProcessorListener::class,
            'consumeMiddleware' => [new stdClass()],
        ]);

        try {
            ExampleSyncJob::dispatch(['id' => 219]);
            $this->fail('Expected InvalidArgumentException for the malformed consumeMiddleware.');
        } catch (InvalidArgumentException) {
            $this->assertSame([], ExampleSyncJob::$executed);
        }

        $localCount = 0;
        foreach ($instance->getEventManager()->prioritisedListeners('Processor.message.start') as $bucket) {
            $localCount += count($bucket);
        }
        $this->assertSame(0, $localCount);

        $this->configureQueueWith([
            'processor' => MiddlewareProcessor::class,
            'listener' => RecordingProcessorListener::class,
        ]);
        ExampleSyncJob::dispatch(['id' => 219]);

        $this->assertCount(1, ExampleSyncJob::$executed);
        $recordedStarts = count(array_filter(
            RecordingProcessorListener::$events,
            static fn(array $row): bool => $row['name'] === 'Processor.message.start',
        ));
        $this->assertSame(1, $recordedStarts);
    }

    /**
     * A pending listener rewriting the payload job class cannot
     * satisfy the `syncOnly` allow-list for the original job: the
     * original job queues async.
     *
     * @return void
     */
    public function testSyncPayloadJobMutationDoesNotSatisfyAllowList(): void
    {
        $this->enableSync();
        Configure::write('CrustumQueue.syncOnly', [ExampleSyncJob::class]);
        EventManager::instance()->on('Crustum/Queue.Job.pending', static function (EventInterface $event): void {
            $payload = $event->getData('payload');
            if (is_array($payload)) {
                $payload['job'] = ExampleSyncJob::class;
                $event->setData('payload', $payload);
            }
        }, ['priority' => 1]);

        ExampleDispatchableJob::dispatch(['id' => 221]);

        $this->assertJobQueued(ExampleDispatchableJob::class);
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleSyncJob::class));
    }

    /**
     * A pending listener removing `delay` from the event options
     * cannot force a delayed dispatch into sync: the job queues
     * with its delay.
     *
     * @return void
     */
    public function testSyncOptionsDelayMutationDoesNotForceSync(): void
    {
        $this->enableSync();
        EventManager::instance()->on('Crustum/Queue.Job.pending', static function (EventInterface $event): void {
            $options = $event->getData('options');
            if (is_array($options)) {
                unset($options['delay']);
                $event->setData('options', $options);
            }
        }, ['priority' => 1]);

        ExampleSyncJob::dispatchLater(['id' => 222], 15);

        $this->assertSame([], ExampleSyncJob::$executed);
        $this->assertJobQueuedWithDelay(ExampleSyncJob::class, 15);
    }

    /**
     * A missing queue config name fails like `QueueManager::push()`
     * instead of silently running the job against defaults, before
     * `Job.pushed` and execution.
     *
     * @return void
     */
    public function testSyncMissingQueueConfigThrowsBeforePushedAndExecution(): void
    {
        $this->enableSync();
        $pushed = 0;
        $this->countPushed($pushed);

        try {
            ExampleSyncJob::dispatch(['id' => 223], ['config' => 'missing_sync_config_xyz']);
            $this->fail('Expected InvalidArgumentException for the missing queue config.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString(
                'Queue config `missing_sync_config_xyz` not found.',
                $exception->getMessage(),
            );
        }

        $this->assertSame([], ExampleSyncJob::$executed);
        $this->assertSame(0, $pushed);
        $this->assertJobNotQueued(ExampleSyncJob::class);
    }
}

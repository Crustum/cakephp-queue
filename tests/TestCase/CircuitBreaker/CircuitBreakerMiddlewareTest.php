<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\CircuitBreaker;

use ArrayObject;
use Cake\Cache\Cache;
use Cake\Core\Configure;
use Cake\Event\EventManager;
use Cake\I18n\DateTime;
use Cake\Lock\Lock;
use Cake\Lock\LockRegistry;
use Cake\Log\Log;
use Cake\Queue\Attribute\JobAttributeReader;
use Cake\Queue\Bus\BusMiddlewareInterface;
use Cake\Queue\Bus\BusStackInterface;
use Cake\Queue\Bus\Envelope;
use Cake\Queue\Bus\MessageBus;
use Cake\Queue\Bus\Middleware\HandlerMiddleware;
use Cake\Queue\Bus\Stamp\HandledStamp;
use Cake\Queue\Bus\Stamp\JobMessageStamp;
use Cake\Queue\Bus\Stamp\ReceivedStamp;
use Cake\Queue\Job\Message;
use Cake\Queue\TestSuite\QueueTrait;
use Cake\TestSuite\TestCase;
use Crustum\Queue\CircuitBreaker\CircuitBreaker;
use Crustum\Queue\CircuitBreaker\Middleware\CircuitBreakerMiddleware;
use Crustum\Queue\Test\TestCase\Job\ExampleAttributedJob;
use Crustum\Queue\Test\TestCase\Job\ExampleDispatchableJob;
use Crustum\Queue\Test\TestCase\Job\ExampleFailingJob;
use Crustum\Queue\Test\TestCase\Job\ExampleMultiAttributedJob;
use Crustum\Queue\Test\TestCase\Middleware\MiddlewareTestTrait;
use Enqueue\Consumption\Result;
use Interop\Queue\Processor;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;
use TypeError;

/**
 * Circuit Breaker Middleware Test Case
 */
class CircuitBreakerMiddlewareTest extends TestCase
{
    use MiddlewareTestTrait;
    use QueueTrait;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        Cache::setConfig('test_breaker_mw', CircuitTestEngines::cacheConfig('test_breaker_mw_'));
        Cache::setConfig('test_breaker_mw_throwing', [
            'className' => ThrowingIncrementCacheEngine::class,
            'prefix' => 'test_breaker_mw_throwing_',
        ]);
        Lock::setConfig('test_breaker_mw_lock', CircuitTestEngines::lockConfig('breaker_mw_', TMP . 'locks_breaker_mw_test' . DS));
        DateTime::setTestNow(new DateTime('2026-01-01 00:00:00'));
        ExampleFailingJob::$executed = [];
        ExampleFailingJob::$behavior = null;
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        DateTime::setTestNow();
        ThrowingIncrementCacheEngine::$failIncrement = false;
        Cache::drop('test_breaker_mw_throwing');
        Cache::drop('test_breaker_mw');
        Lock::drop('test_breaker_mw_lock');
        Lock::setRegistry(new LockRegistry());
        Configure::delete('CrustumQueue.CircuitBreaker');
        ExampleFailingJob::$executed = [];
        ExampleFailingJob::$behavior = null;
        parent::tearDown();
    }

    /**
     * @param string $service Service name
     * @return \Crustum\Queue\CircuitBreaker\Middleware\CircuitBreakerMiddleware
     */
    protected function middleware(string $service = 'stripe-mw'): CircuitBreakerMiddleware
    {
        $this->configureService($service);

        return new CircuitBreakerMiddleware(
            $service,
            null,
            null,
            'test_breaker_mw',
            'test_breaker_mw_lock',
        );
    }

    /**
     * @param string $service Service name
     * @return \Crustum\Queue\CircuitBreaker\CircuitBreaker
     */
    protected function breaker(string $service): CircuitBreaker
    {
        $this->configureService($service);

        return new CircuitBreaker($service);
    }

    /**
     * @param string $service Service name
     * @return void
     */
    protected function configureService(string $service): void
    {
        $services = Configure::read('CrustumQueue.CircuitBreaker.services', []);
        $services[$service] = [
            'threshold' => 50,
            'timeout' => 60,
            'min_requests' => 2,
            'window' => 60,
            'release' => 20,
            'cache_config' => 'test_breaker_mw', 'counters_cache_config' => 'test_breaker_mw',
            'lock_config' => 'test_breaker_mw_lock',
        ];
        Configure::write('CrustumQueue.CircuitBreaker.services', $services);
    }

    /**
     * @param \Crustum\Queue\CircuitBreaker\Middleware\CircuitBreakerMiddleware $middleware Middleware
     * @param \Cake\Queue\Job\Message $message Job message
     * @param list<\Cake\Queue\Bus\StampInterface> $stamps Extra stamps
     * @return \Cake\Queue\Bus\Envelope
     */
    protected function handle(
        CircuitBreakerMiddleware $middleware,
        Message $message,
        array $stamps = [],
    ): Envelope {
        $envelope = new Envelope(new ArrayObject((array)$message->getArgument()), [
            new JobMessageStamp($message),
            new ReceivedStamp('test'),
            ...$stamps,
        ]);
        $bus = new MessageBus([$middleware, new HandlerMiddleware()]);

        return $bus->handle($envelope);
    }

    /**
     * @param \Crustum\Queue\CircuitBreaker\Middleware\CircuitBreakerMiddleware $middleware Middleware
     * @param \Cake\Queue\Job\Message $message Job message
     * @param mixed $result Object-form handler result
     * @return \Cake\Queue\Bus\Envelope
     */
    protected function handleWithResult(CircuitBreakerMiddleware $middleware, Message $message, mixed $result): Envelope
    {
        $terminal = new readonly class ($result) implements BusMiddlewareInterface {
            /**
             * @param mixed $result Handler result
             */
            public function __construct(
                private mixed $result,
            ) {
            }

            /**
             * @param \Cake\Queue\Bus\Envelope $envelope Envelope
             * @param \Cake\Queue\Bus\BusStackInterface $stack Stack
             * @return \Cake\Queue\Bus\Envelope
             */
            public function handle(Envelope $envelope, BusStackInterface $stack): Envelope
            {
                return $envelope->withStamp(new HandledStamp($this->result));
            }
        };

        $envelope = new Envelope(new ArrayObject((array)$message->getArgument()), [
            new JobMessageStamp($message),
            new ReceivedStamp('test'),
        ]);
        $bus = new MessageBus([$middleware, $terminal]);

        return $bus->handle($envelope);
    }

    /**
     * Run the middleware against a terminal that stamps nothing, like a
     * broken consume pipeline with no handler at the end.
     *
     * @param \Crustum\Queue\CircuitBreaker\Middleware\CircuitBreakerMiddleware $middleware Middleware
     * @param \Cake\Queue\Job\Message $message Job message
     * @return \Cake\Queue\Bus\Envelope
     */
    protected function handleWithoutStamp(CircuitBreakerMiddleware $middleware, Message $message): Envelope
    {
        $terminal = new readonly class implements BusMiddlewareInterface {
            /**
             * @param \Cake\Queue\Bus\Envelope $envelope Envelope
             * @param \Cake\Queue\Bus\BusStackInterface $stack Stack
             * @return \Cake\Queue\Bus\Envelope
             */
            public function handle(Envelope $envelope, BusStackInterface $stack): Envelope
            {
                return $envelope;
            }
        };

        $envelope = new Envelope(new ArrayObject((array)$message->getArgument()), [
            new JobMessageStamp($message),
            new ReceivedStamp('test'),
        ]);
        $bus = new MessageBus([$middleware, $terminal]);

        return $bus->handle($envelope);
    }

    /**
     * @return void
     */
    public function testClosedRunsAndCounts(): void
    {
        $middleware = $this->middleware();
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 1]);

        $finished = $this->handle($middleware, $message);

        $result = $finished->getLastStamp(HandledStamp::class)?->getResult();
        $this->assertSame(Processor::ACK, $result);
        $this->assertCount(1, ExampleFailingJob::$executed);
    }

    /**
     * @return void
     */
    public function testFailureOutcomeCounts(): void
    {
        $middleware = $this->middleware('fail-count');
        $breaker = $this->breaker('fail-count');
        ExampleFailingJob::$behavior = 'throw';

        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 10]);
        $finished = $this->handle($middleware, $message);

        $result = $finished->getLastStamp(HandledStamp::class)?->getResult();
        $this->assertInstanceOf(Result::class, $result);

        $stats = $breaker->getStats();
        $this->assertSame(1, $stats['attempts']);
        $this->assertSame(1, $stats['failures']);
    }

    /**
     * @return void
     */
    public function testRejectOutcomeIsIgnored(): void
    {
        $middleware = $this->middleware('reject-ignore');
        $breaker = $this->breaker('reject-ignore');
        ExampleFailingJob::$behavior = 'reject';

        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 11]);
        $finished = $this->handle($middleware, $message);

        $result = $finished->getLastStamp(HandledStamp::class)?->getResult();
        $this->assertSame(Processor::REJECT, $result);

        $stats = $breaker->getStats();
        $this->assertSame(0, $stats['attempts']);
        $this->assertSame(0, $stats['failures']);
    }

    /**
     * @return void
     */
    public function testOpenHoldsWithoutExecuting(): void
    {
        $middleware = $this->middleware('holds');
        $breaker = $this->breaker('holds');
        for ($i = 0; $i < 2; $i++) {
            $breaker->recordFailure(new RuntimeException('boom'));
        }

        $this->assertTrue($breaker->isOpen());

        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 2]);
        $finished = $this->handle($middleware, $message);

        $result = $finished->getLastStamp(HandledStamp::class)?->getResult();
        $this->assertSame(Processor::ACK, $result);
        $this->assertSame([], ExampleFailingJob::$executed);
        $this->assertJobQueuedWithDelay(ExampleFailingJob::class, 20);
    }

    /**
     * @return void
     */
    public function testHoldPreservesEnvelope(): void
    {
        $middleware = $this->middleware('holds-envelope');
        $breaker = $this->breaker('holds-envelope');
        for ($i = 0; $i < 2; $i++) {
            $breaker->recordFailure(new RuntimeException('boom'));
        }

        $metadata = [
            '_uniqueId' => 'env-1',
            '_dispatchedAt' => 123,
            'tags' => ['x'],
        ];
        $message = $this->buildMiddlewareMessage(
            ExampleFailingJob::class,
            ['id' => 9],
            false,
            $metadata,
            stdClass::class,
        );

        $finished = $this->handle($middleware, $message, [new TestStamp('tenant:acme')]);

        $result = $finished->getLastStamp(HandledStamp::class)?->getResult();
        $this->assertSame(Processor::ACK, $result);
        $this->assertSame([], ExampleFailingJob::$executed);

        $expectedMetadata = $metadata + [
            '_breakerParkCount' => 1,
            'stamps' => [['type' => 'TestStamp', 'v' => 1, 'value' => 'tenant:acme']],
        ];
        $this->assertJobQueuedWithMetadata(ExampleFailingJob::class, $expectedMetadata);
        $this->assertJobQueuedWithDtoClass(ExampleFailingJob::class, stdClass::class);
    }

    /**
     * @return void
     */
    public function testHalfOpenProbeSuccessCloses(): void
    {
        $service = 'probe-ok';
        $middleware = $this->middleware($service);
        $breaker = $this->breaker($service);
        for ($i = 0; $i < 2; $i++) {
            $breaker->recordFailure(new RuntimeException('boom'));
        }

        DateTime::setTestNow(new DateTime('2026-01-01 00:02:00'));

        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 3]);
        $finished = $this->handle($middleware, $message);

        $result = $finished->getLastStamp(HandledStamp::class)?->getResult();
        $this->assertSame(Processor::ACK, $result);
        $this->assertCount(1, ExampleFailingJob::$executed);
        $this->assertTrue($breaker->isClosed());
    }

    /**
     * @return void
     */
    public function testProbeFailureReopens(): void
    {
        $service = 'probe-fail';
        $middleware = $this->middleware($service);
        $breaker = $this->breaker($service);
        for ($i = 0; $i < 2; $i++) {
            $breaker->recordFailure(new RuntimeException('boom'));
        }

        ExampleFailingJob::$behavior = 'throw';
        DateTime::setTestNow(new DateTime('2026-01-01 00:02:00'));

        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 4]);
        $finished = $this->handle($middleware, $message);

        $result = $finished->getLastStamp(HandledStamp::class)?->getResult();
        $this->assertInstanceOf(Result::class, $result);
        $this->assertTrue($breaker->isOpen());
    }

    /**
     * @return void
     */
    public function testHalfOpenContentionParks(): void
    {
        $service = 'probe-busy';
        $middleware = $this->middleware($service);
        $breaker = $this->breaker($service);
        for ($i = 0; $i < 2; $i++) {
            $breaker->recordFailure(new RuntimeException('boom'));
        }

        DateTime::setTestNow(new DateTime('2026-01-01 00:02:00'));
        $this->assertFalse($breaker->isOpen());

        $held = Lock::acquire($breaker->getKey('probe'), $breaker->getProbeLockTtl(), 'test_breaker_mw_lock');
        $this->assertNotNull($held);

        try {
            $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 7]);
            $finished = $this->handle($middleware, $message);
        } finally {
            $held->release();
        }

        $result = $finished->getLastStamp(HandledStamp::class)?->getResult();
        $this->assertSame(Processor::ACK, $result);
        $this->assertSame([], ExampleFailingJob::$executed);
        $this->assertJobQueuedWithDelay(ExampleFailingJob::class, 20);
    }

    /**
     * @return void
     */
    public function testBookkeepingFailureHolds(): void
    {
        $middleware = new CircuitBreakerMiddleware(
            'broken-backend',
            null,
            null,
            'missing_breaker_config',
            'test_breaker_mw_lock',
        );

        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 8]);
        $finished = $this->handle($middleware, $message);

        $result = $finished->getLastStamp(HandledStamp::class)?->getResult();
        $this->assertSame(Processor::ACK, $result);
        $this->assertSame([], ExampleFailingJob::$executed);
    }

    /**
     * @return void
     */
    public function testSyncHoldDropsJobSilently(): void
    {
        $middleware = $this->middleware('sync-hold');
        $breaker = $this->breaker('sync-hold');
        for ($i = 0; $i < 2; $i++) {
            $breaker->recordFailure(new RuntimeException('boom'));
        }

        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 5], true);
        $finished = $this->handle($middleware, $message);

        $result = $finished->getLastStamp(HandledStamp::class)?->getResult();
        $this->assertSame(Processor::ACK, $result);
        $this->assertSame([], ExampleFailingJob::$executed);
    }

    /**
     * @return void
     */
    public function testDisabledPassesThrough(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker.enabled', false);
        $middleware = new CircuitBreakerMiddleware(
            'disabled',
            null,
            null,
            'test_breaker_mw',
            'test_breaker_mw_lock',
        );

        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 6]);
        $finished = $this->handle($middleware, $message);

        $result = $finished->getLastStamp(HandledStamp::class)?->getResult();
        $this->assertSame(Processor::ACK, $result);
        $this->assertCount(1, ExampleFailingJob::$executed);
    }

    /**
     * @return void
     */
    public function testResultObjectAckCountsAsSuccess(): void
    {
        $middleware = $this->middleware('result-ack');
        $breaker = $this->breaker('result-ack');
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 31]);

        $this->handleWithResult($middleware, $message, new Result(Processor::ACK));

        $stats = $breaker->getStats();
        $this->assertSame(1, $stats['attempts']);
        $this->assertSame(0, $stats['failures']);
    }

    /**
     * @return void
     */
    public function testResultObjectRejectIsIgnored(): void
    {
        $middleware = $this->middleware('result-reject');
        $breaker = $this->breaker('result-reject');
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 32]);

        $this->handleWithResult($middleware, $message, new Result(Processor::REJECT));

        $stats = $breaker->getStats();
        $this->assertSame(0, $stats['attempts']);
        $this->assertSame(0, $stats['failures']);
    }

    /**
     * @return void
     */
    public function testResultObjectRequeueWithoutExceptionCountsAttemptOnly(): void
    {
        $middleware = $this->middleware('result-requeue');
        $breaker = $this->breaker('result-requeue');
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 33]);

        $this->handleWithResult($middleware, $message, new Result(Processor::REQUEUE));

        $stats = $breaker->getStats();
        $this->assertSame(1, $stats['attempts']);
        $this->assertSame(0, $stats['failures']);
        $this->assertTrue($breaker->isClosed());
    }

    /**
     * @return void
     */
    public function testSyncAdmissionErrorRethrowsUnderlying(): void
    {
        $middleware = new CircuitBreakerMiddleware(
            'sync-broken-backend',
            null,
            null,
            'missing_breaker_config',
            'test_breaker_mw_lock',
        );

        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 34], true);

        try {
            $this->handle($middleware, $message);
            $this->fail('Expected a cache configuration exception.');
        } catch (RuntimeException $runtimeException) {
            $this->assertStringContainsString('missing_breaker_config', $runtimeException->getMessage());
        }
    }

    /**
     * @param string $service Service name
     * @param array<string, mixed> $config Service config
     * @return \Crustum\Queue\CircuitBreaker\CircuitBreaker
     */
    protected function tripService(string $service, array $config): CircuitBreaker
    {
        $base = [
            'threshold' => 50,
            'timeout' => 60,
            'min_requests' => 2,
            'window' => 60,
            'cache_config' => 'test_breaker_mw', 'counters_cache_config' => 'test_breaker_mw',
            'lock_config' => 'test_breaker_mw_lock',
        ];
        Configure::write("CrustumQueue.CircuitBreaker.services.{$service}", $config + $base);

        $breaker = new CircuitBreaker($service);
        for ($i = 0; $i < 2; $i++) {
            $breaker->recordFailure(new RuntimeException('boom'));
        }
        $this->assertTrue($breaker->isOpen());

        return $breaker;
    }

    /**
     * @param string $service Service name
     * @param int|null $release Middleware release override
     * @return \Crustum\Queue\CircuitBreaker\Middleware\CircuitBreakerMiddleware
     */
    protected function plainMiddleware(string $service, ?int $release = null): CircuitBreakerMiddleware
    {
        return new CircuitBreakerMiddleware(
            $service,
            $release,
            null,
            'test_breaker_mw',
            'test_breaker_mw_lock',
        );
    }

    /**
     * @return void
     */
    public function testExplicitMiddlewareReleaseWins(): void
    {
        $this->tripService('release-explicit', ['release' => 15]);

        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 61]);
        $this->handle($this->plainMiddleware('release-explicit', 20), $message);

        $this->assertSame([], ExampleFailingJob::$executed);
        $this->assertJobQueuedWithDelay(ExampleFailingJob::class, 20);
    }

    /**
     * @return void
     */
    public function testPerServiceReleaseUsed(): void
    {
        $this->tripService('release-service', ['release' => 15]);

        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 62]);
        $this->handle($this->plainMiddleware('release-service'), $message);

        $this->assertSame([], ExampleFailingJob::$executed);
        $this->assertJobQueuedWithDelay(ExampleFailingJob::class, 15);
    }

    /**
     * @return void
     */
    public function testGlobalDefaultReleaseUsed(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker.default_release', 12);
        $this->tripService('release-global', []);

        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 63]);
        $this->handle($this->plainMiddleware('release-global'), $message);

        $this->assertSame([], ExampleFailingJob::$executed);
        $this->assertJobQueuedWithDelay(ExampleFailingJob::class, 12);
    }

    /**
     * @return void
     */
    public function testNullGlobalReleaseFallsBackToTen(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker.default_release', null);
        $this->tripService('release-null-global', []);

        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 64]);
        $this->handle($this->plainMiddleware('release-null-global'), $message);

        $this->assertSame([], ExampleFailingJob::$executed);
        $this->assertJobQueuedWithDelay(ExampleFailingJob::class, 10);
    }

    /**
     * @return void
     */
    public function testCacheKillSwitchDisablesProtection(): void
    {
        $breaker = $this->breaker('kill-switch-off');
        for ($i = 0; $i < 2; $i++) {
            $breaker->recordFailure(new RuntimeException('boom'));
        }
        $this->assertTrue($breaker->isOpen());

        Cache::write('circuit-breaker:enabled', false, 'test_breaker_mw');

        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 65]);
        $this->handle($this->middleware('kill-switch-off'), $message);

        $this->assertCount(1, ExampleFailingJob::$executed);
    }

    /**
     * @return void
     */
    public function testCacheEnableOverridesConfigDisable(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker.enabled', false);
        Cache::write('circuit-breaker:enabled', true, 'test_breaker_mw');

        $breaker = $this->breaker('kill-switch-on');
        for ($i = 0; $i < 2; $i++) {
            $breaker->recordFailure(new RuntimeException('boom'));
        }
        $this->assertTrue($breaker->isOpen());

        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 66]);
        $this->handle($this->middleware('kill-switch-on'), $message);

        $this->assertSame([], ExampleFailingJob::$executed);
        $this->assertJobQueuedWithDelay(ExampleFailingJob::class, 20);
    }

    /**
     * @return void
     */
    public function testClosedSuccessCounts(): void
    {
        $middleware = $this->middleware('success-stats');
        $breaker = $this->breaker('success-stats');
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 67]);

        $this->handle($middleware, $message);

        $stats = $breaker->getStats();
        $this->assertSame(1, $stats['attempts']);
        $this->assertSame(0, $stats['failures']);
    }

    /**
     * @return void
     */
    public function testHalfOpenListenerThrowStillProbesAndCloses(): void
    {
        $breaker = $this->breaker('listener-half-open');
        for ($i = 0; $i < 2; $i++) {
            $breaker->recordFailure(new RuntimeException('boom'));
        }
        $this->assertTrue($breaker->isOpen());

        DateTime::setTestNow(new DateTime('2026-01-01 00:02:00'));

        $thrower = static function (): never {
            throw new RuntimeException('listener down');
        };
        EventManager::instance()->on('Crustum/Queue.CircuitBreaker.half_open', $thrower);

        try {
            $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 68]);
            $finished = $this->handle($this->middleware('listener-half-open'), $message);
        } finally {
            EventManager::instance()->off('Crustum/Queue.CircuitBreaker.half_open', $thrower);
        }

        $result = $finished->getLastStamp(HandledStamp::class)?->getResult();
        $this->assertSame(Processor::ACK, $result);
        $this->assertCount(1, ExampleFailingJob::$executed);
        $this->assertTrue($breaker->isClosed());
    }

    /**
     * @return void
     */
    public function testClosedListenerThrowPreservesProbeSuccess(): void
    {
        $breaker = $this->breaker('listener-closed');
        for ($i = 0; $i < 2; $i++) {
            $breaker->recordFailure(new RuntimeException('boom'));
        }
        $this->assertTrue($breaker->isOpen());

        DateTime::setTestNow(new DateTime('2026-01-01 00:02:00'));

        $thrower = static function (): never {
            throw new RuntimeException('listener down');
        };
        EventManager::instance()->on('Crustum/Queue.CircuitBreaker.closed', $thrower);

        try {
            $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 69]);
            $finished = $this->handle($this->middleware('listener-closed'), $message);
        } finally {
            EventManager::instance()->off('Crustum/Queue.CircuitBreaker.closed', $thrower);
        }

        $result = $finished->getLastStamp(HandledStamp::class)?->getResult();
        $this->assertSame(Processor::ACK, $result);
        $this->assertCount(1, ExampleFailingJob::$executed);
        $this->assertTrue($breaker->isClosed());
        $this->assertSame(0, $breaker->getStats()['failures']);
    }

    /**
     * @return void
     */
    public function testOpenedListenerThrowOnFailureStillOpens(): void
    {
        $breaker = $this->breaker('listener-opened');
        ExampleFailingJob::$behavior = 'throw';

        $thrower = static function (): never {
            throw new RuntimeException('listener down');
        };
        EventManager::instance()->on('Crustum/Queue.CircuitBreaker.opened', $thrower);

        try {
            $middleware = $this->middleware('listener-opened');
            $this->handle($middleware, $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 70]));
            $finished = $this->handle(
                $middleware,
                $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 71]),
            );
        } finally {
            EventManager::instance()->off('Crustum/Queue.CircuitBreaker.opened', $thrower);
        }

        $result = $finished->getLastStamp(HandledStamp::class)?->getResult();
        $this->assertInstanceOf(Result::class, $result);
        $this->assertTrue($breaker->isOpen());
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function probingProvider(): iterable
    {
        return [
            'closed' => [false],
            'half-open probe' => [true],
        ];
    }

    /**
     * @param bool $probing Probe admission
     * @return void
     */
    #[DataProvider('probingProvider')]
    public function testSuccessPreservedWhenCacheCannotIncrement(bool $probing): void
    {
        Configure::write('CrustumQueue.CircuitBreaker.services.mw-throwing-service', [
            'threshold' => 50,
            'timeout' => 60,
            'min_requests' => 2,
            'window' => 60,
            'release' => 10,
            'cache_config' => 'test_breaker_mw_throwing', 'counters_cache_config' => 'test_breaker_mw_throwing',
            'lock_config' => 'test_breaker_mw_lock',
        ]);

        $breaker = new CircuitBreaker('mw-throwing-service');
        if ($probing) {
            $breaker->forceOpen();
            DateTime::setTestNow(new DateTime('2026-01-01 00:02:00'));
            $this->assertFalse($breaker->isOpen());
        }

        $middleware = new CircuitBreakerMiddleware(
            'mw-throwing-service',
            null,
            null,
            'test_breaker_mw_throwing',
            'test_breaker_mw_lock',
        );

        ThrowingIncrementCacheEngine::$failIncrement = true;
        try {
            $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 72]);
            $finished = $this->handle($middleware, $message);
        } finally {
            ThrowingIncrementCacheEngine::$failIncrement = false;
        }

        $result = $finished->getLastStamp(HandledStamp::class)?->getResult();
        $this->assertSame(Processor::ACK, $result);
        $this->assertCount(1, ExampleFailingJob::$executed);

        if ($probing) {
            $this->assertTrue($breaker->isClosed());
            $lock = Lock::acquire($breaker->getKey('probe'), 5, 'test_breaker_mw_lock');
            $this->assertNotNull($lock);
            $lock->release();
        }
    }

    /**
     * @return void
     */
    public function testFailurePreservedWhenCacheCannotIncrement(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker.services.mw-throwing-fail-service', [
            'threshold' => 50,
            'timeout' => 60,
            'min_requests' => 2,
            'window' => 60,
            'release' => 10,
            'cache_config' => 'test_breaker_mw_throwing', 'counters_cache_config' => 'test_breaker_mw_throwing',
            'lock_config' => 'test_breaker_mw_lock',
        ]);

        $middleware = new CircuitBreakerMiddleware(
            'mw-throwing-fail-service',
            null,
            null,
            'test_breaker_mw_throwing',
            'test_breaker_mw_lock',
        );

        ExampleFailingJob::$behavior = 'throw';
        ThrowingIncrementCacheEngine::$failIncrement = true;
        try {
            $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 73]);
            $finished = $this->handle($middleware, $message);
        } finally {
            ThrowingIncrementCacheEngine::$failIncrement = false;
        }

        $result = $finished->getLastStamp(HandledStamp::class)?->getResult();
        $this->assertInstanceOf(Result::class, $result);
        $this->assertCount(1, ExampleFailingJob::$executed);
    }

    /**
     * @return void
     */
    public function testSuccessPreservedWhenReporterThrows(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker.services.mw-throwing-reporter-service', [
            'threshold' => 50,
            'timeout' => 60,
            'min_requests' => 2,
            'window' => 60,
            'release' => 10,
            'cache_config' => 'test_breaker_mw_throwing', 'counters_cache_config' => 'test_breaker_mw_throwing',
            'lock_config' => 'test_breaker_mw_lock',
        ]);

        $middleware = new CircuitBreakerMiddleware(
            'mw-throwing-reporter-service',
            null,
            null,
            'test_breaker_mw_throwing',
            'test_breaker_mw_lock',
        );

        $previousLogConfig = Log::getConfig('default');
        Log::drop('default');
        Log::setConfig('default', ['className' => ThrowingLogEngine::class]);

        ThrowingIncrementCacheEngine::$failIncrement = true;
        try {
            $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 74]);
            $finished = $this->handle($middleware, $message);
        } finally {
            ThrowingIncrementCacheEngine::$failIncrement = false;
            Log::drop('default');
            if (is_array($previousLogConfig)) {
                Log::setConfig('default', $previousLogConfig);
            }
        }

        $result = $finished->getLastStamp(HandledStamp::class)?->getResult();
        $this->assertSame(Processor::ACK, $result);
        $this->assertCount(1, ExampleFailingJob::$executed);
    }

    /**
     * @return void
     */
    public function testStrategyGateThrowParksJob(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker.services.gate-throws-service', [
            'threshold' => 50,
            'timeout' => 60,
            'min_requests' => 2,
            'window' => 60,
            'release' => 10,
            'recovery_strategy' => ThrowingProbeGateStrategy::class,
            'cache_config' => 'test_breaker_mw', 'counters_cache_config' => 'test_breaker_mw',
            'lock_config' => 'test_breaker_mw_lock',
        ]);

        $breaker = new CircuitBreaker('gate-throws-service');
        $breaker->forceOpen();
        DateTime::setTestNow(new DateTime('2026-01-01 00:02:00'));
        $this->assertFalse($breaker->isOpen());

        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 75]);
        $this->handle($this->plainMiddleware('gate-throws-service'), $message);

        $this->assertSame([], ExampleFailingJob::$executed);
        $this->assertJobQueuedWithDelay(ExampleFailingJob::class, 10);
    }

    /**
     * @return void
     */
    public function testDispatchPhaseEnvelopePassesThroughWithoutParking(): void
    {
        $breaker = $this->breaker('dispatch-phase');
        $breaker->forceOpen();
        $this->assertTrue($breaker->isOpen());

        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 91]);
        $envelope = new Envelope(new ArrayObject((array)$message->getArgument()), [
            new JobMessageStamp($message),
        ]);
        $bus = new MessageBus([$this->middleware('dispatch-phase'), new HandlerMiddleware()]);
        $bus->handle($envelope);

        $this->assertCount(1, ExampleFailingJob::$executed);
        $this->assertJobNotQueued(ExampleFailingJob::class);
    }

    /**
     * @return void
     */
    public function testKillSwitchReadFromServiceCacheConfig(): void
    {
        $this->configureService('kill-switch-service-cache');
        Cache::write('circuit-breaker:enabled', false, 'test_breaker_mw');

        $middleware = new CircuitBreakerMiddleware(
            'kill-switch-service-cache',
            null,
            null,
            'default',
            'test_breaker_mw_lock',
        );
        $breaker = new CircuitBreaker('kill-switch-service-cache');
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 92]);
        ExampleFailingJob::$behavior = 'throw';

        $this->handle($middleware, $message);

        $this->assertCount(1, ExampleFailingJob::$executed);
        $this->assertSame(0, $breaker->getStats()['attempts']);
    }

    /**
     * @return void
     */
    public function testJobTimeoutFromMetadataRaisesProbeLockTtl(): void
    {
        $this->configureService('job-timeout-service');
        $middleware = new class (
            'job-timeout-service',
            null,
            null,
            'test_breaker_mw',
            'test_breaker_mw_lock',
        ) extends CircuitBreakerMiddleware {
            /**
             * @param \Cake\Queue\Job\Message $message Job message
             * @return \Crustum\Queue\CircuitBreaker\CircuitBreaker
             */
            public function breakerFor(Message $message): CircuitBreaker
            {
                return $this->createBreaker($message);
            }
        };

        $withTimeout = $this->buildMiddlewareMessage(
            ExampleFailingJob::class,
            ['id' => 93],
            false,
            ['timeout' => 300],
        );
        $withoutTimeout = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 94]);

        $this->assertSame(305, $middleware->breakerFor($withTimeout)->getProbeLockTtl());
        $this->assertSame(65, $middleware->breakerFor($withoutTimeout)->getProbeLockTtl());
    }

    /**
     * @return void
     */
    public function testAlreadyAcknowledgedResultIsIgnored(): void
    {
        $middleware = $this->middleware('result-already-acked');
        $breaker = $this->breaker('result-already-acked');
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 95]);

        $this->handleWithResult($middleware, $message, new Result(Result::ALREADY_ACKNOWLEDGED));

        $stats = $breaker->getStats();
        $this->assertSame(0, $stats['attempts']);
        $this->assertSame(0, $stats['failures']);
    }

    /**
     * @return void
     */
    public function testFailureOutcomePreservedWhenReporterThrows(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker.services.mw-failure-reporter-service', [
            'threshold' => 50,
            'timeout' => 60,
            'min_requests' => 2,
            'window' => 60,
            'release' => 10,
            'cache_config' => 'test_breaker_mw_throwing', 'counters_cache_config' => 'test_breaker_mw_throwing',
            'lock_config' => 'test_breaker_mw_lock',
        ]);

        $middleware = new CircuitBreakerMiddleware(
            'mw-failure-reporter-service',
            null,
            null,
            'test_breaker_mw_throwing',
            'test_breaker_mw_lock',
        );

        $previousLogConfig = Log::getConfig('default');
        Log::drop('default');
        Log::setConfig('default', ['className' => ThrowingLogEngine::class]);

        ThrowingIncrementCacheEngine::$failIncrement = true;
        ExampleFailingJob::$behavior = 'throw';
        try {
            $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 96]);
            $finished = $this->handle($middleware, $message);
        } finally {
            ThrowingIncrementCacheEngine::$failIncrement = false;
            ExampleFailingJob::$behavior = null;
            Log::drop('default');
            if (is_array($previousLogConfig)) {
                Log::setConfig('default', $previousLogConfig);
            }
        }

        $result = $finished->getLastStamp(HandledStamp::class)?->getResult();
        $this->assertInstanceOf(Result::class, $result);
        $this->assertSame(Processor::REQUEUE, $result->getStatus());
        $this->assertCount(1, ExampleFailingJob::$executed);
    }

    /**
     * @return void
     */
    public function testCacheDownAndReporterThrowsStillHolds(): void
    {
        $middleware = new CircuitBreakerMiddleware(
            'broken-backend-reporter',
            null,
            null,
            'missing_breaker_config',
            'test_breaker_mw_lock',
        );

        $previousLogConfig = Log::getConfig('default');
        Log::drop('default');
        Log::setConfig('default', ['className' => ThrowingLogEngine::class]);

        try {
            $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 97]);
            $this->handle($middleware, $message);
        } finally {
            Log::drop('default');
            if (is_array($previousLogConfig)) {
                Log::setConfig('default', $previousLogConfig);
            }
        }

        $this->assertSame([], ExampleFailingJob::$executed);
        $this->assertJobQueuedWithDelay(ExampleFailingJob::class, 10);
    }

    /**
     * @return void
     */
    public function testCacheDownWithConfigDisabledPassesThrough(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker.enabled', false);

        $middleware = new CircuitBreakerMiddleware(
            'broken-backend-disabled',
            null,
            null,
            'missing_breaker_config',
            'test_breaker_mw_lock',
        );

        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 98]);
        $this->handle($middleware, $message);

        $this->assertCount(1, ExampleFailingJob::$executed);
    }

    /**
     * @return void
     */
    public function testBookkeepingFailureIsLogged(): void
    {
        $middleware = new CircuitBreakerMiddleware(
            'broken-backend-logged',
            null,
            null,
            'missing_breaker_config',
            'test_breaker_mw_lock',
        );

        $previousLogConfig = Log::getConfig('default');
        Log::drop('default');
        Log::setConfig('default', ['className' => RecordingLogEngine::class]);
        RecordingLogEngine::$records = [];

        try {
            $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 99]);
            $this->handle($middleware, $message);
        } finally {
            Log::drop('default');
            if (is_array($previousLogConfig)) {
                Log::setConfig('default', $previousLogConfig);
            }
        }

        $this->assertSame([], ExampleFailingJob::$executed);
        $this->assertNotSame([], RecordingLogEngine::$records);
        $this->assertSame('error', RecordingLogEngine::$records[0]['level']);
    }

    /**
     * Parked copies carry their park count in metadata; once the count
     * passes the job max attempts, parking stops and the job is rejected
     * instead of being re-queued forever.
     *
     * @return void
     */
    public function testParkBudgetExhaustedRejectsInsteadOfParking(): void
    {
        ExampleFailingJob::$maxAttempts = 2;
        JobAttributeReader::clearCache();
        try {
            $middleware = $this->middleware('park-budget');
            $breaker = $this->breaker('park-budget');
            for ($i = 0; $i < 2; $i++) {
                $breaker->recordFailure(new RuntimeException('boom'));
            }
            $this->assertTrue($breaker->isOpen());

            $first = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 101]);
            $finished = $this->handle($middleware, $first);
            $this->assertSame(Processor::ACK, $finished->getLastStamp(HandledStamp::class)?->getResult());

            $queued = $this->getQueuedJobsByClass(ExampleFailingJob::class);
            $this->assertCount(1, $queued);
            $this->assertSame(1, $queued[0]['metadata']['_breakerParkCount'] ?? null);

            $second = $this->buildMiddlewareMessage(
                ExampleFailingJob::class,
                ['id' => 101],
                false,
                ['_breakerParkCount' => 2],
            );
            $finished = $this->handle($middleware, $second);

            $this->assertSame(Processor::REJECT, $finished->getLastStamp(HandledStamp::class)?->getResult());
            $this->assertCount(1, $this->getQueuedJobsByClass(ExampleFailingJob::class));
            $this->assertSame([], ExampleFailingJob::$executed);
        } finally {
            ExampleFailingJob::$maxAttempts = 1;
            JobAttributeReader::clearCache();
        }
    }

    /**
     * The first park stamps an expiry deadline in metadata; later parks
     * forward only the remaining seconds, and an elapsed deadline rejects
     * instead of parking.
     *
     * @return void
     */
    public function testParkForwardsRemainingExpiryAndRejectsWhenElapsed(): void
    {
        ExampleFailingJob::$maxAttempts = 10;
        JobAttributeReader::clearCache();
        $this->configureService('park-expiry');
        Configure::write('CrustumQueue.CircuitBreaker.services.park-expiry.timeout', 600);
        $middleware = $this->plainMiddleware('park-expiry');
        $breaker = new CircuitBreaker('park-expiry');
        for ($i = 0; $i < 2; $i++) {
            $breaker->recordFailure(new RuntimeException('boom'));
        }
        $this->assertTrue($breaker->isOpen());

        $start = DateTime::now()->getTimestamp();
        $first = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 102]);
        $first->getOriginalMessage()->setProperty('enqueue.expire', 90);
        $this->handle($middleware, $first);

        $queued = $this->getQueuedJobsByClass(ExampleFailingJob::class);
        $this->assertCount(1, $queued);
        $this->assertSame(90, $queued[0]['options']['expires']);
        $this->assertSame($start + 90, $queued[0]['metadata']['_breakerParkDeadline'] ?? null);

        DateTime::setTestNow(new DateTime('2026-01-01 00:00:50'));
        $second = $this->buildMiddlewareMessage(
            ExampleFailingJob::class,
            ['id' => 102],
            false,
            [
                '_breakerParkCount' => 1,
                '_breakerParkDeadline' => $start + 90,
            ],
        );
        $this->handle($middleware, $second);

        $queued = $this->getQueuedJobsByClass(ExampleFailingJob::class);
        $this->assertCount(2, $queued);
        $this->assertSame(40, $queued[1]['options']['expires']);

        DateTime::setTestNow(new DateTime('2026-01-01 00:01:40'));
        $third = $this->buildMiddlewareMessage(
            ExampleFailingJob::class,
            ['id' => 102],
            false,
            [
                '_breakerParkCount' => 2,
                '_breakerParkDeadline' => $start + 90,
            ],
        );
        $finished = $this->handle($middleware, $third);

        $this->assertSame(Processor::REJECT, $finished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertCount(2, $this->getQueuedJobsByClass(ExampleFailingJob::class));
        $this->assertSame([], ExampleFailingJob::$executed);

        ExampleFailingJob::$maxAttempts = 1;
        JobAttributeReader::clearCache();
    }

    /**
     * A job without a static max attempts gets a default
     * budget of one park; exhausting it rejects the job through the
     * failed path (failed event fired), not a silent drop.
     *
     * @return void
     */
    public function testParkBudgetDefaultsToOneAndDeathFiresFailedEvent(): void
    {
        $failedSubjects = [];
        $listener = static function ($event) use (&$failedSubjects): void {
            $failedSubjects[] = $event->getSubject();
        };
        EventManager::instance()->on('Consumption.LimitAttemptsExtension.failed', $listener);

        try {
            $middleware = $this->middleware('park-default-budget');
            $breaker = $this->breaker('park-default-budget');
            $breaker->forceOpen();
            $this->assertTrue($breaker->isOpen());

            // ExampleDispatchableJob defines no static $maxAttempts.
            $first = $this->buildMiddlewareMessage(ExampleDispatchableJob::class, ['id' => 103]);
            $finished = $this->handle($middleware, $first);
            $this->assertSame(Processor::ACK, $finished->getLastStamp(HandledStamp::class)?->getResult());
            $this->assertCount(1, $this->getQueuedJobsByClass(ExampleDispatchableJob::class));

            $second = $this->buildMiddlewareMessage(
                ExampleDispatchableJob::class,
                ['id' => 103],
                false,
                ['_breakerParkCount' => 1],
            );
            $finished = $this->handle($middleware, $second);
        } finally {
            EventManager::instance()->off('Consumption.LimitAttemptsExtension.failed', $listener);
        }

        $this->assertSame(Processor::REJECT, $finished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertCount(1, $this->getQueuedJobsByClass(ExampleDispatchableJob::class));
        $this->assertCount(1, $failedSubjects);
        $this->assertInstanceOf(Message::class, $failedSubjects[0]);
    }

    /**
     * The park count starts from the transport attempts the job already
     * burned on real executions, so parks and failures share one budget.
     *
     * @return void
     */
    public function testParkCountStartsFromTransportAttempts(): void
    {
        ExampleFailingJob::$maxAttempts = 3;
        JobAttributeReader::clearCache();
        try {
            $middleware = $this->middleware('park-unified');
            $breaker = $this->breaker('park-unified');
            $breaker->forceOpen();
            $this->assertTrue($breaker->isOpen());

            $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 104]);
            $message->getOriginalMessage()->setProperty('attempts', 2);
            $this->handle($middleware, $message);

            $queued = $this->getQueuedJobsByClass(ExampleFailingJob::class);
            $this->assertCount(1, $queued);
            $this->assertSame(3, $queued[0]['metadata']['_breakerParkCount'] ?? null);
        } finally {
            ExampleFailingJob::$maxAttempts = 1;
            JobAttributeReader::clearCache();
        }
    }

    /**
     * A probe job that rejects neither closes nor reopens the circuit,
     * counts nothing, and frees the probe slot for the next probe.
     *
     * @return void
     */
    public function testProbeRejectReleasesSlotWithoutCounting(): void
    {
        $middleware = $this->middleware('probe-reject');
        $breaker = $this->breaker('probe-reject');
        $breaker->forceOpen();
        DateTime::setTestNow(new DateTime('2026-01-01 00:01:01'));
        $this->assertFalse($breaker->isOpen());
        $this->assertTrue($breaker->isHalfOpen());

        ExampleFailingJob::$behavior = 'reject';
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 105]);
        $this->handle($middleware, $message);

        $this->assertTrue($breaker->isHalfOpen());
        $stats = $breaker->getStats();
        $this->assertSame(0, $stats['attempts']);
        $this->assertSame(0, $stats['failures']);

        ExampleFailingJob::$behavior = null;
        $probe = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 106]);
        $this->handle($middleware, $probe);

        $this->assertCount(2, ExampleFailingJob::$executed);
        $this->assertTrue($breaker->isClosed());
    }

    /**
     * A probe returning REQUEUE without an exception counts only an
     * attempt, releases the slot, and leaves the circuit half-open.
     *
     * @return void
     */
    public function testProbeExceptionLessRequeueReleasesSlotWithoutReopening(): void
    {
        $middleware = $this->middleware('probe-requeue');
        $breaker = $this->breaker('probe-requeue');
        $breaker->forceOpen();
        DateTime::setTestNow(new DateTime('2026-01-01 00:01:01'));
        $this->assertFalse($breaker->isOpen());
        $this->assertTrue($breaker->isHalfOpen());

        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 107]);
        $this->handleWithResult($middleware, $message, new Result(Processor::REQUEUE));

        $this->assertTrue($breaker->isHalfOpen());
        $stats = $breaker->getStats();
        $this->assertSame(1, $stats['attempts']);
        $this->assertSame(0, $stats['failures']);

        $probe = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 108]);
        $this->handle($middleware, $probe);

        $this->assertCount(1, ExampleFailingJob::$executed);
        $this->assertTrue($breaker->isClosed());
    }

    /**
     * A job-level attribute gates the job by its own service before the
     * queue-level middleware service is consulted.
     *
     * @return void
     */
    public function testAttributeServiceGatesJobBeforeQueueService(): void
    {
        $this->configureService('attr-service');
        $this->configureService('queue-service');
        $attrBreaker = new CircuitBreaker('attr-service');
        $attrBreaker->forceOpen();
        $this->assertTrue($attrBreaker->isOpen());

        ExampleAttributedJob::$executed = [];
        $middleware = $this->plainMiddleware('queue-service');
        $message = $this->buildMiddlewareMessage(ExampleAttributedJob::class, ['id' => 201]);
        $this->handle($middleware, $message);

        $this->assertSame([], ExampleAttributedJob::$executed);
        $queueBreaker = new CircuitBreaker('queue-service');
        $this->assertSame(0, $queueBreaker->getStats()['attempts']);
    }

    /**
     * Repeatable attributes nest: every declared service counts the run.
     *
     * @return void
     */
    public function testRepeatableAttributesAllCountSuccess(): void
    {
        $this->configureService('attr-a');
        $this->configureService('attr-b');
        $this->configureService('queue-service');

        ExampleMultiAttributedJob::$executed = [];
        $middleware = $this->plainMiddleware('queue-service');
        $message = $this->buildMiddlewareMessage(ExampleMultiAttributedJob::class, ['id' => 202]);
        $this->handle($middleware, $message);

        $this->assertCount(1, ExampleMultiAttributedJob::$executed);
        $this->assertSame(1, (new CircuitBreaker('attr-a'))->getStats()['attempts']);
        $this->assertSame(1, (new CircuitBreaker('attr-b'))->getStats()['attempts']);
        $this->assertSame(1, (new CircuitBreaker('queue-service'))->getStats()['attempts']);
    }

    /**
     * A consume pipeline that stamps no outcome is broken, not
     * unknown: it counts as a failure so the breaker trips instead of
     * the transport requeueing blind forever.
     *
     * @return void
     */
    public function testMissingHandledStampCountsAsFailure(): void
    {
        $middleware = $this->middleware('missing-stamp');
        $breaker = $this->breaker('missing-stamp');

        for ($i = 0; $i < 2; $i++) {
            $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 301]);
            $finished = $this->handleWithoutStamp($middleware, $message);
            $this->assertNull($finished->getLastStamp(HandledStamp::class));
        }

        $stats = $breaker->getStats();
        $this->assertSame(2, $stats['attempts']);
        $this->assertSame(2, $stats['failures']);
        $this->assertTrue($breaker->isOpen());
    }

    /**
     * A probe that produces no outcome stamp reopens the circuit like
     * any other counted probe failure.
     *
     * @return void
     */
    public function testMissingHandledStampReopensProbe(): void
    {
        $middleware = $this->middleware('missing-stamp-probe');
        $breaker = $this->breaker('missing-stamp-probe');
        $breaker->forceOpen();
        DateTime::setTestNow(new DateTime('2026-01-01 00:01:01'));
        $this->assertFalse($breaker->isOpen());
        $this->assertTrue($breaker->isHalfOpen());

        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 302]);
        $this->handleWithoutStamp($middleware, $message);

        $this->assertTrue($breaker->isOpen());

        DateTime::setTestNow(new DateTime('2026-01-01 00:02:02'));
        $this->assertFalse($breaker->isOpen());
        $this->assertTrue($breaker->isHalfOpen());
    }

    /**
     * Configure a service whose breaker cannot be constructed (unknown
     * failure classifier class), returning its middleware.
     *
     * @param string $service Service name
     * @return \Crustum\Queue\CircuitBreaker\Middleware\CircuitBreakerMiddleware
     */
    protected function brokenClassifierMiddleware(string $service): CircuitBreakerMiddleware
    {
        $middleware = $this->middleware($service);
        Configure::write(
            "CrustumQueue.CircuitBreaker.services.{$service}.failure_classifier",
            'Missing\\ClassifierClass',
        );

        return $middleware;
    }

    /**
     * Breaker construction failure is part of admission: async the job
     * is held (parked with the fallback delay) without executing, the
     * error is logged instead of escaping the middleware.
     *
     * @return void
     */
    public function testConstructionFailureHoldsJobAsync(): void
    {
        $middleware = $this->brokenClassifierMiddleware('broken-classifier-async');
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 401]);

        $this->handle($middleware, $message);

        $this->assertSame([], ExampleFailingJob::$executed);
        // The service helper configures `release => 20`; the fallback
        // delay honors the per-service release over the default (10).
        $this->assertJobQueuedWithDelay(ExampleFailingJob::class, 20);
    }

    /**
     * The construction-failure fallback delay honors the per-service
     * `release` setting over the configured default.
     *
     * @return void
     */
    public function testConstructionFailureUsesServiceReleaseDelay(): void
    {
        $middleware = $this->brokenClassifierMiddleware('broken-classifier-release');
        Configure::write('CrustumQueue.CircuitBreaker.services.broken-classifier-release.release', 42);
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 403]);

        $this->handle($middleware, $message);

        $this->assertSame([], ExampleFailingJob::$executed);
        $this->assertJobQueuedWithDelay(ExampleFailingJob::class, 42);
    }

    /**
     * In sync mode the same construction failure surfaces to the caller.
     *
     * @return void
     */
    public function testConstructionFailureSurfacesInSync(): void
    {
        $middleware = $this->brokenClassifierMiddleware('broken-classifier-sync');
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 402], true);

        try {
            $this->handle($middleware, $message);
            $this->fail('Expected the breaker construction failure to surface.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('failure_classifier', $exception->getMessage());
        }

        $this->assertSame([], ExampleFailingJob::$executed);
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleFailingJob::class));
    }

    /**
     * The same service declared as a job attribute and as the
     * queue-level middleware is gated once in the closed state:
     * one execution counts one attempt, and the breaker trips only
     * after the configured number of real runs.
     *
     * @return void
     */
    public function testSameServiceAttributeAndQueueCountsOnceClosed(): void
    {
        $this->configureService('attr-service');
        FailingAttributedJob::$executed = [];

        $middleware = $this->plainMiddleware('attr-service');
        $this->handle($middleware, $this->buildMiddlewareMessage(FailingAttributedJob::class, ['id' => 201]));

        $this->assertCount(1, FailingAttributedJob::$executed);
        $stats = (new CircuitBreaker('attr-service'))->getStats();
        $this->assertSame(1, $stats['attempts']);
        $this->assertSame('closed', $stats['state']);

        $this->handle($middleware, $this->buildMiddlewareMessage(FailingAttributedJob::class, ['id' => 202]));

        $this->assertCount(2, FailingAttributedJob::$executed);
        $this->assertTrue((new CircuitBreaker('attr-service'))->isOpen());
    }

    /**
     * Same-service attribute plus queue middleware in half-open:
     * the attribute probe actually executes the job, and a held
     * copy alone (probe slot occupied by another holder) never
     * closes the circuit.
     *
     * @return void
     */
    public function testSameServiceAttributeAndQueueHalfOpenProbeExecutes(): void
    {
        $this->configureService('attr-service');
        $breaker = new CircuitBreaker('attr-service');
        $breaker->forceOpen();

        DateTime::setTestNow(new DateTime('2026-01-01 00:01:01'));
        $this->assertFalse($breaker->isOpen());
        $this->assertTrue($breaker->isHalfOpen());

        ExampleAttributedJob::$executed = [];
        $middleware = $this->plainMiddleware('attr-service');

        $holder = new CircuitBreaker('attr-service');
        $this->assertTrue($holder->getRecoveryStrategy()->allowsAttempt($holder));

        $heldMessage = $this->buildMiddlewareMessage(ExampleAttributedJob::class, ['id' => 301]);
        $this->handle($middleware, $heldMessage);

        $this->assertSame([], ExampleAttributedJob::$executed);
        $this->assertTrue($breaker->isHalfOpen(), 'a held ACK alone must never close the circuit');

        $holder->getRecoveryStrategy()->recordFailure($holder);

        $probeMessage = $this->buildMiddlewareMessage(ExampleAttributedJob::class, ['id' => 302]);
        $this->handle($middleware, $probeMessage);

        $this->assertCount(1, ExampleAttributedJob::$executed);
        $this->assertTrue($breaker->isClosed());
    }

    /**
     * Repeated attributes for the same service collapse to the
     * first declaration.
     *
     * @return void
     */
    public function testRepeatedSameServiceAttributesCollapseToFirst(): void
    {
        $this->configureService('repeat-service');
        $this->configureService('queue-service');
        RepeatedSameServiceAttributedJob::$executed = [];

        $message = $this->buildMiddlewareMessage(RepeatedSameServiceAttributedJob::class, ['id' => 401]);
        $this->handle($this->plainMiddleware('queue-service'), $message);

        $this->assertCount(1, RepeatedSameServiceAttributedJob::$executed);
        $this->assertSame(1, (new CircuitBreaker('repeat-service'))->getStats()['attempts']);
        $this->assertSame(1, (new CircuitBreaker('queue-service'))->getStats()['attempts']);
    }

    /**
     * A JobAware strategy observes jobs turned away while open and
     * while half-open (denied), and is not called for closed runs.
     *
     * @return void
     */
    public function testJobAwareStrategyObservesOpenAndHalfOpenTurnAways(): void
    {
        $spy = new SpyJobAwareRecoveryStrategy();
        $this->configureService('spy-observe-service');
        Configure::write(
            'CrustumQueue.CircuitBreaker.services.spy-observe-service.recovery_strategy',
            $spy,
        );
        $middleware = $this->plainMiddleware('spy-observe-service');

        $closed = $this->buildMiddlewareMessage(
            ExampleFailingJob::class,
            ['id' => 501],
            false,
            ['_uniqueId' => 'spy-closed', '_dispatchedAt' => 100],
        );
        $this->handle($middleware, $closed);
        $this->assertCount(1, ExampleFailingJob::$executed);
        $this->assertSame(0, $spy->observeCalls);
        $this->assertSame(0, $spy->allowsForCalls);

        $breaker = new CircuitBreaker('spy-observe-service');
        $breaker->forceOpen();

        $open = $this->buildMiddlewareMessage(
            ExampleFailingJob::class,
            ['id' => 502],
            false,
            ['_uniqueId' => 'spy-open', '_dispatchedAt' => 200],
        );
        $this->handle($middleware, $open);
        $this->assertCount(1, ExampleFailingJob::$executed);
        $this->assertSame(1, $spy->observeCalls);

        DateTime::setTestNow(new DateTime('2026-01-01 00:01:01'));
        $this->assertFalse($breaker->isOpen());
        $this->assertTrue($breaker->isHalfOpen());

        $halfOpen = $this->buildMiddlewareMessage(
            ExampleFailingJob::class,
            ['id' => 503],
            false,
            ['_uniqueId' => 'spy-half', '_dispatchedAt' => 300],
        );
        $this->handle($middleware, $halfOpen);

        $this->assertCount(1, ExampleFailingJob::$executed);
        $this->assertSame(1, $spy->allowsForCalls);
        $this->assertSame(2, $spy->observeCalls);
    }

    /**
     * A job attribute that cannot be instantiated does not escape
     * the middleware async: it is reported and skipped, and the
     * queue-level stage still runs and counts the job.
     *
     * @return void
     */
    public function testInvalidAttributeIsContainedAsync(): void
    {
        $this->configureService('queue-service');
        InvalidAttributeJob::$executed = [];

        $message = $this->buildMiddlewareMessage(InvalidAttributeJob::class, ['id' => 601]);
        $this->handle($this->plainMiddleware('queue-service'), $message);

        $this->assertCount(1, InvalidAttributeJob::$executed);
        $this->assertSame(1, (new CircuitBreaker('queue-service'))->getStats()['attempts']);
    }

    /**
     * The same invalid attribute surfaces in sync mode, mirroring
     * breaker construction failures.
     *
     * @return void
     */
    public function testInvalidAttributeSurfacesInSync(): void
    {
        $this->configureService('queue-service');
        InvalidAttributeJob::$executed = [];

        $message = $this->buildMiddlewareMessage(InvalidAttributeJob::class, ['id' => 602], true);

        try {
            $this->handle($this->plainMiddleware('queue-service'), $message);
            $this->fail('Expected the invalid attribute TypeError to surface in sync mode.');
        } catch (TypeError $typeError) {
            $this->assertStringContainsString('release', $typeError->getMessage());
        }

        $this->assertSame([], InvalidAttributeJob::$executed);
    }
}

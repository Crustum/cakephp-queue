<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\Bus;

use ArrayObject;
use Cake\Cache\Cache;
use Cake\Event\EventInterface;
use Cake\Event\EventManager;
use Cake\Log\Log;
use Cake\Queue\Attribute\JobAttributeReader;
use Cake\Queue\Bus\BusMiddlewareInterface;
use Cake\Queue\Bus\BusProcessor;
use Cake\Queue\Bus\BusStackInterface;
use Cake\Queue\Bus\Envelope;
use Cake\Queue\Bus\MessageBus;
use Cake\Queue\Bus\Middleware\HandlerMiddleware;
use Cake\Queue\Bus\Middleware\ProcessorAdapterMiddleware;
use Cake\Queue\Bus\Stamp\HandledStamp;
use Cake\Queue\Bus\Stamp\JobMessageStamp;
use Cake\Queue\Bus\Stamp\ReceivedStamp;
use Cake\Queue\Consumption\LimitAttemptsExtension;
use Cake\Queue\Job\Message;
use Cake\Queue\TestSuite\QueueTrait;
use Cake\TestSuite\TestCase;
use Crustum\Queue\Bus\Middleware\FailOnExceptionMiddleware;
use Crustum\Queue\Bus\Middleware\ThrottlesExceptionsMiddleware;
use Crustum\Queue\Contract\RetryDelayAwareInterface;
use Crustum\Queue\Job\JobReleaser;
use Crustum\Queue\Job\MiddlewareJob;
use Crustum\Queue\Limiter\RateLimiter;
use Crustum\Queue\Test\TestCase\Bus\Fixtures\CustomMethodJob;
use Crustum\Queue\Test\TestCase\Bus\Fixtures\MissingMethodJob;
use Crustum\Queue\Test\TestCase\Bus\Fixtures\PrivateMethodJob;
use Crustum\Queue\Test\TestCase\Bus\Fixtures\ThrowingJobExceptionTransportMessage;
use Crustum\Queue\Test\TestCase\Bus\Fixtures\ThrowingMaxAttemptsMessage;
use Crustum\Queue\Test\TestCase\CircuitBreaker\TestStamp;
use Crustum\Queue\Test\TestCase\CircuitBreaker\ThrowingLogEngine;
use Crustum\Queue\Test\TestCase\Job\ExampleFailingJob;
use Crustum\Queue\Test\TestCase\Middleware\MiddlewareTestTrait;
use DateInterval;
use DateTimeInterface;
use Enqueue\Consumption\Context\MessageResult;
use Enqueue\Consumption\Result;
use Enqueue\Null\NullContext;
use Enqueue\Null\NullMessage;
use Interop\Queue\Consumer;
use Interop\Queue\Context;
use Interop\Queue\Message as QueueMessage;
use Interop\Queue\Processor;
use Interop\Queue\Queue;
use InvalidArgumentException;
use LogicException;
use Psr\Log\NullLogger;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * ThrottlesExceptionsMiddleware Test Case
 */
class ThrottlesExceptionsMiddlewareTest extends TestCase
{
    use MiddlewareTestTrait;
    use QueueTrait;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        Cache::setConfig('test_bus_throttle', [
            'className' => 'Array',
            'prefix' => 'test_bus_throttle_',
        ]);
        ExampleFailingJob::$executed = [];
        ExampleFailingJob::$behavior = null;
        ExampleFailingJob::$stack = [];
        ExampleFailingJob::$maxAttempts = 1;
        JobAttributeReader::clearCache();
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        Cache::drop('test_bus_throttle');
        ExampleFailingJob::$executed = [];
        ExampleFailingJob::$behavior = null;
        ExampleFailingJob::$stack = [];
        ExampleFailingJob::$maxAttempts = 1;
        JobAttributeReader::clearCache();
        parent::tearDown();
    }

    /**
     * @param \Crustum\Queue\Limiter\RateLimiter $limiter Counter limiter
     * @param int $maxAttempts Failure budget
     * @param int $decaySeconds Failure window
     * @return \Crustum\Queue\Bus\Middleware\ThrottlesExceptionsMiddleware
     */
    protected function middleware(
        RateLimiter $limiter,
        int $maxAttempts = 10,
        int $decaySeconds = 60,
    ): ThrottlesExceptionsMiddleware {
        $middleware = new ThrottlesExceptionsMiddleware($maxAttempts, $decaySeconds, 'test_bus_throttle');
        $middleware->setLimiter($limiter);

        return $middleware;
    }

    /**
     * @param string $jobClass Job class keyed by default
     * @return string
     */
    protected function keyFor(string $jobClass = ExampleFailingJob::class): string
    {
        return 'crustum-throttles-exceptions:' . md5($jobClass);
    }

    /**
     * @param \Cake\Queue\Job\Message $message Job message
     * @return \Cake\Queue\Bus\Envelope
     */
    protected function envelope(Message $message): Envelope
    {
        return new Envelope(new ArrayObject((array)$message->getArgument()), [
            new JobMessageStamp($message),
            new ReceivedStamp('test'),
        ]);
    }

    /**
     * @param \Crustum\Queue\Bus\Middleware\ThrottlesExceptionsMiddleware $middleware Middleware
     * @param \Cake\Queue\Job\Message $message Job message
     * @return \Cake\Queue\Bus\Envelope
     */
    protected function handleWithHandler(ThrottlesExceptionsMiddleware $middleware, Message $message): Envelope
    {
        $bus = new MessageBus([$middleware, new HandlerMiddleware()]);

        return $bus->handle($this->envelope($message));
    }

    /**
     * @param mixed $result Handled result
     * @return \Cake\Queue\Bus\BusMiddlewareInterface
     */
    protected function handledTerminal(mixed $result): BusMiddlewareInterface
    {
        return new class ($result) implements BusMiddlewareInterface {
            /**
             * @var bool
             */
            public bool $called = false;

            /**
             * @param mixed $result Handled result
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
                $this->called = true;

                return $envelope->withStamp(new HandledStamp($this->result));
            }
        };
    }

    /**
     * @param \Throwable $throwable Exception to throw
     * @return \Cake\Queue\Bus\BusMiddlewareInterface
     */
    protected function throwingTerminal(Throwable $throwable): BusMiddlewareInterface
    {
        return new class ($throwable) implements BusMiddlewareInterface {
            /**
             * @var bool
             */
            public bool $called = false;

            /**
             * @param \Throwable $throwable Exception to throw
             */
            public function __construct(
                private Throwable $throwable,
            ) {
            }

            /**
             * @param \Cake\Queue\Bus\Envelope $envelope Envelope
             * @param \Cake\Queue\Bus\BusStackInterface $stack Stack
             * @return \Cake\Queue\Bus\Envelope
             */
            public function handle(Envelope $envelope, BusStackInterface $stack): Envelope
            {
                $this->called = true;

                throw $this->throwable;
            }
        };
    }

    /**
     * @return void
     */
    public function testAdmissionOverBudgetParksAndSkipsNext(): void
    {
        $limiter = new RateLimiter('test_bus_throttle');
        $middleware = $this->middleware($limiter, 1, 60);
        $key = $this->keyFor();
        $limiter->hit($key, 60);
        $terminal = $this->handledTerminal(Processor::ACK);
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 1]);
        $bus = new MessageBus([$middleware, $terminal]);

        $finished = $bus->handle($this->envelope($message));

        $this->assertFalse($terminal->called);
        $this->assertSame(Processor::ACK, $finished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertSame(1, $limiter->getAttempts($key));

        $queued = $this->getQueuedJobsByClass(ExampleFailingJob::class);
        $this->assertCount(1, $queued);
        $delay = $queued[0]['options']['delay'];
        $this->assertGreaterThanOrEqual(62, $delay);
        $this->assertLessThanOrEqual(63, $delay);
    }

    /**
     * @return void
     */
    public function testHandledRequeueWithJobExceptionHitsAndParksWithBackoffResolver(): void
    {
        $limiter = new RateLimiter('test_bus_throttle');
        $middleware = $this->middleware($limiter);
        $middleware->setBackoff(
            static fn(Throwable $throwable, Envelope $envelope): int => 17,
        );
        ExampleFailingJob::$behavior = 'throw';
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 2]);

        $finished = $this->handleWithHandler($middleware, $message);

        $this->assertCount(1, ExampleFailingJob::$executed);
        $this->assertSame(1, $limiter->getAttempts($this->keyFor()));
        $this->assertSame(Processor::ACK, $finished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertJobQueuedWithDelay(ExampleFailingJob::class, 17);
    }

    /**
     * @return void
     */
    public function testExceptionRetryDelayWinsOverBackoffResolver(): void
    {
        $limiter = new RateLimiter('test_bus_throttle');
        $middleware = $this->middleware($limiter);
        $middleware->setBackoff(
            static fn(Throwable $throwable, Envelope $envelope): int => 7,
        );
        $exception = new class ('provider limited') extends RuntimeException implements RetryDelayAwareInterface {
            /**
             * @return int
             */
            public function retryDelay(): int
            {
                return 45;
            }
        };
        $terminal = $this->throwingTerminal($exception);
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 3]);
        $bus = new MessageBus([$middleware, $terminal]);

        $finished = $bus->handle($this->envelope($message));

        $this->assertSame(1, $limiter->getAttempts($this->keyFor()));
        $this->assertSame(Processor::ACK, $finished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertJobQueuedWithDelay(ExampleFailingJob::class, 45);
    }

    /**
     * @return void
     */
    public function testSuccessClearsCounter(): void
    {
        $limiter = new RateLimiter('test_bus_throttle');
        $middleware = $this->middleware($limiter);
        $key = $this->keyFor();
        $limiter->hit($key, 60);
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 4]);

        $finished = $this->handleWithHandler($middleware, $message);

        $this->assertCount(1, ExampleFailingJob::$executed);
        $this->assertSame(Processor::ACK, $finished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertSame(0, $limiter->getAttempts($key));
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleFailingJob::class));
    }

    /**
     * @return void
     */
    public function testAlreadyAcknowledgedResultClearsCounter(): void
    {
        $limiter = new RateLimiter('test_bus_throttle');
        $middleware = $this->middleware($limiter);
        $key = $this->keyFor();
        $limiter->hit($key, 60);
        $terminal = $this->handledTerminal(new Result(Result::ALREADY_ACKNOWLEDGED));
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 5]);
        $bus = new MessageBus([$middleware, $terminal]);

        $finished = $bus->handle($this->envelope($message));

        $this->assertTrue($terminal->called);
        $result = $finished->getLastStamp(HandledStamp::class)?->getResult();
        $this->assertInstanceOf(Result::class, $result);
        $this->assertSame(Result::ALREADY_ACKNOWLEDGED, $result->getStatus());
        $this->assertSame(0, $limiter->getAttempts($key));
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleFailingJob::class));
    }

    /**
     * @return void
     */
    public function testRejectNeitherHitsNorClears(): void
    {
        $limiter = new RateLimiter('test_bus_throttle');
        $middleware = $this->middleware($limiter);
        $key = $this->keyFor();
        $limiter->hit($key, 60);
        ExampleFailingJob::$behavior = 'reject';
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 6]);

        $finished = $this->handleWithHandler($middleware, $message);

        $this->assertCount(1, ExampleFailingJob::$executed);
        $this->assertSame(Processor::REJECT, $finished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertSame(1, $limiter->getAttempts($key));
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleFailingJob::class));
    }

    /**
     * @return void
     */
    public function testRequeueWithoutJobExceptionPassesThroughWithoutHit(): void
    {
        $limiter = new RateLimiter('test_bus_throttle');
        $middleware = $this->middleware($limiter);
        $terminal = $this->handledTerminal(Processor::REQUEUE);
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 7]);
        $bus = new MessageBus([$middleware, $terminal]);

        $finished = $bus->handle($this->envelope($message));

        $this->assertTrue($terminal->called);
        $this->assertSame(Processor::REQUEUE, $finished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertSame(0, $limiter->getAttempts($this->keyFor()));
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleFailingJob::class));
    }

    /**
     * @return void
     */
    public function testWhenGateFalseHandledRequeuePassesThrough(): void
    {
        $limiter = new RateLimiter('test_bus_throttle');
        $middleware = $this->middleware($limiter);
        $middleware->setWhen(
            static fn(Throwable $throwable, RateLimiter $limiter): bool => false,
        );
        ExampleFailingJob::$behavior = 'throw';
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 8]);

        $finished = $this->handleWithHandler($middleware, $message);

        $this->assertCount(1, ExampleFailingJob::$executed);
        $result = $finished->getLastStamp(HandledStamp::class)?->getResult();
        $this->assertInstanceOf(Result::class, $result);
        $this->assertSame(Processor::REQUEUE, $result->getStatus());
        $this->assertSame(0, $limiter->getAttempts($this->keyFor()));
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleFailingJob::class));
    }

    /**
     * @return void
     */
    public function testWhenGateFalseThrownRethrowsWithoutHit(): void
    {
        $limiter = new RateLimiter('test_bus_throttle');
        $middleware = $this->middleware($limiter);
        $middleware->setWhen(
            static fn(Throwable $throwable, RateLimiter $limiter): bool => false,
        );
        $exception = new RuntimeException('untracked');
        $terminal = $this->throwingTerminal($exception);
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 9]);
        $bus = new MessageBus([$middleware, $terminal]);

        try {
            $bus->handle($this->envelope($message));
            $this->fail('Expected RuntimeException.');
        } catch (RuntimeException $runtimeException) {
            $this->assertSame($exception, $runtimeException);
        }

        $this->assertSame(0, $limiter->getAttempts($this->keyFor()));
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleFailingJob::class));
    }

    /**
     * @return void
     */
    public function testDeleteFastHandledReturnsRejectAndPushesNoCopy(): void
    {
        $limiter = new RateLimiter('test_bus_throttle');
        $middleware = $this->middleware($limiter);
        $middleware->addDeleteWhen(RuntimeException::class);
        ExampleFailingJob::$behavior = 'throw';
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 10]);

        $finished = $this->handleWithHandler($middleware, $message);

        $this->assertCount(1, ExampleFailingJob::$executed);
        $this->assertSame(Processor::REJECT, $finished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertSame(0, $limiter->getAttempts($this->keyFor()));
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleFailingJob::class));
    }

    /**
     * @return void
     */
    public function testFailFastHandledMarksAttemptsAndKeepsRequeue(): void
    {
        $limiter = new RateLimiter('test_bus_throttle');
        $middleware = $this->middleware($limiter);
        $middleware->addFailWhen(RuntimeException::class);
        ExampleFailingJob::$behavior = 'throw';
        ExampleFailingJob::$maxAttempts = 3;
        JobAttributeReader::clearCache();

        try {
            $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 11]);
            $finished = $this->handleWithHandler($middleware, $message);

            $result = $finished->getLastStamp(HandledStamp::class)?->getResult();
            $this->assertInstanceOf(Result::class, $result);
            $this->assertSame(Processor::REQUEUE, $result->getStatus());
            $this->assertSame(0, $limiter->getAttempts($this->keyFor()));
            $this->assertSame([], $this->getQueuedJobsByClass(ExampleFailingJob::class));
            $this->assertSame(
                3,
                $message->getOriginalMessage()->getProperty(LimitAttemptsExtension::ATTEMPTS_PROPERTY),
            );
        } finally {
            ExampleFailingJob::$maxAttempts = 1;
            JobAttributeReader::clearCache();
        }
    }

    /**
     * @return void
     */
    public function testThrownBranchDefaultParksAck(): void
    {
        $limiter = new RateLimiter('test_bus_throttle');
        $middleware = $this->middleware($limiter);
        $terminal = $this->throwingTerminal(new RuntimeException('flaky'));
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 12]);
        $bus = new MessageBus([$middleware, $terminal]);

        $finished = $bus->handle($this->envelope($message));

        $this->assertTrue($terminal->called);
        $this->assertSame(Processor::ACK, $finished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertSame(1, $limiter->getAttempts($this->keyFor()));

        $queued = $this->getQueuedJobsByClass(ExampleFailingJob::class);
        $this->assertCount(1, $queued);
        $this->assertEmpty($queued[0]['options']['delay'] ?? null);
    }

    /**
     * @return void
     */
    public function testThrownDeleteReturnsRejectStamp(): void
    {
        $limiter = new RateLimiter('test_bus_throttle');
        $middleware = $this->middleware($limiter);
        $middleware->addDeleteWhen(InvalidArgumentException::class);
        $terminal = $this->throwingTerminal(new InvalidArgumentException('bad input'));
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 13]);
        $bus = new MessageBus([$middleware, $terminal]);

        $finished = $bus->handle($this->envelope($message));

        $this->assertSame(Processor::REJECT, $finished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertSame(0, $limiter->getAttempts($this->keyFor()));
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleFailingJob::class));
    }

    /**
     * @return void
     */
    public function testThrownFailMarksAttemptsAndReturnsRequeueOutcome(): void
    {
        $limiter = new RateLimiter('test_bus_throttle');
        $middleware = $this->middleware($limiter);
        $middleware->addFailWhen(RuntimeException::class);
        $exception = new RuntimeException('fatal');
        $terminal = $this->throwingTerminal($exception);
        ExampleFailingJob::$maxAttempts = 4;
        JobAttributeReader::clearCache();

        try {
            $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 14]);
            $bus = new MessageBus([$middleware, $terminal]);

            $finished = $bus->handle($this->envelope($message));

            $result = $finished->getLastStamp(HandledStamp::class)?->getResult();
            $this->assertInstanceOf(Result::class, $result);
            $this->assertSame(Processor::REQUEUE, $result->getStatus());
            $this->assertSame(
                4,
                $message->getOriginalMessage()->getProperty(LimitAttemptsExtension::ATTEMPTS_PROPERTY),
            );
            $this->assertSame($exception, $message->getOriginalMessage()->getProperty('jobException'));
            $this->assertSame(0, $limiter->getAttempts($this->keyFor()));
            $this->assertSame([], $this->getQueuedJobsByClass(ExampleFailingJob::class));
        } finally {
            ExampleFailingJob::$maxAttempts = 1;
            JobAttributeReader::clearCache();
        }
    }

    /**
     * A handled-failure park releases the finished envelope, so
     * sendable stamps added downstream survive into the parked copy
     * alongside method, dtoClass, metadata, expires and priority.
     *
     * @return void
     */
    public function testHandledParkPreservesFinishedEnvelopeStampsAndCopyFields(): void
    {
        $limiter = new RateLimiter('test_bus_throttle');
        $middleware = $this->middleware($limiter);
        $middleware->setBackoff(9);

        $transport = new NullMessage((string)json_encode([
            'class' => [CustomMethodJob::class, 'customMethod'],
            'args' => [['id' => 15]],
            'data' => ['id' => 15],
            'dtoClass' => stdClass::class,
            'metadata' => ['custom' => 'v'],
            'requeueOptions' => ['config' => 'default', 'queue' => 'default', 'priority' => 'high'],
        ]));
        $transport->setProperty('enqueue.expire', 600);
        $message = new Message($transport, new NullContext());

        $downstream = new class implements BusMiddlewareInterface {
            /**
             * @param \Cake\Queue\Bus\Envelope $envelope Envelope
             * @param \Cake\Queue\Bus\BusStackInterface $stack Stack
             * @return \Cake\Queue\Bus\Envelope
             */
            public function handle(Envelope $envelope, BusStackInterface $stack): Envelope
            {
                $jobMessage = $envelope->getLastStamp(JobMessageStamp::class)?->getMessage();
                $jobMessage?->getOriginalMessage()->setProperty(
                    'jobException',
                    new RuntimeException('flaky'),
                );

                return $envelope
                    ->withStamp(new TestStamp('downstream'))
                    ->withStamp(new HandledStamp(Processor::REQUEUE));
            }
        };

        $envelope = new Envelope(new ArrayObject(['id' => 15]), [
            new JobMessageStamp($message),
            new ReceivedStamp('test'),
            new TestStamp('incoming'),
        ]);
        $bus = new MessageBus([$middleware, $downstream]);

        $finished = $bus->handle($envelope);

        $this->assertSame(Processor::ACK, $finished->getLastStamp(HandledStamp::class)?->getResult());
        $queued = $this->getQueuedJobsByClass(CustomMethodJob::class);
        $this->assertCount(1, $queued);
        $this->assertSame('customMethod', $queued[0]['method']);
        $this->assertSame(stdClass::class, $queued[0]['dtoClass']);
        $this->assertSame('v', $queued[0]['metadata']['custom'] ?? null);
        $stampValues = array_column($queued[0]['metadata']['stamps'] ?? [], 'value');
        $this->assertContains('incoming', $stampValues);
        $this->assertContains('downstream', $stampValues);
        $this->assertSame(9, $queued[0]['options']['delay']);
        $this->assertSame(600, $queued[0]['options']['expires']);
        $this->assertSame('high', $queued[0]['options']['priority']);
    }

    /**
     * An inner middleware throwing (e.g. a park failure from the
     * releaser) is treated by the outer throttle as a terminal
     * failure: exactly one hit, one parked copy, ACK outcome — the
     * inner failure does not mask or double-count.
     *
     * @return void
     */
    public function testOuterThrottleCatchesInnerParkFailureOnce(): void
    {
        $limiter = new RateLimiter('test_bus_throttle');
        $middleware = $this->middleware($limiter);
        $inner = new class implements BusMiddlewareInterface {
            /**
             * @param \Cake\Queue\Bus\Envelope $envelope Envelope
             * @param \Cake\Queue\Bus\BusStackInterface $stack Stack
             * @return \Cake\Queue\Bus\Envelope
             * @throws \RuntimeException Always, simulating a park failure
             */
            public function handle(Envelope $envelope, BusStackInterface $stack): Envelope
            {
                throw new RuntimeException('Cannot release a job with delay in sync mode');
            }
        };
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 16]);
        $bus = new MessageBus([$middleware, $inner]);

        $finished = $bus->handle($this->envelope($message));

        $this->assertSame(Processor::ACK, $finished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertSame(1, $limiter->getAttempts($this->keyFor()));
        $this->assertCount(1, $this->getQueuedJobsByClass(ExampleFailingJob::class));
    }

    /**
     * A malformed target reaches the terminal (which rejects poison)
     * instead of throwing pre-terminal into a requeue loop.
     *
     * @return void
     */
    public function testPoisonMessageReachesTerminal(): void
    {
        $limiter = new RateLimiter('test_bus_throttle');
        $middleware = $this->middleware($limiter);
        $terminal = $this->handledTerminal(Processor::REJECT);

        $transport = new NullMessage((string)json_encode([
            'class' => 'not-a-pair',
            'args' => [['id' => 17]],
            'data' => ['id' => 17],
            'requeueOptions' => ['config' => 'default', 'queue' => 'default', 'priority' => null],
        ]));
        $message = new Message($transport, new NullContext());
        $bus = new MessageBus([$middleware, $terminal]);

        $finished = $bus->handle($this->envelope($message));

        $this->assertTrue($terminal->called);
        $this->assertSame(Processor::REJECT, $finished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertSame(0, $limiter->getAttempts($this->keyFor()));
    }

    /**
     * A target with the right pair shape but non-string elements is
     * poison too: it must reach the terminal instead of throwing a
     * pre-terminal `TypeError` from typed key derivation.
     *
     * @return void
     */
    public function testNonStringPairPoisonReachesTerminal(): void
    {
        foreach ([[123, 456], [null, null]] as $target) {
            $limiter = new RateLimiter('test_bus_throttle');
            $middleware = $this->middleware($limiter);
            $terminal = $this->handledTerminal(Processor::REJECT);

            $transport = new NullMessage((string)json_encode([
                'class' => $target,
                'args' => [['id' => 18]],
                'data' => ['id' => 18],
                'requeueOptions' => ['config' => 'default', 'queue' => 'default', 'priority' => null],
            ]));
            $message = new Message($transport, new NullContext());
            $bus = new MessageBus([$middleware, $terminal]);

            $finished = $bus->handle($this->envelope($message));

            $this->assertTrue($terminal->called);
            $this->assertSame(Processor::REJECT, $finished->getLastStamp(HandledStamp::class)?->getResult());
            $this->assertSame(0, $limiter->getAttempts($this->keyFor()));
        }
    }

    /**
     * @return \Crustum\Queue\Job\JobReleaser
     */
    protected function failingReleaser(): JobReleaser
    {
        return new class extends JobReleaser {
            /**
             * @param \Cake\Queue\Bus\Envelope $envelope Envelope to release
             * @param int $delay Delay in seconds
             * @return void
             * @throws \RuntimeException Always, simulating a park failure
             */
            public function release(Envelope $envelope, int $delay): void
            {
                throw new RuntimeException('park failed');
            }
        };
    }

    /**
     * @param \Crustum\Queue\Bus\Middleware\ThrottlesExceptionsMiddleware $middleware Middleware
     * @param string $predicate Predicate name to make throw
     * @return void
     */
    protected function configureThrowingPredicate(ThrottlesExceptionsMiddleware $middleware, string $predicate): void
    {
        if ($predicate === 'when') {
            $middleware->setWhen(
                static fn(Throwable $throwable, RateLimiter $limiter): bool => throw new LogicException('when predicate down'),
            );

            return;
        }
        if ($predicate === 'report') {
            $middleware->setReport(
                static fn(Throwable $throwable, RateLimiter $limiter): bool => throw new LogicException('report predicate down'),
            );

            return;
        }
        if ($predicate === 'delete') {
            $middleware->addDeleteWhen(
                static fn(Throwable $throwable): bool => throw new LogicException('delete predicate down'),
            );

            return;
        }
        $middleware->addFailWhen(
            static fn(Throwable $throwable): bool => throw new LogicException('fail predicate down'),
        );
    }

    /**
     * @return \Crustum\Queue\Limiter\RateLimiter Limiter whose hit always throws
     */
    protected function hitThrowingLimiter(): RateLimiter
    {
        return new class ('test_bus_throttle') extends RateLimiter {
            /**
             * @param string $key Counter key
             * @param \DateTimeInterface|\DateInterval|int $decaySeconds Window length
             * @return int
             * @throws \LogicException Always, simulating a cache failure at the hit instant
             */
            public function hit(string $key, DateTimeInterface|DateInterval|int $decaySeconds = 60): int
            {
                throw new LogicException('hit down');
            }
        };
    }

    /**
     * @return \Crustum\Queue\Limiter\RateLimiter Limiter whose clear always throws
     */
    protected function clearThrowingLimiter(): RateLimiter
    {
        return new class ('test_bus_throttle') extends RateLimiter {
            /**
             * @param string $key Counter key
             * @return void
             * @throws \LogicException Always, simulating a cache failure at the clear instant
             */
            public function clear(string $key): void
            {
                throw new LogicException('clear down');
            }
        };
    }

    /**
     * @return \Crustum\Queue\Limiter\RateLimiter Limiter whose budget check always throws
     */
    protected function isLimitedThrowingLimiter(): RateLimiter
    {
        return new class ('test_bus_throttle') extends RateLimiter {
            /**
             * @param string $key Counter key
             * @param int $maxAttempts Failure budget
             * @return bool
             * @throws \LogicException Always, simulating a cache failure at the budget check
             */
            public function isLimited(string $key, int $maxAttempts): bool
            {
                throw new LogicException('isLimited down');
            }
        };
    }

    /**
     * Build a transport message for an arbitrary target pair.
     *
     * @param mixed $target Target pair
     * @param int $attempts Transport attempts property
     * @param bool $sync Annotate as a sync message
     * @return \Enqueue\Null\NullMessage
     */
    protected function transportForTarget(mixed $target, int $attempts = 1, bool $sync = false): NullMessage
    {
        $transport = new NullMessage((string)json_encode([
            'class' => $target,
            'args' => [['id' => 99]],
            'data' => ['id' => 99],
            'requeueOptions' => ['config' => 'default', 'queue' => 'default', 'priority' => null],
        ]));
        $transport->setProperty('attempts', $attempts);
        if ($sync) {
            $transport->setProperty('sync', true);
        }

        return $transport;
    }

    /**
     * Terminal stub recording the original failure and handling as requeue.
     *
     * @param \Throwable $original Original job failure
     * @param bool $addDownstreamStamp Whether to add a downstream test stamp
     * @return \Cake\Queue\Bus\BusMiddlewareInterface
     */
    protected function handledFailureTerminal(
        Throwable $original,
        bool $addDownstreamStamp = false,
    ): BusMiddlewareInterface {
        return new class ($original, $addDownstreamStamp) implements BusMiddlewareInterface {
            /**
             * @param \Throwable $original Original job failure
             * @param bool $addDownstreamStamp Whether to add a downstream test stamp
             */
            public function __construct(
                private Throwable $original,
                private bool $addDownstreamStamp,
            ) {
            }

            /**
             * @param \Cake\Queue\Bus\Envelope $envelope Envelope
             * @param \Cake\Queue\Bus\BusStackInterface $stack Stack
             * @return \Cake\Queue\Bus\Envelope
             */
            public function handle(Envelope $envelope, BusStackInterface $stack): Envelope
            {
                $message = $envelope->getLastStamp(JobMessageStamp::class)?->getMessage();
                $message?->getOriginalMessage()->setProperty('jobException', $this->original);

                $finished = $envelope;
                if ($this->addDownstreamStamp) {
                    $finished = $finished->withStamp(new TestStamp('downstream'));
                }

                return $finished->withStamp(new HandledStamp(Processor::REQUEUE));
            }
        };
    }

    /**
     * A failing handled-branch park is contained: logged and
     * converted to a requeue outcome carrying the original job
     * failure, instead of bubbling out of the worker past the
     * terminal or masking it with the park failure.
     *
     * @return void
     */
    public function testHandledParkFailureBecomesRequeue(): void
    {
        $limiter = new RateLimiter('test_bus_throttle');
        $middleware = new ThrottlesExceptionsMiddleware(10, 60, 'test_bus_throttle', $this->failingReleaser());
        $middleware->setLimiter($limiter);
        ExampleFailingJob::$behavior = 'throw';

        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 19]);
        $finished = $this->handleWithHandler($middleware, $message);

        $result = $finished->getLastStamp(HandledStamp::class)?->getResult();
        $status = $result instanceof Result ? $result->getStatus() : (string)$result;
        $this->assertSame(Processor::REQUEUE, $status);
        $this->assertSame(1, $limiter->getAttempts($this->keyFor()));

        $jobException = $message->getOriginalMessage()->getProperty('jobException');
        $this->assertInstanceOf(RuntimeException::class, $jobException);
        $this->assertSame('job boom', $jobException->getMessage());
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleFailingJob::class));
    }

    /**
     * A failing thrown-branch park is contained the same way: one
     * hit before containment, requeue outcome, and the original
     * throwable kept as the job exception.
     *
     * @return void
     */
    public function testThrownParkFailureBecomesRequeueWithOriginal(): void
    {
        $limiter = new RateLimiter('test_bus_throttle');
        $middleware = new ThrottlesExceptionsMiddleware(10, 60, 'test_bus_throttle', $this->failingReleaser());
        $middleware->setLimiter($limiter);
        $original = new RuntimeException('orig-thrown-park');
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 31]);
        $bus = new MessageBus([$middleware, $this->throwingTerminal($original)]);

        $finished = $bus->handle($this->envelope($message));

        $result = $finished->getLastStamp(HandledStamp::class)?->getResult();
        $status = $result instanceof Result ? $result->getStatus() : (string)$result;
        $this->assertSame(Processor::REQUEUE, $status);
        $this->assertSame(1, $limiter->getAttempts($this->keyFor()));
        $this->assertSame($original, $message->getOriginalMessage()->getProperty('jobException'));
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleFailingJob::class));
    }

    /**
     * A throwing backoff closure in the handled branch is
     * contained: one hit before containment, requeue outcome, and
     * the original throwable kept as the job exception.
     *
     * @return void
     */
    public function testHandledBackoffFailureBecomesRequeueWithOriginal(): void
    {
        $limiter = new RateLimiter('test_bus_throttle');
        $middleware = $this->middleware($limiter);
        $middleware->setBackoff(
            static fn(Throwable $throwable, Envelope $envelope): int => throw new LogicException('backoff down'),
        );
        $original = new RuntimeException('orig-handled-backoff');
        $inner = new class ($original) implements BusMiddlewareInterface {
            /**
             * @param \RuntimeException $original Original job failure
             */
            public function __construct(
                private RuntimeException $original,
            ) {
            }

            /**
             * @param \Cake\Queue\Bus\Envelope $envelope Envelope
             * @param \Cake\Queue\Bus\BusStackInterface $stack Stack
             * @return \Cake\Queue\Bus\Envelope
             */
            public function handle(Envelope $envelope, BusStackInterface $stack): Envelope
            {
                $message = $envelope->getLastStamp(JobMessageStamp::class)?->getMessage();
                $message?->getOriginalMessage()->setProperty('jobException', $this->original);

                return $envelope->withStamp(new HandledStamp(Processor::REQUEUE));
            }
        };
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 32]);
        $bus = new MessageBus([$middleware, $inner]);

        $finished = $bus->handle($this->envelope($message));

        $result = $finished->getLastStamp(HandledStamp::class)?->getResult();
        $status = $result instanceof Result ? $result->getStatus() : (string)$result;
        $this->assertSame(Processor::REQUEUE, $status);
        $this->assertSame(1, $limiter->getAttempts($this->keyFor()));
        $this->assertSame($original, $message->getOriginalMessage()->getProperty('jobException'));
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleFailingJob::class));
    }

    /**
     * A throwing backoff closure in the thrown branch is
     * contained: one hit before containment, requeue outcome, and
     * the original throwable kept as the job exception.
     *
     * @return void
     */
    public function testThrownBackoffFailureBecomesRequeueWithOriginal(): void
    {
        $limiter = new RateLimiter('test_bus_throttle');
        $middleware = $this->middleware($limiter);
        $middleware->setBackoff(
            static fn(Throwable $throwable, Envelope $envelope): int => throw new LogicException('backoff down'),
        );
        $original = new RuntimeException('orig-thrown-backoff');
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 33]);
        $bus = new MessageBus([$middleware, $this->throwingTerminal($original)]);

        $finished = $bus->handle($this->envelope($message));

        $result = $finished->getLastStamp(HandledStamp::class)?->getResult();
        $status = $result instanceof Result ? $result->getStatus() : (string)$result;
        $this->assertSame(Processor::REQUEUE, $status);
        $this->assertSame(1, $limiter->getAttempts($this->keyFor()));
        $this->assertSame($original, $message->getOriginalMessage()->getProperty('jobException'));
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleFailingJob::class));
    }

    /**
     * Each policy predicate throwing in the handled branch is
     * contained: logged, converted to a requeue outcome on the
     * finished envelope, with the original throwable preserved as
     * the job exception and no limiter hit.
     *
     * @return void
     */
    public function testHandledPredicateThrowsBecomeRequeueWithOriginal(): void
    {
        foreach (['when', 'report', 'delete', 'fail'] as $predicate) {
            $limiter = new RateLimiter('test_bus_throttle');
            $middleware = $this->middleware($limiter);
            $this->configureThrowingPredicate($middleware, $predicate);
            $original = new RuntimeException('orig-handled-' . $predicate);
            $inner = new class ($original) implements BusMiddlewareInterface {
                /**
                 * @param \RuntimeException $original Original job failure
                 */
                public function __construct(
                    private RuntimeException $original,
                ) {
                }

                /**
                 * @param \Cake\Queue\Bus\Envelope $envelope Envelope
                 * @param \Cake\Queue\Bus\BusStackInterface $stack Stack
                 * @return \Cake\Queue\Bus\Envelope
                 */
                public function handle(Envelope $envelope, BusStackInterface $stack): Envelope
                {
                    $message = $envelope->getLastStamp(JobMessageStamp::class)?->getMessage();
                    $message?->getOriginalMessage()->setProperty('jobException', $this->original);

                    return $envelope->withStamp(new HandledStamp(Processor::REQUEUE));
                }
            };
            $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 34]);
            $bus = new MessageBus([$middleware, $inner]);

            $finished = $bus->handle($this->envelope($message));

            $result = $finished->getLastStamp(HandledStamp::class)?->getResult();
            $status = $result instanceof Result ? $result->getStatus() : (string)$result;
            $this->assertSame(Processor::REQUEUE, $status, 'predicate: ' . $predicate);
            $this->assertSame($original, $message->getOriginalMessage()->getProperty('jobException'), 'predicate: ' . $predicate);
            $this->assertSame(0, $limiter->getAttempts($this->keyFor()), 'predicate: ' . $predicate);
            $this->assertSame([], $this->getQueuedJobsByClass(ExampleFailingJob::class), 'predicate: ' . $predicate);
        }
    }

    /**
     * Each policy predicate throwing in the thrown branch is
     * contained: logged, converted to a requeue outcome, with the
     * original throwable preserved as the job exception instead of
     * the predicate throwable replacing it.
     *
     * @return void
     */
    public function testThrownPredicateThrowsBecomeRequeueWithOriginal(): void
    {
        foreach (['when', 'report', 'delete', 'fail'] as $predicate) {
            $limiter = new RateLimiter('test_bus_throttle');
            $middleware = $this->middleware($limiter);
            $this->configureThrowingPredicate($middleware, $predicate);
            $original = new RuntimeException('orig-thrown-' . $predicate);
            $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 35]);
            $bus = new MessageBus([$middleware, $this->throwingTerminal($original)]);

            $finished = $bus->handle($this->envelope($message));

            $result = $finished->getLastStamp(HandledStamp::class)?->getResult();
            $status = $result instanceof Result ? $result->getStatus() : (string)$result;
            $this->assertSame(Processor::REQUEUE, $status, 'predicate: ' . $predicate);
            $this->assertSame($original, $message->getOriginalMessage()->getProperty('jobException'), 'predicate: ' . $predicate);
            $this->assertSame(0, $limiter->getAttempts($this->keyFor()), 'predicate: ' . $predicate);
            $this->assertSame([], $this->getQueuedJobsByClass(ExampleFailingJob::class), 'predicate: ' . $predicate);
        }
    }

    /**
     * A predicate throwing behind the real handler does not bubble
     * out of `BusProcessor`: the contained requeue outcome reaches
     * the worker with the original job exception recorded.
     *
     * @return void
     */
    public function testPredicateThrowDoesNotBubbleOutOfBusProcessor(): void
    {
        ExampleFailingJob::$behavior = 'throw';
        $limiter = new RateLimiter('test_bus_throttle');
        $middleware = $this->middleware($limiter);
        $this->configureThrowingPredicate($middleware, 'delete');
        $bus = new MessageBus([$middleware, new HandlerMiddleware()]);
        $transport = $this->jobTransport(36);

        $result = (new BusProcessor($bus))->process($transport, new NullContext());

        $this->assertSame(Processor::REQUEUE, (string)$result);
        $jobException = $transport->getProperty('jobException');
        $this->assertInstanceOf(RuntimeException::class, $jobException);
        $this->assertSame('job boom', $jobException->getMessage());
        $this->assertSame(1, $transport->getProperty('attempts'));
        $this->assertSame(0, $limiter->getAttempts($this->keyFor()));
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleFailingJob::class));
    }

    /**
     * A limiter hit throwing in the handled branch is contained
     * with the park failures: logged, converted to a requeue
     * outcome with the original throwable preserved, and no hit
     * recorded.
     *
     * @return void
     */
    public function testHandledHitFailureBecomesRequeueWithOriginal(): void
    {
        $limiter = $this->hitThrowingLimiter();
        $middleware = $this->middleware($limiter);
        $original = new RuntimeException('orig-handled-hit');
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 37]);
        $bus = new MessageBus([$middleware, $this->handledFailureTerminal($original)]);

        $finished = $bus->handle($this->envelope($message));

        $result = $finished->getLastStamp(HandledStamp::class)?->getResult();
        $status = $result instanceof Result ? $result->getStatus() : (string)$result;
        $this->assertSame(Processor::REQUEUE, $status);
        $this->assertSame($original, $message->getOriginalMessage()->getProperty('jobException'));
        $this->assertSame(0, $limiter->getAttempts($this->keyFor()));
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleFailingJob::class));
    }

    /**
     * A limiter hit throwing in the thrown branch is contained
     * the same way: logged, converted to a requeue outcome with
     * the original throwable preserved, and no hit recorded.
     *
     * @return void
     */
    public function testThrownHitFailureBecomesRequeueWithOriginal(): void
    {
        $limiter = $this->hitThrowingLimiter();
        $middleware = $this->middleware($limiter);
        $original = new RuntimeException('orig-thrown-hit');
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 38]);
        $bus = new MessageBus([$middleware, $this->throwingTerminal($original)]);

        $finished = $bus->handle($this->envelope($message));

        $result = $finished->getLastStamp(HandledStamp::class)?->getResult();
        $status = $result instanceof Result ? $result->getStatus() : (string)$result;
        $this->assertSame(Processor::REQUEUE, $status);
        $this->assertSame($original, $message->getOriginalMessage()->getProperty('jobException'));
        $this->assertSame(0, $limiter->getAttempts($this->keyFor()));
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleFailingJob::class));
    }

    /**
     * A limiter hit throwing behind the real handler does not
     * bubble out of `BusProcessor`: the contained requeue outcome
     * reaches the worker with the original job exception recorded.
     *
     * @return void
     */
    public function testHitFailureDoesNotBubbleOutOfBusProcessor(): void
    {
        ExampleFailingJob::$behavior = 'throw';
        $limiter = $this->hitThrowingLimiter();
        $middleware = $this->middleware($limiter);
        $bus = new MessageBus([$middleware, new HandlerMiddleware()]);
        $transport = $this->jobTransport(39);

        $result = (new BusProcessor($bus))->process($transport, new NullContext());

        $this->assertSame(Processor::REQUEUE, (string)$result);
        $jobException = $transport->getProperty('jobException');
        $this->assertInstanceOf(RuntimeException::class, $jobException);
        $this->assertSame('job boom', $jobException->getMessage());
        $this->assertSame(0, $limiter->getAttempts($this->keyFor()));
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleFailingJob::class));
    }

    /**
     * A false when gate short-circuits predicate evaluation: the
     * report, delete, and fail callbacks are never invoked.
     *
     * @return void
     */
    public function testWhenFalseDoesNotEvaluateLaterPredicates(): void
    {
        $limiter = new RateLimiter('test_bus_throttle');
        $middleware = $this->middleware($limiter);
        $middleware->setWhen(
            static fn(Throwable $throwable, RateLimiter $limiter): bool => false,
        );
        $calls = [];
        $middleware->setReport(
            static function (Throwable $throwable, RateLimiter $limiter) use (&$calls): bool {
                $calls[] = 'report';

                return true;
            },
        );
        $middleware->addDeleteWhen(
            static function (Throwable $throwable) use (&$calls): bool {
                $calls[] = 'delete';

                return true;
            },
        );
        $middleware->addFailWhen(
            static function (Throwable $throwable) use (&$calls): bool {
                $calls[] = 'fail';

                return true;
            },
        );
        $original = new RuntimeException('orig-when-false');
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 40]);
        $bus = new MessageBus([$middleware, $this->handledFailureTerminal($original)]);

        $finished = $bus->handle($this->envelope($message));

        $result = $finished->getLastStamp(HandledStamp::class)?->getResult();
        $status = $result instanceof Result ? $result->getStatus() : (string)$result;
        $this->assertSame([], $calls);
        $this->assertSame(Processor::REQUEUE, $status);
        $this->assertSame(0, $limiter->getAttempts($this->keyFor()));
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleFailingJob::class));
    }

    /**
     * A delete match short-circuits fail-fast evaluation: the
     * fail callbacks are never invoked.
     *
     * @return void
     */
    public function testDeleteMatchDoesNotEvaluateFailPredicate(): void
    {
        $limiter = new RateLimiter('test_bus_throttle');
        $middleware = $this->middleware($limiter);
        $middleware->addDeleteWhen(
            static fn(Throwable $throwable): bool => true,
        );
        $calls = [];
        $middleware->addFailWhen(
            static function (Throwable $throwable) use (&$calls): bool {
                $calls[] = 'fail';

                return true;
            },
        );
        $original = new RuntimeException('orig-delete-match');
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 41]);
        $bus = new MessageBus([$middleware, $this->handledFailureTerminal($original)]);

        $finished = $bus->handle($this->envelope($message));

        $result = $finished->getLastStamp(HandledStamp::class)?->getResult();
        $status = $result instanceof Result ? $result->getStatus() : (string)$result;
        $this->assertSame([], $calls);
        $this->assertSame(Processor::REJECT, $status);
        $this->assertSame(0, $limiter->getAttempts($this->keyFor()));
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleFailingJob::class));
    }

    /**
     * A throwing report predicate short-circuits later evaluation:
     * the delete and fail callbacks are never invoked, and the
     * failure is contained with the original throwable preserved.
     *
     * @return void
     */
    public function testThrowingReportPredicateDoesNotEvaluateDeleteOrFail(): void
    {
        $limiter = new RateLimiter('test_bus_throttle');
        $middleware = $this->middleware($limiter);
        $middleware->setReport(
            static fn(Throwable $throwable, RateLimiter $limiter): bool => throw new LogicException('report predicate down'),
        );
        $calls = [];
        $middleware->addDeleteWhen(
            static function (Throwable $throwable) use (&$calls): bool {
                $calls[] = 'delete';

                return true;
            },
        );
        $middleware->addFailWhen(
            static function (Throwable $throwable) use (&$calls): bool {
                $calls[] = 'fail';

                return true;
            },
        );
        $original = new RuntimeException('orig-report-throw');
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 42]);
        $bus = new MessageBus([$middleware, $this->throwingTerminal($original)]);

        $finished = $bus->handle($this->envelope($message));

        $result = $finished->getLastStamp(HandledStamp::class)?->getResult();
        $status = $result instanceof Result ? $result->getStatus() : (string)$result;
        $this->assertSame([], $calls);
        $this->assertSame(Processor::REQUEUE, $status);
        $this->assertSame($original, $message->getOriginalMessage()->getProperty('jobException'));
        $this->assertSame(0, $limiter->getAttempts($this->keyFor()));
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleFailingJob::class));
    }

    /**
     * Handled-branch predicate containment returns the finished
     * envelope, so stamps added before and after this middleware survive.
     *
     * @return void
     */
    public function testHandledPredicateContainmentPreservesFinishedStamps(): void
    {
        $limiter = new RateLimiter('test_bus_throttle');
        $middleware = $this->middleware($limiter);
        $this->configureThrowingPredicate($middleware, 'delete');
        $original = new RuntimeException('orig-predicate-stamps');
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 43]);
        $envelope = new Envelope(new ArrayObject((array)$message->getArgument()), [
            new JobMessageStamp($message),
            new ReceivedStamp('test'),
            new TestStamp('incoming'),
        ]);
        $bus = new MessageBus([$middleware, $this->handledFailureTerminal($original, true)]);

        $finished = $bus->handle($envelope);

        $values = [];
        foreach ($finished->getStamp(TestStamp::class) as $stamp) {
            $values[] = $stamp->getValue();
        }
        $result = $finished->getLastStamp(HandledStamp::class)?->getResult();
        $status = $result instanceof Result ? $result->getStatus() : (string)$result;
        $this->assertSame(['incoming', 'downstream'], $values);
        $this->assertSame(Processor::REQUEUE, $status);
        $this->assertSame($original, $message->getOriginalMessage()->getProperty('jobException'));
        $this->assertSame(0, $limiter->getAttempts($this->keyFor()));
    }

    /**
     * A retry-delay-aware throwable whose own `retryDelay()` throws
     * is contained like a throwing backoff closure: exactly one
     * hit before containment, requeue outcome, and the original
     * throwable kept as the job exception in both branches.
     *
     * @return void
     */
    public function testThrowingRetryDelayBecomesRequeueWithOriginalAndOneHit(): void
    {
        foreach (['handled', 'thrown'] as $branch) {
            $limiter = new RateLimiter('test_bus_throttle');
            $limiter->clear($this->keyFor());
            $middleware = $this->middleware($limiter);
            $exception = new class ('orig-aware-' . $branch) extends RuntimeException implements RetryDelayAwareInterface {
                /**
                 * @return int|null
                 * @throws \LogicException Always, simulating a failing delay resolver
                 */
                public function retryDelay(): ?int
                {
                    throw new LogicException('retry delay down');
                }
            };
            $terminal = $branch === 'handled'
                ? $this->handledFailureTerminal($exception)
                : $this->throwingTerminal($exception);
            $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 44]);
            $bus = new MessageBus([$middleware, $terminal]);

            $finished = $bus->handle($this->envelope($message));

            $result = $finished->getLastStamp(HandledStamp::class)?->getResult();
            $status = $result instanceof Result ? $result->getStatus() : (string)$result;
            $this->assertSame(Processor::REQUEUE, $status, 'branch: ' . $branch);
            $this->assertSame(1, $limiter->getAttempts($this->keyFor()), 'branch: ' . $branch);
            $this->assertSame($exception, $message->getOriginalMessage()->getProperty('jobException'), 'branch: ' . $branch);
            $this->assertSame([], $this->getQueuedJobsByClass(ExampleFailingJob::class), 'branch: ' . $branch);
        }
    }

    /**
     * The backoff closure receives the finished envelope, including
     * stamps added downstream, matching the envelope the park
     * releases.
     *
     * @return void
     */
    public function testBackoffClosureReceivesFinishedEnvelope(): void
    {
        $limiter = new RateLimiter('test_bus_throttle');
        $middleware = $this->middleware($limiter);
        $sawDownstream = null;
        $middleware->setBackoff(static function (Throwable $throwable, Envelope $envelope) use (&$sawDownstream): int {
            $values = [];
            foreach ($envelope->getStamp(TestStamp::class) as $stamp) {
                $values[] = $stamp->getValue();
            }
            $sawDownstream = in_array('downstream', $values, true);

            return 7;
        });
        $inner = new class implements BusMiddlewareInterface {
            /**
             * @param \Cake\Queue\Bus\Envelope $envelope Envelope
             * @param \Cake\Queue\Bus\BusStackInterface $stack Stack
             * @return \Cake\Queue\Bus\Envelope
             */
            public function handle(Envelope $envelope, BusStackInterface $stack): Envelope
            {
                $message = $envelope->getLastStamp(JobMessageStamp::class)?->getMessage();
                $message?->getOriginalMessage()->setProperty('jobException', new RuntimeException('flaky'));

                return $envelope
                    ->withStamp(new TestStamp('downstream'))
                    ->withStamp(new HandledStamp(Processor::REQUEUE));
            }
        };

        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 20]);
        $envelope = new Envelope(new ArrayObject((array)$message->getArgument()), [
            new JobMessageStamp($message),
            new ReceivedStamp('test'),
            new TestStamp('incoming'),
        ]);
        (new MessageBus([$middleware, $inner]))->handle($envelope);

        $this->assertTrue($sawDownstream);
        $this->assertJobQueuedWithDelay(ExampleFailingJob::class, 7);
        $queued = $this->getQueuedJobsByClass(ExampleFailingJob::class);
        $stampValues = array_column($queued[0]['metadata']['stamps'] ?? [], 'value');
        $this->assertContains('incoming', $stampValues);
        $this->assertContains('downstream', $stampValues);
    }

    /**
     * Truthy non-bool policy callbacks count as matching, like the
     * Skip/Release `(bool)` contract elsewhere on the bus.
     *
     * @return void
     */
    public function testTruthyNonBoolPolicyCallbacksMatch(): void
    {
        ExampleFailingJob::$behavior = 'throw';
        ExampleFailingJob::$maxAttempts = 3;
        JobAttributeReader::clearCache();

        $whenMiddleware = $this->middleware(new RateLimiter('test_bus_throttle'));
        $whenMiddleware->setWhen(static fn(Throwable $throwable): mixed => 1);
        $whenMessage = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 24]);
        $finished = $this->handleWithHandler($whenMiddleware, $whenMessage);

        $this->assertSame(Processor::ACK, $finished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertCount(1, $this->getQueuedJobsByClass(ExampleFailingJob::class));

        $failMiddleware = $this->middleware(new RateLimiter('test_bus_throttle'));
        $failMiddleware->addFailWhen(static fn(Throwable $throwable): mixed => 1);
        $failMessage = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 25]);
        $this->handleWithHandler($failMiddleware, $failMessage);

        $this->assertSame(3, $failMessage->getOriginalMessage()->getProperty('attempts'));
    }

    /**
     * @param \Throwable $throwable Throwable the fake processor throws
     * @return \Interop\Queue\Processor
     */
    protected function throwingProcessor(Throwable $throwable): Processor
    {
        return new class ($throwable) implements Processor {
            /**
             * @param \Throwable $throwable Throwable to throw
             */
            public function __construct(
                protected Throwable $throwable,
            ) {
            }

            /**
             * @param \Interop\Queue\Message $message Queue message
             * @param \Interop\Queue\Context $context Queue context
             * @return string|object
             * @throws \Throwable Always the configured throwable
             */
            public function process(QueueMessage $message, Context $context): string|object
            {
                throw $this->throwable;
            }
        };
    }

    /**
     * @param int $id Job argument id
     * @return \Enqueue\Null\NullMessage
     */
    protected function jobTransport(int $id): NullMessage
    {
        $transport = new NullMessage((string)json_encode([
            'class' => [ExampleFailingJob::class, 'execute'],
            'args' => [['id' => $id]],
            'data' => ['id' => $id],
            'requeueOptions' => ['config' => 'default', 'queue' => 'default', 'priority' => null],
        ]));
        $transport->setProperty('attempts', 1);

        return $transport;
    }

    /**
     * Thrown fail-fast end to end through the vendor consume path:
     * a throwing custom processor surfaces as a requeue carrying the
     * mark, and attempt limiting converts it to reject + failed.
     *
     * @return void
     */
    public function testThrownFailFastReachesFailedPathEndToEnd(): void
    {
        ExampleFailingJob::$maxAttempts = 3;
        JobAttributeReader::clearCache();
        $limiter = new RateLimiter('test_bus_throttle');
        $middleware = $this->middleware($limiter);
        $middleware->addFailWhen(RuntimeException::class);
        $bus = new MessageBus([
            $middleware,
            new ProcessorAdapterMiddleware($this->throwingProcessor(new RuntimeException('boom-throttle'))),
        ]);
        $transport = $this->jobTransport(21);

        $result = (new BusProcessor($bus))->process($transport, new NullContext());

        $this->assertSame(Processor::REQUEUE, (string)$result);
        $this->assertSame(3, $transport->getProperty('attempts'));
        $jobException = $transport->getProperty('jobException');
        $this->assertInstanceOf(RuntimeException::class, $jobException);
        $this->assertSame('boom-throttle', $jobException->getMessage());
        $this->assertSame(0, $limiter->getAttempts($this->keyFor()));

        $failed = 0;
        $onFailed = static function (EventInterface $event) use (&$failed): void {
            $failed++;
        };
        EventManager::instance()->on('Consumption.LimitAttemptsExtension.failed', $onFailed);

        $consumer = new class implements Consumer {
            /**
             * @return \Interop\Queue\Queue
             */
            public function getQueue(): Queue
            {
                throw new LogicException('Consumer queue is not used by the exhausted-attempts path.');
            }

            /**
             * @param int $timeout Timeout in milliseconds
             * @return \Interop\Queue\Message|null
             */
            public function receive(int $timeout = 0): ?QueueMessage
            {
                return null;
            }

            /**
             * @return \Interop\Queue\Message|null
             */
            public function receiveNoWait(): ?QueueMessage
            {
                return null;
            }

            /**
             * @param \Interop\Queue\Message $message Queue message
             * @return void
             */
            public function acknowledge(QueueMessage $message): void
            {
            }

            /**
             * @param \Interop\Queue\Message $message Queue message
             * @param bool $requeue Whether to requeue
             * @return void
             */
            public function reject(QueueMessage $message, bool $requeue = false): void
            {
            }
        };

        try {
            $messageResult = new MessageResult(
                new NullContext(),
                $consumer,
                $transport,
                $result,
                time(),
                new NullLogger(),
            );
            (new LimitAttemptsExtension())->onResult($messageResult);
        } finally {
            EventManager::instance()->off('Consumption.LimitAttemptsExtension.failed', $onFailed);
        }

        $this->assertSame(Processor::REJECT, (string)$messageResult->getResult());
        $this->assertSame(1, $failed);
    }

    /**
     * Composition: the outer throttle parks and ACKs, defeating the
     * inner fail-fast mark (legacy-parity ordering) — one hit, one
     * parked copy, attempts untouched on the ACKed original.
     *
     * @return void
     */
    public function testCompositionOuterThrottleParkDefeatsInnerFailFast(): void
    {
        ExampleFailingJob::$maxAttempts = 3;
        JobAttributeReader::clearCache();
        $limiter = new RateLimiter('test_bus_throttle');
        $throttle = $this->middleware($limiter);
        $bus = new MessageBus([
            $throttle,
            new FailOnExceptionMiddleware([RuntimeException::class]),
            new ProcessorAdapterMiddleware($this->throwingProcessor(new RuntimeException('boom-comp'))),
        ]);
        $transport = $this->jobTransport(22);

        $result = (new BusProcessor($bus))->process($transport, new NullContext());

        $this->assertSame(Processor::ACK, (string)$result);
        $this->assertSame(1, $limiter->getAttempts($this->keyFor()));
        $this->assertCount(1, $this->getQueuedJobsByClass(ExampleFailingJob::class));
    }

    /**
     * Composition with both sides matching fail-fast: the inner mark
     * converts the throw to a requeue outcome, the outer throttle
     * sees the fail-fast predicate and passes it through — mark
     * intact, no throttle hit, nothing parked.
     *
     * @return void
     */
    public function testCompositionBothFailFastMarksWithoutHitOrPark(): void
    {
        ExampleFailingJob::$maxAttempts = 3;
        JobAttributeReader::clearCache();
        $limiter = new RateLimiter('test_bus_throttle');
        $throttle = $this->middleware($limiter);
        $throttle->addFailWhen(RuntimeException::class);
        $bus = new MessageBus([
            $throttle,
            new FailOnExceptionMiddleware([RuntimeException::class]),
            new ProcessorAdapterMiddleware($this->throwingProcessor(new RuntimeException('boom-both'))),
        ]);
        $transport = $this->jobTransport(23);

        $result = (new BusProcessor($bus))->process($transport, new NullContext());

        $this->assertSame(Processor::REQUEUE, (string)$result);
        $this->assertSame(3, $transport->getProperty('attempts'));
        $this->assertSame(0, $limiter->getAttempts($this->keyFor()));
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleFailingJob::class));
    }

    /**
     * A throwing success-path `clear()` is contained: the finished
     * ACK envelope is returned unchanged, the job executed once, and
     * nothing escapes `BusProcessor` to redeliver the completed job.
     *
     * @return void
     */
    public function testSuccessClearFailureIsContainedAndKeepsAck(): void
    {
        $limiter = $this->clearThrowingLimiter();
        $middleware = $this->middleware($limiter);
        $bus = new MessageBus([$middleware, new HandlerMiddleware()]);
        $transport = $this->jobTransport(45);

        $result = (new BusProcessor($bus))->process($transport, new NullContext());

        $this->assertSame(Processor::ACK, (string)$result);
        $this->assertCount(1, ExampleFailingJob::$executed);
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleFailingJob::class));
    }

    /**
     * Sync contract: a post-terminal park failure is contained for
     * sync messages too — the handled and thrown branches both end
     * as a requeue outcome carrying the original throwable, with no
     * sync-mode guard throw escaping.
     *
     * @return void
     */
    public function testSyncPostTerminalParkFailureIsContainedAsRequeue(): void
    {
        ExampleFailingJob::$behavior = 'throw';
        $limiter = new RateLimiter('test_bus_throttle');
        $middleware = $this->middleware($limiter);
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 46], sync: true);
        $bus = new MessageBus([$middleware, new HandlerMiddleware()]);

        $finished = $bus->handle($this->envelope($message));

        $result = $finished->getLastStamp(HandledStamp::class)?->getResult();
        $status = $result instanceof Result ? $result->getStatus() : (string)$result;
        $this->assertSame(Processor::REQUEUE, $status);
        $jobException = $message->getOriginalMessage()->getProperty('jobException');
        $this->assertInstanceOf(RuntimeException::class, $jobException);
        $this->assertSame('job boom', $jobException->getMessage());
        $this->assertSame(1, $limiter->getAttempts($this->keyFor()));

        $limiter->clear($this->keyFor());
        $original = new RuntimeException('orig-thrown-sync');
        $thrownMessage = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 47], sync: true);
        $thrownBus = new MessageBus([$middleware, $this->throwingTerminal($original)]);

        $thrownFinished = $thrownBus->handle($this->envelope($thrownMessage));

        $thrownResult = $thrownFinished->getLastStamp(HandledStamp::class)?->getResult();
        $thrownStatus = $thrownResult instanceof Result ? $thrownResult->getStatus() : (string)$thrownResult;
        $this->assertSame(Processor::REQUEUE, $thrownStatus);
        $this->assertSame($original, $thrownMessage->getOriginalMessage()->getProperty('jobException'));
        $this->assertSame(1, $limiter->getAttempts($this->keyFor()));
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleFailingJob::class));
    }

    /**
     * Sync contract, pre-terminal side: the over-budget deferral
     * still throws the sync-mode `RuntimeException` out of the bus,
     * unlike the contained post-terminal park above.
     *
     * @return void
     */
    public function testSyncOverBudgetDeferralStillThrows(): void
    {
        $limiter = new RateLimiter('test_bus_throttle');
        $middleware = $this->middleware($limiter, 1, 60);
        $limiter->hit($this->keyFor(), 60);
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 48], sync: true);
        $bus = new MessageBus([$middleware, new HandlerMiddleware()]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('sync mode');

        $bus->handle($this->envelope($message));
    }

    /**
     * A throwing fail-fast mark is contained in both branches: the
     * handled outcome passes through unmarked, and the thrown
     * branch still converts to a requeue with the original
     * throwable recorded.
     *
     * @return void
     */
    public function testThrowingFailFastMarkIsContainedInBothBranches(): void
    {
        $limiter = new RateLimiter('test_bus_throttle');
        $middleware = $this->middleware($limiter);
        $middleware->addFailWhen(RuntimeException::class);

        $handledOriginal = new RuntimeException('orig-handled-mark');
        $handledMessage = new ThrowingMaxAttemptsMessage($this->jobTransport(49), new NullContext());
        $handledBus = new MessageBus([$middleware, $this->handledFailureTerminal($handledOriginal)]);
        $handledFinished = $handledBus->handle($this->envelope($handledMessage));

        $handledResult = $handledFinished->getLastStamp(HandledStamp::class)?->getResult();
        $handledStatus = $handledResult instanceof Result ? $handledResult->getStatus() : (string)$handledResult;
        $this->assertSame(Processor::REQUEUE, $handledStatus);
        $this->assertSame($handledOriginal, $handledMessage->getOriginalMessage()->getProperty('jobException'));
        $this->assertSame(1, $handledMessage->getOriginalMessage()->getProperty(LimitAttemptsExtension::ATTEMPTS_PROPERTY));

        $thrownOriginal = new RuntimeException('orig-thrown-mark');
        $thrownMessage = new ThrowingMaxAttemptsMessage($this->jobTransport(50), new NullContext());
        $thrownBus = new MessageBus([$middleware, $this->throwingTerminal($thrownOriginal)]);
        $thrownFinished = $thrownBus->handle($this->envelope($thrownMessage));

        $thrownResult = $thrownFinished->getLastStamp(HandledStamp::class)?->getResult();
        $thrownStatus = $thrownResult instanceof Result ? $thrownResult->getStatus() : (string)$thrownResult;
        $this->assertSame(Processor::REQUEUE, $thrownStatus);
        $this->assertSame($thrownOriginal, $thrownMessage->getOriginalMessage()->getProperty('jobException'));
        $this->assertSame(1, $thrownMessage->getOriginalMessage()->getProperty(LimitAttemptsExtension::ATTEMPTS_PROPERTY));
    }

    /**
     * A throwing log engine cannot escape report logging: with
     * report enabled, both branches still park and ACK with the
     * original throwable recorded, and no logger throwable escapes.
     *
     * @return void
     */
    public function testThrowingLogEngineDoesNotEscapeReportContainment(): void
    {
        $previousLogConfig = Log::getConfig('default');
        Log::drop('default');
        Log::setConfig('default', ['className' => ThrowingLogEngine::class]);

        try {
            $limiter = new RateLimiter('test_bus_throttle');
            $middleware = $this->middleware($limiter);
            $middleware->setReport(static fn(): bool => true);
            $handledOriginal = new RuntimeException('orig-handled-report-log');
            $handledMessage = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 51]);
            $handledBus = new MessageBus([$middleware, $this->handledFailureTerminal($handledOriginal)]);
            $handledFinished = $handledBus->handle($this->envelope($handledMessage));

            $limiter->clear($this->keyFor());
            $thrownOriginal = new RuntimeException('orig-thrown-report-log');
            $thrownMessage = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 52]);
            $thrownBus = new MessageBus([$middleware, $this->throwingTerminal($thrownOriginal)]);
            $thrownFinished = $thrownBus->handle($this->envelope($thrownMessage));
        } finally {
            Log::drop('default');
            if (is_array($previousLogConfig)) {
                Log::setConfig('default', $previousLogConfig);
            }
        }

        $handledResult = $handledFinished->getLastStamp(HandledStamp::class)?->getResult();
        $handledStatus = $handledResult instanceof Result ? $handledResult->getStatus() : (string)$handledResult;
        $this->assertSame(Processor::ACK, $handledStatus);
        $this->assertSame($handledOriginal, $handledMessage->getOriginalMessage()->getProperty('jobException'));

        $thrownResult = $thrownFinished->getLastStamp(HandledStamp::class)?->getResult();
        $thrownStatus = $thrownResult instanceof Result ? $thrownResult->getStatus() : (string)$thrownResult;
        $this->assertSame(Processor::ACK, $thrownStatus);
        $this->assertSame(1, $limiter->getAttempts($this->keyFor()));
    }

    /**
     * Pre-terminal infrastructure failure characterization: a
     * throwing budget check propagates out of the bus, so
     * `BusProcessor` requeues with the infrastructure throwable as
     * the job exception; the terminal never runs and nothing queues.
     *
     * @return void
     */
    public function testPreTerminalIsLimitedFailureRequeuesWithInfraThrowable(): void
    {
        $limiter = $this->isLimitedThrowingLimiter();
        $middleware = $this->middleware($limiter);
        $bus = new MessageBus([$middleware, new HandlerMiddleware()]);
        $transport = $this->jobTransport(53);

        $result = (new BusProcessor($bus))->process($transport, new NullContext());

        $this->assertSame(Processor::REQUEUE, (string)$result);
        $jobException = $transport->getProperty('jobException');
        $this->assertInstanceOf(LogicException::class, $jobException);
        $this->assertSame('isLimited down', $jobException->getMessage());
        $this->assertSame(1, $transport->getProperty('attempts'));
        $this->assertSame([], ExampleFailingJob::$executed);
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleFailingJob::class));
    }

    /**
     * A failing `jobException` record cannot escape predicate
     * containment in either branch: both end as a requeue outcome
     * instead of the record throwable escaping the bus.
     *
     * @return void
     */
    public function testThrowingJobExceptionRecordIsContainedInBothBranches(): void
    {
        $makeMessage = static function (int $id): Message {
            $transport = new ThrowingJobExceptionTransportMessage((string)json_encode([
                'class' => [ExampleFailingJob::class, 'execute'],
                'args' => [['id' => $id]],
                'data' => ['id' => $id],
                'requeueOptions' => ['config' => 'default', 'queue' => 'default', 'priority' => null],
            ]));
            $transport->setProperty('attempts', 1);

            return new Message($transport, new NullContext());
        };

        $thrownLimiter = new RateLimiter('test_bus_throttle');
        $thrownMiddleware = $this->middleware($thrownLimiter);
        $this->configureThrowingPredicate($thrownMiddleware, 'when');
        $thrownBus = new MessageBus([
            $thrownMiddleware,
            $this->throwingTerminal(new RuntimeException('orig-thrown-record')),
        ]);
        $thrownFinished = $thrownBus->handle($this->envelope($makeMessage(54)));

        $thrownResult = $thrownFinished->getLastStamp(HandledStamp::class)?->getResult();
        $thrownStatus = $thrownResult instanceof Result ? $thrownResult->getStatus() : (string)$thrownResult;
        $this->assertSame(Processor::REQUEUE, $thrownStatus);
        $this->assertSame(0, $thrownLimiter->getAttempts($this->keyFor()));

        $handledLimiter = new RateLimiter('test_bus_throttle');
        $handledMiddleware = $this->middleware($handledLimiter);
        $this->configureThrowingPredicate($handledMiddleware, 'delete');
        $handledBus = new MessageBus([
            $handledMiddleware,
            $this->handledFailureTerminal(new RuntimeException('orig-handled-record')),
        ]);
        $handledFinished = $handledBus->handle($this->envelope($makeMessage(55)));

        $handledResult = $handledFinished->getLastStamp(HandledStamp::class)?->getResult();
        $handledStatus = $handledResult instanceof Result ? $handledResult->getStatus() : (string)$handledResult;
        $this->assertSame(Processor::REQUEUE, $handledStatus);
        $this->assertSame(0, $handledLimiter->getAttempts($this->keyFor()));
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleFailingJob::class));
    }

    /**
     * Over-budget throttling of a not-executable target reaches the
     * terminal (which rejects it) instead of parking a copy: no
     * queued copy for missing-method, abstract, private-method, or
     * `stdClass` shapes.
     *
     * @return void
     */
    public function testNotExecutableOverBudgetReachesTerminalRejectWithoutQueueing(): void
    {
        $targets = [
            [MissingMethodJob::class, 'nope'],
            [MiddlewareJob::class, 'execute'],
            [PrivateMethodJob::class, 'execute'],
            [stdClass::class, 'nope'],
        ];
        foreach ($targets as $target) {
            MissingMethodJob::$executed = 0;
            PrivateMethodJob::$executed = 0;
            $limiter = new RateLimiter('test_bus_throttle');
            $middleware = $this->middleware($limiter, 1, 60);
            $limiter->hit($this->keyFor($target[0]), 60);
            $bus = new MessageBus([$middleware, new HandlerMiddleware()]);

            $result = (new BusProcessor($bus))->process($this->transportForTarget($target), new NullContext());

            $label = 'target: ' . json_encode($target);
            $this->assertSame(Processor::REJECT, (string)$result, $label);
            $this->assertSame([], $this->getQueuedJobsByClass($target[0]), $label);
            $this->assertSame(0, MissingMethodJob::$executed, $label);
            $this->assertSame(0, PrivateMethodJob::$executed, $label);
        }
    }
}

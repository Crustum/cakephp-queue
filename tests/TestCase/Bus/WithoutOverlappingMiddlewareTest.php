<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\Bus;

use ArrayObject;
use Cake\Lock\Engine\FileLockEngine;
use Cake\Lock\Exception\InvalidArgumentException as LockInvalidArgumentException;
use Cake\Lock\Lock;
use Cake\Lock\LockRegistry;
use Cake\Queue\Bus\BusMiddlewareInterface;
use Cake\Queue\Bus\BusProcessor;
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
use Crustum\Queue\Bus\Middleware\WithoutOverlappingMiddleware;
use Crustum\Queue\Job\MiddlewareJob;
use Crustum\Queue\Test\TestCase\Bus\Fixtures\MissingMethodJob;
use Crustum\Queue\Test\TestCase\Bus\Fixtures\PrivateMethodJob;
use Crustum\Queue\Test\TestCase\Job\ExampleMiddlewareJob;
use Crustum\Queue\Test\TestCase\Middleware\MiddlewareTestTrait;
use Enqueue\Null\NullContext;
use Enqueue\Null\NullMessage;
use Interop\Queue\Processor;
use RuntimeException;
use stdClass;

/**
 * WithoutOverlappingMiddleware Test Case
 */
class WithoutOverlappingMiddlewareTest extends TestCase
{
    use MiddlewareTestTrait;
    use QueueTrait;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        Lock::setConfig('test_bus_overlap', [
            'className' => FileLockEngine::class,
            'path' => TMP . 'locks_bus_overlap_test' . DS,
            'prefix' => 'bus_overlap_test_',
        ]);
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        Lock::drop('test_bus_overlap');
        Lock::setRegistry(new LockRegistry());
        parent::tearDown();
    }

    /**
     * @param \Cake\Queue\Job\Message $message Job message
     * @return \Cake\Queue\Bus\Envelope
     */
    protected function envelopeFor(Message $message): Envelope
    {
        return new Envelope(new ArrayObject((array)$message->getArgument()), [
            new JobMessageStamp($message),
            new ReceivedStamp('test'),
        ]);
    }

    /**
     * @return \Cake\Queue\Bus\BusMiddlewareInterface
     */
    protected function terminal(): BusMiddlewareInterface
    {
        return new class implements BusMiddlewareInterface {
            /**
             * @var bool
             */
            public bool $called = false;

            /**
             * @param \Cake\Queue\Bus\Envelope $envelope Envelope
             * @param \Cake\Queue\Bus\BusStackInterface $stack Stack
             * @return \Cake\Queue\Bus\Envelope
             */
            public function handle(Envelope $envelope, BusStackInterface $stack): Envelope
            {
                $this->called = true;

                return $envelope->withStamp(new HandledStamp('next'));
            }
        };
    }

    /**
     * @return void
     */
    public function testFirstHolderRunsAndReleases(): void
    {
        $middleware = new WithoutOverlappingMiddleware('email', 30, 60, 'test_bus_overlap');
        $terminal = $this->terminal();
        $bus = new MessageBus([$middleware, $terminal]);
        $message = $this->buildMiddlewareMessage(ExampleMiddlewareJob::class, ['id' => 1]);

        $finished = $bus->handle($this->envelopeFor($message));

        $this->assertSame('next', $finished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertTrue($terminal->called);
        $this->assertFalse(Lock::isLocked(
            $middleware->lockKeyFor(ExampleMiddlewareJob::class),
            'test_bus_overlap',
        ));
    }

    /**
     * @return void
     */
    public function testContentionReleasesDelayedCopy(): void
    {
        $middleware = new WithoutOverlappingMiddleware('email', 30, 60, 'test_bus_overlap');
        $held = Lock::acquire(
            $middleware->lockKeyFor(ExampleMiddlewareJob::class),
            60,
            'test_bus_overlap',
        );
        $this->assertNotNull($held);

        $terminal = $this->terminal();
        $bus = new MessageBus([$middleware, $terminal]);
        $message = $this->buildMiddlewareMessage(ExampleMiddlewareJob::class, ['id' => 2]);

        try {
            $finished = $bus->handle($this->envelopeFor($message));
        } finally {
            $held->release();
        }

        $this->assertSame(Processor::ACK, $finished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertFalse($terminal->called);
        $this->assertJobQueuedWithDelay(ExampleMiddlewareJob::class, 30);
    }

    /**
     * @return void
     */
    public function testContentionWithDisableReleaseDrops(): void
    {
        $middleware = (new WithoutOverlappingMiddleware('email', 30, 60, 'test_bus_overlap'))
            ->disableRelease();
        $held = Lock::acquire(
            $middleware->lockKeyFor(ExampleMiddlewareJob::class),
            60,
            'test_bus_overlap',
        );
        $this->assertNotNull($held);

        $terminal = $this->terminal();
        $bus = new MessageBus([$middleware, $terminal]);
        $message = $this->buildMiddlewareMessage(ExampleMiddlewareJob::class, ['id' => 3]);

        try {
            $finished = $bus->handle($this->envelopeFor($message));
        } finally {
            $held->release();
        }

        $this->assertSame(Processor::ACK, $finished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertFalse($terminal->called);
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleMiddlewareJob::class));
    }

    /**
     * @return void
     */
    public function testSyncContentionReleaseThrows(): void
    {
        $middleware = new WithoutOverlappingMiddleware('email', 30, 60, 'test_bus_overlap');
        $held = Lock::acquire(
            $middleware->lockKeyFor(ExampleMiddlewareJob::class),
            60,
            'test_bus_overlap',
        );
        $this->assertNotNull($held);

        $bus = new MessageBus([$middleware, $this->terminal()]);
        $message = $this->buildMiddlewareMessage(ExampleMiddlewareJob::class, ['id' => 4], sync: true);

        try {
            $bus->handle($this->envelopeFor($message));
            $this->fail('Expected a sync mode RuntimeException.');
        } catch (RuntimeException $caught) {
            $this->assertStringContainsString('sync mode', $caught->getMessage());
        } finally {
            $held->release();
        }
    }

    /**
     * @return void
     */
    public function testSharedKeyIgnoresJobClass(): void
    {
        $middleware = (new WithoutOverlappingMiddleware('email', 30, 60, 'test_bus_overlap'))
            ->setShared();

        $this->assertSame(
            'crustum-queue-overlap:email',
            $middleware->lockKeyFor(ExampleMiddlewareJob::class),
        );
        $this->assertSame(
            $middleware->lockKeyFor(ExampleMiddlewareJob::class),
            $middleware->lockKeyFor(stdClass::class),
        );
    }

    /**
     * @return void
     */
    public function testMissingJobMessageStampPassesThrough(): void
    {
        $terminal = $this->terminal();
        $bus = new MessageBus([
            new WithoutOverlappingMiddleware('email', 30, 60, 'test_bus_overlap'),
            $terminal,
        ]);
        $envelope = new Envelope(new ArrayObject([]), [new ReceivedStamp('test')]);

        $finished = $bus->handle($envelope);

        $this->assertSame('next', $finished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertTrue($terminal->called);
    }

    /**
     * The lock is released in `finally` when the downstream handler
     * throws, so a failing job never blocks its key until TTL.
     *
     * @return void
     */
    public function testLockReleasedWhenNextThrows(): void
    {
        $middleware = new WithoutOverlappingMiddleware('email', 30, 60, 'test_bus_overlap');
        $terminal = new class implements BusMiddlewareInterface {
            /**
             * @param \Cake\Queue\Bus\Envelope $envelope Envelope
             * @param \Cake\Queue\Bus\BusStackInterface $stack Stack
             * @return \Cake\Queue\Bus\Envelope
             * @throws \RuntimeException Always
             */
            public function handle(Envelope $envelope, BusStackInterface $stack): Envelope
            {
                throw new RuntimeException('downstream boom');
            }
        };
        $bus = new MessageBus([$middleware, $terminal]);
        $message = $this->buildMiddlewareMessage(ExampleMiddlewareJob::class, ['id' => 20]);

        try {
            $bus->handle($this->envelopeFor($message));
            $this->fail('Expected the downstream exception.');
        } catch (RuntimeException $caught) {
            $this->assertSame('downstream boom', $caught->getMessage());
        }

        $this->assertFalse(Lock::isLocked(
            $middleware->lockKeyFor(ExampleMiddlewareJob::class),
            'test_bus_overlap',
        ));
    }

    /**
     * A malformed target reaches the terminal (which rejects poison)
     * instead of throwing pre-terminal into a requeue loop.
     *
     * @return void
     */
    public function testPoisonMessageReachesTerminal(): void
    {
        $middleware = new WithoutOverlappingMiddleware('email', 30, 60, 'test_bus_overlap');
        $terminal = $this->terminal();
        $bus = new MessageBus([$middleware, $terminal]);

        $transport = new NullMessage((string)json_encode([
            'class' => 'not-a-pair',
            'args' => [['id' => 21]],
            'data' => ['id' => 21],
            'requeueOptions' => ['config' => 'default', 'queue' => 'default', 'priority' => null],
        ]));
        $message = new Message($transport, new NullContext());

        $finished = $bus->handle($this->envelopeFor($message));

        $this->assertTrue($terminal->called);
        $this->assertSame('next', $finished->getLastStamp(HandledStamp::class)?->getResult());
    }

    /**
     * A target with the right pair shape but non-string elements is
     * poison too: it reaches the terminal instead of throwing a
     * pre-terminal `TypeError` from typed lock-key derivation.
     *
     * @return void
     */
    public function testNonStringPairPoisonReachesTerminal(): void
    {
        foreach ([[123, 456], [null, null]] as $target) {
            $middleware = new WithoutOverlappingMiddleware('email', 30, 60, 'test_bus_overlap');
            $terminal = $this->terminal();
            $bus = new MessageBus([$middleware, $terminal]);

            $transport = new NullMessage((string)json_encode([
                'class' => $target,
                'args' => [['id' => 22]],
                'data' => ['id' => 22],
                'requeueOptions' => ['config' => 'default', 'queue' => 'default', 'priority' => null],
            ]));
            $message = new Message($transport, new NullContext());

            $finished = $bus->handle($this->envelopeFor($message));

            $this->assertTrue($terminal->called);
            $this->assertSame('next', $finished->getLastStamp(HandledStamp::class)?->getResult());
        }
    }

    /**
     * Pre-terminal lock failure characterization: a missing lock
     * config propagates out of the bus, so `BusProcessor` requeues
     * with the lock throwable as the job exception; the terminal
     * never runs and nothing queues.
     *
     * @return void
     */
    public function testMissingLockConfigRequeuesWithInfraThrowable(): void
    {
        $middleware = new WithoutOverlappingMiddleware('email', 30, 60, 'missing_bus_overlap_config');
        $bus = new MessageBus([$middleware, new HandlerMiddleware()]);
        $transport = $this->buildMiddlewareMessage(ExampleMiddlewareJob::class, ['id' => 22])
            ->getOriginalMessage();
        $transport->setProperty('attempts', 1);

        $result = (new BusProcessor($bus))->process($transport, new NullContext());

        $this->assertSame(Processor::REQUEUE, (string)$result);
        $jobException = $transport->getProperty('jobException');
        $this->assertInstanceOf(LockInvalidArgumentException::class, $jobException);
        $this->assertStringContainsString('missing_bus_overlap_config', $jobException->getMessage());
        $this->assertSame([], ExampleMiddlewareJob::$executed);
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleMiddlewareJob::class));
    }

    /**
     * Not-executable targets reach the terminal instead of taking
     * (or contending for) a lock.
     *
     * @return void
     */
    public function testNotExecutableTargetsReachTerminal(): void
    {
        $targets = [
            [MissingMethodJob::class, 'nope'],
            [MiddlewareJob::class, 'execute'],
            [PrivateMethodJob::class, 'execute'],
            [stdClass::class, 'nope'],
        ];
        foreach ($targets as $target) {
            $middleware = new WithoutOverlappingMiddleware('email', 30, 60, 'test_bus_overlap');
            $terminal = $this->terminal();
            $bus = new MessageBus([$middleware, $terminal]);
            $transport = new NullMessage((string)json_encode([
                'class' => $target,
                'args' => [['id' => 23]],
                'data' => ['id' => 23],
                'requeueOptions' => ['config' => 'default', 'queue' => 'default', 'priority' => null],
            ]));
            $message = new Message($transport, new NullContext());

            $finished = $bus->handle($this->envelopeFor($message));

            $label = 'target: ' . json_encode($target);
            $this->assertTrue($terminal->called, $label);
            $this->assertSame('next', $finished->getLastStamp(HandledStamp::class)?->getResult(), $label);
        }
    }
}

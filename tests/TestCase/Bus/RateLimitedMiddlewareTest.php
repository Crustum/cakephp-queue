<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\Bus;

use ArrayObject;
use Cake\Cache\Cache;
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
use Crustum\Queue\Bus\Middleware\RateLimitedMiddleware;
use Crustum\Queue\Job\MiddlewareJob;
use Crustum\Queue\Limiter\Limit;
use Crustum\Queue\Limiter\RateLimiter;
use Crustum\Queue\Limiter\Unlimited;
use Crustum\Queue\Test\TestCase\Bus\Fixtures\MissingMethodJob;
use Crustum\Queue\Test\TestCase\Bus\Fixtures\PrivateMethodJob;
use Crustum\Queue\Test\TestCase\Job\ExampleMiddlewareJob;
use Crustum\Queue\Test\TestCase\Middleware\MiddlewareTestTrait;
use DateInterval;
use DateTimeInterface;
use Enqueue\Null\NullContext;
use Enqueue\Null\NullMessage;
use Interop\Queue\Processor;
use LogicException;
use RuntimeException;
use stdClass;

/**
 * RateLimitedMiddleware Test Case
 */
class RateLimitedMiddlewareTest extends TestCase
{
    use MiddlewareTestTrait;
    use QueueTrait;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        Cache::setConfig('test_bus_ratelimit', [
            'className' => 'Array',
            'prefix' => 'test_bus_ratelimit_',
        ]);
        ExampleMiddlewareJob::$executed = [];
        ExampleMiddlewareJob::$behavior = null;
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        Cache::drop('test_bus_ratelimit');
        ExampleMiddlewareJob::$executed = [];
        ExampleMiddlewareJob::$behavior = null;
        parent::tearDown();
    }

    /**
     * @param string $name Limiter name
     * @param \Crustum\Queue\Limiter\RateLimiter|null $limiter Counter limiter
     * @return \Crustum\Queue\Bus\Middleware\RateLimitedMiddleware
     */
    protected function middleware(string $name = 'sending', ?RateLimiter $limiter = null): RateLimitedMiddleware
    {
        $middleware = new RateLimitedMiddleware($name, 'test_bus_ratelimit');
        if ($limiter instanceof RateLimiter) {
            $middleware->setRateLimiter($limiter);
        }

        return $middleware;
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
     * Expected counter key under the length-prefixed name join.
     *
     * @param string $name Limiter name
     * @param string $key Limit key
     * @return string
     */
    protected function expectedCounterKey(string $name, string $key): string
    {
        return md5(strlen($name) . ':' . $name . $key);
    }

    /**
     * @param \Crustum\Queue\Bus\Middleware\RateLimitedMiddleware $middleware Middleware
     * @param \Cake\Queue\Job\Message $message Job message
     * @return \Cake\Queue\Bus\Envelope
     */
    protected function handleWithHandler(RateLimitedMiddleware $middleware, Message $message): Envelope
    {
        $bus = new MessageBus([$middleware, new HandlerMiddleware()]);

        return $bus->handle($this->envelope($message));
    }

    /**
     * @return void
     */
    public function testUnregisteredNamePasses(): void
    {
        $limiter = new RateLimiter('test_bus_ratelimit');
        $middleware = $this->middleware('missing', $limiter);
        $message = $this->buildMiddlewareMessage(ExampleMiddlewareJob::class, ['id' => 1]);

        $finished = $this->handleWithHandler($middleware, $message);

        $this->assertSame(Processor::ACK, $finished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertCount(1, ExampleMiddlewareJob::$executed);
    }

    /**
     * @return void
     */
    public function testUnlimitedPasses(): void
    {
        $limiter = new RateLimiter('test_bus_ratelimit');
        $middleware = $this->middleware('sending', $limiter);
        $middleware->setLimiter('sending', static fn(): Limit => Limit::none());
        $message = $this->buildMiddlewareMessage(ExampleMiddlewareJob::class, ['id' => 2]);

        $finished = $this->handleWithHandler($middleware, $message);

        $this->assertSame(Processor::ACK, $finished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertCount(1, ExampleMiddlewareJob::$executed);
        $this->assertSame(0, $limiter->getAttempts($this->expectedCounterKey('sending', '')));
    }

    /**
     * @return void
     */
    public function testInvalidResolverReturnRejects(): void
    {
        $limiter = new RateLimiter('test_bus_ratelimit');
        $middleware = $this->middleware('sending', $limiter);
        $middleware->setLimiter(
            'sending',
            static fn(Envelope $envelope, Message $message): mixed => 'nope',
        );
        $message = $this->buildMiddlewareMessage(ExampleMiddlewareJob::class, ['id' => 3]);

        $finished = $this->handleWithHandler($middleware, $message);

        $this->assertSame(Processor::REJECT, $finished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertSame([], ExampleMiddlewareJob::$executed);
    }

    /**
     * @return void
     */
    public function testUnderBudgetHitsBeforeNext(): void
    {
        $limiter = new RateLimiter('test_bus_ratelimit');
        $key = $this->expectedCounterKey('sending', 'emails');
        $terminal = new class ($limiter, $key) implements BusMiddlewareInterface {
            /**
             * @var bool
             */
            public bool $called = false;

            /**
             * @var int|null
             */
            public ?int $attemptsAtCall = null;

            /**
             * @param \Crustum\Queue\Limiter\RateLimiter $limiter Counter limiter
             * @param string $key Counter key
             */
            public function __construct(
                private RateLimiter $limiter,
                private string $key,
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
                $this->attemptsAtCall = $this->limiter->getAttempts($this->key);

                return $envelope->withStamp(new HandledStamp(Processor::ACK));
            }
        };

        $middleware = $this->middleware('sending', $limiter);
        $middleware->setLimiter(
            'sending',
            static fn(): Limit => Limit::perMinute(2)->setKey('emails'),
        );
        $message = $this->buildMiddlewareMessage(ExampleMiddlewareJob::class, ['id' => 4]);
        $bus = new MessageBus([$middleware, $terminal]);

        $finished = $bus->handle($this->envelope($message));

        $this->assertSame(Processor::ACK, $finished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertTrue($terminal->called);
        $this->assertSame(1, $terminal->attemptsAtCall);
        $this->assertSame(1, $limiter->getAttempts($key));
    }

    /**
     * @return void
     */
    public function testOverBudgetParksWithReleaseAfter(): void
    {
        $limiter = new RateLimiter('test_bus_ratelimit');
        $middleware = $this->middleware('sending', $limiter);
        $middleware->setLimiter(
            'sending',
            static fn(): Limit => Limit::perMinute(1)->setKey('emails'),
        );
        $middleware->setReleaseAfter(42);
        $limiter->hit($this->expectedCounterKey('sending', 'emails'), 60);
        $message = $this->buildMiddlewareMessage(ExampleMiddlewareJob::class, ['id' => 5]);

        $finished = $this->handleWithHandler($middleware, $message);

        $this->assertSame(Processor::ACK, $finished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertSame([], ExampleMiddlewareJob::$executed);
        $this->assertJobQueuedWithDelay(ExampleMiddlewareJob::class, 42);
    }

    /**
     * @return void
     */
    public function testOverBudgetDisableReleaseDrops(): void
    {
        $limiter = new RateLimiter('test_bus_ratelimit');
        $middleware = $this->middleware('sending', $limiter);
        $middleware->setLimiter(
            'sending',
            static fn(): Limit => Limit::perMinute(1)->setKey('emails'),
        );
        $middleware->disableRelease();
        $limiter->hit($this->expectedCounterKey('sending', 'emails'), 60);
        $message = $this->buildMiddlewareMessage(ExampleMiddlewareJob::class, ['id' => 6]);

        $finished = $this->handleWithHandler($middleware, $message);

        $this->assertSame(Processor::ACK, $finished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertSame([], ExampleMiddlewareJob::$executed);
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleMiddlewareJob::class));
    }

    /**
     * @return void
     */
    public function testDuplicateLimitKeysUseFallbackCounters(): void
    {
        $limiter = new RateLimiter('test_bus_ratelimit');
        $middleware = $this->middleware('sending', $limiter);
        $middleware->setLimiter(
            'sending',
            static fn(): array => [
                Limit::perMinute(1)->setKey('emails'),
                Limit::perMinute(5)->setKey('emails'),
            ],
        );
        $middleware->setReleaseAfter(30);
        $limiter->hit($this->expectedCounterKey('sending', 'emails:attempts:1:decay:60'), 60);
        $message = $this->buildMiddlewareMessage(ExampleMiddlewareJob::class, ['id' => 7]);

        $finished = $this->handleWithHandler($middleware, $message);

        $this->assertSame(Processor::ACK, $finished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertSame([], ExampleMiddlewareJob::$executed);
        $this->assertSame(0, $limiter->getAttempts($this->expectedCounterKey('sending', 'emails')));
        $this->assertJobQueuedWithDelay(ExampleMiddlewareJob::class, 30);
    }

    /**
     * @return void
     */
    public function testSyncOverBudgetParkThrows(): void
    {
        $limiter = new RateLimiter('test_bus_ratelimit');
        $middleware = $this->middleware('sending', $limiter);
        $middleware->setLimiter(
            'sending',
            static fn(): Limit => Limit::perMinute(1)->setKey('emails'),
        );
        $limiter->hit($this->expectedCounterKey('sending', 'emails'), 60);
        $message = $this->buildMiddlewareMessage(ExampleMiddlewareJob::class, ['id' => 8], true);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('sync mode');

        $this->handleWithHandler($middleware, $message);
    }

    /**
     * @return void
     */
    public function testResolverReceivesEnvelopeAndMessageAndScopesByTenant(): void
    {
        $limiter = new RateLimiter('test_bus_ratelimit');
        $middleware = $this->middleware('sending', $limiter);
        $middleware->setReleaseAfter(25);
        $seenEnvelopes = [];
        $seenMessages = [];
        $middleware->setLimiter(
            'sending',
            static function (Envelope $envelope, Message $message) use (&$seenEnvelopes, &$seenMessages): Limit {
                $seenEnvelopes[] = $envelope;
                $seenMessages[] = $message;
                $tenant = (string)($message->getArgument()['tenant'] ?? 'unknown');

                return Limit::perMinute(1)->setKey('tenant:' . $tenant);
            },
        );

        $first = $this->buildMiddlewareMessage(ExampleMiddlewareJob::class, ['id' => 9, 'tenant' => 'acme']);
        $this->handleWithHandler($middleware, $first);
        $this->assertCount(1, ExampleMiddlewareJob::$executed);

        $second = $this->buildMiddlewareMessage(ExampleMiddlewareJob::class, ['id' => 10, 'tenant' => 'acme']);
        $this->handleWithHandler($middleware, $second);
        $this->assertCount(1, ExampleMiddlewareJob::$executed);
        $this->assertJobQueuedWithDelay(ExampleMiddlewareJob::class, 25);

        $third = $this->buildMiddlewareMessage(ExampleMiddlewareJob::class, ['id' => 11, 'tenant' => 'globex']);
        $this->handleWithHandler($middleware, $third);
        $this->assertCount(2, ExampleMiddlewareJob::$executed);

        $this->assertCount(3, $seenEnvelopes);
        $this->assertCount(3, $seenMessages);
        foreach ($seenEnvelopes as $seenEnvelope) {
            $this->assertInstanceOf(Envelope::class, $seenEnvelope);
        }
        foreach ($seenMessages as $seenMessage) {
            $this->assertInstanceOf(Message::class, $seenMessage);
        }
        $this->assertSame(1, $limiter->getAttempts($this->expectedCounterKey('sending', 'tenant:acme')));
        $this->assertSame(1, $limiter->getAttempts($this->expectedCounterKey('sending', 'tenant:globex')));
    }

    /**
     * A limiter registered only on the injected `RateLimiter` (the
     * legacy registry) is a deterministic configuration error: the
     * message is rejected (logged) instead of silently passing
     * through unlimited or requeue-looping.
     *
     * @return void
     */
    public function testLimiterRegisteredOnlyOnRateLimiterRejects(): void
    {
        $limiter = new RateLimiter('test_bus_ratelimit');
        $limiter->setLimiter(
            'sending',
            static fn(object $job, Message $message): Limit => Limit::perMinute(1)->setKey('emails'),
        );
        $middleware = $this->middleware('sending', $limiter);
        $message = $this->buildMiddlewareMessage(ExampleMiddlewareJob::class, ['id' => 12]);

        $finished = $this->handleWithHandler($middleware, $message);

        $this->assertSame(Processor::REJECT, $finished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertSame([], ExampleMiddlewareJob::$executed);
    }

    /**
     * Two identical limits in one resolution (same key, max attempts
     * and decay) get distinct counters via occurrence-suffixed
     * fallback keys instead of sharing one.
     *
     * @return void
     */
    public function testIdenticalDuplicateLimitsGetDistinctCounters(): void
    {
        $limiter = new RateLimiter('test_bus_ratelimit');
        $middleware = $this->middleware('sending', $limiter);
        $middleware->setLimiter(
            'sending',
            static fn(): array => [
                Limit::perMinute(1)->setKey('emails'),
                Limit::perMinute(1)->setKey('emails'),
            ],
        );
        $middleware->setReleaseAfter(30);

        $first = $this->buildMiddlewareMessage(ExampleMiddlewareJob::class, ['id' => 13]);
        $this->handleWithHandler($middleware, $first);

        $this->assertSame(1, $limiter->getAttempts($this->expectedCounterKey('sending', 'emails:attempts:1:decay:60')));
        $this->assertSame(1, $limiter->getAttempts($this->expectedCounterKey('sending', 'emails:attempts:1:decay:60:2')));
        $this->assertCount(1, ExampleMiddlewareJob::$executed);

        $second = $this->buildMiddlewareMessage(ExampleMiddlewareJob::class, ['id' => 14]);
        $this->handleWithHandler($middleware, $second);

        $this->assertCount(1, ExampleMiddlewareJob::$executed);
        $this->assertJobQueuedWithDelay(ExampleMiddlewareJob::class, 30);
    }

    /**
     * A generated fallback key colliding with an explicit limit key
     * equal to it is suffixed by the final uniqueness pass, so all
     * three limits keep distinct counters.
     *
     * @return void
     */
    public function testFallbackCollisionWithExplicitKeyGetsDistinctCounters(): void
    {
        $limiter = new RateLimiter('test_bus_ratelimit');
        $middleware = $this->middleware('sending', $limiter);
        $middleware->setLimiter(
            'sending',
            static fn(): array => [
                Limit::perMinute(1)->setKey('emails'),
                Limit::perMinute(1)->setKey('emails'),
                Limit::perMinute(1)->setKey('emails:attempts:1:decay:60'),
            ],
        );

        $message = $this->buildMiddlewareMessage(ExampleMiddlewareJob::class, ['id' => 15]);
        $this->handleWithHandler($middleware, $message);

        $this->assertSame(1, $limiter->getAttempts($this->expectedCounterKey('sending', 'emails:attempts:1:decay:60')));
        $this->assertSame(1, $limiter->getAttempts($this->expectedCounterKey('sending', 'emails:attempts:1:decay:60:2')));
        $this->assertSame(1, $limiter->getAttempts($this->expectedCounterKey('sending', 'emails:attempts:1:decay:60:3')));
        $this->assertCount(1, ExampleMiddlewareJob::$executed);
    }

    /**
     * An empty resolver list is an invalid return: logged REJECT,
     * terminal not called, nothing hit.
     *
     * @return void
     */
    public function testEmptyResolverListRejectsWithoutHitting(): void
    {
        $limiter = new RateLimiter('test_bus_ratelimit');
        $middleware = $this->middleware('sending', $limiter);
        $middleware->setLimiter('sending', static fn(): array => []);
        $message = $this->buildMiddlewareMessage(ExampleMiddlewareJob::class, ['id' => 16]);

        $finished = $this->handleWithHandler($middleware, $message);

        $this->assertSame(Processor::REJECT, $finished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertSame([], ExampleMiddlewareJob::$executed);
        $this->assertSame(0, $limiter->getAttempts($this->expectedCounterKey('sending', '')));
    }

    /**
     * `Unlimited` entries inside a list are skipped: they do not
     * hit (or pollute) the shared empty-key counter, while the
     * real limit in the same list still applies.
     *
     * @return void
     */
    public function testUnlimitedEntriesInListAreSkipped(): void
    {
        $limiter = new RateLimiter('test_bus_ratelimit');
        $middleware = $this->middleware('sending', $limiter);
        $middleware->setLimiter(
            'sending',
            static fn(): array => [new Unlimited(), Limit::perMinute(5)->setKey('emails')],
        );
        $message = $this->buildMiddlewareMessage(ExampleMiddlewareJob::class, ['id' => 17]);

        $finished = $this->handleWithHandler($middleware, $message);

        $this->assertSame(Processor::ACK, $finished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertCount(1, ExampleMiddlewareJob::$executed);
        $this->assertSame(0, $limiter->getAttempts($this->expectedCounterKey('sending', '')));
        $this->assertSame(1, $limiter->getAttempts($this->expectedCounterKey('sending', 'emails')));
    }

    /**
     * The same `Limit` instance returned twice is cloned before
     * fallback keys are applied: two distinct counters each stay
     * at 1, and the resolver's instance keeps its original key.
     *
     * @return void
     */
    public function testSameLimitInstanceTwiceGetsDistinctCounters(): void
    {
        $limiter = new RateLimiter('test_bus_ratelimit');
        $middleware = $this->middleware('sending', $limiter);
        $shared = Limit::perMinute(5)->setKey('emails');
        $middleware->setLimiter(
            'sending',
            static function () use ($shared): array {
                return [$shared, $shared];
            },
        );
        $message = $this->buildMiddlewareMessage(ExampleMiddlewareJob::class, ['id' => 18]);

        $finished = $this->handleWithHandler($middleware, $message);

        $this->assertSame(Processor::ACK, $finished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertSame('emails', $shared->getKey());
        $this->assertSame(1, $limiter->getAttempts($this->expectedCounterKey('sending', 'emails:attempts:5:decay:60')));
        $this->assertSame(1, $limiter->getAttempts($this->expectedCounterKey('sending', 'emails:attempts:5:decay:60:2')));
        $this->assertCount(1, ExampleMiddlewareJob::$executed);
    }

    /**
     * The length-prefixed counter key separates the collision pair
     * `sendin` + `gemails` from `sending` + `emails` into distinct
     * counters.
     *
     * @return void
     */
    public function testCounterKeyCollisionPairGetsDistinctCounters(): void
    {
        $limiter = new RateLimiter('test_bus_ratelimit');

        $first = $this->middleware('sendin', $limiter);
        $first->setLimiter(
            'sendin',
            static fn(): Limit => Limit::perMinute(5)->setKey('gemails'),
        );
        $this->handleWithHandler(
            $first,
            $this->buildMiddlewareMessage(ExampleMiddlewareJob::class, ['id' => 19]),
        );

        $second = $this->middleware('sending', $limiter);
        $second->setLimiter(
            'sending',
            static fn(): Limit => Limit::perMinute(5)->setKey('emails'),
        );
        $this->handleWithHandler(
            $second,
            $this->buildMiddlewareMessage(ExampleMiddlewareJob::class, ['id' => 20]),
        );

        $firstKey = $this->expectedCounterKey('sendin', 'gemails');
        $secondKey = $this->expectedCounterKey('sending', 'emails');
        $this->assertNotSame($firstKey, $secondKey);
        $this->assertSame(1, $limiter->getAttempts($firstKey));
        $this->assertSame(1, $limiter->getAttempts($secondKey));
        $this->assertCount(2, ExampleMiddlewareJob::$executed);
    }

    /**
     * Multi-limit hit-loop characterization: a second-hit failure
     * leaves the first counter incremented, propagates
     * pre-terminal, and `BusProcessor` requeues with the hit
     * throwable as the job exception; the job never executes.
     *
     * @return void
     */
    public function testSecondHitFailureLeavesFirstCounterIncremented(): void
    {
        $limiter = new class ('test_bus_ratelimit') extends RateLimiter {
            /**
             * @var int Hit calls seen
             */
            public int $hits = 0;

            /**
             * @param string $key Counter key
             * @param \DateTimeInterface|\DateInterval|int $decaySeconds Window length
             * @return int
             * @throws \LogicException On the second hit
             */
            public function hit(string $key, DateTimeInterface|DateInterval|int $decaySeconds = 60): int
            {
                $this->hits++;
                if ($this->hits === 2) {
                    throw new LogicException('second hit down');
                }

                return parent::hit($key, $decaySeconds);
            }
        };
        $middleware = $this->middleware('sending', $limiter);
        $middleware->setLimiter(
            'sending',
            static fn(): array => [
                Limit::perMinute(5)->setKey('emails'),
                Limit::perMinute(5)->setKey('clicks'),
            ],
        );
        $bus = new MessageBus([$middleware, new HandlerMiddleware()]);
        $transport = $this->buildMiddlewareMessage(ExampleMiddlewareJob::class, ['id' => 21])
            ->getOriginalMessage();
        $transport->setProperty('attempts', 1);

        $result = (new BusProcessor($bus))->process($transport, new NullContext());

        $this->assertSame(Processor::REQUEUE, (string)$result);
        $jobException = $transport->getProperty('jobException');
        $this->assertInstanceOf(LogicException::class, $jobException);
        $this->assertSame('second hit down', $jobException->getMessage());
        $this->assertSame([], ExampleMiddlewareJob::$executed);
        $this->assertSame(1, $limiter->getAttempts($this->expectedCounterKey('sending', 'emails')));
        $this->assertSame(0, $limiter->getAttempts($this->expectedCounterKey('sending', 'clicks')));
    }

    /**
     * Pre-terminal infrastructure failure characterization: a
     * throwing budget check propagates, so `BusProcessor` requeues
     * with the infrastructure throwable as the job exception and
     * the job never executes.
     *
     * @return void
     */
    public function testPreTerminalIsLimitedFailureRequeuesWithInfraThrowable(): void
    {
        $limiter = new class ('test_bus_ratelimit') extends RateLimiter {
            /**
             * @param string $key Counter key
             * @param int $maxAttempts Maximum attempts
             * @return bool
             * @throws \LogicException Always
             */
            public function isLimited(string $key, int $maxAttempts): bool
            {
                throw new LogicException('isLimited down');
            }
        };
        $middleware = $this->middleware('sending', $limiter);
        $middleware->setLimiter(
            'sending',
            static fn(): Limit => Limit::perMinute(5)->setKey('emails'),
        );
        $bus = new MessageBus([$middleware, new HandlerMiddleware()]);
        $transport = $this->buildMiddlewareMessage(ExampleMiddlewareJob::class, ['id' => 22])
            ->getOriginalMessage();
        $transport->setProperty('attempts', 1);

        $result = (new BusProcessor($bus))->process($transport, new NullContext());

        $this->assertSame(Processor::REQUEUE, (string)$result);
        $jobException = $transport->getProperty('jobException');
        $this->assertInstanceOf(LogicException::class, $jobException);
        $this->assertSame('isLimited down', $jobException->getMessage());
        $this->assertSame([], ExampleMiddlewareJob::$executed);
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleMiddlewareJob::class));
    }

    /**
     * Not-executable targets never reach the resolver: the terminal
     * rejects them without invoking the registered resolver.
     *
     * @return void
     */
    public function testNotExecutableTargetsRejectWithoutInvokingResolver(): void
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
            $invoked = false;
            $limiter = new RateLimiter('test_bus_ratelimit');
            $middleware = $this->middleware('sending', $limiter);
            $middleware->setLimiter(
                'sending',
                static function () use (&$invoked): Limit {
                    $invoked = true;

                    return Limit::perMinute(1)->setKey('emails');
                },
            );
            $bus = new MessageBus([$middleware, new HandlerMiddleware()]);
            $transport = new NullMessage((string)json_encode([
                'class' => $target,
                'args' => [['id' => 23]],
                'data' => ['id' => 23],
                'requeueOptions' => ['config' => 'default', 'queue' => 'default', 'priority' => null],
            ]));
            $transport->setProperty('attempts', 1);

            $result = (new BusProcessor($bus))->process($transport, new NullContext());

            $label = 'target: ' . json_encode($target);
            $this->assertSame(Processor::REJECT, (string)$result, $label);
            $this->assertFalse($invoked, $label);
            $this->assertSame([], $this->getQueuedJobsByClass($target[0]), $label);
        }
    }
}

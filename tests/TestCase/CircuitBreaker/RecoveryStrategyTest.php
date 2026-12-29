<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\CircuitBreaker;

use ArrayObject;
use Cake\Cache\Cache;
use Cake\Container\Container;
use Cake\Core\Configure;
use Cake\I18n\DateTime;
use Cake\Lock\Engine\FileLockEngine;
use Cake\Lock\Lock;
use Cake\Lock\LockRegistry;
use Cake\Queue\Bus\Envelope;
use Cake\Queue\Bus\MessageBus;
use Cake\Queue\Bus\Middleware\HandlerMiddleware;
use Cake\Queue\Bus\Stamp\JobMessageStamp;
use Cake\Queue\Bus\Stamp\ReceivedStamp;
use Cake\Queue\Job\Message;
use Cake\Queue\TestSuite\QueueTrait;
use Cake\TestSuite\TestCase;
use Crustum\Queue\CircuitBreaker\CircuitBreaker;
use Crustum\Queue\CircuitBreaker\Contract\RecoveryStrategyInterface;
use Crustum\Queue\CircuitBreaker\Middleware\CircuitBreakerMiddleware;
use Crustum\Queue\CircuitBreaker\Strategy\SingleProbeStrategy;
use Crustum\Queue\ContainerRegistry;
use Crustum\Queue\Test\TestCase\Job\ExampleFailingJob;
use Crustum\Queue\Test\TestCase\Middleware\MiddlewareTestTrait;
use InvalidArgumentException;
use ReflectionProperty;
use RuntimeException;
use stdClass;

/**
 * Recovery Strategy Test Case
 *
 * Default strategy, container resolution, closed-success isolation,
 * ramping/denying strategies and middleware hook invocation.
 * Probe-lock TTL expiry is exercised through the strategy's takeover:
 * after the probe TTL elapses, another instance may force-release the
 * stale slot and probe, matching engine-side TTL expiry.
 */
class RecoveryStrategyTest extends TestCase
{
    use MiddlewareTestTrait;
    use QueueTrait;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        Cache::setConfig('test_breaker_recovery', CircuitTestEngines::cacheConfig('test_breaker_recovery_'));
        Lock::setConfig('test_breaker_recovery_lock', CircuitTestEngines::lockConfig('breaker_recovery_', TMP . 'locks_breaker_recovery_test' . DS));
        DateTime::setTestNow(new DateTime('2026-01-01 00:00:00'));
        ExampleFailingJob::$executed = [];
        ExampleFailingJob::$behavior = null;
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        ContainerRegistry::clear();
        DateTime::setTestNow();
        Cache::drop('test_breaker_recovery');
        Lock::drop('test_breaker_recovery_lock');
        Lock::setRegistry(new LockRegistry());
        Configure::delete('CrustumQueue.CircuitBreaker');
        ExampleFailingJob::$executed = [];
        ExampleFailingJob::$behavior = null;
        parent::tearDown();
    }

    /**
     * @param string $service Service name
     * @param array<string, mixed> $overrides Service config overrides
     * @return \Crustum\Queue\CircuitBreaker\CircuitBreaker
     */
    protected function serviceBreaker(string $service, array $overrides = []): CircuitBreaker
    {
        $base = [
            'threshold' => 50,
            'timeout' => 60,
            'min_requests' => 2,
            'window' => 60,
            'release' => 10,
            'cache_config' => 'test_breaker_recovery', 'counters_cache_config' => 'test_breaker_recovery',
            'lock_config' => 'test_breaker_recovery_lock',
        ];
        Configure::write("CrustumQueue.CircuitBreaker.services.{$service}", $overrides + $base);

        return new CircuitBreaker($service);
    }

    /**
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
     * @return void
     */
    protected function tripHalfOpen(CircuitBreaker $breaker): void
    {
        $breaker->forceOpen();
        DateTime::setTestNow(new DateTime('2026-01-01 00:01:01'));
        $this->assertFalse($breaker->isOpen());
        $this->assertTrue($breaker->isHalfOpen());
    }

    /**
     * @param string $service Service name
     * @return \Crustum\Queue\CircuitBreaker\Middleware\CircuitBreakerMiddleware
     */
    protected function middleware(string $service): CircuitBreakerMiddleware
    {
        return new CircuitBreakerMiddleware(
            $service,
            null,
            null,
            'test_breaker_recovery',
            'test_breaker_recovery_lock',
        );
    }

    /**
     * @param \Crustum\Queue\CircuitBreaker\Middleware\CircuitBreakerMiddleware $middleware Middleware
     * @param \Cake\Queue\Job\Message $message Job message
     * @return \Cake\Queue\Bus\Envelope
     */
    protected function handle(CircuitBreakerMiddleware $middleware, Message $message): Envelope
    {
        $envelope = new Envelope(new ArrayObject((array)$message->getArgument()), [
            new JobMessageStamp($message),
            new ReceivedStamp('test'),
        ]);
        $bus = new MessageBus([$middleware, new HandlerMiddleware()]);

        return $bus->handle($envelope);
    }

    /**
     * @return void
     */
    public function testDefaultsToSingleProbeStrategy(): void
    {
        $breaker = $this->serviceBreaker('default-strategy-service');

        $this->assertInstanceOf(SingleProbeStrategy::class, $breaker->getRecoveryStrategy());
    }

    /**
     * @return void
     */
    public function testResolvesStrategyFromContainerWithDependencies(): void
    {
        $expected = new SingleProbeStrategy();
        $container = new Container();
        $container->addShared('test-single-probe-strategy', static fn(): object => $expected);
        ContainerRegistry::setInstance($container);

        $breaker = $this->serviceBreaker('di-strategy-service', [
            'recovery_strategy' => 'test-single-probe-strategy',
        ]);

        $this->assertSame($expected, $breaker->getRecoveryStrategy());
    }

    /**
     * A successful finish always notifies the strategy, even in the
     * closed state: a stale probe holder whose circuit was closed by a
     * successor or an admin must still drop its handle token-safely.
     * The notification never transitions state outside half-open.
     *
     * @return void
     */
    public function testClosedSuccessNotifiesStrategyWithoutTransition(): void
    {
        $spy = new class implements RecoveryStrategyInterface {
            /**
             * @var int
             */
            public int $successes = 0;

            /**
             * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
             * @return bool
             */
            public function allowsAttempt(CircuitBreaker $breaker): bool
            {
                return true;
            }

            /**
             * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
             * @return bool
             */
            public function recordSuccess(CircuitBreaker $breaker): bool
            {
                $this->successes++;

                return true;
            }

            /**
             * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
             * @return void
             */
            public function recordFailure(CircuitBreaker $breaker): bool
            {
                return true;
            }
        };

        $breaker = $this->serviceBreaker('spy-closed-service', [
            'recovery_strategy' => $spy,
        ]);

        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 77]);
        $this->handle($this->middleware('spy-closed-service'), $message);

        $this->assertSame(1, $spy->successes);
        $this->assertSame(1, $breaker->getStats()['attempts']);
        $this->assertCount(1, ExampleFailingJob::$executed);
    }

    /**
     * @return void
     */
    public function testBadStrategyThrows(): void
    {
        try {
            $this->serviceBreaker('bad-strategy-service', [
                'recovery_strategy' => new stdClass(),
            ]);
            $this->fail('Expected InvalidArgumentException.');
        } catch (InvalidArgumentException $invalidArgumentException) {
            $this->assertStringContainsString('recovery_strategy', $invalidArgumentException->getMessage());
        }
    }

    /**
     * @return void
     */
    public function testRampingStrategyStaysHalfOpen(): void
    {
        $strategy = new class implements RecoveryStrategyInterface {
            /**
             * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
             * @return bool
             */
            public function allowsAttempt(CircuitBreaker $breaker): bool
            {
                return true;
            }

            /**
             * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
             * @return bool
             */
            public function recordSuccess(CircuitBreaker $breaker): bool
            {
                return false;
            }

            /**
             * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
             * @return void
             */
            public function recordFailure(CircuitBreaker $breaker): bool
            {
                return true;
            }
        };

        $breaker = $this->serviceBreaker('ramping-service', [
            'recovery_strategy' => $strategy,
        ]);
        $this->tripHalfOpen($breaker);

        $breaker->recordSuccess();

        $this->assertTrue($breaker->isHalfOpen());
    }

    /**
     * @return void
     */
    public function testDenyingStrategyParksJobThroughMiddleware(): void
    {
        $strategy = new class implements RecoveryStrategyInterface {
            /**
             * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
             * @return bool
             */
            public function allowsAttempt(CircuitBreaker $breaker): bool
            {
                return false;
            }

            /**
             * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
             * @return bool
             */
            public function recordSuccess(CircuitBreaker $breaker): bool
            {
                return true;
            }

            /**
             * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
             * @return void
             */
            public function recordFailure(CircuitBreaker $breaker): bool
            {
                return true;
            }
        };

        $breaker = $this->serviceBreaker('denying-service', [
            'recovery_strategy' => $strategy,
        ]);
        $this->tripHalfOpen($breaker);

        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 41]);
        $this->handle($this->middleware('denying-service'), $message);

        $this->assertSame([], ExampleFailingJob::$executed);
        $this->assertJobQueuedWithDelay(ExampleFailingJob::class, 10);
    }

    /**
     * @return void
     */
    public function testSpyHooksInvokedThroughMiddleware(): void
    {
        $spy = new class implements RecoveryStrategyInterface {
            /**
             * @var bool
             */
            public bool $allowed = false;

            /**
             * @var bool
             */
            public bool $succeeded = false;

            /**
             * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
             * @return bool
             */
            public function allowsAttempt(CircuitBreaker $breaker): bool
            {
                $this->allowed = true;

                return true;
            }

            /**
             * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
             * @return bool
             */
            public function recordSuccess(CircuitBreaker $breaker): bool
            {
                $this->succeeded = true;

                return true;
            }

            /**
             * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
             * @return void
             */
            public function recordFailure(CircuitBreaker $breaker): bool
            {
                return true;
            }
        };

        $breaker = $this->serviceBreaker('spy-service', [
            'recovery_strategy' => $spy,
        ]);
        $this->tripHalfOpen($breaker);

        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 42]);
        $this->handle($this->middleware('spy-service'), $message);

        $this->assertCount(1, ExampleFailingJob::$executed);
        $this->assertTrue($spy->allowed);
        $this->assertTrue($spy->succeeded);
        $this->assertTrue($breaker->isClosed());
    }

    /**
     * @return void
     */
    public function testProbeLockExpiresAndAnotherInstanceTakesOver(): void
    {
        $breaker = $this->serviceBreaker('cross-instance-service');
        $this->tripHalfOpen($breaker);

        $first = $breaker->getRecoveryStrategy();
        $this->assertTrue($first->allowsAttempt($breaker));
        $this->assertFalse($first->allowsAttempt($breaker));

        $otherBreaker = new CircuitBreaker('cross-instance-service');
        $otherStrategy = $otherBreaker->getRecoveryStrategy();
        $this->assertFalse($otherStrategy->allowsAttempt($otherBreaker));

        DateTime::setTestNow(new DateTime('2026-01-01 00:02:07'));
        $this->assertTrue($otherStrategy->allowsAttempt($otherBreaker));
        $this->assertFalse($first->allowsAttempt($breaker));

        $otherStrategy->recordFailure($otherBreaker);
        $this->assertTrue($first->allowsAttempt($breaker));
        $first->recordFailure($breaker);
    }

    /**
     * A stale holder finishing after a TTL takeover must not release
     * its successor's probe slot: the dropped handle frees nothing,
     * and a third contender stays blocked until the successor itself
     * finishes.
     *
     * @return void
     */
    public function testStaleHolderFinishDoesNotFreeSuccessorSlot(): void
    {
        $breaker = $this->serviceBreaker('stale-holder-service');
        $this->tripHalfOpen($breaker);

        $first = $breaker->getRecoveryStrategy();
        $this->assertTrue($first->allowsAttempt($breaker));

        DateTime::setTestNow(new DateTime('2026-01-01 00:02:07'));
        $otherBreaker = new CircuitBreaker('stale-holder-service');
        $otherStrategy = $otherBreaker->getRecoveryStrategy();
        $this->assertTrue($otherStrategy->allowsAttempt($otherBreaker));

        $first->recordFailure($breaker);

        $thirdBreaker = new CircuitBreaker('stale-holder-service');
        $thirdStrategy = $thirdBreaker->getRecoveryStrategy();
        $this->assertFalse($thirdStrategy->allowsAttempt($thirdBreaker));

        $otherStrategy->recordFailure($otherBreaker);
        $this->assertTrue($thirdStrategy->allowsAttempt($thirdBreaker));
        $thirdStrategy->recordFailure($thirdBreaker);
    }

    /**
     * Two contenders racing an expired slot: only the one that claims
     * the takeover may force-release and acquire. A fresh claim planted
     * by a contender that has not acquired yet blocks the other one.
     *
     * @return void
     */
    public function testTakeoverClaimBlocksSecondContender(): void
    {
        $breaker = $this->serviceBreaker('takeover-claim-service');
        $this->tripHalfOpen($breaker);

        $first = $breaker->getRecoveryStrategy();
        $this->assertTrue($first->allowsAttempt($breaker));

        DateTime::setTestNow(new DateTime('2026-01-01 00:02:07'));
        $now = DateTime::now()->getTimestamp();
        Cache::write(
            $breaker->getKey('probe-takeover'),
            $now . ':rival-token',
            'test_breaker_recovery',
        );

        $otherBreaker = new CircuitBreaker('takeover-claim-service');
        $otherStrategy = $otherBreaker->getRecoveryStrategy();
        $this->assertFalse($otherStrategy->allowsAttempt($otherBreaker));

        Cache::delete($breaker->getKey('probe-takeover'), 'test_breaker_recovery');
        $this->assertTrue($otherStrategy->allowsAttempt($otherBreaker));

        $otherStrategy->recordFailure($otherBreaker);
        $first->recordFailure($breaker);
    }

    /**
     * A stale holder finishing at breaker level must not move breaker
     * state under its successor: the stale counted failure does not
     * reopen the circuit, and the successor's success still closes it.
     *
     * @return void
     */
    public function testStaleHolderBreakerFailureDoesNotReopenUnderSuccessor(): void
    {
        $firstBreaker = $this->serviceBreaker('stale-breaker-service');
        $this->tripHalfOpen($firstBreaker);

        $first = $firstBreaker->getRecoveryStrategy();
        $this->assertTrue($first->allowsAttempt($firstBreaker));

        DateTime::setTestNow(new DateTime('2026-01-01 00:02:07'));
        $successorBreaker = new CircuitBreaker('stale-breaker-service');
        $successor = $successorBreaker->getRecoveryStrategy();
        $this->assertTrue($successor->allowsAttempt($successorBreaker));

        $firstBreaker->recordFailure(new RuntimeException('late failure'));
        $this->assertFalse($firstBreaker->isOpen());
        $this->assertTrue($firstBreaker->isHalfOpen());

        $successorBreaker->recordSuccess();
        $this->assertTrue($successorBreaker->isClosed());

        $successor->recordFailure($successorBreaker);
    }

    /**
     * A stale holder whose successor holds the slot under a
     * different recorded token must not release the successor's
     * slot: the handle is dropped untouched. (A successor with no
     * record at all cannot occur through built-in admission, which
     * is serialized under the transition lock and fails closed when
     * its token cannot be recorded; a missing record on a live held
     * handle therefore counts as owned — see
     * `testMissingTokenRecordCountsAsOwnedFinish`.)
     *
     * @return void
     */
    public function testStaleHolderDoesNotFreeRecordedSuccessor(): void
    {
        $breaker = $this->serviceBreaker('stale-null-service');
        $this->tripHalfOpen($breaker);

        $first = $breaker->getRecoveryStrategy();
        $this->assertTrue($first->allowsAttempt($breaker));

        Lock::forceRelease($breaker->getKey('probe'), 'test_breaker_recovery_lock');
        $successorLock = Lock::acquire($breaker->getKey('probe'), 65, 'test_breaker_recovery_lock');
        $this->assertNotNull($successorLock);
        Cache::write(
            $breaker->getKey('probe-acquired-at'),
            DateTime::now()->getTimestamp() . ':successor-token',
            'test_breaker_recovery',
        );

        $this->assertFalse($first->recordFailure($breaker));

        $thirdBreaker = new CircuitBreaker('stale-null-service');
        $this->assertFalse($thirdBreaker->getRecoveryStrategy()->allowsAttempt($thirdBreaker));

        $successorLock->release();
    }

    /**
     * Mid-probe loss of the ownership record (eviction/expiry): the
     * live holder still owns the transition-locked finish, so its
     * success closes the circuit and frees the slot instead of
     * stranding the circuit half-open.
     *
     * @return void
     */
    public function testMissingTokenRecordCountsAsOwnedFinish(): void
    {
        $breaker = $this->serviceBreaker('missing-token-service');
        $this->tripHalfOpen($breaker);

        $strategy = $breaker->getRecoveryStrategy();
        $this->assertTrue($strategy->allowsAttempt($breaker));

        Cache::delete($breaker->getKey('probe-acquired-at'), 'test_breaker_recovery');

        $this->assertTrue($strategy->ownsProbe($breaker));
        $breaker->recordSuccess();

        $this->assertTrue($breaker->isClosed());
        $raw = Lock::acquire($breaker->getKey('probe'), 65, 'test_breaker_recovery_lock');
        $this->assertNotNull($raw, 'probe slot was not freed after the owned finish');
        $raw->release();
    }

    /**
     * Mid-probe loss of the ownership record with the holder still
     * running: once the earliest possible admission (half-open
     * transition) is a full probe TTL old, a contender is admitted
     * through the atomic takeover claim instead of being denied
     * forever on the missing timestamp.
     *
     * @return void
     */
    public function testMissingTokenRecordContenderAdmittedAfterTtl(): void
    {
        $breaker = $this->serviceBreaker('missing-token-takeover-service');
        $this->tripHalfOpen($breaker);

        $first = $breaker->getRecoveryStrategy();
        $this->assertTrue($first->allowsAttempt($breaker));

        Cache::delete($breaker->getKey('probe-acquired-at'), 'test_breaker_recovery');

        DateTime::setTestNow(new DateTime('2026-01-01 00:03:00'));
        $contenderBreaker = new CircuitBreaker('missing-token-takeover-service');
        $contender = $contenderBreaker->getRecoveryStrategy();
        $this->assertTrue($contender->allowsAttempt($contenderBreaker));

        $contender->recordFailure($contenderBreaker);
        // Cleanup: the original holder's handle is dropped at the
        // strategy level without affecting breaker state.
        $first->recordFailure($breaker);
    }

    /**
     * When the ownership token cannot be recorded at admission,
     * admission fails closed: the probe is denied and the slot is
     * released, never admitting an unrecorded holder. Once writes
     * succeed again a probe is admitted normally.
     *
     * @return void
     */
    public function testTokenWriteFailureDeniesAdmissionAndFreesSlot(): void
    {
        Cache::setConfig('test_breaker_token_write', [
            'className' => ThrowingTokenWriteCacheEngine::class,
            'prefix' => 'test_breaker_token_write_',
        ]);

        try {
            $breaker = $this->serviceBreaker('token-write-service', [
                'cache_config' => 'test_breaker_token_write',
                'counters_cache_config' => 'test_breaker_token_write',
            ]);
            $this->tripHalfOpen($breaker);
            $strategy = $breaker->getRecoveryStrategy();

            ThrowingTokenWriteCacheEngine::$failTokenWrite = true;
            try {
                $this->assertFalse($strategy->allowsAttempt($breaker));
            } finally {
                ThrowingTokenWriteCacheEngine::$failTokenWrite = false;
            }

            $raw = Lock::acquire($breaker->getKey('probe'), 65, 'test_breaker_recovery_lock');
            $this->assertNotNull($raw, 'probe slot was not released after token-write failure');
            $raw->release();

            $this->assertTrue($strategy->allowsAttempt($breaker));
            $strategy->recordFailure($breaker);
        } finally {
            ThrowingTokenWriteCacheEngine::$failTokenWrite = false;
            Cache::drop('test_breaker_token_write');
        }
    }

    /**
     * Cross-engine FileLock takeover: holder and contender on
     * separate lock-engine instances over the same path/prefix, as
     * in two worker processes. On POSIX the contender's
     * force-release unlinks the stale file and re-acquires; on
     * Windows the held compatible file cannot be opened that way
     * (the documented `FileLockEngine` single-process limitation —
     * multi-process workers need a shared Redis/Memcached lock),
     * so the Windows run is pinned as skipped instead of emitting
     * platform warnings.
     *
     * @return void
     */
    public function testCrossEngineFileLockTakeoverAfterTtl(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped(
                'FileLockEngine cross-process TTL takeover is unsupported on Windows '
                . '(held lock file cannot be force-released/re-opened across engine instances); '
                . 'multi-process workers need a shared Redis/Memcached lock. See SingleProbeStrategy docs.',
            );
        }

        Lock::setConfig('test_breaker_recovery_lock_b', [
            'className' => FileLockEngine::class,
            'path' => TMP . 'locks_breaker_recovery_test' . DS,
            'prefix' => 'breaker_recovery_',
        ]);

        try {
            $holder = $this->serviceBreaker('cross-engine-filelock-service');
            $this->tripHalfOpen($holder);
            $this->assertTrue($holder->getRecoveryStrategy()->allowsAttempt($holder));

            DateTime::setTestNow(new DateTime('2026-01-01 00:02:07'));
            $contender = new CircuitBreaker(
                'cross-engine-filelock-service',
                lockConfig: 'test_breaker_recovery_lock_b',
            );
            $strategy = $contender->getRecoveryStrategy();
            $this->assertTrue($strategy->allowsAttempt($contender));
            $strategy->recordFailure($contender);
        } finally {
            Lock::drop('test_breaker_recovery_lock_b');
        }
    }

    /**
     * Ownership is a unique token, not a bare timestamp: a successor
     * acquiring in the same second as the stale holder (after a reset
     * cleared the record) is still recognized as the owner, and the
     * stale holder's finish frees nothing.
     *
     * @return void
     */
    public function testSameSecondSuccessorIsNotFreedByStaleHolder(): void
    {
        $breaker = $this->serviceBreaker('same-second-service');
        $this->tripHalfOpen($breaker);

        $first = $breaker->getRecoveryStrategy();
        $this->assertTrue($first->allowsAttempt($breaker));

        $breaker->reset();
        Cache::write($breaker->getKey('state'), 'half_open', 'test_breaker_recovery');

        $successorBreaker = new CircuitBreaker('same-second-service');
        $successor = $successorBreaker->getRecoveryStrategy();
        $this->assertTrue($successor->allowsAttempt($successorBreaker));

        $this->assertFalse($first->recordFailure($breaker));

        $thirdBreaker = new CircuitBreaker('same-second-service');
        $this->assertFalse($thirdBreaker->getRecoveryStrategy()->allowsAttempt($thirdBreaker));

        $successor->recordFailure($successorBreaker);
    }

    /**
     * Two contenders racing to steal an expired takeover claim: the
     * steal is serialized, so exactly one contender wins the takeover
     * and acquires the slot.
     *
     * @return void
     */
    public function testTakeoverClaimStealAdmitsExactlyOneContender(): void
    {
        Cache::setConfig('test_breaker_claim', [
            'className' => ClaimInterleavingCacheEngine::class,
            'prefix' => 'test_breaker_claim_',
        ]);

        try {
            $holder = $this->serviceBreaker('claim-steal-service', [
                'cache_config' => 'test_breaker_claim',
                'counters_cache_config' => 'test_breaker_claim',
            ]);
            $this->tripHalfOpen($holder);
            $holderStrategy = $holder->getRecoveryStrategy();
            $this->assertTrue($holderStrategy->allowsAttempt($holder));

            DateTime::setTestNow(new DateTime('2026-01-01 00:02:07'));
            $contenderBreaker = new CircuitBreaker('claim-steal-service');
            $contender = $contenderBreaker->getRecoveryStrategy();
            Cache::write(
                $contenderBreaker->getKey('probe-takeover'),
                (DateTime::now()->getTimestamp() - 100) . ':dead',
                'test_breaker_claim',
            );

            $nestedResult = null;
            $nestedBreaker = null;
            $nestedStrategy = null;
            ClaimInterleavingCacheEngine::resetHooks();
            ClaimInterleavingCacheEngine::$onClaimGet = static function () use (
                &$nestedResult,
                &$nestedBreaker,
                &$nestedStrategy,
            ): void {
                $nestedBreaker = new CircuitBreaker('claim-steal-service');
                $nestedStrategy = $nestedBreaker->getRecoveryStrategy();
                $nestedResult = $nestedStrategy->allowsAttempt($nestedBreaker);
            };

            $contenderResult = $contender->allowsAttempt($contenderBreaker);
            ClaimInterleavingCacheEngine::$onClaimGet = null;

            $this->assertFalse($nestedResult);
            $this->assertTrue($contenderResult);

            $contender->recordFailure($contenderBreaker);
            $holderStrategy->recordFailure($holder);
            if ($nestedStrategy instanceof RecoveryStrategyInterface && $nestedBreaker instanceof CircuitBreaker) {
                $nestedStrategy->recordFailure($nestedBreaker);
            }
        } finally {
            ClaimInterleavingCacheEngine::resetHooks();
            Cache::drop('test_breaker_claim');
        }
    }

    /**
     * Owner release-to-transition window: while the owner finishes a
     * failed probe, a contender attempting admission from inside the
     * owner's token clear must not be admitted under the reopening
     * circuit. The state transition lands before the slot is freed.
     *
     * @return void
     */
    public function testOwnerFailureDoesNotAdmitSuccessorDuringFinish(): void
    {
        Cache::setConfig('test_breaker_owner_race', [
            'className' => InterleavingCacheEngine::class,
            'prefix' => 'test_breaker_owner_race_',
        ]);

        try {
            $ownerBreaker = $this->serviceBreaker('owner-race-service', [
                'cache_config' => 'test_breaker_owner_race',
                'counters_cache_config' => 'test_breaker_owner_race',
            ]);
            $this->tripHalfOpen($ownerBreaker);
            $owner = $ownerBreaker->getRecoveryStrategy();
            $this->assertTrue($owner->allowsAttempt($ownerBreaker));

            $successorResult = null;
            InterleavingCacheEngine::$onFirstProbeAcquiredAtDelete = static function () use (&$successorResult): void {
                $successorBreaker = new CircuitBreaker('owner-race-service');
                $successorResult = $successorBreaker->getRecoveryStrategy()->allowsAttempt($successorBreaker);
            };

            $ownerBreaker->recordFailure(new RuntimeException('probe failed'));
            InterleavingCacheEngine::$onFirstProbeAcquiredAtDelete = null;

            $this->assertFalse($successorResult);
            $this->assertTrue($ownerBreaker->isOpen());
        } finally {
            InterleavingCacheEngine::resetHooks();
            Cache::drop('test_breaker_owner_race');
        }
    }

    /**
     * Owner release-to-transition window, success mirror: a contender
     * attempting admission from inside the owner's token clear must
     * not be admitted as a probe under the closing circuit.
     *
     * @return void
     */
    public function testOwnerSuccessDoesNotAdmitSuccessorDuringFinish(): void
    {
        Cache::setConfig('test_breaker_owner_race', [
            'className' => InterleavingCacheEngine::class,
            'prefix' => 'test_breaker_owner_race_',
        ]);

        try {
            $ownerBreaker = $this->serviceBreaker('owner-race-success-service', [
                'cache_config' => 'test_breaker_owner_race',
                'counters_cache_config' => 'test_breaker_owner_race',
            ]);
            $this->tripHalfOpen($ownerBreaker);
            $owner = $ownerBreaker->getRecoveryStrategy();
            $this->assertTrue($owner->allowsAttempt($ownerBreaker));

            $successorResult = null;
            InterleavingCacheEngine::$onFirstProbeAcquiredAtDelete = static function () use (&$successorResult): void {
                $successorBreaker = new CircuitBreaker('owner-race-success-service');
                $successorResult = $successorBreaker->getRecoveryStrategy()->allowsAttempt($successorBreaker);
            };

            $ownerBreaker->recordSuccess();
            InterleavingCacheEngine::$onFirstProbeAcquiredAtDelete = null;

            $this->assertFalse($successorResult);
            $this->assertTrue($ownerBreaker->isClosed());
        } finally {
            InterleavingCacheEngine::resetHooks();
            Cache::drop('test_breaker_owner_race');
        }
    }

    /**
     * @param string $cache Cache config name
     * @return int Number of `:state` reads the interleaving engine has served
     */
    protected function stateGets(string $cache): int
    {
        $pool = Cache::pool($cache);
        $property = new ReflectionProperty($pool, 'stateGets');

        return (int)$property->getValue($pool);
    }

    /**
     * TTL takeover between the ownership peek and the state write of
     * an owner finish: admission is serialized against the finish, so
     * a successor taken over from inside the write's state read is
     * not admitted under the reopening circuit.
     *
     * @return void
     */
    public function testTakeoverDuringProbeFinishWriteIsNotAdmitted(): void
    {
        Cache::setConfig('test_breaker_takeover_race', [
            'className' => InterleavingCacheEngine::class,
            'prefix' => 'test_breaker_takeover_race_',
        ]);

        try {
            $ownerBreaker = $this->serviceBreaker('takeover-during-finish-service', [
                'cache_config' => 'test_breaker_takeover_race',
                'counters_cache_config' => 'test_breaker_takeover_race',
            ]);
            $this->tripHalfOpen($ownerBreaker);
            $this->assertTrue($ownerBreaker->getRecoveryStrategy()->allowsAttempt($ownerBreaker));

            $successorBreaker = new CircuitBreaker('takeover-during-finish-service');
            $successorResult = null;
            InterleavingCacheEngine::resetHooks();
            // recordFailure state read (+1), finish peek (+2), write read (+3)
            InterleavingCacheEngine::$stateGetHookAt = $this->stateGets('test_breaker_takeover_race') + 3;
            InterleavingCacheEngine::$onStateGet = static function () use (&$successorResult, $successorBreaker): void {
                DateTime::setTestNow(new DateTime('2026-01-01 00:02:07'));
                $successorResult = $successorBreaker->getRecoveryStrategy()->allowsAttempt($successorBreaker);
            };

            $ownerBreaker->recordFailure(new RuntimeException('probe failed'));
            InterleavingCacheEngine::resetHooks();

            $this->assertFalse($successorResult, 'successor admitted during owner finish write');
            $this->assertTrue($ownerBreaker->isOpen());
        } finally {
            InterleavingCacheEngine::resetHooks();
            Cache::drop('test_breaker_takeover_race');
        }
    }

    /**
     * Plain-strategy finish window, failure mirror: a non-probe-aware
     * delegating strategy finishes under the transition lock, so a
     * successor attempting admission from inside the owner's token
     * clear is not admitted under the reopening circuit.
     *
     * @return void
     */
    public function testPlainStrategyOwnerFailureDoesNotAdmitSuccessorDuringFinish(): void
    {
        Cache::setConfig('test_breaker_plain_race', [
            'className' => InterleavingCacheEngine::class,
            'prefix' => 'test_breaker_plain_race_',
        ]);

        try {
            $plain = new PlainDelegatingProbeStrategy();
            $ownerBreaker = $this->serviceBreaker('plain-finish-failure-service', [
                'recovery_strategy' => $plain,
                'cache_config' => 'test_breaker_plain_race',
                'counters_cache_config' => 'test_breaker_plain_race',
            ]);
            $this->tripHalfOpen($ownerBreaker);
            $this->assertTrue($ownerBreaker->getRecoveryStrategy()->allowsAttempt($ownerBreaker));

            $successorBreaker = new CircuitBreaker('plain-finish-failure-service');
            $successorResult = null;
            InterleavingCacheEngine::$onFirstProbeAcquiredAtDelete = static function () use (
                &$successorResult,
                $successorBreaker,
            ): void {
                $successorResult = $successorBreaker->getRecoveryStrategy()->allowsAttempt($successorBreaker);
            };

            $ownerBreaker->recordFailure(new RuntimeException('probe failed'));
            InterleavingCacheEngine::$onFirstProbeAcquiredAtDelete = null;

            $this->assertFalse($successorResult, 'successor admitted during plain-strategy owner finish');
            $this->assertTrue($ownerBreaker->isOpen());
        } finally {
            InterleavingCacheEngine::resetHooks();
            Cache::drop('test_breaker_plain_race');
        }
    }

    /**
     * Plain-strategy finish window, success mirror: a successor
     * attempting admission from inside the owner's token clear must
     * not be admitted as a probe under the closing circuit.
     *
     * @return void
     */
    public function testPlainStrategyOwnerSuccessDoesNotAdmitSuccessorDuringFinish(): void
    {
        Cache::setConfig('test_breaker_plain_race', [
            'className' => InterleavingCacheEngine::class,
            'prefix' => 'test_breaker_plain_race_',
        ]);

        try {
            $plain = new PlainDelegatingProbeStrategy();
            $ownerBreaker = $this->serviceBreaker('plain-finish-success-service', [
                'recovery_strategy' => $plain,
                'cache_config' => 'test_breaker_plain_race',
                'counters_cache_config' => 'test_breaker_plain_race',
            ]);
            $this->tripHalfOpen($ownerBreaker);
            $this->assertTrue($ownerBreaker->getRecoveryStrategy()->allowsAttempt($ownerBreaker));

            $successorBreaker = new CircuitBreaker('plain-finish-success-service');
            $successorResult = null;
            InterleavingCacheEngine::$onFirstProbeAcquiredAtDelete = static function () use (
                &$successorResult,
                $successorBreaker,
            ): void {
                $successorResult = $successorBreaker->getRecoveryStrategy()->allowsAttempt($successorBreaker);
            };

            $ownerBreaker->recordSuccess();
            InterleavingCacheEngine::$onFirstProbeAcquiredAtDelete = null;

            $this->assertFalse($successorResult, 'successor admitted during plain-strategy owner finish');
            $this->assertTrue($ownerBreaker->isClosed());
        } finally {
            InterleavingCacheEngine::resetHooks();
            Cache::drop('test_breaker_plain_race');
        }
    }

    /**
     * Plain-custom contract pin (base `RecoveryStrategyInterface`
     * docblock): a compliant plain strategy whose admission takes
     * the transition lock (here by delegating to the single-probe
     * strategy) cannot admit a successor from inside the owner's
     * `recordFailure()` release hook, before the breaker writes the
     * reopening transition.
     *
     * @return void
     */
    public function testPlainCustomSuccessorDeniedFromOwnerReleaseHook(): void
    {
        $plain = new HookedPlainProbeStrategy();
        $ownerBreaker = $this->serviceBreaker('plain-hook-service', [
            'recovery_strategy' => $plain,
        ]);
        $this->tripHalfOpen($ownerBreaker);
        $this->assertTrue($plain->allowsAttempt($ownerBreaker));

        $nestedAdmitted = null;
        HookedPlainProbeStrategy::$afterReleaseHook = static function () use (&$nestedAdmitted): void {
            $contender = new CircuitBreaker('plain-hook-service');
            $nestedAdmitted = $contender->getRecoveryStrategy()->allowsAttempt($contender);
        };

        try {
            $ownerBreaker->recordFailure(new RuntimeException('probe failed'));
        } finally {
            HookedPlainProbeStrategy::$afterReleaseHook = null;
        }

        $this->assertFalse($nestedAdmitted);
        $this->assertTrue($ownerBreaker->isOpen());
    }

    /**
     * Armed-handle destructor: a stale holder finishing after an
     * admin force-close must have its handle neutralized by the
     * breaker finish, so destroying its breaker and strategy cannot
     * free the successor's probe slot.
     *
     * @return void
     */
    public function testStaleHolderFinishAfterForceCloseNeutralizesHandle(): void
    {
        $staleBreaker = $this->serviceBreaker('armed-handle-service');
        $this->tripHalfOpen($staleBreaker);
        $staleStrategy = $staleBreaker->getRecoveryStrategy();
        $this->assertTrue($staleStrategy->allowsAttempt($staleBreaker));

        DateTime::setTestNow(new DateTime('2026-01-01 00:02:07'));
        $successorBreaker = new CircuitBreaker('armed-handle-service');
        $successorStrategy = $successorBreaker->getRecoveryStrategy();
        $this->assertTrue($successorStrategy->allowsAttempt($successorBreaker));

        $probeKey = $successorBreaker->getKey('probe');
        $lockConfig = $successorBreaker->getLockConfig();

        (new CircuitBreaker('armed-handle-service'))->forceClose();

        $staleBreaker->recordSuccess();
        unset($staleBreaker, $staleStrategy);

        $raw = Lock::acquire($probeKey, 65, $lockConfig);
        $this->assertNull($raw, 'Destroying the stale holder freed the successor probe slot.');
        $raw?->release();

        $successorStrategy->recordFailure($successorBreaker);
    }
}

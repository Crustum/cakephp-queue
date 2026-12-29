<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\CircuitBreaker;

use ArrayObject;
use Cake\Cache\Cache;
use Cake\Core\Configure;
use Cake\I18n\DateTime;
use Cake\Lock\AcquiredLock;
use Cake\Lock\Lock;
use Cake\Lock\LockRegistry;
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
use Closure;
use Crustum\Queue\CircuitBreaker\CircuitBreaker;
use Crustum\Queue\CircuitBreaker\HeldJob;
use Crustum\Queue\CircuitBreaker\Middleware\CircuitBreakerMiddleware;
use Crustum\Queue\CircuitBreaker\Strategy\OldestJobProbeStrategy;
use Crustum\Queue\Test\TestCase\Job\ExampleFailingJob;
use Crustum\Queue\Test\TestCase\Middleware\MiddlewareTestTrait;
use Interop\Queue\Processor;
use RuntimeException;

/**
 * Oldest Job Probe Strategy Test Case
 */
class OldestJobProbeStrategyTest extends TestCase
{
    use MiddlewareTestTrait;
    use QueueTrait;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        Cache::setConfig('test_breaker_oldest', CircuitTestEngines::cacheConfig('test_breaker_oldest_'));
        Lock::setConfig('test_breaker_oldest_lock', CircuitTestEngines::lockConfig('breaker_oldest_', TMP . 'locks_breaker_oldest_test' . DS));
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
        Cache::drop('test_breaker_oldest');
        Lock::drop('test_breaker_oldest_lock');
        Lock::setRegistry(new LockRegistry());
        Configure::delete('CrustumQueue.CircuitBreaker');
        parent::tearDown();
    }

    /**
     * @param string $service Service name
     * @return \Crustum\Queue\CircuitBreaker\CircuitBreaker
     */
    protected function breaker(string $service): CircuitBreaker
    {
        Configure::write("CrustumQueue.CircuitBreaker.services.{$service}", [
            'threshold' => 50,
            'timeout' => 60,
            'min_requests' => 2,
            'window' => 60,
            'release' => 10,
            'recovery_strategy' => OldestJobProbeStrategy::class,
            'cache_config' => 'test_breaker_oldest', 'counters_cache_config' => 'test_breaker_oldest',
            'lock_config' => 'test_breaker_oldest_lock',
        ]);

        return new CircuitBreaker($service);
    }

    /**
     * @return void
     */
    public function testOldestHeldJobWinsElection(): void
    {
        $breaker = $this->breaker('oldest');
        for ($i = 0; $i < 2; $i++) {
            $breaker->recordFailure(new RuntimeException('boom'));
        }

        $this->assertTrue($breaker->isOpen());

        $strategy = new OldestJobProbeStrategy();
        $newer = new HeldJob('newer', 200, 'JobA');
        $older = new HeldJob('older', 100, 'JobA');

        $strategy->observeHeldJob($breaker, $newer);
        $strategy->observeHeldJob($breaker, $older);

        $candidate = $strategy->candidate($breaker);
        $this->assertNotNull($candidate);
        $this->assertSame('older', $candidate['uuid']);

        $this->assertFalse($strategy->allowsAttemptFor($breaker, $newer));
    }

    /**
     * @return void
     */
    public function testForgetCandidateReleasesElection(): void
    {
        $breaker = $this->breaker('forget');
        for ($i = 0; $i < 2; $i++) {
            $breaker->recordFailure(new RuntimeException('boom'));
        }

        $strategy = new OldestJobProbeStrategy();
        $job = new HeldJob('job-one', 100, 'JobA');
        $strategy->observeHeldJob($breaker, $job);
        $this->assertNotNull($strategy->candidate($breaker));

        $strategy->forgetCandidate($breaker);
        $this->assertNull($strategy->candidate($breaker));
    }

    /**
     * @return void
     */
    public function testCandidateExpiresAfterTtl(): void
    {
        $breaker = $this->breaker('ttl');
        for ($i = 0; $i < 2; $i++) {
            $breaker->recordFailure(new RuntimeException('boom'));
        }
        $this->assertTrue($breaker->isOpen());

        $strategy = new OldestJobProbeStrategy();
        $strategy->observeHeldJob($breaker, new HeldJob('job-ttl', 100, 'JobA'));
        $this->assertNotNull($strategy->candidate($breaker));

        DateTime::setTestNow(new DateTime('2026-01-01 00:01:31'));

        $this->assertNull($strategy->candidate($breaker));
    }

    /**
     * @return void
     */
    public function testCandidateTtlUsesReleaseDelay(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker.services.ttl-release', [
            'threshold' => 50,
            'timeout' => 60,
            'min_requests' => 2,
            'window' => 60,
            'release' => 20,
            'recovery_strategy' => OldestJobProbeStrategy::class,
            'cache_config' => 'test_breaker_oldest', 'counters_cache_config' => 'test_breaker_oldest',
            'lock_config' => 'test_breaker_oldest_lock',
        ]);

        $breaker = new CircuitBreaker('ttl-release');
        for ($i = 0; $i < 2; $i++) {
            $breaker->recordFailure(new RuntimeException('boom'));
        }
        $this->assertTrue($breaker->isOpen());

        $strategy = new OldestJobProbeStrategy();
        $strategy->observeHeldJob($breaker, new HeldJob('job-ttl-release', 100, 'JobA'));
        $this->assertNotNull($strategy->candidate($breaker));

        DateTime::setTestNow(new DateTime('2026-01-01 00:01:40'));
        $this->assertNotNull($strategy->candidate($breaker));

        DateTime::setTestNow(new DateTime('2026-01-01 00:02:01'));
        $this->assertNull($strategy->candidate($breaker));
    }

    /**
     * @return void
     */
    public function testClosedCircuitDoesNotElect(): void
    {
        $breaker = $this->breaker('closed-no-elect');
        $this->assertTrue($breaker->isClosed());

        $strategy = new OldestJobProbeStrategy();
        $strategy->observeHeldJob($breaker, new HeldJob('late', 1000, 'JobA'));

        $this->assertNull($strategy->candidate($breaker));
        $this->assertNull(OldestJobProbeStrategy::serviceForJob('circuit-breaker', 'late', 'test_breaker_oldest'));
    }

    /**
     * @return void
     */
    public function testForgetLeavesKeysWhenElectionLockHeld(): void
    {
        $breaker = $this->breaker('forget-lock');
        for ($i = 0; $i < 2; $i++) {
            $breaker->recordFailure(new RuntimeException('boom'));
        }
        $this->assertTrue($breaker->isOpen());

        $strategy = new OldestJobProbeStrategy();
        $strategy->observeHeldJob($breaker, new HeldJob('job-lock', 100, 'JobA'));
        $this->assertNotNull($strategy->candidate($breaker));

        $lock = Lock::acquire($breaker->getKey('probe-candidate-lock'), 2, 'test_breaker_oldest_lock');
        $this->assertInstanceOf(AcquiredLock::class, $lock);

        try {
            OldestJobProbeStrategy::forget('circuit-breaker', 'forget-lock', 'job-lock', 'test_breaker_oldest', 'test_breaker_oldest_lock');
            $this->assertNotNull($strategy->candidate($breaker));
        } finally {
            $lock->release();
        }

        OldestJobProbeStrategy::forget('circuit-breaker', 'forget-lock', 'job-lock', 'test_breaker_oldest', 'test_breaker_oldest_lock');
        $this->assertNull($strategy->candidate($breaker));
    }

    /**
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
     * @return void
     */
    protected function tripHalfOpen(CircuitBreaker $breaker): void
    {
        for ($i = 0; $i < 2; $i++) {
            $breaker->recordFailure(new RuntimeException('boom'));
        }
        $this->assertTrue($breaker->isOpen());

        DateTime::setTestNow(new DateTime('2026-01-01 00:01:01'));
        $this->assertFalse($breaker->isOpen());
        $this->assertTrue($breaker->isHalfOpen());
    }

    /**
     * @param string $service Service name
     * @param string $uuid Job uuid
     * @return void
     */
    protected function seedCandidate(string $service, string $uuid): void
    {
        $breaker = new CircuitBreaker($service);
        $expiresAt = DateTime::now()->getTimestamp() + 3600;
        Cache::write(
            $breaker->getKey('probe-candidate'),
            ['uuid' => $uuid, 'created_at' => 1000, 'name' => 'JobA', 'expires_at' => $expiresAt],
            'test_breaker_oldest',
        );
        Cache::write(
            "circuit-breaker:probe-candidate:{$uuid}",
            ['service' => $service, 'expires_at' => $expiresAt],
            'test_breaker_oldest',
        );
    }

    /**
     * @param \Crustum\Queue\CircuitBreaker\Middleware\CircuitBreakerMiddleware $middleware Middleware
     * @param \Cake\Queue\Job\Message $message Job message
     * @return \Cake\Queue\Bus\Envelope
     */
    protected function handleBus(
        CircuitBreakerMiddleware $middleware,
        Message $message,
        ?BusMiddlewareInterface $terminal = null,
    ): Envelope {
        $envelope = new Envelope(new ArrayObject((array)$message->getArgument()), [
            new JobMessageStamp($message),
            new ReceivedStamp('test'),
        ]);
        $bus = new MessageBus([$middleware, $terminal ?? new HandlerMiddleware()]);

        return $bus->handle($envelope);
    }

    /**
     * @return void
     */
    public function testTieKeepsFirstSeen(): void
    {
        $breaker = $this->breaker('tie');
        for ($i = 0; $i < 2; $i++) {
            $breaker->recordFailure(new RuntimeException('boom'));
        }
        $this->assertTrue($breaker->isOpen());

        $strategy = new OldestJobProbeStrategy();
        $strategy->observeHeldJob($breaker, new HeldJob('first', 1000, 'JobA'));
        $strategy->observeHeldJob($breaker, new HeldJob('second', 1000, 'JobA'));

        $candidate = $strategy->candidate($breaker);
        $this->assertNotNull($candidate);
        $this->assertSame('first', $candidate['uuid']);
    }

    /**
     * @return void
     */
    public function testDuplicateDeliveryWhileProbingDenied(): void
    {
        $breaker = $this->breaker('duplicate');
        $this->tripHalfOpen($breaker);

        $strategy = new OldestJobProbeStrategy();
        $job = new HeldJob('older', 1000, 'JobA');

        $this->assertTrue($strategy->allowsAttemptFor($breaker, $job));
        $this->assertFalse($strategy->allowsAttemptFor($breaker, $job));

        $strategy->recordFailure($breaker);
    }

    /**
     * @return void
     */
    public function testStickinessAfterFailedProbe(): void
    {
        $breaker = $this->breaker('sticky');
        for ($i = 0; $i < 2; $i++) {
            $breaker->recordFailure(new RuntimeException('boom'));
        }
        $this->assertTrue($breaker->isOpen());

        $strategy = new OldestJobProbeStrategy();
        $strategy->observeHeldJob($breaker, new HeldJob('older', 1000, 'JobA'));

        DateTime::setTestNow(new DateTime('2026-01-01 00:01:01'));
        $this->assertFalse($breaker->isOpen());
        $this->assertTrue($breaker->isHalfOpen());

        $breaker->recordFailure(new RuntimeException('still down'));

        $this->assertTrue($breaker->isOpen());
        $candidate = $strategy->candidate($breaker);
        $this->assertNotNull($candidate);
        $this->assertSame('older', $candidate['uuid']);
    }

    /**
     * @return void
     */
    public function testForceCloseClearsCandidate(): void
    {
        $breaker = $this->breaker('force-close');
        for ($i = 0; $i < 2; $i++) {
            $breaker->recordFailure(new RuntimeException('boom'));
        }
        $this->assertTrue($breaker->isOpen());

        $strategy = new OldestJobProbeStrategy();
        $strategy->observeHeldJob($breaker, new HeldJob('older', 1000, 'JobA'));
        $this->assertNotNull($strategy->candidate($breaker));

        $this->assertTrue($breaker->forceClose());

        $this->assertNull($strategy->candidate($breaker));
        $this->assertNull(
            OldestJobProbeStrategy::serviceForJob('circuit-breaker', 'older', 'test_breaker_oldest'),
        );
    }

    /**
     * @return void
     */
    public function testForceCloseOnClosedRepairsStaleCandidate(): void
    {
        $breaker = $this->breaker('stale-repair');
        $this->seedCandidate('stale-repair', 'stale');

        $strategy = new OldestJobProbeStrategy();
        $this->assertNotNull($strategy->candidate($breaker));

        $this->assertFalse($breaker->forceClose());

        $this->assertNull($strategy->candidate($breaker));
        $this->assertNull(
            Cache::read('circuit-breaker:probe-candidate:stale', 'test_breaker_oldest'),
        );
    }

    /**
     * @return void
     */
    public function testFreshElectionOnReopen(): void
    {
        $breaker = $this->breaker('reopen');
        $this->seedCandidate('reopen', 'stale');

        $this->assertTrue($breaker->forceOpen());

        $strategy = new OldestJobProbeStrategy();
        $this->assertNull($strategy->candidate($breaker));
        $this->assertNull(
            Cache::read('circuit-breaker:probe-candidate:stale', 'test_breaker_oldest'),
        );
    }

    /**
     * @return void
     */
    public function testFirstJobInHalfOpenElectedAndAdmitted(): void
    {
        $breaker = $this->breaker('first-half-open');
        $this->tripHalfOpen($breaker);

        $strategy = new OldestJobProbeStrategy();
        $this->assertTrue($strategy->allowsAttemptFor($breaker, new HeldJob('first', 1000, 'JobA')));

        $strategy->recordFailure($breaker);
    }

    /**
     * @return void
     */
    public function testCandidateInStatsShape(): void
    {
        $breaker = $this->breaker('stats-shape');
        for ($i = 0; $i < 2; $i++) {
            $breaker->recordFailure(new RuntimeException('boom'));
        }
        $this->assertTrue($breaker->isOpen());

        $strategy = new OldestJobProbeStrategy();
        $strategy->observeHeldJob($breaker, new HeldJob('older', 1000, 'App\\Jobs\\ChargeCustomer'));

        $this->assertSame(
            ['uuid' => 'older', 'created_at' => 1000, 'name' => 'App\\Jobs\\ChargeCustomer'],
            $breaker->getStats()['probe_candidate'],
        );
    }

    /**
     * @return void
     */
    public function testNoCandidateInStatsWhileClosed(): void
    {
        $breaker = $this->breaker('stats-closed');
        $this->seedCandidate('stats-closed', 'stale');

        $this->assertNull($breaker->getStats()['probe_candidate']);
    }

    /**
     * @return void
     */
    public function testNoCandidateUnderDefaultStrategy(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker.services.plain-stats-service', [
            'threshold' => 50,
            'timeout' => 60,
            'min_requests' => 2,
            'window' => 60,
            'release' => 10,
            'cache_config' => 'test_breaker_oldest', 'counters_cache_config' => 'test_breaker_oldest',
            'lock_config' => 'test_breaker_oldest_lock',
        ]);

        $breaker = new CircuitBreaker('plain-stats-service');
        for ($i = 0; $i < 2; $i++) {
            $breaker->recordFailure(new RuntimeException('boom'));
        }
        $this->assertTrue($breaker->isOpen());

        $this->assertNull($breaker->getStats()['probe_candidate']);
    }

    /**
     * @return void
     */
    public function testObserveThrowingStrategyParksJob(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker.services.throwing-observe-service', [
            'threshold' => 50,
            'timeout' => 60,
            'min_requests' => 2,
            'window' => 60,
            'release' => 10,
            'recovery_strategy' => ThrowingObserveStrategy::class,
            'cache_config' => 'test_breaker_oldest', 'counters_cache_config' => 'test_breaker_oldest',
            'lock_config' => 'test_breaker_oldest_lock',
        ]);

        $breaker = new CircuitBreaker('throwing-observe-service');
        for ($i = 0; $i < 2; $i++) {
            $breaker->recordFailure(new RuntimeException('boom'));
        }
        $this->assertTrue($breaker->isOpen());

        $middleware = new CircuitBreakerMiddleware(
            'throwing-observe-service',
            null,
            null,
            'test_breaker_oldest',
            'test_breaker_oldest_lock',
        );
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 51]);
        $this->handleBus($middleware, $message);

        $this->assertSame([], ExampleFailingJob::$executed);
        $this->assertJobQueuedWithDelay(ExampleFailingJob::class, 10);
    }

    /**
     * @return void
     */
    public function testCandidateWithoutExpiryIsHonoured(): void
    {
        $breaker = $this->breaker('legacy-candidate');
        for ($i = 0; $i < 2; $i++) {
            $breaker->recordFailure(new RuntimeException('boom'));
        }
        $this->assertTrue($breaker->isOpen());

        Cache::write(
            $breaker->getKey('probe-candidate'),
            ['uuid' => 'legacy-job', 'created_at' => 1000, 'name' => 'JobA'],
            'test_breaker_oldest',
        );
        Cache::write('circuit-breaker:probe-candidate:legacy-job', 'legacy-candidate', 'test_breaker_oldest');

        $strategy = new OldestJobProbeStrategy();
        $candidate = $strategy->candidate($breaker);
        $this->assertNotNull($candidate);
        $this->assertSame('legacy-job', $candidate['uuid']);
        $this->assertSame(
            'legacy-candidate',
            OldestJobProbeStrategy::serviceForJob('circuit-breaker', 'legacy-job', 'test_breaker_oldest'),
        );
    }

    /**
     * @return void
     */
    public function testStaleCleanupDoesNotDeleteReplacement(): void
    {
        $breaker = $this->breaker('stale-cleanup');
        for ($i = 0; $i < 2; $i++) {
            $breaker->recordFailure(new RuntimeException('boom'));
        }
        $this->assertTrue($breaker->isOpen());

        $strategy = new OldestJobProbeStrategy();
        $strategy->observeHeldJob($breaker, new HeldJob('replaced-job', 200, 'JobA'));
        $strategy->observeHeldJob($breaker, new HeldJob('older-job', 100, 'JobA'));

        $candidate = $strategy->candidate($breaker);
        $this->assertNotNull($candidate);
        $this->assertSame('older-job', $candidate['uuid']);

        OldestJobProbeStrategy::forget(
            'circuit-breaker',
            'stale-cleanup',
            'replaced-job',
            'test_breaker_oldest',
            'test_breaker_oldest_lock',
        );

        $candidate = $strategy->candidate($breaker);
        $this->assertNotNull($candidate);
        $this->assertSame('older-job', $candidate['uuid']);
        $this->assertSame(
            'stale-cleanup',
            OldestJobProbeStrategy::serviceForJob('circuit-breaker', 'older-job', 'test_breaker_oldest'),
        );
    }

    /**
     * @return void
     */
    public function testOldestSuccessClearsCandidateAndCloses(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker.services.oldest-success', [
            'threshold' => 50,
            'timeout' => 60,
            'min_requests' => 2,
            'window' => 60,
            'release' => 10,
            'recovery_strategy' => OldestJobProbeStrategy::class,
            'cache_config' => 'test_breaker_oldest', 'counters_cache_config' => 'test_breaker_oldest',
            'lock_config' => 'test_breaker_oldest_lock',
        ]);

        $breaker = new CircuitBreaker('oldest-success');
        for ($i = 0; $i < 2; $i++) {
            $breaker->recordFailure(new RuntimeException('boom'));
        }
        $this->assertTrue($breaker->isOpen());

        $strategy = $breaker->getRecoveryStrategy();
        $this->assertInstanceOf(OldestJobProbeStrategy::class, $strategy);
        $strategy->observeHeldJob($breaker, new HeldJob('probe-job', 100, 'JobA'));
        $this->assertNotNull($strategy->candidate($breaker));

        DateTime::setTestNow(new DateTime('2026-01-01 00:01:01'));
        $this->assertFalse($breaker->isOpen());
        $this->assertTrue($breaker->isHalfOpen());

        $breaker->recordSuccess();

        $this->assertTrue($breaker->isClosed());
        $this->assertNull($strategy->candidate($breaker));
    }

    /**
     * The probe succeeds but counting the attempt fails: the circuit
     * still closes, the candidate is still cleared, and the counting
     * error is rethrown afterwards.
     *
     * @return void
     */
    public function testOldestSuccessClearsCandidateWhenCountingFails(): void
    {
        Cache::setConfig('test_breaker_oldest_throwing', [
            'className' => ThrowingIncrementCacheEngine::class,
            'prefix' => 'test_breaker_oldest_throwing_',
        ]);

        try {
            Configure::write('CrustumQueue.CircuitBreaker.services.oldest-counting-fail', [
                'threshold' => 50,
                'timeout' => 60,
                'min_requests' => 2,
                'window' => 60,
                'release' => 10,
                'recovery_strategy' => OldestJobProbeStrategy::class,
                'cache_config' => 'test_breaker_oldest_throwing', 'counters_cache_config' => 'test_breaker_oldest_throwing',
                'lock_config' => 'test_breaker_oldest_lock',
            ]);

            $breaker = new CircuitBreaker('oldest-counting-fail');
            for ($i = 0; $i < 2; $i++) {
                $breaker->recordFailure(new RuntimeException('boom'));
            }
            $this->assertTrue($breaker->isOpen());

            $strategy = $breaker->getRecoveryStrategy();
            $this->assertInstanceOf(OldestJobProbeStrategy::class, $strategy);
            $strategy->observeHeldJob($breaker, new HeldJob('probe-job', 100, 'JobA'));
            $this->assertNotNull($strategy->candidate($breaker));

            DateTime::setTestNow(new DateTime('2026-01-01 00:01:01'));
            $this->assertFalse($breaker->isOpen());
            $this->assertTrue($breaker->isHalfOpen());

            ThrowingIncrementCacheEngine::$failIncrement = true;
            try {
                $breaker->recordSuccess();
                $this->fail('Expected RuntimeException.');
            } catch (RuntimeException $runtimeException) {
                $this->assertSame('cache increment failed', $runtimeException->getMessage());
            } finally {
                ThrowingIncrementCacheEngine::$failIncrement = false;
            }

            $this->assertTrue($breaker->isClosed());
            $this->assertNull($strategy->candidate($breaker));
            $this->assertNull(
                OldestJobProbeStrategy::serviceForJob('circuit-breaker', 'probe-job', 'test_breaker_oldest_throwing'),
            );
        } finally {
            ThrowingIncrementCacheEngine::$failIncrement = false;
            Cache::drop('test_breaker_oldest_throwing');
        }
    }

    /**
     * @return void
     */
    public function testElectedOnlyJobRunsInHalfOpenThroughMiddleware(): void
    {
        $breaker = $this->breaker('elected-half-open');
        for ($i = 0; $i < 2; $i++) {
            $breaker->recordFailure(new RuntimeException('boom'));
        }
        $this->assertTrue($breaker->isOpen());

        $strategy = new OldestJobProbeStrategy();
        $strategy->observeHeldJob($breaker, new HeldJob('mw-newer', 200, 'JobA'));
        $strategy->observeHeldJob($breaker, new HeldJob('mw-older', 100, 'JobA'));

        DateTime::setTestNow(new DateTime('2026-01-01 00:01:01'));
        $this->assertFalse($breaker->isOpen());
        $this->assertTrue($breaker->isHalfOpen());

        $middleware = new CircuitBreakerMiddleware(
            'elected-half-open',
            null,
            null,
            'test_breaker_oldest',
            'test_breaker_oldest_lock',
        );

        $newer = $this->buildMiddlewareMessage(
            ExampleFailingJob::class,
            ['id' => 1],
            false,
            ['_uniqueId' => 'mw-newer', '_dispatchedAt' => 200],
        );
        $this->handleBus($middleware, $newer);
        $this->assertSame([], ExampleFailingJob::$executed);

        $older = $this->buildMiddlewareMessage(
            ExampleFailingJob::class,
            ['id' => 2],
            false,
            ['_uniqueId' => 'mw-older', '_dispatchedAt' => 100],
        );
        $this->handleBus($middleware, $older);

        $this->assertCount(1, ExampleFailingJob::$executed);
        $this->assertTrue((new CircuitBreaker('elected-half-open'))->isClosed());
    }

    /**
     * @return void
     */
    public function testJobWithoutUniqueIdFallsBackToSingleProbeInHalfOpen(): void
    {
        $breaker = $this->breaker('no-identity-half-open');
        $breaker->forceOpen();

        DateTime::setTestNow(new DateTime('2026-01-01 00:01:01'));
        $this->assertFalse($breaker->isOpen());
        $this->assertTrue($breaker->isHalfOpen());

        $middleware = new CircuitBreakerMiddleware(
            'no-identity-half-open',
            null,
            null,
            'test_breaker_oldest',
            'test_breaker_oldest_lock',
        );
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 3]);
        $this->handleBus($middleware, $message);

        $this->assertCount(1, ExampleFailingJob::$executed);
        $this->assertTrue((new CircuitBreaker('no-identity-half-open'))->isClosed());
    }

    /**
     * @return void
     */
    public function testMiddlewareReleaseOverrideDrivesCandidateTtl(): void
    {
        $breaker = $this->breaker('mw-release-ttl');
        for ($i = 0; $i < 2; $i++) {
            $breaker->recordFailure(new RuntimeException('boom'));
        }
        $this->assertTrue($breaker->isOpen());

        $middleware = new CircuitBreakerMiddleware(
            'mw-release-ttl',
            20,
            null,
            'test_breaker_oldest',
            'test_breaker_oldest_lock',
        );
        $message = $this->buildMiddlewareMessage(
            ExampleFailingJob::class,
            ['id' => 4],
            false,
            ['_uniqueId' => 'ttl-job', '_dispatchedAt' => 1000],
        );
        $this->handleBus($middleware, $message);
        $this->assertSame([], ExampleFailingJob::$executed);

        $strategy = new OldestJobProbeStrategy();
        $this->assertNotNull($strategy->candidate($breaker));

        DateTime::setTestNow(new DateTime('2026-01-01 00:01:40'));
        $this->assertNotNull($strategy->candidate($breaker));

        DateTime::setTestNow(new DateTime('2026-01-01 00:02:01'));
        $this->assertNull($strategy->candidate($breaker));
    }

    /**
     * The reverse lookup is single-valued per uuid: clearing one
     * service's candidate must not delete the reverse entry when it
     * currently points at a sibling service whose candidate is live.
     *
     * @return void
     */
    public function testForgetKeepsReverseLookupPointingAtSiblingService(): void
    {
        $first = $this->breaker('rev-a');
        $second = $this->breaker('rev-b');
        $first->forceOpen();
        $second->forceOpen();

        $job = new HeldJob('uuid-rev', DateTime::now()->getTimestamp() - 100, 'SomeJob');
        $strategy = new OldestJobProbeStrategy();
        $strategy->observeHeldJob($first, $job);
        $strategy->observeHeldJob($second, $job);

        $prefix = 'circuit-breaker';
        $this->assertSame('rev-b', OldestJobProbeStrategy::serviceForJob($prefix, 'uuid-rev', 'test_breaker_oldest'));

        OldestJobProbeStrategy::forget($prefix, 'rev-a', 'uuid-rev', 'test_breaker_oldest', 'test_breaker_oldest_lock');

        $this->assertSame('rev-b', OldestJobProbeStrategy::serviceForJob($prefix, 'uuid-rev', 'test_breaker_oldest'));
    }

    /**
     * Interleaving: while `forget(A)` reads the reverse lookup, the
     * same uuid is elected under sibling B. A's stale guard must not
     * delete B's live reverse entry.
     *
     * @return void
     */
    public function testForgetDoesNotDeleteReverseElectedDuringForget(): void
    {
        Cache::setConfig('test_breaker_oldest_race', [
            'className' => InterleavingCacheEngine::class,
            'prefix' => 'test_breaker_oldest_race_',
        ]);

        try {
            foreach (['rev-race-a', 'rev-race-b'] as $name) {
                Configure::write("CrustumQueue.CircuitBreaker.services.{$name}", [
                    'threshold' => 50,
                    'timeout' => 60,
                    'min_requests' => 2,
                    'window' => 60,
                    'release' => 10,
                    'recovery_strategy' => OldestJobProbeStrategy::class,
                    'cache_config' => 'test_breaker_oldest_race', 'counters_cache_config' => 'test_breaker_oldest_race',
                    'lock_config' => 'test_breaker_oldest_lock',
                ]);
            }

            $first = new CircuitBreaker('rev-race-a');
            $second = new CircuitBreaker('rev-race-b');
            $first->forceOpen();
            $second->forceOpen();

            $job = new HeldJob('uuid-race', DateTime::now()->getTimestamp() - 100, 'SomeJob');
            $strategy = new OldestJobProbeStrategy();
            $strategy->observeHeldJob($first, $job);
            $this->assertSame(
                'rev-race-a',
                OldestJobProbeStrategy::serviceForJob('circuit-breaker', 'uuid-race', 'test_breaker_oldest_race'),
            );

            InterleavingCacheEngine::$onFirstReverseGet = static function () use ($second, $job, $strategy): void {
                $strategy->observeHeldJob($second, $job);
            };

            OldestJobProbeStrategy::forget(
                'circuit-breaker',
                'rev-race-a',
                'uuid-race',
                'test_breaker_oldest_race',
                'test_breaker_oldest_lock',
            );
            InterleavingCacheEngine::$onFirstReverseGet = null;

            $this->assertSame(
                'rev-race-b',
                OldestJobProbeStrategy::serviceForJob('circuit-breaker', 'uuid-race', 'test_breaker_oldest_race'),
            );
        } finally {
            InterleavingCacheEngine::resetHooks();
            Cache::drop('test_breaker_oldest_race');
        }
    }

    /**
     * Interleaving: `serviceForJob()` reads an expired reverse
     * entry, and the same uuid is freshly elected under a sibling
     * before the expired cleanup runs. The stale snapshot must not
     * delete the fresh reverse entry.
     *
     * @return void
     */
    public function testServiceForJobDoesNotDeleteFreshReverseElectedDuringExpiredRead(): void
    {
        Cache::setConfig('test_breaker_oldest_expiry_race', [
            'className' => InterleavingCacheEngine::class,
            'prefix' => 'test_breaker_oldest_expiry_race_',
        ]);

        try {
            Configure::write('CrustumQueue.CircuitBreaker.services.expiry-race-b', [
                'threshold' => 50,
                'timeout' => 60,
                'min_requests' => 2,
                'window' => 60,
                'release' => 10,
                'recovery_strategy' => OldestJobProbeStrategy::class,
                'cache_config' => 'test_breaker_oldest_expiry_race',
                'counters_cache_config' => 'test_breaker_oldest_expiry_race',
                'lock_config' => 'test_breaker_oldest_lock',
            ]);

            $breakerB = new CircuitBreaker('expiry-race-b');
            $breakerB->forceOpen();

            $uuid = 'uuid-expiry-race';
            $prefix = 'circuit-breaker';
            $reverseKey = "{$prefix}:probe-candidate:{$uuid}";
            Cache::write(
                $reverseKey,
                ['service' => 'expiry-race-a', 'expires_at' => DateTime::now()->getTimestamp() - 10],
                'test_breaker_oldest_expiry_race',
            );

            $job = new HeldJob($uuid, DateTime::now()->getTimestamp() - 100, 'SomeJob');
            $strategy = new OldestJobProbeStrategy();
            InterleavingCacheEngine::$onFirstReverseGet = static function () use ($breakerB, $job, $strategy): void {
                $strategy->observeHeldJob($breakerB, $job);
            };

            $first = OldestJobProbeStrategy::serviceForJob(
                $prefix,
                $uuid,
                'test_breaker_oldest_expiry_race',
                'test_breaker_oldest_lock',
            );
            InterleavingCacheEngine::$onFirstReverseGet = null;

            $this->assertSame('expiry-race-b', $first);
            $this->assertSame(
                'expiry-race-b',
                OldestJobProbeStrategy::serviceForJob(
                    $prefix,
                    $uuid,
                    'test_breaker_oldest_expiry_race',
                    'test_breaker_oldest_lock',
                ),
            );
        } finally {
            InterleavingCacheEngine::resetHooks();
            Cache::drop('test_breaker_oldest_expiry_race');
        }
    }

    /**
     * Interleaving: an unlocked candidate read sees an expired row,
     * and a fresh election lands before the read returns. The
     * expired read is pure and must not delete the fresh election.
     *
     * @return void
     */
    public function testExpiredCandidateReadDoesNotDeleteFreshElection(): void
    {
        Cache::setConfig('test_breaker_oldest_cand_race', [
            'className' => InterleavingCacheEngine::class,
            'prefix' => 'test_breaker_oldest_cand_race_',
        ]);

        try {
            Configure::write('CrustumQueue.CircuitBreaker.services.cand-race-service', [
                'threshold' => 50,
                'timeout' => 60,
                'min_requests' => 2,
                'window' => 60,
                'release' => 10,
                'recovery_strategy' => OldestJobProbeStrategy::class,
                'cache_config' => 'test_breaker_oldest_cand_race',
                'counters_cache_config' => 'test_breaker_oldest_cand_race',
                'lock_config' => 'test_breaker_oldest_lock',
            ]);

            $breaker = new CircuitBreaker('cand-race-service');
            $key = $breaker->getKey('probe-candidate');
            $now = DateTime::now()->getTimestamp();
            Cache::write(
                $key,
                ['uuid' => 'old-job', 'created_at' => 100, 'name' => 'JobA', 'expires_at' => $now - 10],
                'test_breaker_oldest_cand_race',
            );

            InterleavingCacheEngine::$onFirstCandidateGet = static function () use ($key, $now): void {
                Cache::write(
                    $key,
                    ['uuid' => 'fresh-job', 'created_at' => 200, 'name' => 'JobB', 'expires_at' => $now + 3600],
                    'test_breaker_oldest_cand_race',
                );
            };

            $strategy = new OldestJobProbeStrategy();
            $result = $strategy->candidate($breaker);
            InterleavingCacheEngine::$onFirstCandidateGet = null;

            $this->assertNull($result);
            $candidate = $strategy->candidate($breaker);
            $this->assertNotNull($candidate);
            $this->assertSame('fresh-job', $candidate['uuid']);
        } finally {
            InterleavingCacheEngine::resetHooks();
            Cache::drop('test_breaker_oldest_cand_race');
        }
    }

    /**
     * A probe ending in REJECT frees the slot and drops its
     * candidate, so the next job can probe immediately instead of
     * waiting for the candidate TTL.
     *
     * @return void
     */
    public function testProbeRejectClearsCandidateThroughMiddleware(): void
    {
        $breaker = $this->breaker('oldest-reject');
        $breaker->forceOpen();

        DateTime::setTestNow(new DateTime('2026-01-01 00:01:01'));
        $this->assertFalse($breaker->isOpen());
        $this->assertTrue($breaker->isHalfOpen());

        $rejectTerminal = new readonly class implements BusMiddlewareInterface {
            /**
             * @param \Cake\Queue\Bus\Envelope $envelope Envelope
             * @param \Cake\Queue\Bus\BusStackInterface $stack Stack
             * @return \Cake\Queue\Bus\Envelope
             */
            public function handle(Envelope $envelope, BusStackInterface $stack): Envelope
            {
                return $envelope->withStamp(new HandledStamp(Processor::REJECT));
            }
        };

        $middleware = new CircuitBreakerMiddleware(
            'oldest-reject',
            null,
            null,
            'test_breaker_oldest',
            'test_breaker_oldest_lock',
        );

        $rejected = $this->buildMiddlewareMessage(
            ExampleFailingJob::class,
            ['id' => 77],
            false,
            ['_uniqueId' => 'reject-job-1', '_dispatchedAt' => 100],
        );
        $this->handleBus($middleware, $rejected, $rejectTerminal);

        $this->assertTrue($breaker->isHalfOpen());
        $this->assertNull((new OldestJobProbeStrategy())->candidate($breaker));

        $probe = $this->buildMiddlewareMessage(
            ExampleFailingJob::class,
            ['id' => 78],
            false,
            ['_uniqueId' => 'probe-next', '_dispatchedAt' => 200],
        );
        $this->handleBus($middleware, $probe);

        $this->assertCount(1, ExampleFailingJob::$executed);
        $this->assertTrue($breaker->isClosed());
    }

    /**
     * A stale probe ending in REJECT frees only its own handle: the
     * successor candidate elected during the stale probe flight
     * remains the candidate.
     *
     * @return void
     */
    public function testStaleProbeRejectKeepsSuccessorCandidateThroughMiddleware(): void
    {
        $breaker = $this->breaker('oldest-reject-stale');
        $breaker->forceOpen();

        DateTime::setTestNow(new DateTime('2026-01-01 00:01:01'));
        $this->assertFalse($breaker->isOpen());
        $this->assertTrue($breaker->isHalfOpen());

        $successorAdmitted = false;
        $candidateDuring = null;
        $rejectTerminal = new readonly class (
            function () use (&$successorAdmitted, &$candidateDuring): void {
            DateTime::setTestNow(new DateTime('2026-01-01 00:02:07'));
            $successorBreaker = new CircuitBreaker('oldest-reject-stale');
            $strategyB = $successorBreaker->getRecoveryStrategy();
            if ($strategyB instanceof OldestJobProbeStrategy) {
            $successorAdmitted = $strategyB->allowsAttemptFor(
                $successorBreaker,
                new HeldJob('reject-stale-b', 500, 'JobB'),
            );
            $candidateDuring = $strategyB->candidate($successorBreaker);
            }
            },
        ) implements BusMiddlewareInterface {
            /**
             * @param \Closure $sideEffect Side effect run inside the probe job
             */
            public function __construct(
                private Closure $sideEffect,
            ) {
            }

            /**
             * @param \Cake\Queue\Bus\Envelope $envelope Envelope
             * @param \Cake\Queue\Bus\BusStackInterface $stack Stack
             * @return \Cake\Queue\Bus\Envelope
             */
            public function handle(Envelope $envelope, BusStackInterface $stack): Envelope
            {
                ($this->sideEffect)();

                return $envelope->withStamp(new HandledStamp(Processor::REJECT));
            }
        };

        $middleware = new CircuitBreakerMiddleware(
            'oldest-reject-stale',
            null,
            null,
            'test_breaker_oldest',
            'test_breaker_oldest_lock',
        );

        $rejected = $this->buildMiddlewareMessage(
            ExampleFailingJob::class,
            ['id' => 79],
            false,
            ['_uniqueId' => 'reject-stale-a', '_dispatchedAt' => 1000],
        );
        $this->handleBus($middleware, $rejected, $rejectTerminal);

        $this->assertTrue($successorAdmitted);
        $this->assertSame('reject-stale-b', $candidateDuring['uuid'] ?? null);
        $this->assertTrue($breaker->isHalfOpen());
        $candidate = (new OldestJobProbeStrategy())->candidate($breaker);
        $this->assertNotNull($candidate);
        $this->assertSame('reject-stale-b', $candidate['uuid']);
    }
}

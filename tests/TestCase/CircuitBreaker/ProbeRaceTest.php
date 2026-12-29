<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\CircuitBreaker;

use Cake\Cache\Cache;
use Cake\Core\Configure;
use Cake\I18n\DateTime;
use Cake\Lock\AcquiredLock;
use Cake\Lock\Lock;
use Cake\Lock\LockRegistry;
use Cake\TestSuite\TestCase;
use Crustum\Queue\CircuitBreaker\CircuitBreaker;
use Crustum\Queue\CircuitBreaker\CircuitStateEnum;
use Crustum\Queue\CircuitBreaker\HeldJob;
use Crustum\Queue\CircuitBreaker\Strategy\OldestJobProbeStrategy;
use Crustum\Queue\CircuitBreaker\Strategy\SingleProbeStrategy;
use Crustum\Queue\Limiter\Time;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Probe Race Test Case
 *
 * A job that saw half-open must not probe
 * a circuit that reopened in the meantime, and a circuit whose timeout was
 * read before a failed probe reopened it must stay open. The mid-read
 * rewrite is staged with a `timedOut()` double instead of a cache-hit
 * listener (Cake Cache has no equivalent event).
 */
class ProbeRaceTest extends TestCase
{
    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        Cache::setConfig('test_breaker_race', CircuitTestEngines::cacheConfig('test_breaker_race_'));
        Lock::setConfig('test_breaker_race_lock', CircuitTestEngines::lockConfig('breaker_race_', TMP . 'locks_breaker_race_test' . DS));
        Configure::write('CrustumQueue.CircuitBreaker.services', [
            'race-service' => [
                'threshold' => 50,
                'timeout' => 60,
                'min_requests' => 2,
                'window' => 60,
                'release' => 10,
                'cache_config' => 'test_breaker_race', 'counters_cache_config' => 'test_breaker_race',
                'lock_config' => 'test_breaker_race_lock',
            ],
        ]);
        DateTime::setTestNow(new DateTime('2026-01-01 12:00:00'));
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        DateTime::setTestNow();
        Cache::drop('test_breaker_race');
        Lock::drop('test_breaker_race_lock');
        Lock::setRegistry(new LockRegistry());
        Configure::delete('CrustumQueue.CircuitBreaker');
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function strategyProvider(): iterable
    {
        return [
            'single' => ['single'],
            'oldest' => ['oldest'],
        ];
    }

    /**
     * @param string $strategy Strategy kind
     * @return void
     */
    #[DataProvider('strategyProvider')]
    public function testReopenedCircuitDeniesProbe(string $strategy): void
    {
        $breaker = new CircuitBreaker('race-service');
        $breaker->forceOpen();

        DateTime::setTestNow(new DateTime('2026-01-01 12:01:00'));
        $this->assertFalse($breaker->isOpen());
        $this->assertTrue($breaker->isHalfOpen());

        $breaker->forceOpen();

        $allowed = $strategy === 'single'
            ? (new SingleProbeStrategy())->allowsAttempt($breaker)
            : (new OldestJobProbeStrategy())->allowsAttemptFor(
                $breaker,
                new HeldJob('job-1', 1, 'ExampleJob'),
            );

        $this->assertFalse($allowed);

        $lock = Lock::acquire($breaker->getKey('probe'), 5, 'test_breaker_race_lock');
        $this->assertInstanceOf(AcquiredLock::class, $lock);
        $lock->release();
    }

    /**
     * @return void
     */
    public function testReopenedDuringTimeoutReadStaysOpen(): void
    {
        $breaker = new class ('race-service') extends CircuitBreaker {
            /**
             * @var bool
             */
            public bool $rewritten = false;

            /**
             * @param \Crustum\Queue\CircuitBreaker\CircuitStateEnum $state Current state
             * @return bool
             */
            protected function timedOut(CircuitStateEnum $state): bool
            {
                $result = parent::timedOut($state);
                if (!$this->rewritten && $result) {
                    $this->rewritten = true;
                    Cache::write($this->getKey('opened_at'), Time::now(), 'test_breaker_race');
                }

                return $result;
            }
        };

        $breaker->forceOpen();

        DateTime::setTestNow(new DateTime('2026-01-01 12:01:01'));

        $this->assertTrue($breaker->isOpen());
        $this->assertSame(CircuitStateEnum::Open, $breaker->getState());
        $this->assertFalse($breaker->isHalfOpen());
    }

    /**
     * @return void
     */
    public function testStaysOpenWhenTransitionLockHeldExternally(): void
    {
        $breaker = new CircuitBreaker('race-service');
        $breaker->forceOpen();

        DateTime::setTestNow(new DateTime('2026-01-01 12:01:01'));

        $transition = Lock::acquire($breaker->getKey('transition'), 5, 'test_breaker_race_lock');
        $this->assertInstanceOf(AcquiredLock::class, $transition);

        try {
            $this->assertTrue($breaker->isOpen());
            $this->assertFalse($breaker->isHalfOpen());
            $this->assertSame(CircuitStateEnum::Open, $breaker->getState());
        } finally {
            $transition->release();
        }
    }
}

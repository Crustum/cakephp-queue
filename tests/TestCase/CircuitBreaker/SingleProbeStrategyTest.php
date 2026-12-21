<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\CircuitBreaker;

use Cake\Cache\Cache;
use Cake\Core\Configure;
use Cake\I18n\DateTime;
use Cake\Lock\Lock;
use Cake\Lock\LockRegistry;
use Cake\TestSuite\TestCase;
use Crustum\Queue\CircuitBreaker\CircuitBreaker;

/**
 * Single Probe Strategy Test Case
 */
class SingleProbeStrategyTest extends TestCase
{
    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        Cache::setConfig('test_breaker_probe', CircuitTestEngines::cacheConfig('test_breaker_probe_'));
        Lock::setConfig('test_breaker_probe_lock', CircuitTestEngines::lockConfig('breaker_probe_', TMP . 'locks_breaker_probe_test' . DS));
        DateTime::setTestNow(new DateTime('2026-01-01 00:00:00'));
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        DateTime::setTestNow();
        Cache::drop('test_breaker_probe');
        Lock::drop('test_breaker_probe_lock');
        Lock::setRegistry(new LockRegistry());
        Configure::delete('CrustumQueue.CircuitBreaker');
        parent::tearDown();
    }

    /**
     * @return void
     */
    public function testSingleProbeAdmitsOnce(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker.services', [
            'probe-once' => [
                'threshold' => 50,
                'timeout' => 60,
                'min_requests' => 2,
                'window' => 60,
                'release' => 10,
                'cache_config' => 'test_breaker_probe', 'counters_cache_config' => 'test_breaker_probe',
                'lock_config' => 'test_breaker_probe_lock',
            ],
        ]);

        $breaker = new CircuitBreaker('probe-once');
        // Admission and finishing must go through the breaker's own
        // strategy instance, which carries the probe ownership token.
        $strategy = $breaker->getRecoveryStrategy();

        $this->assertFalse($strategy->allowsAttempt($breaker));

        $breaker->forceOpen();
        DateTime::setTestNow(new DateTime('2026-01-01 00:01:01'));
        $this->assertFalse($breaker->isOpen());
        $this->assertTrue($breaker->isHalfOpen());

        $this->assertTrue($strategy->allowsAttempt($breaker));
        $this->assertFalse($strategy->allowsAttempt($breaker));

        $strategy->recordFailure($breaker);
        $this->assertTrue($strategy->allowsAttempt($breaker));

        $breaker->recordSuccess();
        $this->assertTrue($breaker->isClosed());
        $this->assertFalse($strategy->allowsAttempt($breaker));
    }
}

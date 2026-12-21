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
use Crustum\Queue\CircuitBreaker\Service\CircuitBreakerStatusService;
use stdClass;

/**
 * Circuit Breaker Status Service Test Case
 *
 * The shared read model behind the status command and any host
 * controller: services mapped by name with stats, state history,
 * the resolved enabled flag, and a server timestamp.
 */
class CircuitBreakerStatusServiceTest extends TestCase
{
    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        Cache::setConfig('test_breaker_status', CircuitTestEngines::cacheConfig('test_breaker_status_'));
        Lock::setConfig('test_breaker_status_lock', CircuitTestEngines::lockConfig('breaker_status_', TMP . 'locks_breaker_status_test' . DS));
        DateTime::setTestNow(new DateTime('2026-01-01 12:00:00'));
        Configure::write('CrustumQueue.CircuitBreaker.services', [
            'status-a' => [
                'threshold' => 50,
                'timeout' => 60,
                'min_requests' => 2,
                'window' => 60,
                'release' => 10,
                'cache_config' => 'test_breaker_status', 'counters_cache_config' => 'test_breaker_status',
                'lock_config' => 'test_breaker_status_lock',
            ],
            'status-b' => [
                'threshold' => 50,
                'timeout' => 30,
                'min_requests' => 2,
                'window' => 60,
                'release' => 10,
                'cache_config' => 'test_breaker_status', 'counters_cache_config' => 'test_breaker_status',
                'lock_config' => 'test_breaker_status_lock',
            ],
        ]);
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        DateTime::setTestNow();
        Cache::drop('test_breaker_status');
        Lock::drop('test_breaker_status_lock');
        Lock::setRegistry(new LockRegistry());
        Configure::delete('CrustumQueue.CircuitBreaker');
        parent::tearDown();
    }

    /**
     * @return void
     */
    public function testReadStatusMapsServicesWithEnabledAndTimestamp(): void
    {
        (new CircuitBreaker('status-a'))->forceOpen();

        $status = (new CircuitBreakerStatusService())->readStatus();

        $this->assertSame(['status-a', 'status-b'], array_keys($status['services']));
        $this->assertSame('open', $status['services']['status-a']['state']);
        $this->assertSame('closed', $status['services']['status-b']['state']);
        $this->assertSame([], $status['services']['status-a']['state_history']);
        $this->assertTrue($status['enabled']);
        $this->assertSame(DateTime::now()->format('H:i:s'), $status['timestamp']);
    }

    /**
     * @return void
     */
    public function testEnabledPrefersCacheKillSwitch(): void
    {
        Cache::write('circuit-breaker:enabled', false, 'test_breaker_status');

        $status = (new CircuitBreakerStatusService())->readStatus();

        $this->assertFalse($status['enabled']);
    }

    /**
     * @return void
     */
    public function testAdvanceMovesTimedOutOpenCircuitToHalfOpen(): void
    {
        (new CircuitBreaker('status-a'))->forceOpen();

        DateTime::setTestNow(new DateTime('2026-01-01 12:01:01'));

        $service = new CircuitBreakerStatusService();
        $this->assertSame('open', $service->readStatus()['services']['status-a']['state']);
        $this->assertSame('half_open', $service->readStatus(true)['services']['status-a']['state']);
    }

    /**
     * @return void
     */
    public function testHistoryRecordsTransitionsWhenTracking(): void
    {
        (new CircuitBreaker('status-a'))->forceOpen();

        $service = new CircuitBreakerStatusService();
        $service->readStatus(true, true);

        DateTime::setTestNow(new DateTime('2026-01-01 12:01:01'));
        $status = $service->readStatus(true, true);

        $history = $status['services']['status-a']['state_history'];
        $this->assertCount(1, $history);
        $this->assertSame('open', $history[0]['from']);
        $this->assertSame('half_open', $history[0]['to']);
        $this->assertSame('12:01:01', $history[0]['time']);

        $service->readStatus(true, true);
        $this->assertCount(1, $service->getHistory('status-a'));
    }

    /**
     * When services on different stores disagree on the kill
     * switch, the top-level enabled flag is null (no single value
     * represents per-store reality) and each row carries its own
     * resolved value.
     *
     * @return void
     */
    public function testEnabledAggregationAcrossDisagreeingStoresIsNull(): void
    {
        Cache::setConfig('test_breaker_status_b', [
            'className' => 'Array',
            'prefix' => 'test_breaker_status_b_',
        ]);

        try {
            $services = Configure::read('CrustumQueue.CircuitBreaker.services', []);
            $services['status-b']['cache_config'] = 'test_breaker_status_b';
            $services['status-b']['counters_cache_config'] = 'test_breaker_status_b';
            Configure::write('CrustumQueue.CircuitBreaker.services', $services);

            Cache::write('circuit-breaker:enabled', false, 'test_breaker_status');
            Cache::write('circuit-breaker:enabled', true, 'test_breaker_status_b');

            $status = (new CircuitBreakerStatusService())->readStatus();

            $this->assertNull($status['enabled']);
            $this->assertFalse($status['services']['status-a']['enabled']);
            $this->assertTrue($status['services']['status-b']['enabled']);
        } finally {
            Cache::drop('test_breaker_status_b');
        }
    }

    /**
     * One sibling service with an invalid classifier object must not
     * make the whole status read throw: healthy services keep their
     * rows, the broken one gets a contained error row, and a filtered
     * read only constructs the requested services.
     *
     * @return void
     */
    public function testBrokenSiblingIsContainedAndFilterable(): void
    {
        $services = Configure::read('CrustumQueue.CircuitBreaker.services', []);
        $services['status-broken'] = [
            'threshold' => 50,
            'timeout' => 60,
            'min_requests' => 2,
            'window' => 60,
            'release' => 10,
            'failure_classifier' => new stdClass(),
            'cache_config' => 'test_breaker_status', 'counters_cache_config' => 'test_breaker_status',
            'lock_config' => 'test_breaker_status_lock',
        ];
        Configure::write('CrustumQueue.CircuitBreaker.services', $services);

        $service = new CircuitBreakerStatusService();
        $status = $service->readStatus();

        $this->assertSame('closed', $status['services']['status-a']['state']);
        $this->assertSame('error', $status['services']['status-broken']['state']);
        $this->assertStringContainsString(
            'failure_classifier',
            (string)($status['services']['status-broken']['error'] ?? ''),
        );

        $filtered = $service->readStatus(false, false, ['status-a']);
        $this->assertSame(['status-a'], array_keys($filtered['services']));
    }

    /**
     * `getHistory()` contains construction failures the same way
     * `readStatus()` does: a service with an invalid classifier
     * object yields an empty history instead of throwing.
     *
     * @return void
     */
    public function testGetHistoryContainedForBrokenService(): void
    {
        $services = Configure::read('CrustumQueue.CircuitBreaker.services', []);
        $services['status-broken'] = [
            'threshold' => 50,
            'timeout' => 60,
            'min_requests' => 2,
            'window' => 60,
            'release' => 10,
            'failure_classifier' => new stdClass(),
            'cache_config' => 'test_breaker_status', 'counters_cache_config' => 'test_breaker_status',
            'lock_config' => 'test_breaker_status_lock',
        ];
        Configure::write('CrustumQueue.CircuitBreaker.services', $services);

        $this->assertSame([], (new CircuitBreakerStatusService())->getHistory('status-broken'));
    }
}

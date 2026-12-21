<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\CircuitBreaker;

use Cake\Cache\Cache;
use Cake\Core\Configure;
use Cake\Event\EventManager;
use Cake\Http\Client\Response as ClientResponse;
use Cake\I18n\DateTime;
use Cake\Lock\AcquiredLock;
use Cake\Lock\Engine\FileLockEngine;
use Cake\Lock\Lock;
use Cake\Lock\LockRegistry;
use Cake\Log\Log;
use Cake\TestSuite\TestCase;
use Crustum\Queue\CircuitBreaker\CircuitBreaker;
use Crustum\Queue\CircuitBreaker\CircuitStateEnum;
use Crustum\Queue\CircuitBreaker\Exception\HttpResponseException;
use Crustum\Queue\CircuitBreaker\Strategy\SingleProbeStrategy;
use Crustum\Queue\QueuePlugin;
use InvalidArgumentException;
use ReflectionProperty;
use RuntimeException;
use Throwable;
use ValueError;

/**
 * Circuit Breaker State Test Case
 */
class CircuitBreakerStateTest extends TestCase
{
    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        Cache::setConfig('test_breaker', CircuitTestEngines::cacheConfig('test_breaker_'));
        Lock::setConfig('test_breaker_lock', CircuitTestEngines::lockConfig('breaker_test_', TMP . 'locks_breaker_test' . DS));
        DateTime::setTestNow(new DateTime('2026-01-01 00:00:00'));
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        DateTime::setTestNow();
        InterleavingCacheEngine::resetHooks();
        Cache::delete('test_breaker', 'test_breaker');
        Cache::drop('test_breaker');
        Lock::drop('test_breaker_lock');
        Lock::setRegistry(new LockRegistry());
        Configure::delete('CrustumQueue.CircuitBreaker');
        parent::tearDown();
    }

    /**
     * @param string $service Service name
     * @return \Crustum\Queue\CircuitBreaker\CircuitBreaker
     */
    protected function breaker(string $service = 'stripe'): CircuitBreaker
    {
        $services = Configure::read('CrustumQueue.CircuitBreaker.services', []);
        $services[$service] = [
            'threshold' => 50,
            'timeout' => 60,
            'min_requests' => 4,
            'window' => 60,
            'release' => 10,
            'cache_config' => 'test_breaker', 'counters_cache_config' => 'test_breaker',
            'lock_config' => 'test_breaker_lock',
        ];
        Configure::write('CrustumQueue.CircuitBreaker.services', $services);

        return new CircuitBreaker($service);
    }

    /**
     * @return void
     */
    public function testCountingWorksOnFileCache(): void
    {
        Cache::setConfig('test_breaker_file', [
            'className' => 'File',
            'path' => TMP . 'cache_breaker_file' . DS,
            'prefix' => 'breaker_file_',
        ]);

        try {
            $service = 'file-cache-service-' . uniqid();
            Configure::write("CrustumQueue.CircuitBreaker.services.{$service}", [
                'threshold' => 50,
                'timeout' => 60,
                'min_requests' => 2,
                'window' => 60,
                'release' => 10,
                'cache_config' => 'test_breaker_file', 'counters_cache_config' => 'test_breaker_file',
                'lock_config' => 'test_breaker_lock',
            ]);

            $breaker = new CircuitBreaker($service);
            $breaker->recordFailure(new RuntimeException('one'));
            $breaker->recordFailure(new RuntimeException('two'));

            $this->assertTrue($breaker->isOpen());
            $this->assertSame(2, $breaker->getStats()['failures']);
        } finally {
            Cache::drop('test_breaker_file');
        }
    }

    /**
     * @return void
     */
    public function testClosedTripsOpenAtThreshold(): void
    {
        $breaker = $this->breaker();

        $this->assertTrue($breaker->isClosed());
        $this->assertSame(CircuitStateEnum::Closed, $breaker->getState());

        $breaker->recordSuccess();
        $breaker->recordFailure(new RuntimeException('one'));
        $breaker->recordFailure(new RuntimeException('two'));

        $this->assertTrue($breaker->isClosed());

        $breaker->recordFailure(new RuntimeException('three'));

        $this->assertTrue($breaker->isOpen());
        $this->assertSame(CircuitStateEnum::Open, $breaker->getState());
    }

    /**
     * @return void
     */
    public function testMinRequestsGatesTrip(): void
    {
        $breaker = $this->breaker();

        $breaker->recordFailure(new RuntimeException('one'));
        $breaker->recordFailure(new RuntimeException('two'));

        $this->assertTrue($breaker->isClosed());
    }

    /**
     * @return void
     */
    public function testOpenTransitionsToHalfOpenAfterTimeout(): void
    {
        $breaker = $this->breaker();

        for ($i = 0; $i < 4; $i++) {
            $breaker->recordFailure(new RuntimeException('boom'));
        }

        $this->assertTrue($breaker->isOpen());

        DateTime::setTestNow(new DateTime('2026-01-01 00:02:00'));

        $this->assertFalse($breaker->isOpen());
        $this->assertTrue($breaker->isHalfOpen());
    }

    /**
     * @return void
     */
    public function testProbeSuccessClosesAndProbeFailureReopens(): void
    {
        $breaker = $this->breaker();

        for ($i = 0; $i < 4; $i++) {
            $breaker->recordFailure(new RuntimeException('boom'));
        }

        DateTime::setTestNow(new DateTime('2026-01-01 00:02:00'));
        $this->assertFalse($breaker->isOpen());
        $this->assertTrue($breaker->isHalfOpen());

        $breaker->recordFailure(new RuntimeException('probe failed'));

        $this->assertTrue($breaker->isOpen());

        DateTime::setTestNow(new DateTime('2026-01-01 00:04:00'));
        $this->assertFalse($breaker->isOpen());
        $this->assertTrue($breaker->isHalfOpen());

        $breaker->recordSuccess();

        $this->assertTrue($breaker->isClosed());
    }

    /**
     * @return void
     */
    public function testIgnoredFailuresNeverTrip(): void
    {
        $breaker = $this->breaker();

        $response = new readonly class (429) {
            /**
             * @param int $status HTTP status code
             */
            public function __construct(
                private int $status,
            ) {
            }

            /**
             * @return int
             */
            public function getStatusCode(): int
            {
                return $this->status;
            }
        };
        $rateLimited = new class ('rate limited', $response) extends RuntimeException {
            /**
             * @param string $message Error message
             * @param object $response HTTP response fixture
             */
            public function __construct(
                string $message,
                private readonly object $response,
            ) {
                parent::__construct($message);
            }

            /**
             * @return object
             */
            public function getResponse(): object
            {
                return $this->response;
            }
        };

        for ($i = 0; $i < 10; $i++) {
            $breaker->recordFailure($rateLimited);
        }

        $this->assertTrue($breaker->isClosed());
        $stats = $breaker->getStats();
        $this->assertSame(0, $stats['failures']);
        $this->assertSame(10, $stats['attempts']);
    }

    /**
     * @return void
     */
    public function testRegistryIsolationPerService(): void
    {
        $one = $this->breaker('one');
        $two = $this->breaker('two');

        for ($i = 0; $i < 4; $i++) {
            $one->recordFailure(new RuntimeException('boom'));
        }

        $this->assertTrue($one->isOpen());
        $this->assertTrue($two->isClosed());
    }

    /**
     * @return void
     */
    public function testResetForceOpenForceClose(): void
    {
        $breaker = $this->breaker();

        $this->assertFalse($breaker->forceClose());

        $this->assertTrue($breaker->forceOpen());
        $this->assertTrue($breaker->isOpen());

        $this->assertFalse($breaker->forceOpen());

        $breaker->recordFailure(new RuntimeException('counted'));
        $breaker->reset();
        $this->assertTrue($breaker->isClosed());

        $stats = $breaker->getStats();
        $this->assertSame('closed', $stats['state']);
        $this->assertSame(50, $stats['threshold']);
        $this->assertSame(0, $stats['attempts']);
        $this->assertSame(0, $stats['failures']);
    }

    /**
     * @return void
     */
    public function testResetSurfacesCandidateCleanupFailure(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker.services.throwing-cleanup-service', [
            'threshold' => 50,
            'timeout' => 60,
            'min_requests' => 4,
            'window' => 60,
            'release' => 10,
            'recovery_strategy' => ThrowingCleanupStrategy::class,
            'cache_config' => 'test_breaker', 'counters_cache_config' => 'test_breaker',
            'lock_config' => 'test_breaker_lock',
        ]);

        $breaker = new CircuitBreaker('throwing-cleanup-service');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('cache unavailable');
        $breaker->reset();
    }

    /**
     * @return void
     */
    public function testStatsShape(): void
    {
        $breaker = $this->breaker();
        $breaker->recordFailure(new RuntimeException('one'));

        $stats = $breaker->getStats();

        $this->assertSame('closed', $stats['state']);
        $this->assertSame(1, $stats['attempts']);
        $this->assertSame(1, $stats['failures']);
        $this->assertSame(100.0, $stats['failure_rate']);
        $this->assertNull($stats['opened_at']);
        $this->assertNull($stats['recovery_at']);
        $this->assertSame(60, $stats['timeout']);
        $this->assertSame(4, $stats['min_requests']);
        $this->assertSame(60, $stats['window']);
        $this->assertNull($stats['probe_candidate']);
    }

    /**
     * @return void
     */
    public function testCorruptStoredStateThrows(): void
    {
        $breaker = $this->breaker();
        Cache::write($breaker->getKey('state'), 'bogus', 'test_breaker');

        $this->expectException(ValueError::class);
        $breaker->getState();
    }

    /**
     * @return void
     */
    public function testCorruptStoredStateNonStringThrows(): void
    {
        $breaker = $this->breaker();
        Cache::write($breaker->getKey('state'), 123, 'test_breaker');

        $this->expectException(ValueError::class);
        $breaker->getState();
    }

    /**
     * Window counters live in the counters cache config, breaker
     * state in the state cache config; the counters config duration
     * is the buckets' only lifetime.
     *
     * @return void
     */
    public function testCountersLiveInCountersCacheConfig(): void
    {
        Cache::setConfig('test_breaker_counters_only', [
            'className' => 'Array',
            'prefix' => 'test_breaker_counters_only_',
        ]);

        try {
            Configure::write('CrustumQueue.CircuitBreaker.services.counters-store-service', [
                'threshold' => 50,
                'timeout' => 60,
                'min_requests' => 4,
                'window' => 60,
                'release' => 10,
                'cache_config' => 'test_breaker',
                'counters_cache_config' => 'test_breaker_counters_only',
                'lock_config' => 'test_breaker_lock',
            ]);
            $breaker = new CircuitBreaker('counters-store-service');
            $window = (string)intdiv(DateTime::now()->getTimestamp(), 60);
            $attemptsKey = $breaker->getKey("attempts:{$window}");

            $breaker->recordFailure(new RuntimeException('one'));

            $this->assertSame(1, Cache::read($attemptsKey, 'test_breaker_counters_only'));
            $this->assertNull(Cache::read($attemptsKey, 'test_breaker'));
            $this->assertSame(1, $breaker->getStats()['attempts']);
        } finally {
            Cache::drop('test_breaker_counters_only');
        }
    }

    /**
     * Without explicit cache configs the breaker resolves the
     * plugin-registered state and counters configs.
     *
     * @return void
     */
    public function testDefaultCacheConfigsArePluginRegisteredOnes(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker.services.default-stores-service', [
            'threshold' => 50,
            'timeout' => 60,
            'min_requests' => 4,
            'window' => 60,
            'release' => 10,
            'lock_config' => 'test_breaker_lock',
        ]);

        $breaker = new CircuitBreaker('default-stores-service');

        $this->assertSame(CircuitBreaker::CACHE_CONFIG, $breaker->getCacheConfig());
        $this->assertSame(CircuitBreaker::COUNTERS_CACHE_CONFIG, $breaker->getCountersCacheConfig());
    }

    /**
     * @return void
     */
    public function testDottedServiceNameWorks(): void
    {
        $breaker = $this->breaker('payments.stripe');

        for ($i = 0; $i < 4; $i++) {
            $breaker->recordFailure(new RuntimeException('boom'));
        }

        $this->assertTrue($breaker->isOpen());
        $this->assertSame('open', $breaker->getStats()['state']);
    }

    /**
     * @return void
     */
    public function testCustomCachePrefixIsolatesBreakers(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker.cache.prefix', 'my-app');
        $prefixed = $this->breaker('stripe');
        for ($i = 0; $i < 4; $i++) {
            $prefixed->recordFailure(new RuntimeException('boom'));
        }
        $this->assertTrue($prefixed->isOpen());

        Configure::write('CrustumQueue.CircuitBreaker.cache.prefix', 'circuit-breaker');
        $plain = $this->breaker('stripe');

        $this->assertTrue($plain->isClosed());
        $this->assertTrue($prefixed->isOpen());
    }

    /**
     * @return void
     */
    public function testUnicodeServiceNamesDoNotCollide(): void
    {
        $accented = $this->breaker('café');
        $plain = $this->breaker('cafe');

        $this->assertNotSame($accented->getKey('state'), $plain->getKey('state'));

        for ($i = 0; $i < 4; $i++) {
            $accented->recordFailure(new RuntimeException('boom'));
        }

        $this->assertTrue($accented->isOpen());
        $this->assertTrue($plain->isClosed());
    }

    /**
     * @return void
     */
    public function testBelowFailureThresholdStaysClosed(): void
    {
        $breaker = $this->breaker();

        for ($i = 0; $i < 6; $i++) {
            $breaker->recordSuccess();
        }
        for ($i = 0; $i < 4; $i++) {
            $breaker->recordFailure(new RuntimeException('boom'));
        }

        $this->assertTrue($breaker->isClosed());
    }

    /**
     * @return void
     */
    public function testExactTimeoutBoundary(): void
    {
        $breaker = $this->breaker();
        $breaker->forceOpen();

        DateTime::setTestNow(new DateTime('2026-01-01 00:00:59'));
        $this->assertTrue($breaker->isOpen());

        DateTime::setTestNow(new DateTime('2026-01-01 00:01:00'));
        $this->assertFalse($breaker->isOpen());
        $this->assertTrue($breaker->isHalfOpen());
    }

    /**
     * @return void
     */
    public function testEpochOpenedAtRecovers(): void
    {
        DateTime::setTestNow(new DateTime('@0'));

        $breaker = $this->breaker();
        $breaker->forceOpen();

        $this->assertSame(60, $breaker->getStats()['recovery_at']);

        DateTime::setTestNow(new DateTime('@60'));
        $this->assertFalse($breaker->isOpen());
        $this->assertTrue($breaker->isHalfOpen());
    }

    /**
     * @return void
     */
    public function testServiceConfigCascade(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker.services.cascade-service', [
            'threshold' => 30,
            'timeout' => 120,
            'min_requests' => 3,
            'window' => 60,
            'release' => 10,
            'cache_config' => 'test_breaker', 'counters_cache_config' => 'test_breaker',
            'lock_config' => 'test_breaker_lock',
        ]);

        $stats = (new CircuitBreaker('cascade-service'))->getStats();

        $this->assertSame(30, $stats['threshold']);
        $this->assertSame(120, $stats['timeout']);
        $this->assertSame(3, $stats['min_requests']);
    }

    /**
     * @return void
     */
    public function testDefaultThresholdForConfiguredService(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker.default_threshold', 30);
        Configure::write('CrustumQueue.CircuitBreaker.services.defaulted-service', [
            'timeout' => 30,
            'min_requests' => 10,
            'window' => 60,
            'release' => 10,
            'cache_config' => 'test_breaker', 'counters_cache_config' => 'test_breaker',
            'lock_config' => 'test_breaker_lock',
        ]);

        $breaker = new CircuitBreaker('defaulted-service');
        $this->assertSame(30, $breaker->getStats()['threshold']);

        for ($i = 0; $i < 7; $i++) {
            $breaker->recordSuccess();
        }
        for ($i = 0; $i < 3; $i++) {
            $breaker->recordFailure(new RuntimeException('boom'));
        }

        $this->assertTrue($breaker->isOpen());
    }

    /**
     * @return void
     */
    public function testReleaseAndProbeLockTtlFromConfigAndJobTimeout(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker.services.timing-service', [
            'threshold' => 50,
            'timeout' => 60,
            'min_requests' => 4,
            'window' => 60,
            'release' => 20,
            'probe_lock_ttl' => 90,
            'cache_config' => 'test_breaker', 'counters_cache_config' => 'test_breaker',
            'lock_config' => 'test_breaker_lock',
        ]);

        $configured = new CircuitBreaker('timing-service');
        $this->assertSame(20, $configured->getReleaseDelay());
        $this->assertSame(90, $configured->getProbeLockTtl());

        $withJobTimeout = new CircuitBreaker('timing-service', release: 30, jobTimeout: 120);
        $this->assertSame(30, $withJobTimeout->getReleaseDelay());
        $this->assertSame(125, $withJobTimeout->getProbeLockTtl());
    }

    /**
     * @return void
     */
    public function testNullGlobalTimingFallbacks(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker.default_release', null);
        Configure::write('CrustumQueue.CircuitBreaker.default_probe_lock_ttl', null);
        Configure::write('CrustumQueue.CircuitBreaker.services.null-defaults-service', [
            'threshold' => 50,
            'timeout' => 60,
            'min_requests' => 4,
            'window' => 60,
            'cache_config' => 'test_breaker', 'counters_cache_config' => 'test_breaker',
            'lock_config' => 'test_breaker_lock',
        ]);

        $breaker = new CircuitBreaker('null-defaults-service');

        $this->assertSame(10, $breaker->getReleaseDelay());
        $this->assertSame(65, $breaker->getProbeLockTtl());
    }

    /**
     * @return void
     */
    public function testPeakHoursThresholdInStats(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker.services.peak-service', [
            'threshold' => 40,
            'timeout' => 60,
            'min_requests' => 4,
            'window' => 60,
            'release' => 10,
            'peak_hours_threshold' => 70,
            'peak_hours_start' => 9,
            'peak_hours_end' => 17,
            'cache_config' => 'test_breaker', 'counters_cache_config' => 'test_breaker',
            'lock_config' => 'test_breaker_lock',
        ]);

        DateTime::setTestNow(new DateTime('2026-01-01 12:00:00'));
        $this->assertSame(70, (new CircuitBreaker('peak-service'))->getStats()['threshold']);

        DateTime::setTestNow(new DateTime('2026-01-01 22:00:00'));
        $this->assertSame(40, (new CircuitBreaker('peak-service'))->getStats()['threshold']);
    }

    /**
     * @return void
     */
    public function testTripsByTimeOfDay(): void
    {
        $serviceConfig = [
            'threshold' => 40,
            'timeout' => 60,
            'min_requests' => 10,
            'window' => 60,
            'release' => 10,
            'peak_hours_threshold' => 80,
            'peak_hours_start' => 9,
            'peak_hours_end' => 17,
            'cache_config' => 'test_breaker', 'counters_cache_config' => 'test_breaker',
            'lock_config' => 'test_breaker_lock',
        ];
        Configure::write('CrustumQueue.CircuitBreaker.services.peak-trip', $serviceConfig);
        Configure::write('CrustumQueue.CircuitBreaker.services.offpeak-trip', $serviceConfig);

        DateTime::setTestNow(new DateTime('2026-01-01 12:00:00'));
        $peakBreaker = new CircuitBreaker('peak-trip');
        for ($i = 0; $i < 3; $i++) {
            $peakBreaker->recordSuccess();
        }
        for ($i = 0; $i < 7; $i++) {
            $peakBreaker->recordFailure(new RuntimeException('boom'));
        }
        $this->assertTrue($peakBreaker->isClosed());

        DateTime::setTestNow(new DateTime('2026-01-01 22:00:00'));
        $offpeakBreaker = new CircuitBreaker('offpeak-trip');
        for ($i = 0; $i < 5; $i++) {
            $offpeakBreaker->recordSuccess();
        }
        for ($i = 0; $i < 5; $i++) {
            $offpeakBreaker->recordFailure(new RuntimeException('boom'));
        }
        $this->assertTrue($offpeakBreaker->isOpen());
    }

    /**
     * @return void
     */
    public function testDefaultWindowInStats(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker.services.window-default-service', [
            'threshold' => 50,
            'timeout' => 60,
            'min_requests' => 4,
            'release' => 10,
            'cache_config' => 'test_breaker', 'counters_cache_config' => 'test_breaker',
            'lock_config' => 'test_breaker_lock',
        ]);

        $this->assertSame(60, (new CircuitBreaker('window-default-service'))->getStats()['window']);
    }

    /**
     * @return void
     */
    public function testConfiguredWindowInStats(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker.services.window-300-service', [
            'threshold' => 50,
            'timeout' => 60,
            'min_requests' => 4,
            'window' => 300,
            'release' => 10,
            'cache_config' => 'test_breaker', 'counters_cache_config' => 'test_breaker',
            'lock_config' => 'test_breaker_lock',
        ]);

        $stats = (new CircuitBreaker('window-300-service'))->getStats();

        $this->assertSame(300, $stats['window']);
        $this->assertSame(60, $stats['timeout']);
        $this->assertSame(50, $stats['threshold']);
        $this->assertSame(4, $stats['min_requests']);
    }

    /**
     * @return void
     */
    public function testWindowAccumulatesAcrossMinutes(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker.services.slow-service', [
            'threshold' => 50,
            'timeout' => 60,
            'min_requests' => 10,
            'window' => 600,
            'release' => 10,
            'cache_config' => 'test_breaker', 'counters_cache_config' => 'test_breaker',
            'lock_config' => 'test_breaker_lock',
        ]);

        $breaker = new CircuitBreaker('slow-service');
        for ($minute = 0; $minute < 10; $minute++) {
            DateTime::setTestNow(new DateTime(sprintf('2026-01-01 12:%02d:00', $minute)));
            $breaker->recordFailure(new RuntimeException('boom'));
        }

        $this->assertSame(10, $breaker->getStats()['attempts']);
        $this->assertTrue($breaker->isOpen());
    }

    /**
     * @return void
     */
    public function testDefaultWindowDoesNotTripLowThroughput(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker.services.slow-default-service', [
            'threshold' => 50,
            'timeout' => 60,
            'min_requests' => 10,
            'release' => 10,
            'cache_config' => 'test_breaker', 'counters_cache_config' => 'test_breaker',
            'lock_config' => 'test_breaker_lock',
        ]);

        $breaker = new CircuitBreaker('slow-default-service');
        for ($minute = 0; $minute < 10; $minute++) {
            DateTime::setTestNow(new DateTime(sprintf('2026-01-01 12:%02d:00', $minute)));
            $breaker->recordFailure(new RuntimeException('boom'));
        }

        $this->assertSame(1, $breaker->getStats()['attempts']);
        $this->assertTrue($breaker->isClosed());
    }

    /**
     * @return void
     */
    public function testFreshWindowAfterElapse(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker.services.slow-fresh-service', [
            'threshold' => 50,
            'timeout' => 60,
            'min_requests' => 5,
            'window' => 120,
            'release' => 10,
            'cache_config' => 'test_breaker', 'counters_cache_config' => 'test_breaker',
            'lock_config' => 'test_breaker_lock',
        ]);

        $breaker = new CircuitBreaker('slow-fresh-service');
        $breaker->recordFailure(new RuntimeException('boom'));
        $breaker->recordFailure(new RuntimeException('boom'));
        $this->assertSame(2, $breaker->getStats()['attempts']);

        DateTime::setTestNow(new DateTime('2026-01-01 00:05:00'));

        $this->assertSame(0, $breaker->getStats()['attempts']);
    }

    /**
     * @return void
     */
    public function testInlineWindowOverride(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker.default_window', 60);
        Configure::write('CrustumQueue.CircuitBreaker.services.window-inline-service', [
            'threshold' => 50,
            'timeout' => 60,
            'min_requests' => 4,
            'window' => 120,
            'release' => 10,
            'cache_config' => 'test_breaker', 'counters_cache_config' => 'test_breaker',
            'lock_config' => 'test_breaker_lock',
        ]);

        $this->assertSame(300, (new CircuitBreaker('window-inline-service', 300))->getStats()['window']);
        $this->assertSame(120, (new CircuitBreaker('window-inline-service'))->getStats()['window']);
    }

    /**
     * @return void
     */
    public function testWindowClampedToOneSecond(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker.services.window-clamp-service', [
            'threshold' => 50,
            'timeout' => 60,
            'min_requests' => 4,
            'window' => 0,
            'release' => 10,
            'cache_config' => 'test_breaker', 'counters_cache_config' => 'test_breaker',
            'lock_config' => 'test_breaker_lock',
        ]);
        $this->assertSame(1, (new CircuitBreaker('window-clamp-service'))->getStats()['window']);

        Configure::write('CrustumQueue.CircuitBreaker.services.window-clamp-service.window', -5);
        $this->assertSame(1, (new CircuitBreaker('window-clamp-service'))->getStats()['window']);
    }

    /**
     * @return void
     */
    public function testForceCloseSurvivesCandidateCleanupFailure(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker.services.throwing-cleanup-service', [
            'threshold' => 50,
            'timeout' => 60,
            'min_requests' => 4,
            'window' => 60,
            'release' => 10,
            'recovery_strategy' => ThrowingCleanupStrategy::class,
            'cache_config' => 'test_breaker', 'counters_cache_config' => 'test_breaker',
            'lock_config' => 'test_breaker_lock',
        ]);

        $breaker = new CircuitBreaker('throwing-cleanup-service');
        $breaker->forceOpen();

        $this->assertTrue($breaker->forceClose());
        $this->assertTrue($breaker->isClosed());
    }

    /**
     * @return void
     */
    public function testProbeSuccessClosesWhenCleanupFails(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker.services.throwing-cleanup-service', [
            'threshold' => 50,
            'timeout' => 60,
            'min_requests' => 4,
            'window' => 60,
            'release' => 10,
            'recovery_strategy' => ThrowingCleanupStrategy::class,
            'cache_config' => 'test_breaker', 'counters_cache_config' => 'test_breaker',
            'lock_config' => 'test_breaker_lock',
        ]);

        $breaker = new CircuitBreaker('throwing-cleanup-service');
        $breaker->forceOpen();
        Cache::write(
            $breaker->getKey('opened_at'),
            DateTime::now()->getTimestamp() - 61,
            'test_breaker',
        );

        $this->assertFalse($breaker->isOpen());
        $this->assertTrue($breaker->isHalfOpen());

        $breaker->recordSuccess();

        $this->assertTrue($breaker->isClosed());
    }

    /**
     * @return void
     */
    public function testCleanupRunsBeforeOpenPublishes(): void
    {
        $strategy = new RecordingCleanupStrategy();
        Configure::write('CrustumQueue.CircuitBreaker.services.recording-cleanup-service', [
            'threshold' => 50,
            'timeout' => 60,
            'min_requests' => 4,
            'window' => 60,
            'release' => 10,
            'recovery_strategy' => $strategy,
            'cache_config' => 'test_breaker', 'counters_cache_config' => 'test_breaker',
            'lock_config' => 'test_breaker_lock',
        ]);

        $breaker = new CircuitBreaker('recording-cleanup-service');
        $breaker->forceOpen();

        $this->assertSame([CircuitStateEnum::Closed], $strategy->states);
        $this->assertTrue($breaker->isOpen());
    }

    /**
     * @return void
     */
    public function testSuccessCountedBeforeStrategySeesIt(): void
    {
        $strategy = new CountingSuccessStrategy();
        Configure::write('CrustumQueue.CircuitBreaker.services.counting-service', [
            'threshold' => 50,
            'timeout' => 60,
            'min_requests' => 4,
            'window' => 60,
            'release' => 10,
            'recovery_strategy' => $strategy,
            'cache_config' => 'test_breaker', 'counters_cache_config' => 'test_breaker',
            'lock_config' => 'test_breaker_lock',
        ]);

        $breaker = new CircuitBreaker('counting-service');
        $breaker->forceOpen();
        DateTime::setTestNow(new DateTime('2026-01-01 00:01:01'));
        $this->assertFalse($breaker->isOpen());

        $breaker->recordSuccess();

        $this->assertSame(1, $strategy->attemptsSeen);
    }

    /**
     * @return void
     */
    public function testCountingErrorFinishesProbeBeforeRethrow(): void
    {
        Cache::setConfig('test_breaker_throwing', [
            'className' => ThrowingIncrementCacheEngine::class,
            'prefix' => 'test_breaker_throwing_',
        ]);
        Configure::write('CrustumQueue.CircuitBreaker.services.throwing-count-service', [
            'threshold' => 50,
            'timeout' => 60,
            'min_requests' => 4,
            'window' => 60,
            'release' => 10,
            'cache_config' => 'test_breaker_throwing', 'counters_cache_config' => 'test_breaker_throwing',
            'lock_config' => 'test_breaker_lock',
        ]);

        $breaker = new CircuitBreaker('throwing-count-service');
        $breaker->forceOpen();
        DateTime::setTestNow(new DateTime('2026-01-01 00:01:01'));
        $this->assertFalse($breaker->isOpen());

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
        Cache::drop('test_breaker_throwing');
    }

    /**
     * A read must never rewrite the value it just read: when a second
     * worker closes the circuit between this worker's state read and
     * its return, the stale `open` must not be written back (which
     * previously brought the circuit back with no `opened_at`, stuck
     * open forever).
     *
     * @return void
     */
    public function testGetStateDoesNotResurrectConcurrentClose(): void
    {
        Cache::setConfig('test_breaker_race', [
            'className' => InterleavingCacheEngine::class,
            'prefix' => 'test_breaker_race_',
        ]);
        Configure::write('CrustumQueue.CircuitBreaker.services.race-state-service', [
            'threshold' => 50,
            'timeout' => 60,
            'min_requests' => 4,
            'window' => 60,
            'release' => 10,
            'cache_config' => 'test_breaker_race', 'counters_cache_config' => 'test_breaker_race',
            'lock_config' => 'test_breaker_lock',
        ]);

        try {
            $breaker = new CircuitBreaker('race-state-service');
            $breaker->forceOpen();
            $this->assertSame(CircuitStateEnum::Open, $breaker->getState());

            InterleavingCacheEngine::$onFirstStateGet = static function () use ($breaker): void {
                Cache::write($breaker->getKey('state'), CircuitStateEnum::Closed->value, 'test_breaker_race');
                Cache::delete($breaker->getKey('opened_at'), 'test_breaker_race');
            };

            $this->assertSame(CircuitStateEnum::Open, $breaker->getState());
            $this->assertSame(
                CircuitStateEnum::Closed->value,
                Cache::read($breaker->getKey('state'), 'test_breaker_race'),
            );
        } finally {
            InterleavingCacheEngine::resetHooks();
            Cache::drop('test_breaker_race');
        }
    }

    /**
     * A counter increment must not rewrite its result afterwards: when
     * a second worker increments the same bucket between this worker's
     * increment and its return, the newer value must survive.
     *
     * @return void
     */
    public function testIncrementDoesNotOverwriteConcurrentIncrement(): void
    {
        Cache::setConfig('test_breaker_race', [
            'className' => InterleavingCacheEngine::class,
            'prefix' => 'test_breaker_race_',
        ]);
        Configure::write('CrustumQueue.CircuitBreaker.services.race-counter-service', [
            'threshold' => 50,
            'timeout' => 60,
            'min_requests' => 100,
            'window' => 60,
            'release' => 10,
            'cache_config' => 'test_breaker_race', 'counters_cache_config' => 'test_breaker_race',
            'lock_config' => 'test_breaker_lock',
        ]);

        try {
            $breaker = new CircuitBreaker('race-counter-service');
            $window = (string)intdiv(DateTime::now()->getTimestamp(), 60);
            $attemptsKey = $breaker->getKey("attempts:{$window}");
            Cache::write($attemptsKey, 4, 'test_breaker_race');

            InterleavingCacheEngine::$onFirstIncrement = static function (string $key) use ($attemptsKey): void {
                if ($key === $attemptsKey) {
                    Cache::increment($attemptsKey, 1, 'test_breaker_race');
                }
            };

            $breaker->recordFailure(new RuntimeException('boom'));

            $this->assertSame(6, Cache::read($attemptsKey, 'test_breaker_race'));
        } finally {
            InterleavingCacheEngine::resetHooks();
            Cache::drop('test_breaker_race');
        }
    }

    /**
     * `reset()` is serialized under the transition lock: while another
     * worker holds it, reset refuses loudly instead of force-releasing
     * the lock and being overwritten by the in-flight transition. Once
     * the holder releases, reset proceeds.
     *
     * @return void
     */
    public function testResetRefusesWhileTransitionLockHeld(): void
    {
        $breaker = $this->breaker('reset-lock-service');
        $breaker->forceOpen();
        $this->assertTrue($breaker->isOpen());

        $held = Lock::acquire($breaker->getKey('transition'), 5, 'test_breaker_lock');
        $this->assertNotNull($held);

        try {
            try {
                $breaker->reset();
                $this->fail('Expected reset to refuse while the transition lock is held.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('transition is in progress', $exception->getMessage());
            }

            $this->assertSame(CircuitStateEnum::Open, $breaker->getState());
        } finally {
            $held->release();
        }

        $breaker->reset();
        $this->assertTrue($breaker->isClosed());
    }

    /**
     * `timedOut()` is a single read with no rewrite: when a concurrent
     * close deletes `opened_at` between the read and the timeout
     * evaluation, the stale timestamp must not be resurrected and the
     * closed state must survive.
     *
     * @return void
     */
    public function testTimedOutDoesNotResurrectOpenedAtAfterConcurrentClose(): void
    {
        Cache::setConfig('test_breaker_race', [
            'className' => InterleavingCacheEngine::class,
            'prefix' => 'test_breaker_race_',
        ]);
        Configure::write('CrustumQueue.CircuitBreaker.services.race-opened-service', [
            'threshold' => 50,
            'timeout' => 60,
            'min_requests' => 4,
            'window' => 60,
            'release' => 10,
            'cache_config' => 'test_breaker_race', 'counters_cache_config' => 'test_breaker_race',
            'lock_config' => 'test_breaker_lock',
        ]);

        try {
            $breaker = new CircuitBreaker('race-opened-service');
            $breaker->forceOpen();
            DateTime::setTestNow(new DateTime('2026-01-01 00:01:01'));

            InterleavingCacheEngine::$onFirstOpenedAtGet = static function () use ($breaker): void {
                Cache::write($breaker->getKey('state'), CircuitStateEnum::Closed->value, 'test_breaker_race');
                Cache::delete($breaker->getKey('opened_at'), 'test_breaker_race');
            };

            $breaker->isOpen();

            $this->assertSame(
                CircuitStateEnum::Closed,
                $breaker->getState(),
            );
            $this->assertNull(Cache::read($breaker->getKey('opened_at'), 'test_breaker_race'));
        } finally {
            InterleavingCacheEngine::resetHooks();
            Cache::drop('test_breaker_race');
        }
    }

    /**
     * On engines without an atomic increment (File), the counter
     * fallback read-add-write runs under a per-counter lock, so a
     * concurrent increment cannot interleave between read and write.
     *
     * @return void
     */
    public function testFileFallbackIncrementRunsUnderCounterLock(): void
    {
        Cache::setConfig('test_breaker_fallback', [
            'className' => FallbackInterleavingFileEngine::class,
            'prefix' => 'breaker_fallback_',
            'path' => TMP . 'cache_breaker_fallback' . DS,
        ]);
        Configure::write('CrustumQueue.CircuitBreaker.services.fallback-lock-service', [
            'threshold' => 50,
            'timeout' => 60,
            'min_requests' => 100,
            'window' => 60,
            'release' => 10,
            'cache_config' => 'test_breaker', 'counters_cache_config' => 'test_breaker_fallback',
            'lock_config' => 'test_breaker_lock',
        ]);

        try {
            $breaker = new CircuitBreaker('fallback-lock-service');
            $window = (string)intdiv(DateTime::now()->getTimestamp(), 60);
            $attemptsKey = $breaker->getKey("attempts:{$window}");
            Cache::write($attemptsKey, 5, 'test_breaker_fallback');

            $probeResult = 'not-run';
            FallbackInterleavingFileEngine::resetHooks();
            FallbackInterleavingFileEngine::$onCounterGet = static function () use ($attemptsKey, &$probeResult): void {
                $probe = Lock::acquire($attemptsKey . ':lock', 5, 'test_breaker_lock');
                $probeResult = $probe instanceof AcquiredLock ? 'free' : 'held';
                $probe?->release();
            };

            $breaker->recordSuccess();
            FallbackInterleavingFileEngine::$onCounterGet = null;

            $this->assertSame('held', $probeResult);
            $this->assertSame(6, (int)Cache::read($attemptsKey, 'test_breaker_fallback'));

            $after = Lock::acquire($attemptsKey . ':lock', 5, 'test_breaker_lock');
            $this->assertNotNull($after);
            $after->release();
        } finally {
            FallbackInterleavingFileEngine::resetHooks();
            Cache::drop('test_breaker_fallback');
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
     * A probe finish that cannot acquire the transition lock must
     * not silently drop its outcome: the slot is freed and the loss
     * is reported, leaving the circuit half-open but observable.
     *
     * @return void
     */
    public function testOwnerFailureUnderHeldTransitionLockIsReported(): void
    {
        $breaker = $this->breaker('finish-lock-service');
        $breaker->forceOpen();
        DateTime::setTestNow(new DateTime('2026-01-01 00:01:01'));
        $this->assertFalse($breaker->isOpen());
        $this->assertTrue($breaker->isHalfOpen());
        $this->assertTrue($breaker->getRecoveryStrategy()->allowsAttempt($breaker));

        $held = Lock::acquire($breaker->getKey('transition'), 30, 'test_breaker_lock');
        $this->assertNotNull($held);

        $previousLogConfig = Log::getConfig('default');
        Log::drop('default');
        Log::setConfig('default', ['className' => RecordingLogEngine::class]);
        RecordingLogEngine::$records = [];

        try {
            $breaker->recordFailure(new RuntimeException('probe failed'));
        } finally {
            $held->release();
            Log::drop('default');
            if (is_array($previousLogConfig)) {
                Log::setConfig('default', $previousLogConfig);
            }
        }

        $messages = implode("\n", array_column(RecordingLogEngine::$records, 'message'));
        $this->assertNotSame([], RecordingLogEngine::$records);
        $this->assertStringContainsString('transition lock', $messages);
        $this->assertSame(CircuitStateEnum::HalfOpen, $breaker->getState());

        $raw = Lock::acquire($breaker->getKey('probe'), 65, 'test_breaker_lock');
        $this->assertNotNull($raw, 'probe slot was not freed after the reported finish');
        $raw?->release();
    }

    /**
     * A throwing state write during a probe finish must still free
     * the probe slot while the owner is alive: the release runs in
     * a `finally`, token-safely.
     *
     * @return void
     */
    public function testThrowingStateWriteDuringFinishFreesProbeSlot(): void
    {
        Cache::setConfig('test_breaker_finish_race', [
            'className' => InterleavingCacheEngine::class,
            'prefix' => 'test_breaker_finish_race_',
        ]);

        try {
            Configure::write('CrustumQueue.CircuitBreaker.services.finish-throw-service', [
                'threshold' => 50,
                'timeout' => 60,
                'min_requests' => 2,
                'window' => 60,
                'release' => 10,
                'cache_config' => 'test_breaker_finish_race',
                'counters_cache_config' => 'test_breaker_finish_race',
                'lock_config' => 'test_breaker_lock',
            ]);

            $ownerBreaker = new CircuitBreaker('finish-throw-service');
            $ownerBreaker->forceOpen();
            DateTime::setTestNow(new DateTime('2026-01-01 00:01:01'));
            $this->assertFalse($ownerBreaker->isOpen());
            $this->assertTrue($ownerBreaker->isHalfOpen());
            $this->assertTrue($ownerBreaker->getRecoveryStrategy()->allowsAttempt($ownerBreaker));

            InterleavingCacheEngine::resetHooks();
            // recordFailure state read (+1), finish peek (+2): corrupt during +2
            InterleavingCacheEngine::$stateGetHookAt = $this->stateGets('test_breaker_finish_race') + 2;
            $stateKey = $ownerBreaker->getKey('state');
            InterleavingCacheEngine::$onStateGet = static function () use ($stateKey): void {
                Cache::write($stateKey, 123, 'test_breaker_finish_race');
            };

            try {
                $ownerBreaker->recordFailure(new RuntimeException('probe failed'));
                $this->fail('Expected ValueError from the corrupt state read.');
            } catch (ValueError) {
                // expected corrupt-state throw
            }
            InterleavingCacheEngine::resetHooks();
            Cache::delete($stateKey, 'test_breaker_finish_race');

            $raw = Lock::acquire($ownerBreaker->getKey('probe'), 65, 'test_breaker_lock');
            $this->assertNotNull($raw, 'probe slot still held after finish exception (owner still alive)');
            $raw?->release();
        } finally {
            InterleavingCacheEngine::resetHooks();
            Cache::drop('test_breaker_finish_race');
        }
    }

    /**
     * @param string $service Service name
     * @param array<string, mixed> $overrides Service config overrides
     * @return \Crustum\Queue\CircuitBreaker\CircuitBreaker
     */
    protected function timingBreaker(string $service, array $overrides = []): CircuitBreaker
    {
        $services = Configure::read('CrustumQueue.CircuitBreaker.services', []);
        $services[$service] = array_merge([
            'threshold' => 50,
            'timeout' => 30,
            'min_requests' => 2,
            'window' => 300,
            'release' => 10,
            'cache_config' => 'test_breaker', 'counters_cache_config' => 'test_breaker',
            'lock_config' => 'test_breaker_lock',
        ], $overrides);
        Configure::write('CrustumQueue.CircuitBreaker.services', $services);

        return new CircuitBreaker($service);
    }

    /**
     * Trip a breaker open with counted failures and advance it to
     * half-open inside the same 300s window bucket.
     *
     * @param string $service Service name
     * @param array<string, mixed> $overrides Service config overrides
     * @return \Crustum\Queue\CircuitBreaker\CircuitBreaker
     */
    protected function halfOpenBreaker(string $service, array $overrides = []): CircuitBreaker
    {
        $breaker = $this->timingBreaker($service, $overrides);
        $breaker->recordFailure(new RuntimeException('one'));
        $breaker->recordFailure(new RuntimeException('two'));
        $this->assertTrue($breaker->isOpen());

        DateTime::setTestNow(new DateTime('2026-01-01 00:00:31'));
        $this->assertFalse($breaker->isOpen());
        $this->assertTrue($breaker->isHalfOpen());

        return $breaker;
    }

    /**
     * Empty-string cache, counters and lock names are rejected by
     * the constructor instead of throwing on every later operation.
     *
     * @return void
     */
    public function testEmptyCacheCountersAndLockNamesThrow(): void
    {
        $cases = [
            'cache_config' => ['cache_config' => ''],
            'counters_cache_config' => ['counters_cache_config' => ''],
            'lock_config' => ['lock_config' => ''],
        ];
        foreach ($cases as $setting => $overrides) {
            $services = Configure::read('CrustumQueue.CircuitBreaker.services', []);
            $services['empty-names-service'] = array_merge([
                'threshold' => 50,
                'timeout' => 60,
                'min_requests' => 2,
                'window' => 60,
                'release' => 10,
                'cache_config' => 'test_breaker', 'counters_cache_config' => 'test_breaker',
                'lock_config' => 'test_breaker_lock',
            ], $overrides);
            Configure::write('CrustumQueue.CircuitBreaker.services', $services);

            try {
                new CircuitBreaker('empty-names-service');
                $this->fail("Expected InvalidArgumentException for empty {$setting}.");
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString($setting, $exception->getMessage());
            }
        }

        try {
            new CircuitBreaker('empty-names-service', countersCacheConfig: '');
            $this->fail('Expected InvalidArgumentException for empty explicit counters config.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('counters_cache_config', $exception->getMessage());
        }
    }

    /**
     * Non-numeric timeout/probe TTL/release throw instead of
     * silently casting; numeric strings are accepted and a
     * negative release clamps to zero.
     *
     * @return void
     */
    public function testNonNumericTimingSettingsThrowAndNegativeReleaseClamps(): void
    {
        foreach (['timeout', 'probe_lock_ttl', 'release'] as $setting) {
            $services = Configure::read('CrustumQueue.CircuitBreaker.services', []);
            $services['bad-timing-service'] = [
                'threshold' => 50,
                'timeout' => 60,
                'min_requests' => 2,
                'window' => 60,
                'release' => 10,
                'cache_config' => 'test_breaker', 'counters_cache_config' => 'test_breaker',
                'lock_config' => 'test_breaker_lock',
                $setting => 'abc',
            ];
            Configure::write('CrustumQueue.CircuitBreaker.services', $services);

            try {
                new CircuitBreaker('bad-timing-service');
                $this->fail("Expected InvalidArgumentException for non-numeric {$setting}.");
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString($setting, $exception->getMessage());
            }
        }

        $breaker = $this->timingBreaker('numeric-strings-service', [
            'timeout' => '30',
            'probe_lock_ttl' => '90',
            'release' => '-5',
        ]);
        $this->assertSame(0, $breaker->getReleaseDelay());
        $this->assertSame(90, $breaker->getProbeLockTtl());
        $this->assertSame(30, $breaker->getStats()['timeout']);
    }

    /**
     * Explicit `'default'` means unspecified for state and lock but
     * is honoured as the literal counters config name.
     *
     * @return void
     */
    public function testExplicitDefaultSentinelResolution(): void
    {
        $breaker = $this->timingBreaker('sentinel-service');

        $resolved = new CircuitBreaker(
            'sentinel-service',
            cacheConfig: 'default',
            lockConfig: 'default',
            countersCacheConfig: 'default',
        );

        $this->assertSame('test_breaker', $resolved->getCacheConfig());
        $this->assertSame('test_breaker_lock', $resolved->getLockConfig());
        $this->assertSame('default', $resolved->getCountersCacheConfig());
        $this->assertNotSame($breaker->getServiceName(), '');
    }

    /**
     * The plugin self-registers its dedicated lock config (never
     * Cake Lock `'default'`, which stays unregistered), and a
     * service without `lock_config` resolves to the dedicated name
     * and trips instead of throwing at the transition lock.
     *
     * @return void
     */
    public function testPluginRegistersDedicatedLockAndBreakerTrips(): void
    {
        foreach (['default', CircuitBreaker::LOCK_CONFIG] as $name) {
            if (in_array($name, Lock::configured(), true)) {
                Lock::drop($name);
            }
        }
        Lock::setRegistry(new LockRegistry());
        $cacheBefore = Cache::configured();

        try {
            QueuePlugin::registerCircuitBreakerCacheConfigs();
            QueuePlugin::registerCircuitBreakerCacheConfigs();
            QueuePlugin::registerCircuitBreakerLockConfig();

            $this->assertContains(CircuitBreaker::LOCK_CONFIG, Lock::configured());
            $this->assertInstanceOf(FileLockEngine::class, Lock::engine(CircuitBreaker::LOCK_CONFIG));
            $this->assertNotContains('default', Lock::configured());

            Configure::write('CrustumQueue.CircuitBreaker.services.no-host-lock-service', [
                'threshold' => 50,
                'timeout' => 60,
                'min_requests' => 2,
                'window' => 300,
                'release' => 10,
                'cache_config' => 'test_breaker', 'counters_cache_config' => 'test_breaker',
            ]);
            $breaker = new CircuitBreaker('no-host-lock-service');
            $this->assertSame(CircuitBreaker::LOCK_CONFIG, $breaker->getLockConfig());

            $breaker->recordFailure(new RuntimeException('one'));
            $breaker->recordFailure(new RuntimeException('two'));

            $this->assertTrue($breaker->isOpen());
        } finally {
            foreach ([CircuitBreaker::LOCK_CONFIG, 'default'] as $name) {
                if (in_array($name, Lock::configured(), true)) {
                    Lock::drop($name);
                }
            }
            Lock::setRegistry(new LockRegistry());
            foreach (Cache::configured() as $config) {
                if (!in_array($config, $cacheBefore, true)) {
                    Cache::drop($config);
                }
            }
        }
    }

    /**
     * A host-preconfigured dedicated lock config is never
     * overwritten by plugin registration.
     *
     * @return void
     */
    public function testPluginRegistrationKeepsHostDedicatedLockConfig(): void
    {
        if (in_array(CircuitBreaker::LOCK_CONFIG, Lock::configured(), true)) {
            Lock::drop(CircuitBreaker::LOCK_CONFIG);
        }
        Lock::setRegistry(new LockRegistry());
        Lock::setConfig(CircuitBreaker::LOCK_CONFIG, [
            'className' => FileLockEngine::class,
            'path' => TMP . 'locks_host_dedicated_test' . DS,
            'prefix' => 'host_dedicated_',
        ]);

        try {
            QueuePlugin::registerCircuitBreakerLockConfig();

            $config = Lock::getConfig(CircuitBreaker::LOCK_CONFIG);
            $this->assertIsArray($config);
            $this->assertSame('host_dedicated_', $config['prefix'] ?? null);
        } finally {
            if (in_array(CircuitBreaker::LOCK_CONFIG, Lock::configured(), true)) {
                Lock::drop(CircuitBreaker::LOCK_CONFIG);
            }
            Lock::setRegistry(new LockRegistry());
        }
    }

    /**
     * Owned counted half-open failure: attempts and failures both
     * increment by exactly one and the circuit reopens.
     *
     * @return void
     */
    public function testHalfOpenOwnedCountedFailureCountsAttemptAndFailure(): void
    {
        $breaker = $this->halfOpenBreaker('half-owned-counted');
        $this->assertTrue($breaker->getRecoveryStrategy()->allowsAttempt($breaker));

        $breaker->recordFailure(new RuntimeException('probe failed'));

        $stats = $breaker->getStats();
        $this->assertSame(3, $stats['attempts']);
        $this->assertSame(3, $stats['failures']);
        $this->assertSame('open', $stats['state']);
    }

    /**
     * Stale counted half-open failure after takeover: attempts
     * increment by one, failures do not, and the circuit stays
     * half-open under the successor.
     *
     * @return void
     */
    public function testHalfOpenStaleCountedFailureCountsAttemptOnly(): void
    {
        $breaker = $this->halfOpenBreaker('half-stale-counted');
        $this->assertTrue($breaker->getRecoveryStrategy()->allowsAttempt($breaker));

        DateTime::setTestNow(new DateTime('2026-01-01 00:02:07'));
        $successor = new CircuitBreaker('half-stale-counted');
        $this->assertTrue($successor->getRecoveryStrategy()->allowsAttempt($successor));

        $breaker->recordFailure(new RuntimeException('stale probe failed'));

        $stats = $breaker->getStats();
        $this->assertSame(3, $stats['attempts']);
        $this->assertSame(2, $stats['failures']);
        $this->assertSame('half_open', $stats['state']);

        $successor->recordSuccess();
        $this->assertTrue($successor->isClosed());
    }

    /**
     * Exempt half-open failure: attempts increment by one, failures
     * do not, the circuit stays half-open, and the slot is freed.
     *
     * @return void
     */
    public function testHalfOpenExemptFailureCountsAttemptOnlyAndFreesSlot(): void
    {
        $breaker = $this->halfOpenBreaker('half-exempt-counted');
        $this->assertTrue($breaker->getRecoveryStrategy()->allowsAttempt($breaker));

        $exempt = HttpResponseException::fromResponse(
            new ClientResponse(['HTTP/1.1 429 Too Many Requests'], ''),
        );
        $breaker->recordFailure($exempt);

        $stats = $breaker->getStats();
        $this->assertSame(3, $stats['attempts']);
        $this->assertSame(2, $stats['failures']);
        $this->assertSame('half_open', $stats['state']);

        $raw = Lock::acquire($breaker->getKey('probe'), 65, 'test_breaker_lock');
        $this->assertNotNull($raw, 'probe slot was not freed after exempt finish');
        $raw->release();
    }

    /**
     * A counting error during an exempt half-open failure propagates
     * after the probe finish frees the slot and clears the token.
     *
     * @return void
     */
    public function testHalfOpenExemptCountingErrorFreesProbeSlot(): void
    {
        Cache::setConfig('test_breaker_throwing', [
            'className' => ThrowingIncrementCacheEngine::class,
            'prefix' => 'test_breaker_throwing_',
        ]);

        try {
            $breaker = $this->halfOpenBreaker('half-exempt-throwing-count', [
                'cache_config' => 'test_breaker_throwing',
                'counters_cache_config' => 'test_breaker_throwing',
            ]);
            $this->assertTrue($breaker->getRecoveryStrategy()->allowsAttempt($breaker));

            $exempt = HttpResponseException::fromResponse(
                new ClientResponse(['HTTP/1.1 429 Too Many Requests'], ''),
            );

            ThrowingIncrementCacheEngine::$failIncrement = true;
            try {
                $breaker->recordFailure($exempt);
                $this->fail('Expected RuntimeException.');
            } catch (RuntimeException $runtimeException) {
                $this->assertSame('cache increment failed', $runtimeException->getMessage());
            } finally {
                ThrowingIncrementCacheEngine::$failIncrement = false;
            }

            $this->assertSame('half_open', $breaker->getStats()['state']);
            $this->assertNull(
                Cache::read($breaker->getKey('probe-acquired-at'), 'test_breaker_throwing'),
                'probe token record remained after exempt counting error',
            );
            $raw = Lock::acquire($breaker->getKey('probe'), 65, 'test_breaker_lock');
            $this->assertNotNull($raw, 'probe slot remained held after exempt counting error');
            $raw->release();
        } finally {
            ThrowingIncrementCacheEngine::$failIncrement = false;
            Cache::drop('test_breaker_throwing');
        }
    }

    /**
     * Probe success: attempts increment by one, failures do not,
     * and the circuit closes.
     *
     * @return void
     */
    public function testHalfOpenSuccessCountsAttemptOnly(): void
    {
        $breaker = $this->halfOpenBreaker('half-success-counted');
        $this->assertTrue($breaker->getRecoveryStrategy()->allowsAttempt($breaker));

        $breaker->recordSuccess();

        $stats = $breaker->getStats();
        $this->assertSame(3, $stats['attempts']);
        $this->assertSame(2, $stats['failures']);
        $this->assertSame('closed', $stats['state']);
    }

    /**
     * A throwing classifier on a probe failure is reported and the
     * failure counts fail-closed: the finish runs, the circuit
     * reopens, and the slot frees while the shared strategy
     * instance is still alive (no destructor rescue).
     *
     * @return void
     */
    public function testThrowingClassifierFailsClosedAndFreesProbeSlot(): void
    {
        $strategy = new SingleProbeStrategy();
        $breaker = $this->timingBreaker('throwing-classifier-state', [
            'failure_classifier' => new ThrowingFailureClassifier(),
            'recovery_strategy' => $strategy,
        ]);
        $this->assertSame($strategy, $breaker->getRecoveryStrategy());

        $breaker->forceOpen();
        DateTime::setTestNow(new DateTime('2026-01-01 00:00:31'));
        $this->assertFalse($breaker->isOpen());
        $this->assertTrue($breaker->isHalfOpen());
        $this->assertTrue($strategy->allowsAttempt($breaker));

        $breaker->recordFailure(new RuntimeException('job failed'));

        $this->assertTrue($breaker->isOpen());
        $raw = Lock::acquire($breaker->getKey('probe'), 65, 'test_breaker_lock');
        $this->assertNotNull($raw, 'probe slot still held after throwing classifier (strategy still alive)');
        $raw->release();
    }

    /**
     * A `releaseProbe()` that throws after releasing must not lose
     * the opened event for the transition already written, and the
     * slot is free afterwards.
     *
     * @return void
     */
    public function testThrowingReleaseProbeStillDispatchesOpenedEventOnce(): void
    {
        $breaker = $this->timingBreaker('throwing-release-state', [
            'recovery_strategy' => ThrowingReleaseProbeStrategy::class,
        ]);
        $breaker->forceOpen();
        DateTime::setTestNow(new DateTime('2026-01-01 00:00:31'));
        $this->assertFalse($breaker->isOpen());
        $this->assertTrue($breaker->isHalfOpen());
        $this->assertTrue($breaker->getRecoveryStrategy()->allowsAttempt($breaker));

        $opened = 0;
        $listener = static function () use (&$opened): void {
            $opened++;
        };
        EventManager::instance()->on('Crustum/Queue.CircuitBreaker.opened', $listener);

        try {
            $breaker->recordFailure(new RuntimeException('probe failed'));
        } catch (Throwable $throwable) {
            $this->fail('Throwing releaseProbe escaped: ' . $throwable->getMessage());
        } finally {
            EventManager::instance()->off('Crustum/Queue.CircuitBreaker.opened', $listener);
        }

        $this->assertSame(1, $opened);
        $this->assertTrue($breaker->isOpen());
        $raw = Lock::acquire($breaker->getKey('probe'), 65, 'test_breaker_lock');
        $this->assertNotNull($raw, 'probe slot was not freed by the throwing release');
        $raw->release();
    }
}

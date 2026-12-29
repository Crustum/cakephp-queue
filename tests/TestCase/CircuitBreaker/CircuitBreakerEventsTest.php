<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\CircuitBreaker;

use Cake\Cache\Cache;
use Cake\Core\Configure;
use Cake\Event\EventManager;
use Cake\I18n\DateTime;
use Cake\Lock\Lock;
use Cake\Lock\LockRegistry;
use Cake\Log\Log;
use Cake\TestSuite\TestCase;
use Crustum\Queue\CircuitBreaker\CircuitBreaker;
use RuntimeException;

/**
 * Circuit Breaker Events Test Case
 */
class CircuitBreakerEventsTest extends TestCase
{
    /**
     * @var list<string>
     */
    protected array $seen = [];

    /**
     * @var list<object>
     */
    protected array $events = [];

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        Cache::setConfig('test_breaker_events', CircuitTestEngines::cacheConfig('test_breaker_events_'));
        Lock::setConfig('test_breaker_events_lock', CircuitTestEngines::lockConfig('breaker_events_', TMP . 'locks_breaker_events_test' . DS));
        DateTime::setTestNow(new DateTime('2026-01-01 00:00:00'));

        $this->seen = [];
        $this->events = [];
        EventManager::instance()->on(
            'Crustum/Queue.CircuitBreaker.opened',
            function ($event): void {
                $this->seen[] = 'opened:' . $event->getData('service');
                $this->events[] = $event;
            },
        );
        EventManager::instance()->on(
            'Crustum/Queue.CircuitBreaker.half_open',
            function ($event): void {
                $this->seen[] = 'half_open:' . $event->getData('service');
                $this->events[] = $event;
            },
        );
        EventManager::instance()->on(
            'Crustum/Queue.CircuitBreaker.closed',
            function ($event): void {
                $this->seen[] = 'closed:' . $event->getData('service');
                $this->events[] = $event;
            },
        );
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        EventManager::instance()->off('Crustum/Queue.CircuitBreaker.opened');
        EventManager::instance()->off('Crustum/Queue.CircuitBreaker.half_open');
        EventManager::instance()->off('Crustum/Queue.CircuitBreaker.closed');
        DateTime::setTestNow();
        Cache::drop('test_breaker_events');
        Lock::drop('test_breaker_events_lock');
        Lock::setRegistry(new LockRegistry());
        Configure::delete('CrustumQueue.CircuitBreaker');
        parent::tearDown();
    }

    /**
     * @return void
     */
    public function testTransitionsEmitEvents(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker.services', [
            'stripe-events' => [
                'threshold' => 50,
                'timeout' => 60,
                'min_requests' => 2,
                'window' => 60,
                'release' => 10,
                'cache_config' => 'test_breaker_events', 'counters_cache_config' => 'test_breaker_events',
                'lock_config' => 'test_breaker_events_lock',
            ],
        ]);

        $breaker = new CircuitBreaker('stripe-events');

        $breaker->recordFailure(new RuntimeException('one'));
        $breaker->recordFailure(new RuntimeException('two'));

        $this->assertContains('opened:stripe-events', $this->seen);

        DateTime::setTestNow(new DateTime('2026-01-01 00:02:00'));
        $breaker->isOpen();

        $this->assertContains('half_open:stripe-events', $this->seen);

        $breaker->recordSuccess();

        $this->assertContains('closed:stripe-events', $this->seen);

        $opened = $this->events[0];
        $this->assertSame('stripe-events', $opened->getData('service'));
        $this->assertSame(100.0, $opened->getData('failure_rate'));
        $this->assertSame(2, $opened->getData('attempts'));
        $this->assertSame(2, $opened->getData('failures'));
        $this->assertInstanceOf(CircuitBreaker::class, $opened->getSubject());
    }

    /**
     * @param string $service Service name
     * @param int $minRequests Minimum requests
     * @return \Crustum\Queue\CircuitBreaker\CircuitBreaker
     */
    protected function breakerFor(string $service, int $minRequests = 2): CircuitBreaker
    {
        Configure::write("CrustumQueue.CircuitBreaker.services.{$service}", [
            'threshold' => 50,
            'timeout' => 60,
            'min_requests' => $minRequests,
            'window' => 60,
            'release' => 10,
            'cache_config' => 'test_breaker_events', 'counters_cache_config' => 'test_breaker_events',
            'lock_config' => 'test_breaker_events_lock',
        ]);

        return new CircuitBreaker($service);
    }

    /**
     * @param string $prefix Seen entry prefix
     * @return int
     */
    protected function seenCount(string $prefix): int
    {
        $count = 0;
        foreach ($this->seen as $entry) {
            if (str_starts_with($entry, $prefix)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @return void
     */
    public function testOpenedPayloadWithMixedOutcomes(): void
    {
        $breaker = $this->breakerFor('stripe-events-mixed', 10);

        for ($i = 0; $i < 4; $i++) {
            $breaker->recordSuccess();
        }
        for ($i = 0; $i < 6; $i++) {
            $breaker->recordFailure(new RuntimeException('boom'));
        }

        $opened = $this->events[array_key_last($this->events)];
        $this->assertSame('stripe-events-mixed', $opened->getData('service'));
        $this->assertSame(60.0, $opened->getData('failure_rate'));
        $this->assertSame(10, $opened->getData('attempts'));
        $this->assertSame(6, $opened->getData('failures'));
        $this->assertSame('stripe-events-mixed', $opened->service);
        $this->assertSame(60.0, $opened->failureRate);
        $this->assertSame(10, $opened->attempts);
        $this->assertSame(6, $opened->failures);
    }

    /**
     * @return void
     */
    public function testNoRedispatchWhenAlreadyOpen(): void
    {
        $breaker = $this->breakerFor('stripe-events');

        for ($i = 0; $i < 2; $i++) {
            $breaker->recordFailure(new RuntimeException('boom'));
        }
        for ($i = 0; $i < 5; $i++) {
            $breaker->recordFailure(new RuntimeException('boom'));
        }

        $this->assertSame(1, $this->seenCount('opened:'));
    }

    /**
     * @return void
     */
    public function testProbeFailureReopensWithPayload(): void
    {
        $breaker = $this->breakerFor('stripe-events');
        for ($i = 0; $i < 2; $i++) {
            $breaker->recordFailure(new RuntimeException('boom'));
        }

        DateTime::setTestNow(new DateTime('2026-01-01 00:02:00'));
        $this->assertFalse($breaker->isOpen());
        $this->assertTrue($breaker->isHalfOpen());

        $breaker->recordFailure(new RuntimeException('probe failed'));

        $this->assertSame(2, $this->seenCount('opened:'));
        $opened = $this->events[array_key_last($this->events)];
        $this->assertSame(100.0, $opened->getData('failure_rate'));
        $this->assertSame(1, $opened->getData('attempts'));
        $this->assertSame(1, $opened->getData('failures'));
    }

    /**
     * @return void
     */
    public function testThrowingOpenedListenerDoesNotEscape(): void
    {
        $breaker = $this->breakerFor('stripe-events');

        $thrower = static function (): never {
            throw new RuntimeException('listener down');
        };
        EventManager::instance()->on('Crustum/Queue.CircuitBreaker.opened', $thrower);

        $previousLogConfig = Log::getConfig('default');
        Log::drop('default');
        Log::setConfig('default', ['className' => RecordingLogEngine::class]);
        RecordingLogEngine::$records = [];

        try {
            $breaker->forceOpen();
            $this->assertTrue($breaker->isOpen());
        } finally {
            EventManager::instance()->off('Crustum/Queue.CircuitBreaker.opened', $thrower);
            Log::drop('default');
            if (is_array($previousLogConfig)) {
                Log::setConfig('default', $previousLogConfig);
            }
        }

        $this->assertNotSame([], RecordingLogEngine::$records);
        $this->assertSame('error', RecordingLogEngine::$records[0]['level']);
        $this->assertStringContainsString('listener down', RecordingLogEngine::$records[0]['message']);
    }

    /**
     * Internal failures are also dispatched on the error event, so hosts
     * can observe them beyond the default log.
     *
     * @return void
     */
    public function testThrowingListenerDispatchesErrorEvent(): void
    {
        $breaker = $this->breakerFor('stripe-events');

        $thrower = static function (): never {
            throw new RuntimeException('listener down');
        };
        EventManager::instance()->on('Crustum/Queue.CircuitBreaker.opened', $thrower);

        $errors = [];
        $onError = static function ($event) use (&$errors): void {
            $errors[] = $event;
        };
        EventManager::instance()->on('Crustum/Queue.CircuitBreaker.error', $onError);

        try {
            $breaker->forceOpen();
            $this->assertTrue($breaker->isOpen());
        } finally {
            EventManager::instance()->off('Crustum/Queue.CircuitBreaker.opened', $thrower);
            EventManager::instance()->off('Crustum/Queue.CircuitBreaker.error', $onError);
        }

        $this->assertNotSame([], $errors);
        $this->assertStringContainsString('listener down', (string)$errors[0]->getData('exception')->getMessage());
    }

    /**
     * @return void
     */
    public function testProbeLockReleasedWhenOpenedListenerThrows(): void
    {
        $breaker = $this->breakerFor('stripe-events');
        $breaker->forceOpen();
        DateTime::setTestNow(new DateTime('2026-01-01 00:02:00'));
        $this->assertFalse($breaker->isOpen());

        $this->assertTrue($breaker->getRecoveryStrategy()->allowsAttempt($breaker));

        $thrower = static function (): never {
            throw new RuntimeException('listener down');
        };
        EventManager::instance()->on('Crustum/Queue.CircuitBreaker.opened', $thrower);

        try {
            $breaker->recordFailure(new RuntimeException('probe failed'));
            $this->assertTrue($breaker->isOpen());
        } finally {
            EventManager::instance()->off('Crustum/Queue.CircuitBreaker.opened', $thrower);
        }

        $lock = Lock::acquire($breaker->getKey('probe'), 5, 'test_breaker_events_lock');
        $this->assertNotNull($lock);
        $lock->release();
    }

    /**
     * @return void
     */
    public function testProbeLockReleasedWhenListenerAndReporterThrow(): void
    {
        $breaker = $this->breakerFor('stripe-events');
        $breaker->forceOpen();
        DateTime::setTestNow(new DateTime('2026-01-01 00:02:00'));
        $this->assertFalse($breaker->isOpen());

        $this->assertTrue($breaker->getRecoveryStrategy()->allowsAttempt($breaker));

        $thrower = static function (): never {
            throw new RuntimeException('listener down');
        };
        EventManager::instance()->on('Crustum/Queue.CircuitBreaker.opened', $thrower);

        $previousLogConfig = Log::getConfig('default');
        Log::drop('default');
        Log::setConfig('default', ['className' => ThrowingLogEngine::class]);

        try {
            $breaker->recordFailure(new RuntimeException('probe failed'));
            $this->assertTrue($breaker->isOpen());
        } finally {
            EventManager::instance()->off('Crustum/Queue.CircuitBreaker.opened', $thrower);
            Log::drop('default');
            if (is_array($previousLogConfig)) {
                Log::setConfig('default', $previousLogConfig);
            }
        }

        $lock = Lock::acquire($breaker->getKey('probe'), 5, 'test_breaker_events_lock');
        $this->assertNotNull($lock);
        $lock->release();
    }
}

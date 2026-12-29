<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\CircuitBreaker;

use Cake\Cache\Cache;
use Cake\Container\Container;
use Cake\Core\Configure;
use Cake\Event\Event;
use Cake\I18n\DateTime;
use Cake\Lock\Lock;
use Cake\Lock\LockRegistry;
use Cake\Queue\Job\Message;
use Cake\TestSuite\TestCase;
use Crustum\Queue\CircuitBreaker\CircuitBreaker;
use Crustum\Queue\CircuitBreaker\Contract\JobAwareRecoveryStrategyInterface;
use Crustum\Queue\CircuitBreaker\HeldJob;
use Crustum\Queue\CircuitBreaker\Listener\ClearFailedProbeCandidateListener;
use Crustum\Queue\CircuitBreaker\Strategy\OldestJobProbeStrategy;
use Crustum\Queue\ContainerRegistry;
use Crustum\Queue\Test\TestCase\Job\ExampleFailingJob;
use Crustum\Queue\Test\TestCase\Middleware\MiddlewareTestTrait;
use RuntimeException;

/**
 * Clear Failed Probe Candidate Listener Test Case
 *
 * Listener scenarios: the elected candidate is
 * cleared when its job fails for good; services without the oldest-job
 * strategy (or with another job-aware strategy) are left untouched; a
 * broken service entry never lets an exception escape or blocks others.
 */
class ClearFailedProbeCandidateListenerTest extends TestCase
{
    use MiddlewareTestTrait;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        Cache::setConfig('test_breaker_listener', CircuitTestEngines::cacheConfig('test_breaker_listener_'));
        Lock::setConfig('test_breaker_listener_lock', CircuitTestEngines::lockConfig('breaker_listener_', TMP . 'locks_breaker_listener_test' . DS));
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        Cache::drop('test_breaker_listener');
        Lock::drop('test_breaker_listener_lock');
        Lock::setRegistry(new LockRegistry());
        Configure::delete('CrustumQueue.CircuitBreaker');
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
            'cache_config' => 'test_breaker_listener', 'counters_cache_config' => 'test_breaker_listener',
            'lock_config' => 'test_breaker_listener_lock',
        ];
        Configure::write("CrustumQueue.CircuitBreaker.services.{$service}", $overrides + $base);

        $breaker = new CircuitBreaker($service);
        for ($i = 0; $i < 2; $i++) {
            $breaker->recordFailure(new RuntimeException('boom'));
        }
        $this->assertTrue($breaker->isOpen());

        return $breaker;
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
            ['uuid' => $uuid, 'created_at' => 1000, 'name' => 'ExampleFailingJob', 'expires_at' => $expiresAt],
            'test_breaker_listener',
        );
        Cache::write(
            "circuit-breaker:probe-candidate:{$uuid}",
            ['service' => $service, 'expires_at' => $expiresAt],
            'test_breaker_listener',
        );
    }

    /**
     * @param \Cake\Queue\Job\Message $message Job message
     * @return \Cake\Event\Event<object>
     */
    protected function failedEvent(Message $message): Event
    {
        return new Event('Consumption.LimitAttemptsExtension.failed', $message);
    }

    /**
     * @return \Cake\Queue\Job\Message
     */
    protected function jobMessage(): Message
    {
        return $this->buildMiddlewareMessage(
            ExampleFailingJob::class,
            ['id' => 1],
            false,
            ['_uniqueId' => 'job-older', '_dispatchedAt' => 1000],
        );
    }

    /**
     * @return void
     */
    public function testClearsCandidateWhenJobFailsForGood(): void
    {
        $breaker = $this->serviceBreaker('listener-service', [
            'recovery_strategy' => OldestJobProbeStrategy::class,
        ]);

        $message = $this->jobMessage();
        $held = HeldJob::fromMessage($message);
        $this->assertInstanceOf(HeldJob::class, $held);

        $strategy = new OldestJobProbeStrategy();
        $strategy->observeHeldJob($breaker, $held);
        $this->assertNotNull($breaker->getStats()['probe_candidate']);
        $this->assertSame(
            'listener-service',
            OldestJobProbeStrategy::serviceForJob('circuit-breaker', $held->uuid, 'test_breaker_listener'),
        );

        (new ClearFailedProbeCandidateListener())->handle($this->failedEvent($message));

        $this->assertNull($breaker->getStats()['probe_candidate']);
        $this->assertNull(
            OldestJobProbeStrategy::serviceForJob('circuit-breaker', $held->uuid, 'test_breaker_listener'),
        );
    }

    /**
     * @return void
     */
    public function testLeavesCacheAloneWhenNoServiceUsesOldest(): void
    {
        $this->serviceBreaker('plain-service');

        $message = $this->jobMessage();
        $held = HeldJob::fromMessage($message);
        $this->assertInstanceOf(HeldJob::class, $held);

        $this->seedCandidate('plain-service', $held->uuid);

        (new ClearFailedProbeCandidateListener())->handle($this->failedEvent($message));

        $breaker = new CircuitBreaker('plain-service');
        $this->assertNotNull(Cache::read($breaker->getKey('probe-candidate'), 'test_breaker_listener'));
        $this->assertSame(
            'plain-service',
            OldestJobProbeStrategy::serviceForJob('circuit-breaker', $held->uuid, 'test_breaker_listener'),
        );
    }

    /**
     * @return void
     */
    public function testDoesNotApplyToOtherJobAwareStrategy(): void
    {
        $other = new class implements JobAwareRecoveryStrategyInterface {
            /**
             * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
             * @param \Crustum\Queue\CircuitBreaker\HeldJob $job Held job
             * @return void
             */
            public function observeHeldJob(CircuitBreaker $breaker, HeldJob $job): void
            {
            }

            /**
             * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
             * @param \Crustum\Queue\CircuitBreaker\HeldJob $job Held job
             * @return bool
             */
            public function allowsAttemptFor(CircuitBreaker $breaker, HeldJob $job): bool
            {
                return false;
            }

            /**
             * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
             * @return array{uuid: string, created_at: int, name: string}|null
             */
            public function candidate(CircuitBreaker $breaker): ?array
            {
                return null;
            }

            /**
             * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
             * @return void
             */
            public function forgetCandidate(CircuitBreaker $breaker): void
            {
            }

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

        $this->serviceBreaker('other-service', [
            'recovery_strategy' => $other,
        ]);

        $message = $this->jobMessage();
        $held = HeldJob::fromMessage($message);
        $this->assertInstanceOf(HeldJob::class, $held);

        $this->seedCandidate('other-service', $held->uuid);

        (new ClearFailedProbeCandidateListener())->handle($this->failedEvent($message));

        $breaker = new CircuitBreaker('other-service');
        $this->assertNotNull(Cache::read($breaker->getKey('probe-candidate'), 'test_breaker_listener'));
        $this->assertSame(
            'other-service',
            OldestJobProbeStrategy::serviceForJob('circuit-breaker', $held->uuid, 'test_breaker_listener'),
        );
    }

    /**
     * @return void
     */
    public function testBrokenServiceDoesNotEscapeOrBlockOthers(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker.services.broken-service', [
            'threshold' => 50,
            'timeout' => 60,
            'min_requests' => 2,
            'window' => 60,
            'release' => 10,
            'recovery_strategy' => OldestJobProbeStrategy::class,
            'cache_config' => 'missing_listener_config', 'counters_cache_config' => 'missing_listener_config',
            'lock_config' => 'test_breaker_listener_lock',
        ]);
        $breaker = $this->serviceBreaker('listener-service', [
            'recovery_strategy' => OldestJobProbeStrategy::class,
        ]);

        $message = $this->jobMessage();
        $held = HeldJob::fromMessage($message);
        $this->assertInstanceOf(HeldJob::class, $held);

        $strategy = new OldestJobProbeStrategy();
        $strategy->observeHeldJob($breaker, $held);
        $this->assertNotNull($breaker->getStats()['probe_candidate']);

        (new ClearFailedProbeCandidateListener())->handle($this->failedEvent($message));

        $this->assertNull($breaker->getStats()['probe_candidate']);
    }

    /**
     * A candidate job that turns out invalid (unresolvable callable)
     * never returns through the middleware either; the listener clears
     * its election from the invalid sink too.
     *
     * @return void
     */
    public function testClearsCandidateWhenJobInvalid(): void
    {
        $breaker = $this->serviceBreaker('invalid-service', [
            'recovery_strategy' => OldestJobProbeStrategy::class,
        ]);

        $message = $this->jobMessage();
        $held = HeldJob::fromMessage($message);
        $this->assertInstanceOf(HeldJob::class, $held);

        $strategy = new OldestJobProbeStrategy();
        $strategy->observeHeldJob($breaker, $held);
        $this->assertNotNull($breaker->getStats()['probe_candidate']);

        $listener = new ClearFailedProbeCandidateListener();
        $this->assertArrayHasKey('Processor.message.invalid', $listener->implementedEvents());
        $listener->handle(new Event('Processor.message.invalid', $message));

        $this->assertNull($breaker->getStats()['probe_candidate']);
    }

    /**
     * @return void
     */
    public function testUnconstructableServiceDoesNotBlockOthers(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker.services.broken-classifier', [
            'threshold' => 50,
            'timeout' => 60,
            'min_requests' => 2,
            'window' => 60,
            'release' => 10,
            'recovery_strategy' => OldestJobProbeStrategy::class,
            'failure_classifier' => 'Missing\\ClassifierClass',
            'cache_config' => 'test_breaker_listener', 'counters_cache_config' => 'test_breaker_listener',
            'lock_config' => 'test_breaker_listener_lock',
        ]);
        $breaker = $this->serviceBreaker('listener-service', [
            'recovery_strategy' => OldestJobProbeStrategy::class,
        ]);

        $message = $this->jobMessage();
        $held = HeldJob::fromMessage($message);
        $this->assertInstanceOf(HeldJob::class, $held);

        $strategy = new OldestJobProbeStrategy();
        $strategy->observeHeldJob($breaker, $held);
        $this->assertNotNull($breaker->getStats()['probe_candidate']);

        (new ClearFailedProbeCandidateListener())->handle($this->failedEvent($message));

        $this->assertNull($breaker->getStats()['probe_candidate']);
    }

    /**
     * The same job can be elected under two stacked oldest-job
     * services at once (the single-valued reverse lookup only ever
     * points at one of them): a for-good failure clears the election
     * from every service where the job is the candidate.
     *
     * @return void
     */
    public function testClearsCandidateFromEveryElectedService(): void
    {
        $first = $this->serviceBreaker('multi-first-service', [
            'recovery_strategy' => OldestJobProbeStrategy::class,
        ]);
        $second = $this->serviceBreaker('multi-second-service', [
            'recovery_strategy' => OldestJobProbeStrategy::class,
        ]);

        $message = $this->jobMessage();
        $held = HeldJob::fromMessage($message);
        $this->assertInstanceOf(HeldJob::class, $held);

        $strategy = new OldestJobProbeStrategy();
        $strategy->observeHeldJob($first, $held);
        $strategy->observeHeldJob($second, $held);
        $this->assertNotNull($first->getStats()['probe_candidate']);
        $this->assertNotNull($second->getStats()['probe_candidate']);

        (new ClearFailedProbeCandidateListener())->handle($this->failedEvent($message));

        $this->assertNull($first->getStats()['probe_candidate']);
        $this->assertNull($second->getStats()['probe_candidate']);
    }

    /**
     * A container id resolving to the oldest-job strategy receives
     * the same candidate clearing as a class-string configuration.
     *
     * @return void
     */
    public function testClearsCandidateForContainerResolvedOldestStrategy(): void
    {
        $oldest = new OldestJobProbeStrategy();
        $container = new Container();
        $container->addShared('test-oldest-alias', static fn(): object => $oldest);
        ContainerRegistry::setInstance($container);

        try {
            $breaker = $this->serviceBreaker('listener-alias-service', [
                'recovery_strategy' => 'test-oldest-alias',
            ]);
            $this->assertSame($oldest, $breaker->getRecoveryStrategy());

            $message = $this->jobMessage();
            $held = HeldJob::fromMessage($message);
            $this->assertInstanceOf(HeldJob::class, $held);

            $oldest->observeHeldJob($breaker, $held);
            $this->assertNotNull($breaker->getStats()['probe_candidate']);

            (new ClearFailedProbeCandidateListener())->handle($this->failedEvent($message));

            $this->assertNull((new CircuitBreaker('listener-alias-service'))->getStats()['probe_candidate']);
        } finally {
            ContainerRegistry::clear();
        }
    }
}

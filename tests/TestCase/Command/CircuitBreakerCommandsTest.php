<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\Command;

use Cake\Cache\Cache;
use Cake\Console\ConsoleIo;
use Cake\Console\TestSuite\StubConsoleOutput;
use Cake\Core\Configure;
use Cake\Event\EventManager;
use Cake\I18n\DateTime;
use Cake\Lock\Lock;
use Cake\Lock\LockRegistry;
use Cake\TestSuite\TestCase;
use Crustum\Queue\CircuitBreaker\CircuitBreaker;
use Crustum\Queue\CircuitBreaker\CircuitStateEnum;
use Crustum\Queue\CircuitBreaker\HeldJob;
use Crustum\Queue\CircuitBreaker\Strategy\OldestJobProbeStrategy;
use Crustum\Queue\Command\CircuitBreakerCloseCommand;
use Crustum\Queue\Command\CircuitBreakerOpenCommand;
use Crustum\Queue\Command\CircuitBreakerResetCommand;
use Crustum\Queue\Command\CircuitBreakerStatusCommand;
use Crustum\Queue\Test\TestCase\CircuitBreaker\CircuitTestEngines;
use Crustum\Queue\Test\TestCase\CircuitBreaker\InterleavingCacheEngine;
use RuntimeException;
use stdClass;

/**
 * Circuit Breaker Commands Test Case
 */
class CircuitBreakerCommandsTest extends TestCase
{
    /**
     * @var \Cake\Console\TestSuite\StubConsoleOutput
     */
    protected StubConsoleOutput $out;

    /**
     * @var \Cake\Console\TestSuite\StubConsoleOutput
     */
    protected StubConsoleOutput $err;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        Cache::setConfig('test_breaker_cmd', CircuitTestEngines::cacheConfig('test_breaker_cmd_'));
        Lock::setConfig('test_breaker_cmd_lock', CircuitTestEngines::lockConfig('breaker_cmd_', TMP . 'locks_breaker_cmd_test' . DS));
        Configure::write('CrustumQueue.CircuitBreaker.services', [
            'stripe-cmd' => [
                'threshold' => 50,
                'timeout' => 60,
                'min_requests' => 2,
                'cache_config' => 'test_breaker_cmd', 'counters_cache_config' => 'test_breaker_cmd',
                'lock_config' => 'test_breaker_cmd_lock',
            ],
        ]);

        $this->out = new StubConsoleOutput();
        $this->err = new StubConsoleOutput();
        DateTime::setTestNow(new DateTime('2026-01-01 00:00:00'));
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        DateTime::setTestNow();
        Cache::drop('test_breaker_cmd');
        Lock::drop('test_breaker_cmd_lock');
        Lock::setRegistry(new LockRegistry());
        Configure::delete('CrustumQueue.CircuitBreaker');
        parent::tearDown();
    }

    /**
     * @param list<string> $argv Command argv
     * @return \Cake\Console\ConsoleIo
     */
    protected function io(array $argv = []): ConsoleIo
    {
        $this->out->clear();
        $this->err->clear();

        return new ConsoleIo($this->out, $this->err);
    }

    /**
     * @return void
     */
    public function testOpenCloseReset(): void
    {
        $open = new CircuitBreakerOpenCommand();
        $code = $open->run(['stripe-cmd'], $this->io());
        $this->assertSame(0, $code);
        $this->assertStringContainsString('manually opened', implode("\n", $this->out->messages()));

        $breaker = new CircuitBreaker(
            'stripe-cmd',
            cacheConfig: 'test_breaker_cmd',
            lockConfig: 'test_breaker_cmd_lock',
            countersCacheConfig: 'test_breaker_cmd',
        );
        $this->assertTrue($breaker->isOpen());

        $close = new CircuitBreakerCloseCommand();
        $code = $close->run(['stripe-cmd'], $this->io());
        $this->assertSame(0, $code);
        $this->assertTrue($breaker->isClosed());

        $open->run(['stripe-cmd'], $this->io());
        $reset = new CircuitBreakerResetCommand();
        $code = $reset->run(['stripe-cmd'], $this->io());
        $this->assertSame(0, $code);
        $this->assertTrue($breaker->isClosed());
    }

    /**
     * @return void
     */
    public function testStatusTableAndJson(): void
    {
        $status = new CircuitBreakerStatusCommand();

        $code = $status->run(['stripe-cmd'], $this->io());
        $this->assertSame(0, $code);
        $this->assertStringContainsString('stripe-cmd', implode("\n", $this->out->messages()));

        $code = $status->run(['stripe-cmd', '--json'], $this->io());
        $this->assertSame(0, $code);
        $output = implode("\n", $this->out->messages());
        $this->assertStringContainsString('stripe-cmd', $output);

        $decoded = json_decode($output, true);
        $this->assertIsArray($decoded);
        $this->assertSame('stripe-cmd', $decoded['services'][0]['service']);
        $this->assertArrayHasKey('state_history', $decoded['services'][0]);
        $this->assertTrue($decoded['circuit_breaker_enabled']);
        $this->assertArrayHasKey('timestamp', $decoded);
    }

    /**
     * @return void
     */
    public function testUnknownServiceWarns(): void
    {
        $status = new CircuitBreakerStatusCommand();
        $code = $status->run(['missing'], $this->io());
        $this->assertSame(CircuitBreakerStatusCommand::CODE_ERROR, $code);
        $this->assertStringContainsString(
            "Service 'missing' is not configured in config/crustum_queue.php",
            implode("\n", $this->err->messages()),
        );
    }

    /**
     * @param string $name Service name
     * @param array<string, mixed> $overrides Service config overrides
     * @return void
     */
    protected function addService(string $name, array $overrides = []): void
    {
        $base = [
            'threshold' => 50,
            'timeout' => 60,
            'min_requests' => 2,
            'cache_config' => 'test_breaker_cmd', 'counters_cache_config' => 'test_breaker_cmd',
            'lock_config' => 'test_breaker_cmd_lock',
        ];
        $services = Configure::read('CrustumQueue.CircuitBreaker.services', []);
        $services[$name] = $overrides + $base;
        Configure::write('CrustumQueue.CircuitBreaker.services', $services);
    }

    /**
     * @param string $service Service name
     * @return \Crustum\Queue\CircuitBreaker\CircuitBreaker
     */
    protected function tripOpen(string $service): CircuitBreaker
    {
        $breaker = new CircuitBreaker($service);
        for ($i = 0; $i < 2; $i++) {
            $breaker->recordFailure(new RuntimeException('boom'));
        }
        $this->assertTrue($breaker->isOpen());

        return $breaker;
    }

    /**
     * While a state transition holds the transition lock, close and
     * reset commands fail loudly instead of reporting success on a
     * circuit whose state did not change.
     *
     * @return void
     */
    public function testCloseAndResetFailWhileTransitionLockHeld(): void
    {
        $breaker = $this->tripOpen('stripe-cmd');
        $held = Lock::acquire($breaker->getKey('transition'), 5, 'test_breaker_cmd_lock');
        $this->assertNotNull($held);

        try {
            $code = (new CircuitBreakerCloseCommand())->run(['stripe-cmd'], $this->io());
            $this->assertSame(CircuitBreakerCloseCommand::CODE_ERROR, $code);
            $this->assertStringContainsString(
                'could not be closed',
                implode("\n", $this->err->messages()),
            );
            $this->assertTrue($breaker->isOpen());

            $code = (new CircuitBreakerResetCommand())->run(['stripe-cmd'], $this->io());
            $this->assertSame(CircuitBreakerResetCommand::CODE_ERROR, $code);
            $this->assertTrue($breaker->isOpen());
        } finally {
            $held->release();
        }
    }

    /**
     * @return void
     */
    public function testUnknownServiceWarnsForAllCommands(): void
    {
        $expected = "Service 'missing' is not configured in config/crustum_queue.php";

        $code = (new CircuitBreakerResetCommand())->run(['missing'], $this->io());
        $this->assertSame(CircuitBreakerResetCommand::CODE_ERROR, $code);
        $this->assertStringContainsString($expected, implode("\n", $this->err->messages()));

        $code = (new CircuitBreakerOpenCommand())->run(['missing'], $this->io());
        $this->assertSame(CircuitBreakerOpenCommand::CODE_ERROR, $code);
        $this->assertStringContainsString($expected, implode("\n", $this->err->messages()));

        $code = (new CircuitBreakerCloseCommand())->run(['missing'], $this->io());
        $this->assertSame(CircuitBreakerCloseCommand::CODE_ERROR, $code);
        $this->assertStringContainsString($expected, implode("\n", $this->err->messages()));
    }

    /**
     * @return void
     */
    public function testWarnsWhenNoServicesConfigured(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker.services', []);

        (new CircuitBreakerStatusCommand())->run([], $this->io());
        $this->assertStringContainsString(
            'No services configured in config/crustum_queue.php',
            implode("\n", $this->err->messages()),
        );

        (new CircuitBreakerResetCommand())->run([], $this->io());
        $this->assertStringContainsString(
            'No services configured in config/crustum_queue.php',
            implode("\n", $this->err->messages()),
        );
    }

    /**
     * Status with `--json` and no configured services emits an
     * empty JSON payload on stdout.
     *
     * @return void
     */
    public function testStatusJsonWithNoServicesEmitsEmptyPayload(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker.services', []);

        $code = (new CircuitBreakerStatusCommand())->run(['--json'], $this->io());

        $this->assertSame(0, $code);
        $decoded = json_decode(implode("\n", $this->out->messages()), true);
        $this->assertIsArray($decoded);
        $this->assertSame([], $decoded['services']);
        $this->assertTrue($decoded['circuit_breaker_enabled']);
        $this->assertArrayHasKey('timestamp', $decoded);
    }

    /**
     * Status with `--json` and an invalid UTF-8 service name emits
     * a parseable JSON error payload.
     *
     * @return void
     */
    public function testStatusJsonWithInvalidUtf8ServiceEmitsErrorPayload(): void
    {
        $code = (new CircuitBreakerStatusCommand())->run(["\xFF\xFEsvc", '--json'], $this->io());

        $this->assertSame(CircuitBreakerStatusCommand::CODE_ERROR, $code);
        $decoded = json_decode(implode("\n", $this->out->messages()), true);
        $this->assertIsArray($decoded);
        $this->assertSame([], $decoded['services']);
        $this->assertStringContainsString('is not configured', (string)($decoded['error'] ?? ''));
    }

    /**
     * @return void
     */
    public function testResetAllServices(): void
    {
        $this->addService('mailgun-cmd');
        $stripe = $this->tripOpen('stripe-cmd');
        $mailgun = $this->tripOpen('mailgun-cmd');

        $code = (new CircuitBreakerResetCommand())->run([], $this->io());

        $this->assertSame(0, $code);
        $this->assertTrue($stripe->isClosed());
        $this->assertTrue($mailgun->isClosed());
        $output = implode("\n", $this->out->messages());
        $this->assertStringContainsString('stripe-cmd has been reset', $output);
        $this->assertStringContainsString('mailgun-cmd has been reset', $output);
    }

    /**
     * Reset-all reports a failing service and resets the healthy
     * services after it.
     *
     * @return void
     */
    public function testResetAllContinuesAfterFailure(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker.services', [
            'broken-reset-cmd' => [
                'threshold' => 50,
                'timeout' => 60,
                'min_requests' => 2,
                'cache_config' => 'missing_cmd_cache',
                'counters_cache_config' => 'missing_cmd_cache',
                'lock_config' => 'test_breaker_cmd_lock',
            ],
            'good-reset-cmd' => [
                'threshold' => 50,
                'timeout' => 60,
                'min_requests' => 2,
                'cache_config' => 'test_breaker_cmd',
                'counters_cache_config' => 'test_breaker_cmd',
                'lock_config' => 'test_breaker_cmd_lock',
            ],
        ]);

        $good = new CircuitBreaker('good-reset-cmd');
        $good->forceOpen();
        $this->assertTrue($good->isOpen());

        $code = (new CircuitBreakerResetCommand())->run([], $this->io());

        $this->assertSame(CircuitBreakerResetCommand::CODE_ERROR, $code);
        $this->assertStringContainsString(
            'missing_cmd_cache',
            implode("\n", $this->err->messages()),
        );
        $this->assertStringContainsString(
            'good-reset-cmd has been reset',
            implode("\n", $this->out->messages()),
        );
        $this->assertTrue($good->isClosed());
    }

    /**
     * @return void
     */
    public function testAlreadyOpenAndClosedMessages(): void
    {
        $open = new CircuitBreakerOpenCommand();
        $open->run(['stripe-cmd'], $this->io());
        $open->run(['stripe-cmd'], $this->io());
        $this->assertStringContainsString(
            'Circuit breaker for stripe-cmd was already open.',
            implode("\n", $this->out->messages()),
        );

        $close = new CircuitBreakerCloseCommand();
        $close->run(['stripe-cmd'], $this->io());
        $close->run(['stripe-cmd'], $this->io());
        $this->assertStringContainsString(
            'Circuit breaker for stripe-cmd was already closed.',
            implode("\n", $this->out->messages()),
        );
    }

    /**
     * @return void
     */
    public function testOpenCloseEventsDispatchedOnce(): void
    {
        $opened = 0;
        $closed = 0;
        $openedService = null;
        $closedService = null;
        $onOpened = static function ($event) use (&$opened, &$openedService): void {
            $opened++;
            $openedService = $event->getData('service');
        };
        $onClosed = static function ($event) use (&$closed, &$closedService): void {
            $closed++;
            $closedService = $event->getData('service');
        };
        EventManager::instance()->on('Crustum/Queue.CircuitBreaker.opened', $onOpened);
        EventManager::instance()->on('Crustum/Queue.CircuitBreaker.closed', $onClosed);

        try {
            $open = new CircuitBreakerOpenCommand();
            $open->run(['stripe-cmd'], $this->io());
            $open->run(['stripe-cmd'], $this->io());
            $this->assertSame(1, $opened);

            $close = new CircuitBreakerCloseCommand();
            $close->run(['stripe-cmd'], $this->io());
            $close->run(['stripe-cmd'], $this->io());
            $this->assertSame(1, $closed);
            $this->assertSame('stripe-cmd', $openedService);
            $this->assertSame('stripe-cmd', $closedService);
        } finally {
            EventManager::instance()->off('Crustum/Queue.CircuitBreaker.opened', $onOpened);
            EventManager::instance()->off('Crustum/Queue.CircuitBreaker.closed', $onClosed);
        }
    }

    /**
     * @return void
     */
    public function testManualOpenRecoversAfterTimeout(): void
    {
        (new CircuitBreakerOpenCommand())->run(['stripe-cmd'], $this->io());

        $breaker = new CircuitBreaker('stripe-cmd');
        $this->assertTrue($breaker->isOpen());

        DateTime::setTestNow(new DateTime('2026-01-01 00:01:01'));

        $this->assertFalse($breaker->isOpen());
        $this->assertTrue($breaker->isHalfOpen());
    }

    /**
     * @return void
     */
    public function testCloseClearsOpenedAt(): void
    {
        $breaker = $this->tripOpen('stripe-cmd');
        $this->assertNotNull($breaker->getStats()['opened_at']);

        (new CircuitBreakerCloseCommand())->run(['stripe-cmd'], $this->io());

        $this->assertNull((new CircuitBreaker('stripe-cmd'))->getStats()['opened_at']);
    }

    /**
     * @return void
     */
    public function testStatusJsonSingleServiceOnly(): void
    {
        $this->addService('mailgun-cmd');

        $code = (new CircuitBreakerStatusCommand())->run(['stripe-cmd', '--json'], $this->io());

        $this->assertSame(0, $code);
        $decoded = json_decode(implode("\n", $this->out->messages()), true);
        $this->assertIsArray($decoded);
        $this->assertCount(1, $decoded['services']);
        $this->assertSame('stripe-cmd', $decoded['services'][0]['service']);
        $this->assertSame(50, $decoded['services'][0]['threshold']);
    }

    /**
     * @return void
     */
    public function testStatusShowsProbeCandidate(): void
    {
        $this->addService('probe-cmd-service', [
            'recovery_strategy' => OldestJobProbeStrategy::class,
        ]);

        $breaker = new CircuitBreaker('probe-cmd-service');
        $breaker->forceOpen();
        Cache::write(
            $breaker->getKey('probe-candidate'),
            [
                'uuid' => 'abc-123',
                'created_at' => DateTime::now()->getTimestamp() - 30,
                'name' => 'App\\Jobs\\ChargeCustomer',
                'expires_at' => DateTime::now()->getTimestamp() + 3600,
            ],
            'test_breaker_cmd',
        );

        $status = new CircuitBreakerStatusCommand();
        $status->run(['probe-cmd-service'], $this->io());
        $table = implode("\n", $this->out->messages());
        $this->assertStringContainsString('ChargeCustomer (30s old)', $table);

        $status->run(['probe-cmd-service', '--json'], $this->io());
        $decoded = json_decode(implode("\n", $this->out->messages()), true);
        $this->assertIsArray($decoded);
        $this->assertSame('abc-123', $decoded['services'][0]['probe_candidate']['uuid']);
        $this->assertSame('App\\Jobs\\ChargeCustomer', $decoded['services'][0]['probe_candidate']['name']);
    }

    /**
     * @return void
     */
    public function testCloseClearsElectedProbeCandidate(): void
    {
        $this->addService('close-clears-service', [
            'recovery_strategy' => OldestJobProbeStrategy::class,
        ]);

        $breaker = new CircuitBreaker('close-clears-service');
        $breaker->forceOpen();
        $this->assertTrue($breaker->isOpen());

        $strategy = new OldestJobProbeStrategy();
        $strategy->observeHeldJob($breaker, new HeldJob('cmd-probe-job', 1000, 'App\\Jobs\\ChargeCustomer'));
        $this->assertNotNull($strategy->candidate($breaker));
        $this->assertSame(
            'close-clears-service',
            OldestJobProbeStrategy::serviceForJob('circuit-breaker', 'cmd-probe-job', 'test_breaker_cmd'),
        );

        $close = new CircuitBreakerCloseCommand();
        $code = $close->run(['close-clears-service'], $this->io());

        $this->assertSame(0, $code);
        $this->assertNull($strategy->candidate($breaker));
        $this->assertNull(
            OldestJobProbeStrategy::serviceForJob('circuit-breaker', 'cmd-probe-job', 'test_breaker_cmd'),
        );
    }

    /**
     * Close under a held transition lock: when an in-flight open
     * transition completes during the command's state recheck, the
     * command must report the lock failure instead of a false
     * "already closed" success.
     *
     * @return void
     */
    public function testCloseDoesNotFalseSucceedWhenOpenCompletesDuringRecheck(): void
    {
        Cache::setConfig('test_breaker_cmd_race', [
            'className' => InterleavingCacheEngine::class,
            'prefix' => 'test_breaker_cmd_race_',
        ]);

        try {
            $this->addService('stripe-race-cmd', [
                'cache_config' => 'test_breaker_cmd_race',
                'counters_cache_config' => 'test_breaker_cmd_race',
            ]);

            $breaker = new CircuitBreaker('stripe-race-cmd');

            $held = Lock::acquire($breaker->getKey('transition'), 30, 'test_breaker_cmd_lock');
            $this->assertNotNull($held);

            InterleavingCacheEngine::resetHooks();
            InterleavingCacheEngine::$stateGetHookAt = 2;
            InterleavingCacheEngine::$onStateGet = static function () use ($breaker): void {
                Cache::write(
                    $breaker->getKey('state'),
                    CircuitStateEnum::Open->value,
                    'test_breaker_cmd_race',
                );
            };

            try {
                $code = (new CircuitBreakerCloseCommand())->run(['stripe-race-cmd'], $this->io());
            } finally {
                InterleavingCacheEngine::resetHooks();
                $held->release();
            }

            $this->assertSame(CircuitBreakerCloseCommand::CODE_ERROR, $code);
            $this->assertStringContainsString(
                'could not be closed',
                implode("\n", $this->err->messages()),
            );
            $this->assertStringNotContainsString(
                'already closed',
                implode("\n", $this->out->messages()),
            );
        } finally {
            InterleavingCacheEngine::resetHooks();
            Cache::drop('test_breaker_cmd_race');
        }
    }

    /**
     * Status for one healthy service must not be blocked by a sibling
     * service whose breaker cannot even be constructed.
     *
     * @return void
     */
    public function testStatusForHealthyServiceWithBrokenSibling(): void
    {
        $this->addService('broken-cmd-service', [
            'failure_classifier' => new stdClass(),
        ]);

        $code = (new CircuitBreakerStatusCommand())->run(['stripe-cmd', '--json'], $this->io());
        $this->assertSame(CircuitBreakerStatusCommand::CODE_SUCCESS, $code);
        $decoded = json_decode(implode("\n", $this->out->messages()), true);
        $this->assertIsArray($decoded);
        $this->assertSame('stripe-cmd', $decoded['services'][0]['service']);
        $this->assertSame('closed', $decoded['services'][0]['state']);

        $code = (new CircuitBreakerStatusCommand())->run(['--json'], $this->io());
        $this->assertSame(CircuitBreakerStatusCommand::CODE_SUCCESS, $code);
        $decoded = json_decode(implode("\n", $this->out->messages()), true);
        $this->assertIsArray($decoded);
        $states = [];
        foreach ($decoded['services'] as $row) {
            $states[(string)$row['service']] = (string)$row['state'];
        }
        $this->assertSame('closed', $states['stripe-cmd'] ?? null);
        $this->assertSame('error', $states['broken-cmd-service'] ?? null);
    }

    /**
     * A contained error row renders distinctly in the status table
     * (error state plus its message) instead of generic zeros.
     *
     * @return void
     */
    public function testStatusTableShowsErrorRowForBrokenService(): void
    {
        $this->addService('broken-table-service', [
            'failure_classifier' => new stdClass(),
        ]);

        $code = (new CircuitBreakerStatusCommand())->run(['broken-table-service'], $this->io());

        $this->assertSame(CircuitBreakerStatusCommand::CODE_SUCCESS, $code);
        $table = implode("\n", $this->out->messages());
        $this->assertStringContainsString('broken-table-service', $table);
        $this->assertStringContainsString('ERROR', $table);
        $this->assertStringContainsString('failure_classifier', $table);
    }

    /**
     * Open/close/reset contain a broken service (unresolvable
     * failure classifier) the way status does: an error on stderr
     * and `CODE_ERROR`, with no escaped exception.
     *
     * @return void
     */
    public function testOpenCloseResetContainBrokenClassifier(): void
    {
        $this->addService('broken-classifier-cmd', [
            'failure_classifier' => 'Missing\\ClassifierClass',
        ]);

        foreach (
            [
                new CircuitBreakerOpenCommand(),
                new CircuitBreakerCloseCommand(),
                new CircuitBreakerResetCommand(),
            ] as $command
        ) {
            $code = $command->run(['broken-classifier-cmd'], $this->io());
            $this->assertSame(CircuitBreakerOpenCommand::CODE_ERROR, $code);
            $this->assertStringContainsString(
                'failure_classifier',
                implode("\n", $this->err->messages()),
            );
        }
    }

    /**
     * Open contains a service whose lock (or cache) config is
     * missing instead of letting the exception escape `run()`.
     *
     * @return void
     */
    public function testOpenContainsMissingLockAndCacheConfigs(): void
    {
        $this->addService('missing-lock-cmd', [
            'lock_config' => 'missing_cmd_lock_xyz',
        ]);

        $code = (new CircuitBreakerOpenCommand())->run(['missing-lock-cmd'], $this->io());
        $this->assertSame(CircuitBreakerOpenCommand::CODE_ERROR, $code);
        $this->assertStringContainsString(
            'missing_cmd_lock_xyz',
            implode("\n", $this->err->messages()),
        );

        $this->addService('missing-cache-cmd', [
            'cache_config' => 'missing_cmd_cache_xyz',
            'counters_cache_config' => 'missing_cmd_cache_xyz',
        ]);

        $code = (new CircuitBreakerOpenCommand())->run(['missing-cache-cmd'], $this->io());
        $this->assertSame(CircuitBreakerOpenCommand::CODE_ERROR, $code);
        $this->assertStringContainsString(
            'missing_cmd_cache_xyz',
            implode("\n", $this->err->messages()),
        );
    }

    /**
     * Reset also contains construction `InvalidArgumentException`s
     * (empty config names, non-numeric settings) instead of only
     * catching the transition-lock `RuntimeException`.
     *
     * @return void
     */
    public function testResetContainsConstructionFailures(): void
    {
        $this->addService('empty-cache-cmd', [
            'cache_config' => '',
        ]);

        $code = (new CircuitBreakerResetCommand())->run(['empty-cache-cmd'], $this->io());
        $this->assertSame(CircuitBreakerResetCommand::CODE_ERROR, $code);
        $this->assertStringContainsString(
            'cache_config',
            implode("\n", $this->err->messages()),
        );
    }

    /**
     * Status with `--json` for an unknown service emits a
     * parseable JSON error payload on stdout.
     *
     * @return void
     */
    public function testStatusJsonUnknownServiceEmitsJsonErrorPayload(): void
    {
        $code = (new CircuitBreakerStatusCommand())->run(['missing', '--json'], $this->io());

        $this->assertSame(CircuitBreakerStatusCommand::CODE_ERROR, $code);
        $decoded = json_decode(implode("\n", $this->out->messages()), true);
        $this->assertIsArray($decoded);
        $this->assertSame([], $decoded['services']);
        $this->assertStringContainsString(
            "Service 'missing' is not configured",
            (string)($decoded['error'] ?? ''),
        );
    }
}

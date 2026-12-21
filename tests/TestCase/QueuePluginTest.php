<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase;

use Cake\Cache\Cache;
use Cake\Cache\Engine\ArrayEngine;
use Cake\Console\CommandCollection;
use Cake\Core\Configure;
use Cake\Core\Plugin;
use Cake\Event\EventManager;
use Cake\TestSuite\TestCase;
use Closure;
use Crustum\Queue\CircuitBreaker\CircuitBreaker;
use Crustum\Queue\CircuitBreaker\Listener\ClearFailedProbeCandidateListener;
use Crustum\Queue\Command\CircuitBreakerCheckCommand;
use Crustum\Queue\Command\CircuitBreakerCloseCommand;
use Crustum\Queue\Command\CircuitBreakerOpenCommand;
use Crustum\Queue\Command\CircuitBreakerResetCommand;
use Crustum\Queue\Command\CircuitBreakerStatusCommand;
use Crustum\Queue\ContainerRegistry;
use Crustum\Queue\Debug\WorkerRecorder;
use Crustum\Queue\Job\ConfigurableInterface;
use Crustum\Queue\Job\DispatchableInterface;
use Crustum\Queue\Job\DispatchableTrait;
use Crustum\Queue\Job\SyncSuppressibleInterface;
use Crustum\Queue\Job\TaggableInterface;
use Crustum\Queue\Manifest\QueueManifest;
use Crustum\Queue\QueuePlugin;
use Crustum\Queue\Sync\SyncDispatchListener;
use Crustum\Queue\Sync\SyncJobRunner;
use ReflectionFunction;
use TestApp\Application;

/**
 * QueuePlugin load smoke test.
 */
class QueuePluginTest extends TestCase
{
    /**
     * @return void
     */
    protected function tearDown(): void
    {
        ContainerRegistry::clear();
        Configure::write('CrustumQueue', [
            'sync' => false,
            'syncOnly' => [],
        ]);
        parent::tearDown();
    }

    /**
     * Count listeners of a given class registered on an event.
     *
     * @param string $event Event name
     * @param string $class Listener class
     * @return int
     */
    protected function listenerCount(string $event, string $class): int
    {
        $found = 0;
        foreach (EventManager::instance()->listeners($event) as $listener) {
            $callable = $listener['callable'] ?? null;
            $target = null;
            if (is_array($callable)) {
                $target = $callable[0] ?? null;
            } elseif ($callable instanceof Closure) {
                $target = (new ReflectionFunction($callable))->getClosureThis();
            }
            if ($target instanceof $class) {
                $found++;
            }
        }

        return $found;
    }

    /**
     * Remove every listener of a given class registered on an event.
     *
     * @param string $event Event name
     * @param string $class Listener class
     * @return void
     */
    protected function removeListenersOf(string $event, string $class): void
    {
        $manager = EventManager::instance();
        foreach ($manager->listeners($event) as $listener) {
            $callable = $listener['callable'] ?? null;
            $target = null;
            if (is_array($callable)) {
                $target = $callable[0] ?? null;
            } elseif ($callable instanceof Closure) {
                $target = (new ReflectionFunction($callable))->getClosureThis();
            }
            if ($target instanceof $class) {
                $manager->off($target);
            }
        }
    }

    /**
     * @return void
     */
    public function testPluginIsLoadable(): void
    {
        $this->assertTrue(Plugin::isLoaded('Crustum/Queue') || class_exists(QueuePlugin::class));
        $this->assertTrue(interface_exists(DispatchableInterface::class));
        $this->assertTrue(interface_exists(ConfigurableInterface::class));
        $this->assertTrue(interface_exists(TaggableInterface::class));
        $this->assertTrue(interface_exists(SyncSuppressibleInterface::class));
        $this->assertTrue(trait_exists(DispatchableTrait::class));
        $this->assertTrue(class_exists(SyncJobRunner::class));
    }

    /**
     * Plugin carries no hard manifest contract; the standalone provider publishes config.
     *
     * @return void
     */
    public function testUsesStandaloneManifestProvider(): void
    {
        $this->assertFalse(method_exists(QueuePlugin::class, 'manifest'));
        $manifest = QueueManifest::manifest();
        $this->assertNotEmpty($manifest);

        $sources = array_column($manifest, 'source');
        $this->assertTrue(array_any(
            $sources,
            static fn(mixed $source): bool => is_string($source) && str_ends_with(
                str_replace('\\', '/', $source),
                'config/crustum_queue.php',
            ),
        ));
    }

    /**
     * @return void
     */
    public function testBootstrapLoadsPluginConfigWhenMissing(): void
    {
        Configure::delete('CrustumQueue');
        $this->assertFalse(Configure::check('CrustumQueue'));

        $plugin = new QueuePlugin();
        $plugin->bootstrap(new Application(CONFIG));

        $this->assertTrue(Configure::check('CrustumQueue'));
        $this->assertFalse((bool)Configure::read('CrustumQueue.sync'));
        $this->assertSame([], Configure::read('CrustumQueue.syncOnly'));
    }

    /**
     * @return void
     */
    public function testConsoleRegistersCircuitBreakerCommands(): void
    {
        $plugin = new QueuePlugin();
        $commands = $plugin->console(new CommandCollection());

        $this->assertTrue($commands->has(CircuitBreakerStatusCommand::defaultName()));
        $this->assertTrue($commands->has(CircuitBreakerCheckCommand::defaultName()));
        $this->assertTrue($commands->has(CircuitBreakerResetCommand::defaultName()));
        $this->assertTrue($commands->has(CircuitBreakerOpenCommand::defaultName()));
        $this->assertTrue($commands->has(CircuitBreakerCloseCommand::defaultName()));
    }

    /**
     * The plugin registers no worker command: parked unique locks are
     * handled by the park-aware client through `clientClass`, and the
     * vendor `queue worker` stays untouched.
     *
     * @return void
     */
    public function testConsoleDoesNotRegisterWorkerCommand(): void
    {
        $plugin = new QueuePlugin();
        $commands = $plugin->console(new CommandCollection());

        $this->assertFalse($commands->has('queue worker'));
    }

    /**
     * The plugin registers the default breaker cache configs: a long
     * lived state store and a finite counters store whose duration
     * bounds expired window buckets.
     *
     * @return void
     */
    public function testRegisterCircuitBreakerCacheConfigsRegistersPluginDefaults(): void
    {
        foreach ([CircuitBreaker::CACHE_CONFIG, CircuitBreaker::COUNTERS_CACHE_CONFIG] as $config) {
            if (in_array($config, Cache::configured(), true)) {
                Cache::drop($config);
            }
        }

        try {
            QueuePlugin::registerCircuitBreakerCacheConfigs();
            QueuePlugin::registerCircuitBreakerCacheConfigs();

            $this->assertTrue(in_array(CircuitBreaker::CACHE_CONFIG, Cache::configured(), true));
            $this->assertTrue(in_array(CircuitBreaker::COUNTERS_CACHE_CONFIG, Cache::configured(), true));
            $this->assertSame(86400, Cache::pool(CircuitBreaker::CACHE_CONFIG)->getConfig('duration'));
            $this->assertSame(3600, Cache::pool(CircuitBreaker::COUNTERS_CACHE_CONFIG)->getConfig('duration'));
        } finally {
            foreach ([CircuitBreaker::CACHE_CONFIG, CircuitBreaker::COUNTERS_CACHE_CONFIG] as $config) {
                if (in_array($config, Cache::configured(), true)) {
                    Cache::drop($config);
                }
            }
        }
    }

    /**
     * Host-defined breaker cache configs (for example Redis stores)
     * are kept as they are.
     *
     * @return void
     */
    public function testRegisterCircuitBreakerCacheConfigsKeepsHostDefinitions(): void
    {
        Cache::setConfig(CircuitBreaker::CACHE_CONFIG, [
            'className' => ArrayEngine::class,
            'prefix' => 'host_breaker_state_',
        ]);
        Cache::setConfig(CircuitBreaker::COUNTERS_CACHE_CONFIG, [
            'className' => ArrayEngine::class,
            'prefix' => 'host_breaker_counters_',
        ]);

        try {
            QueuePlugin::registerCircuitBreakerCacheConfigs();

            $this->assertInstanceOf(ArrayEngine::class, Cache::pool(CircuitBreaker::CACHE_CONFIG));
            $this->assertInstanceOf(ArrayEngine::class, Cache::pool(CircuitBreaker::COUNTERS_CACHE_CONFIG));
        } finally {
            Cache::drop(CircuitBreaker::CACHE_CONFIG);
            Cache::drop(CircuitBreaker::COUNTERS_CACHE_CONFIG);
        }
    }

    /**
     * @return void
     */
    public function testBootstrapRegistersFailedProbeCandidateListenerOnce(): void
    {
        $plugin = new QueuePlugin();
        $plugin->bootstrap(new Application(CONFIG));
        QueuePlugin::registerFailedProbeListener();

        $found = 0;
        foreach (EventManager::instance()->listeners('Consumption.LimitAttemptsExtension.failed') as $listener) {
            $callable = $listener['callable'] ?? null;
            $target = null;
            if (is_array($callable)) {
                $target = $callable[0] ?? null;
            } elseif ($callable instanceof Closure) {
                $target = (new ReflectionFunction($callable))->getClosureThis();
            }
            if ($target instanceof ClearFailedProbeCandidateListener) {
                $found++;
            }
        }

        $this->assertSame(1, $found);
    }

    /**
     * @return void
     */
    public function testRegisterSyncListenerIsIdempotent(): void
    {
        Configure::write('CrustumQueue.sync', true);
        try {
            QueuePlugin::registerSyncListener();
            QueuePlugin::registerSyncListener();

            $this->assertSame(1, $this->listenerCount('Crustum/Queue.Job.pending', SyncDispatchListener::class));
        } finally {
            $this->removeListenersOf('Crustum/Queue.Job.pending', SyncDispatchListener::class);
        }
    }

    /**
     * @return void
     */
    public function testRegisterWorkerRecorderIsIdempotent(): void
    {
        try {
            QueuePlugin::registerWorkerRecorder();
            QueuePlugin::registerWorkerRecorder();

            $this->assertSame(1, $this->listenerCount('Processor.message.start', WorkerRecorder::class));
        } finally {
            $this->removeListenersOf('Processor.message.start', WorkerRecorder::class);
        }
    }

    /**
     * A container built before plugin bootstrap (an application declaring
     * `eventListeners()` builds it during its own bootstrap) must still be
     * captured through the plugin `services()` hook.
     *
     * @return void
     */
    public function testContainerCapturedWhenBuiltBeforePluginBootstrap(): void
    {
        $app = new Application(CONFIG);
        $plugin = new QueuePlugin();
        $app->addPlugin($plugin);

        $container = $app->getContainer();
        $plugin->bootstrap($app);

        $this->assertSame($container, ContainerRegistry::getInstance());
    }

    /**
     * @return void
     */
    public function testContainerCapturedWhenBuiltAfterPluginBootstrap(): void
    {
        $app = new Application(CONFIG);
        $plugin = new QueuePlugin();
        $app->addPlugin($plugin);

        $plugin->bootstrap($app);
        $container = $app->getContainer();

        $this->assertSame($container, ContainerRegistry::getInstance());
    }

    /**
     * @return void
     */
    public function testBootstrapFillsMissingCircuitBreakerConfigSection(): void
    {
        Configure::write('CrustumQueue', ['sync' => false]);

        $plugin = new QueuePlugin();
        $plugin->bootstrap(new Application(CONFIG));

        $this->assertFalse((bool)Configure::read('CrustumQueue.sync'));
        $this->assertTrue((bool)Configure::read('CrustumQueue.CircuitBreaker.enabled'));
        $this->assertSame(50, Configure::read('CrustumQueue.CircuitBreaker.default_threshold'));
    }
}

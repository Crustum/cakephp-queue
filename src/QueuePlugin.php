<?php
declare(strict_types=1);

namespace Crustum\Queue;

use Cake\Cache\Cache;
use Cake\Cache\Engine\FileEngine;
use Cake\Console\CommandCollection;
use Cake\Container\ContainerInterface;
use Cake\Core\BasePlugin;
use Cake\Core\Configure;
use Cake\Core\ContainerApplicationInterface;
use Cake\Core\PluginApplicationInterface;
use Cake\Event\EventManager;
use Cake\Lock\Engine\FileLockEngine;
use Cake\Lock\Lock;
use Closure;
use Crustum\Queue\CircuitBreaker\CircuitBreaker;
use Crustum\Queue\CircuitBreaker\Listener\ClearFailedProbeCandidateListener;
use Crustum\Queue\Command\CircuitBreakerCheckCommand;
use Crustum\Queue\Command\CircuitBreakerCloseCommand;
use Crustum\Queue\Command\CircuitBreakerOpenCommand;
use Crustum\Queue\Command\CircuitBreakerResetCommand;
use Crustum\Queue\Command\CircuitBreakerStatusCommand;
use Crustum\Queue\Debug\WorkerRecorder;
use Crustum\Queue\Sync\SyncDispatchListener;
use Crustum\Queue\Sync\SyncModeResolver;
use Override;
use ReflectionFunction;

/**
 * Crustum Queue — Dispatchable / Configurable / Taggable job helpers.
 */
class QueuePlugin extends BasePlugin
{
    /**
     * @var string|null
     */
    protected ?string $name = 'Crustum/Queue';

    /**
     * @var bool
     */
    protected bool $bootstrapEnabled = true;

    /**
     * @var bool
     */
    protected bool $consoleEnabled = true;

    /**
     * @var bool
     */
    protected bool $middlewareEnabled = false;

    /**
     * @var bool
     */
    protected bool $routesEnabled = true;

    /**
     * @param \Cake\Core\PluginApplicationInterface $app Application
     * @return void
     */
    #[Override]
    public function bootstrap(PluginApplicationInterface $app): void
    {
        parent::bootstrap($app);

        if (!Configure::check('CrustumQueue')) {
            if (file_exists(CONFIG . 'crustum_queue.php')) {
                Configure::load('crustum_queue', 'default');
            } elseif (file_exists($this->getConfigPath() . 'crustum_queue.php')) {
                Configure::load('Crustum/Queue.crustum_queue', 'default', false);
            }
        } elseif (!Configure::check('CrustumQueue.CircuitBreaker')) {
            $configFile = file_exists(CONFIG . 'crustum_queue.php')
                ? CONFIG . 'crustum_queue.php'
                : $this->getConfigPath() . 'crustum_queue.php';
            if (file_exists($configFile)) {
                $defaults = require $configFile;
                $circuitBreaker = is_array($defaults) ? ($defaults['CrustumQueue']['CircuitBreaker'] ?? null) : null;
                if (is_array($circuitBreaker)) {
                    Configure::write('CrustumQueue.CircuitBreaker', $circuitBreaker);
                }
            }
        }

        if ($app instanceof ContainerApplicationInterface) {
            $app->getEventManager()->on('Application.buildContainer', function ($event): void {
                $container = $event->getData('container');
                if ($container instanceof ContainerInterface) {
                    ContainerRegistry::setInstance($container);
                }
            });
        }

        self::registerAttributeCache();
        self::registerCircuitBreakerCacheConfigs();
        self::registerCircuitBreakerLockConfig();
        self::registerSyncListener();
        self::registerFailedProbeListener();
        self::registerWorkerRecorder();

        $descriptions = (array)Configure::read('DebugBar.inspectorDescriptions');
        $descriptions['Queue'] ??= 'Pushed jobs and worker executions with status.';
        Configure::write('DebugBar.inspectorDescriptions', $descriptions);
    }

    /**
     * Capture the application container while it is built.
     *
     * Plugin `services()` hooks run inside `buildContainer()` before the
     * `Application.buildContainer` event is dispatched, so this capture
     * is deterministic regardless of bootstrap order: an application that
     * declares `eventListeners()` builds its container during its own
     * bootstrap, before plugin bootstrap registers the event listener.
     * The bootstrap listener stays as a fallback for containers replaced
     * through the event result.
     *
     * @param \Cake\Container\ContainerInterface $container Application container
     * @return void
     */
    #[Override]
    public function services(ContainerInterface $container): void
    {
        ContainerRegistry::setInstance($container);
    }

    /**
     * Add console commands for the plugin.
     *
     * @param \Cake\Console\CommandCollection $commands The command collection to update
     * @return \Cake\Console\CommandCollection
     */
    #[Override]
    public function console(CommandCollection $commands): CommandCollection
    {
        return $commands
            ->add(CircuitBreakerStatusCommand::defaultName(), CircuitBreakerStatusCommand::class)
            ->add(CircuitBreakerCheckCommand::defaultName(), CircuitBreakerCheckCommand::class)
            ->add(CircuitBreakerResetCommand::defaultName(), CircuitBreakerResetCommand::class)
            ->add(CircuitBreakerOpenCommand::defaultName(), CircuitBreakerOpenCommand::class)
            ->add(CircuitBreakerCloseCommand::defaultName(), CircuitBreakerCloseCommand::class);
    }

    /**
     * Ensure the attribute-resolver cache config exists (self-registering plugin).
     *
     * CommandBus scans #[Handles] job attributes; the scan result is cached via
     * Cake Cache. The plugin registers its own `_queue_attributes_` config if the
     * host has not already provided one, so no manual app setup is required.
     *
     * @return void
     */
    public static function registerAttributeCache(): void
    {
        if (in_array(CommandBus::ATTRIBUTES_CACHE, Cache::configured(), true)) {
            return;
        }

        Cache::setConfig(CommandBus::ATTRIBUTES_CACHE, [
            'className' => FileEngine::class,
            'prefix' => 'queue_attributes_',
            'path' => CACHE . 'persistent' . DS,
            'serialize' => true,
            'duration' => '+1 hour',
        ]);
    }

    /**
     * Register the default circuit breaker cache configs (self-registering plugin).
     *
     * Breaker state and window counters need different lifetimes, and
     * Cake Cache has no per-key TTL, so each gets its own config: the
     * state store with a long duration, the counters store with a
     * finite duration longer than any window (expired buckets die
     * with it). Both default to the File engine for local development;
     * applications redefining the same config names (for example with
     * Redis or Memcached) before plugin bootstrap keep their own
     * definitions untouched. Production counters need an engine with
     * atomic increment shared by all workers.
     *
     * @return void
     */
    public static function registerCircuitBreakerCacheConfigs(): void
    {
        if (!in_array(CircuitBreaker::CACHE_CONFIG, Cache::configured(), true)) {
            Cache::setConfig(CircuitBreaker::CACHE_CONFIG, [
                'className' => FileEngine::class,
                'prefix' => 'circuit_breaker_',
                'path' => CACHE . 'persistent' . DS,
                'serialize' => true,
                'duration' => '+24 hours',
            ]);
        }

        if (!in_array(CircuitBreaker::COUNTERS_CACHE_CONFIG, Cache::configured(), true)) {
            Cache::setConfig(CircuitBreaker::COUNTERS_CACHE_CONFIG, [
                'className' => FileEngine::class,
                'prefix' => 'circuit_breaker_counters_',
                'path' => CACHE . 'persistent' . DS,
                'serialize' => true,
                'duration' => '+1 hour',
            ]);
        }

        self::registerCircuitBreakerLockConfig();
    }

    /**
     * Register the dedicated circuit-breaker lock config
     * (`CircuitBreaker::LOCK_CONFIG`, FileLockEngine) if unconfigured;
     * services without `lock_config` resolve to it. Cake's `'default'`
     * lock is never touched. Multi-process deployments should
     * configure a shared lock engine under this name or per service
     * (`circuit_breaker check` validates the resolved config).
     *
     * @return void
     */
    public static function registerCircuitBreakerLockConfig(): void
    {
        if (in_array(CircuitBreaker::LOCK_CONFIG, Lock::configured(), true)) {
            return;
        }

        Lock::setConfig(CircuitBreaker::LOCK_CONFIG, [
            'className' => FileLockEngine::class,
            'path' => TMP . 'locks' . DS,
            'prefix' => 'crustum_circuit_breaker_lock_',
        ]);
    }

    /**
     * Attach SyncDispatchListener once when global sync is enabled.
     *
     * When `CrustumQueue.sync` / `CRUSTUM_QUEUE_SYNC` is false (typical production),
     * the listener is not attached. Bootstrap calls this once; `DispatchableTrait`
     * also calls it lazily on dispatch while sync is enabled, so turning sync on
     * at runtime after bootstrap takes effect instead of silently staying async.
     * The listener is never detached here: `SyncModeResolver` still decides per
     * dispatch, so toggling sync off afterwards stays async. Other pending
     * listeners (decorators, emitters) are unaffected.
     *
     * @return void
     */
    public static function registerSyncListener(): void
    {
        if (!SyncModeResolver::isGlobalSyncEnabled()) {
            return;
        }

        $manager = EventManager::instance();
        foreach ($manager->listeners('Crustum/Queue.Job.pending') as $listener) {
            if (static::listenerTarget($listener['callable'] ?? null) instanceof SyncDispatchListener) {
                return;
            }
        }

        $manager->on(new SyncDispatchListener());
    }

    /**
     * Attach the failed-probe candidate listener once.
     *
     * @return void
     */
    public static function registerFailedProbeListener(): void
    {
        $manager = EventManager::instance();
        foreach ($manager->listeners('Consumption.LimitAttemptsExtension.failed') as $listener) {
            if (static::listenerTarget($listener['callable'] ?? null) instanceof ClearFailedProbeCandidateListener) {
                return;
            }
        }

        $manager->on(new ClearFailedProbeCandidateListener());
    }

    /**
     * Attach the toolbar worker recorder (self-registering plugin).
     *
     * Boots on every process including queue workers: the recorder itself
     * stays quiet unless the debug toolbar is installed and enabled, so
     * workers without it never notice the subscription. Attaching twice
     * is a no-op.
     *
     * @return void
     */
    public static function registerWorkerRecorder(): void
    {
        $manager = EventManager::instance();
        foreach ($manager->listeners('Processor.message.start') as $listener) {
            if (static::listenerTarget($listener['callable'] ?? null) instanceof WorkerRecorder) {
                return;
            }
        }

        WorkerRecorder::subscribe($manager);
    }

    /**
     * Resolve the object behind a stored listener callable.
     *
     * Cake stores first-class-callable subscribers as `Closure`s bound to
     * the listener object, so duplicate scans must unwrap closures (via
     * `getClosureThis()`) as well as array callables; scanning for arrays
     * alone never matches and double-registers.
     *
     * @param mixed $callable Stored listener callable
     * @return object|null Listener object, if any
     */
    protected static function listenerTarget(mixed $callable): ?object
    {
        if (is_array($callable)) {
            $target = $callable[0] ?? null;

            return is_object($target) ? $target : null;
        }

        if ($callable instanceof Closure) {
            $target = (new ReflectionFunction($callable))->getClosureThis();

            return is_object($target) ? $target : null;
        }

        return is_object($callable) ? $callable : null;
    }
}

<?php
declare(strict_types=1);

namespace Crustum\Queue\CircuitBreaker\Service;

use Cake\Cache\Cache;
use Cake\Cache\CacheEngine;
use Cake\Cache\Engine\ApcuEngine;
use Cake\Cache\Engine\ArrayEngine;
use Cake\Cache\Engine\FileEngine;
use Cake\Cache\Engine\MemcachedEngine;
use Cake\Cache\Engine\NullEngine;
use Cake\Cache\Engine\RedisEngine;
use Cake\Core\App;
use Cake\Core\Configure;
use Cake\Lock\Engine\NullLockEngine;
use Cake\Lock\Lock;
use Cake\Lock\LockEngine;
use Crustum\Queue\CircuitBreaker\CircuitBreaker;
use Crustum\Queue\CircuitBreaker\ThresholdCalculator;
use Throwable;

/**
 * Circuit Breaker Cache Config Validator
 *
 * No per-key TTL in Cake Cache: counters need a finite duration
 * covering the longest window; state must cover timeout, probe TTL
 * and candidate lifetime (`timeout + 3*release`), or `0` where `0`
 * means no expiry. Also validates numeric ranges and resolved lock
 * configs (registered, excluding engine). Constructor-level
 * overrides are out of scope (configured services only).
 */
class CircuitBreakerCacheConfigValidator
{
    /**
     * Validate the cache configs of the configured services.
     *
     * @param string|null $service Single service to check, null for all configured services
     * @return array{ok: bool, services: list<string>, configs: list<array<string, mixed>>, problems: list<array{service: string, level: string, message: string}>}
     */
    public function validate(?string $service = null): array
    {
        $configured = $this->configuredServices();
        if ($service !== null && !isset($configured[$service])) {
            return [
                'ok' => false,
                'services' => [],
                'configs' => [],
                'problems' => [[
                    'service' => $service,
                    'level' => 'error',
                    'message' => "Service '{$service}' is not configured in config/crustum_queue.php",
                ]],
            ];
        }

        $services = $configured;
        if ($service !== null) {
            $services = [$service => $services[$service]];
        }

        $serviceProblems = [];
        foreach ($services as $name => $serviceConfig) {
            $serviceProblems = [...$serviceProblems, ...$this->serviceProblems($name, $serviceConfig)];
        }
        if ($services === []) {
            $serviceProblems = $this->defaultProblems();
        }

        $defaultWindow = max(1, (int)Configure::read('CrustumQueue.CircuitBreaker.default_window', 60));
        $defaultTimeout = max(1, (int)Configure::read('CrustumQueue.CircuitBreaker.default_timeout', 60));

        $meta = [];
        $required = [];
        $members = [];
        $lockMeta = [];
        $lockMembers = [];

        foreach ($services as $name => $serviceConfig) {
            $window = $this->serviceWindow($serviceConfig, $defaultWindow);
            $timeout = ThresholdCalculator::getConfig($name)['timeout'];
            $stateRequired = max(
                $timeout,
                $this->serviceProbeLockTtl($serviceConfig),
                $timeout + 3 * $this->serviceRelease($serviceConfig),
            );

            foreach (
                [
                ['state', $this->stateConfig($serviceConfig), $stateRequired],
                ['counters', $this->countersConfig($serviceConfig), $window],
                ] as [$role, $config, $minimum]
            ) {
                $key = $role . ':' . $config;
                $meta[$key] ??= ['config' => $config, 'role' => $role];
                $required[$key] = max($required[$key] ?? 0, $minimum);
                $members[$key][] = $name;
            }

            $lockConfig = $this->lockConfig($serviceConfig);
            $lockKey = 'lock:' . $lockConfig;
            $lockMeta[$lockKey] ??= ['config' => $lockConfig, 'role' => 'lock'];
            $lockMembers[$lockKey][] = $name;
        }

        if ($services === []) {
            $meta['state:' . CircuitBreaker::CACHE_CONFIG] = [
                'config' => CircuitBreaker::CACHE_CONFIG,
                'role' => 'state',
            ];
            $meta['counters:' . CircuitBreaker::COUNTERS_CACHE_CONFIG] = [
                'config' => CircuitBreaker::COUNTERS_CACHE_CONFIG,
                'role' => 'counters',
            ];
            $required['state:' . CircuitBreaker::CACHE_CONFIG] = max(
                $defaultTimeout,
                $this->serviceProbeLockTtl([]),
                $defaultTimeout + 3 * $this->serviceRelease([]),
            );
            $required['counters:' . CircuitBreaker::COUNTERS_CACHE_CONFIG] = $defaultWindow;
            $members['state:' . CircuitBreaker::CACHE_CONFIG] = [];
            $members['counters:' . CircuitBreaker::COUNTERS_CACHE_CONFIG] = [];
            $lockMeta['lock:' . CircuitBreaker::LOCK_CONFIG] = [
                'config' => CircuitBreaker::LOCK_CONFIG,
                'role' => 'lock',
            ];
            $lockMembers['lock:' . CircuitBreaker::LOCK_CONFIG] = [];
        }

        $rows = [];
        $ok = $serviceProblems === [];
        foreach ($meta as $key => $info) {
            $group = $this->newGroup($info['config'], $info['role'], $required[$key]);
            $group['services'] = $members[$key];
            $row = $this->checkGroup($group);
            $ok = $ok && $row['ok'];
            $rows[] = $row;
        }

        foreach ($lockMeta as $key => $info) {
            $group = $this->newGroup($info['config'], $info['role'], 0);
            $group['services'] = $lockMembers[$key];
            $row = $this->checkLockGroup($group);
            $ok = $ok && $row['ok'];
            $rows[] = $row;
        }

        return [
            'ok' => $ok,
            'services' => array_keys($services),
            'configs' => $rows,
            'problems' => $serviceProblems,
        ];
    }

    /**
     * Numeric range problems for one service's resolved settings.
     * The raw base threshold is checked too, because a valid peak
     * threshold would hide an invalid base off-peak; the resolved
     * check is skipped when it resolves from the same or a
     * non-numeric raw value. Timeout carries the constructor
     * numeric requirement on its raw resolved value.
     *
     * @param string $name
     * @param array<string, mixed> $serviceConfig
     * @return list<array{service: string, level: string, message: string}>
     */
    protected function serviceProblems(string $name, array $serviceConfig): array
    {
        $resolved = ThresholdCalculator::getConfig($name);
        $problems = [];

        $baseThreshold = $serviceConfig['threshold']
            ?? Configure::read('CrustumQueue.CircuitBreaker.default_threshold', 50);
        if (is_numeric($baseThreshold) && (int)$baseThreshold !== $resolved['threshold']) {
            $this->rangeProblem($problems, $name, 'threshold', $resolved['threshold'], 1, 100);
        }
        $this->rawRangeProblem($problems, $name, 'threshold', $baseThreshold, 1, 100);
        if (isset($serviceConfig['peak_hours_threshold'])) {
            $this->rawRangeProblem(
                $problems,
                $name,
                'peak_hours_threshold',
                $serviceConfig['peak_hours_threshold'],
                1,
                100,
            );
        }

        $timeout = $serviceConfig['timeout']
            ?? Configure::read('CrustumQueue.CircuitBreaker.default_timeout', 60)
            ?? 60;
        if (is_numeric($timeout) && (int)$timeout !== $resolved['timeout']) {
            $this->rangeProblem($problems, $name, 'timeout', $resolved['timeout'], 1, null);
        }
        $this->rawRangeProblem($problems, $name, 'timeout', $timeout, 1, null);
        $this->rangeProblem($problems, $name, 'min_requests', $resolved['min_requests'], 1, null);

        $release = $serviceConfig['release'] ?? Configure::read('CrustumQueue.CircuitBreaker.default_release', 10);
        $this->rawRangeProblem($problems, $name, 'release', $release, 0, null);

        $probeLockTtl = $serviceConfig['probe_lock_ttl']
            ?? Configure::read('CrustumQueue.CircuitBreaker.default_probe_lock_ttl', 65);
        $this->rawRangeProblem($problems, $name, 'probe_lock_ttl', $probeLockTtl, 1, null);

        $window = $serviceConfig['window']
            ?? Configure::read('CrustumQueue.CircuitBreaker.default_window', 60);
        $this->rawRangeProblem($problems, $name, 'window', $window, 1, null);

        foreach (['peak_hours_start', 'peak_hours_end'] as $key) {
            if (isset($serviceConfig[$key])) {
                $this->rawRangeProblem($problems, $name, $key, $serviceConfig[$key], 0, 23);
            }
        }

        return $problems;
    }

    /**
     * Checked only with no services configured, so an invalid
     * default cannot pass silently.
     *
     * @return list<array{service: string, level: string, message: string}>
     */
    protected function defaultProblems(): array
    {
        $problems = [];

        $this->rawRangeProblem(
            $problems,
            'defaults',
            'default_threshold',
            Configure::read('CrustumQueue.CircuitBreaker.default_threshold', 50),
            1,
            100,
        );
        $this->rawRangeProblem(
            $problems,
            'defaults',
            'default_timeout',
            Configure::read('CrustumQueue.CircuitBreaker.default_timeout', 60),
            1,
            null,
        );
        $this->rawRangeProblem(
            $problems,
            'defaults',
            'default_window',
            Configure::read('CrustumQueue.CircuitBreaker.default_window', 60),
            1,
            null,
        );
        $this->rawRangeProblem(
            $problems,
            'defaults',
            'default_release',
            Configure::read('CrustumQueue.CircuitBreaker.default_release', 10),
            0,
            null,
        );
        $this->rawRangeProblem(
            $problems,
            'defaults',
            'default_probe_lock_ttl',
            Configure::read('CrustumQueue.CircuitBreaker.default_probe_lock_ttl', 65),
            1,
            null,
        );
        $this->rawRangeProblem(
            $problems,
            'defaults',
            'default_min_requests',
            Configure::read('CrustumQueue.CircuitBreaker.default_min_requests', 10),
            1,
            null,
        );

        return $problems;
    }

    /**
     * Resolve the hold (`release`) delay for a service, using the
     * constructor cast (clamped at 0); the raw check flags
     * non-numeric values.
     *
     * @param array<string, mixed> $serviceConfig
     * @return int
     */
    protected function serviceRelease(array $serviceConfig): int
    {
        $release = $serviceConfig['release']
            ?? Configure::read('CrustumQueue.CircuitBreaker.default_release', 10)
            ?? 10;

        return max(0, (int)$release);
    }

    /**
     * Resolve the probe lock TTL for a service.
     *
     * @param array<string, mixed> $serviceConfig
     * @return int
     */
    protected function serviceProbeLockTtl(array $serviceConfig): int
    {
        $ttl = $serviceConfig['probe_lock_ttl']
            ?? Configure::read('CrustumQueue.CircuitBreaker.default_probe_lock_ttl', 65)
            ?? 65;

        return max(1, (int)$ttl);
    }

    /**
     * Append a range error for an already-resolved integer value.
     *
     * @param list<array{service: string, level: string, message: string}> $problems
     * @param string $name Service name
     * @param string $key Setting name
     * @param int $value Resolved value
     * @param int $minimum Minimum allowed value
     * @param int|null $maximum Maximum allowed value, null for unbounded
     * @return void
     */
    protected function rangeProblem(
        array &$problems,
        string $name,
        string $key,
        int $value,
        int $minimum,
        ?int $maximum,
    ): void {
        if ($value < $minimum || ($maximum !== null && $value > $maximum)) {
            $problems[] = [
                'service' => $name,
                'level' => 'error',
                'message' => sprintf(
                    'Service `%s` setting `%s` must be between %d and %s, got %d.',
                    $name,
                    $key,
                    $minimum,
                    $maximum === null ? 'unbounded' : (string)$maximum,
                    $value,
                ),
            ];
        }
    }

    /**
     * Append a range error for a raw configured value, requiring numeric input.
     *
     * @param list<array{service: string, level: string, message: string}> $problems
     * @param string $name Service name
     * @param string $key Setting name
     * @param mixed $raw Raw configured value
     * @param int $minimum Minimum allowed value
     * @param int|null $maximum Maximum allowed value, null for unbounded
     * @return void
     */
    protected function rawRangeProblem(
        array &$problems,
        string $name,
        string $key,
        mixed $raw,
        int $minimum,
        ?int $maximum,
    ): void {
        if (!is_numeric($raw)) {
            $problems[] = [
                'service' => $name,
                'level' => 'error',
                'message' => sprintf(
                    'Service `%s` setting `%s` must be an integer between %d and %s, got %s.',
                    $name,
                    $key,
                    $minimum,
                    $maximum === null ? 'unbounded' : (string)$maximum,
                    var_export($raw, true),
                ),
            ];

            return;
        }

        $this->rangeProblem($problems, $name, $key, (int)$raw, $minimum, $maximum);
    }

    /**
     * Start a fresh config group.
     *
     * @param string $config
     * @param string $role `state`, `counters` or `lock`
     * @param int $required
     * @return array{config: string, role: string, required: int, services: list<string>}
     */
    protected function newGroup(string $config, string $role, int $required = 0): array
    {
        return [
            'config' => $config,
            'role' => $role,
            'required' => $required,
            'services' => [],
        ];
    }

    /**
     * Check one resolved cache config against its required duration.
     *
     * @param array{config: string, role: string, required: int, services: list<string>} $group
     * @return array<string, mixed>
     */
    protected function checkGroup(array $group): array
    {
        $config = $group['config'];
        $required = (int)$group['required'];
        $problems = [];
        $engine = null;
        $duration = null;
        $pool = null;

        if ($config === '') {
            $problems[] = [
                'level' => 'error',
                'message' => sprintf(
                    'Cache config name (%s role) must not be empty.',
                    $group['role'],
                ),
            ];

            return [
                'config' => $config,
                'role' => $group['role'],
                'engine' => null,
                'duration' => null,
                'required' => $required,
                'ok' => false,
                'services' => $group['services'],
                'problems' => $problems,
            ];
        }

        try {
            $pool = Cache::pool($config);
        } catch (Throwable) {
            $problems[] = [
                'level' => 'error',
                'message' => sprintf('Cache config `%s` is not registered.', $config),
            ];
        }

        if ($pool !== null) {
            $engine = $pool::class;
            $duration = $this->poolDuration($pool);

            if ($pool instanceof NullEngine) {
                $problems[] = [
                    'level' => 'error',
                    'message' => sprintf(
                        'Cache config `%s` uses the null engine; it stores nothing and the breaker cannot persist %s.',
                        $config,
                        $group['role'],
                    ),
                ];
            } elseif ($duration === null) {
                $problems[] = [
                    'level' => 'error',
                    'message' => sprintf('Cache config `%s` duration is not available.', $config),
                ];
            } elseif ($group['role'] === 'counters') {
                $problems = [...$problems, ...$this->countersProblems($pool, $config, $duration, $required)];
            } else {
                $problems = [...$problems, ...$this->stateProblems($pool, $config, $duration, $required)];
            }
        }

        $ok = true;
        foreach ($problems as $problem) {
            if ($problem['level'] === 'error') {
                $ok = false;
            }
        }

        return [
            'config' => $config,
            'role' => $group['role'],
            'engine' => $engine,
            'duration' => $duration,
            'required' => $required,
            'ok' => $ok,
            'services' => $group['services'],
            'problems' => $problems,
        ];
    }

    /**
     * Registered, non-null engine, no fallback: without real
     * locking the breaker can admit concurrent probes.
     *
     * @param array{config: string, role: string, required: int, services: list<string>} $group
     * @return array<string, mixed>
     */
    protected function checkLockGroup(array $group): array
    {
        $config = $group['config'];
        $problems = [];
        $engine = null;

        if ($config === '') {
            $problems[] = [
                'level' => 'error',
                'message' => 'Lock config name must not be empty.',
            ];
        } elseif (!in_array($config, Lock::configured(), true)) {
            $problems[] = [
                'level' => 'error',
                'message' => sprintf('Lock config `%s` is not registered.', $config),
            ];
        } else {
            $problems = [...$problems, ...$this->lockEngineProblems($config, $engine)];
        }

        return [
            'config' => $config,
            'role' => $group['role'],
            'engine' => $engine,
            'duration' => null,
            'required' => 0,
            'ok' => $problems === [],
            'services' => $group['services'],
            'problems' => $problems,
        ];
    }

    /**
     * Problems with instantiating one registered lock config.
     * Short engine names resolve through the same classname
     * resolution the lock registry applies at runtime.
     *
     * @param string $config
     * @param string|null $engine
     * @return list<array{level: string, message: string}>
     */
    protected function lockEngineProblems(string $config, ?string &$engine): array
    {
        $configured = Lock::getConfig($config);
        $className = null;
        if (is_array($configured)) {
            $className = $configured['className'] ?? $configured['engine'] ?? null;
        } elseif (is_object($configured)) {
            $className = $configured;
        }

        if (is_object($className)) {
            $engine = $className::class;

            return $className instanceof NullLockEngine ? [[
                'level' => 'error',
                'message' => sprintf(
                    'Lock config `%s` uses the null lock engine; it provides no exclusion, so concurrent probes can be admitted.',
                    $config,
                ),
            ]] : [];
        }

        if (!is_string($className) || $className === '') {
            return [[
                'level' => 'error',
                'message' => sprintf('Lock config `%s` has no engine class configured.', $config),
            ]];
        }

        $trimmed = ltrim($className, '\\');
        $engine = ltrim(App::className($trimmed, 'Lock/Engine', 'LockEngine') ?? $trimmed, '\\');
        if (strtolower($engine) === strtolower(NullLockEngine::class) || strtolower($engine) === 'null') {
            return [[
                'level' => 'error',
                'message' => sprintf(
                    'Lock config `%s` uses the null lock engine; it provides no exclusion, so concurrent probes can be admitted.',
                    $config,
                ),
            ]];
        }

        if (!class_exists($engine) || !is_subclass_of($engine, LockEngine::class)) {
            return [[
                'level' => 'error',
                'message' => sprintf(
                    'Lock config `%s` engine `%s` cannot be instantiated and would fall back to the null lock engine.',
                    $config,
                    $engine,
                ),
            ]];
        }

        try {
            $instance = Lock::engine($config);
        } catch (Throwable $throwable) {
            return [[
                'level' => 'error',
                'message' => sprintf(
                    'Lock config `%s` engine could not be instantiated: %s',
                    $config,
                    $throwable->getMessage(),
                ),
            ]];
        }

        $engine = $instance::class;
        if ($instance instanceof NullLockEngine) {
            return [[
                'level' => 'error',
                'message' => sprintf(
                    'Lock config `%s` fell back to the null lock engine; it provides no exclusion, so concurrent probes can be admitted.',
                    $config,
                ),
            ]];
        }

        return [];
    }

    /**
     * Duration problems for the counters store.
     *
     * @param mixed $pool
     * @param string $config
     * @param int $duration
     * @param int $required
     * @return list<array{level: string, message: string}>
     */
    protected function countersProblems(mixed $pool, string $config, int $duration, int $required): array
    {
        $problems = [];

        if ($duration === 0) {
            $problems[] = [
                'level' => 'error',
                'message' => sprintf(
                    'Cache config `%s` counters duration must be finite and greater than 0; expired window buckets rely on it.',
                    $config,
                ),
            ];
        } elseif ($duration < $required) {
            $problems[] = [
                'level' => 'error',
                'message' => sprintf(
                    'Cache config `%s` duration %ds is shorter than the longest window %ds of the services using it.',
                    $config,
                    $duration,
                    $required,
                ),
            ];
        }

        if ($pool instanceof FileEngine || $pool instanceof ArrayEngine) {
            $problems[] = [
                'level' => 'warning',
                'message' => sprintf(
                    'Cache config `%s` engine `%s` is local and its increment is not atomic; use Redis, Memcached, or APCu in production.',
                    $config,
                    $this->shortName($pool::class),
                ),
            ];
        }

        return $problems;
    }

    /**
     * Duration problems for the breaker state store. Duration 0
     * means no expiry on Redis/Memcached/APCu, because Cake passes
     * the configured duration straight through.
     *
     * @param mixed $pool
     * @param string $config
     * @param int $duration
     * @param int $required Required minimum (timeout, probe TTL or candidate lifetime)
     * @return list<array{level: string, message: string}>
     */
    protected function stateProblems(mixed $pool, string $config, int $duration, int $required): array
    {
        $problems = [];

        if ($duration === 0) {
            if (
                !$pool instanceof RedisEngine
                && !$pool instanceof MemcachedEngine
                && !$pool instanceof ApcuEngine
            ) {
                $problems[] = [
                    'level' => 'error',
                    'message' => sprintf(
                        'Cache config `%s` duration 0 expires immediately on this engine; the state store needs a finite duration at least the required %ds (longest timeout, probe TTL, or candidate lifetime).',
                        $config,
                        $required,
                    ),
                ];
            }
        } elseif ($duration < $required) {
            $problems[] = [
                'level' => 'error',
                'message' => sprintf(
                    'Cache config `%s` duration %ds is shorter than the required %ds (longest timeout, probe TTL, or candidate lifetime) of the services using it.',
                    $config,
                    $duration,
                    $required,
                ),
            ];
        }

        if ($pool instanceof FileEngine || $pool instanceof ArrayEngine) {
            $problems[] = [
                'level' => 'warning',
                'message' => sprintf(
                    'Cache config `%s` engine `%s` is local and does not share breaker state across workers; use Redis, Memcached, or APCu in production.',
                    $config,
                    $this->shortName($pool::class),
                ),
            ];
        }

        return $problems;
    }

    /**
     * Engine duration in seconds for a cache pool, if the engine exposes it.
     *
     * @param mixed $pool
     * @return int|null
     */
    protected function poolDuration(mixed $pool): ?int
    {
        if (!$pool instanceof CacheEngine) {
            return null;
        }

        $duration = $pool->getConfig('duration');

        return is_numeric($duration) ? (int)$duration : null;
    }

    /**
     * Read the configured services, normalized to arrays.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function configuredServices(): array
    {
        $services = Configure::read('CrustumQueue.CircuitBreaker.services', []);
        $services = is_array($services) ? $services : [];

        $normalized = [];
        foreach ($services as $name => $serviceConfig) {
            $normalized[(string)$name] = is_array($serviceConfig) ? $serviceConfig : [];
        }

        return $normalized;
    }

    /**
     * Resolve the state cache config name for a service.
     *
     * @param array<string, mixed> $serviceConfig
     * @return string
     */
    protected function stateConfig(array $serviceConfig): string
    {
        $config = $serviceConfig['cache_config'] ?? null;

        return is_string($config) ? $config : CircuitBreaker::CACHE_CONFIG;
    }

    /**
     * Resolve the counters cache config name for a service.
     *
     * @param array<string, mixed> $serviceConfig
     * @return string
     */
    protected function countersConfig(array $serviceConfig): string
    {
        $config = $serviceConfig['counters_cache_config'] ?? null;

        return is_string($config) ? $config : CircuitBreaker::COUNTERS_CACHE_CONFIG;
    }

    /**
     * Follows the constructor: a string is the resolved name,
     * otherwise the plugin lock config, never Cake `'default'`.
     *
     * @param array<string, mixed> $serviceConfig
     * @return string
     */
    protected function lockConfig(array $serviceConfig): string
    {
        $config = $serviceConfig['lock_config'] ?? null;

        return is_string($config) ? $config : CircuitBreaker::LOCK_CONFIG;
    }

    /**
     * Resolve the window length for a service.
     *
     * @param array<string, mixed> $serviceConfig
     * @param int $defaultWindow
     * @return int
     */
    protected function serviceWindow(array $serviceConfig, int $defaultWindow): int
    {
        $window = $serviceConfig['window'] ?? $defaultWindow;

        return is_numeric($window) ? max(1, (int)$window) : 1;
    }

    /**
     * Short class name without the namespace.
     *
     * @param string $class
     * @return string
     */
    protected function shortName(string $class): string
    {
        $pos = strrpos($class, '\\');

        return $pos === false ? $class : substr($class, $pos + 1);
    }
}

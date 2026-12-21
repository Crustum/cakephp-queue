<?php
declare(strict_types=1);

namespace Crustum\Queue\CircuitBreaker\Service;

use Cake\Cache\Cache;
use Cake\Core\Configure;
use Cake\I18n\DateTime;
use Crustum\Queue\CircuitBreaker\CircuitBreaker;
use Throwable;

/**
 * Circuit Breaker Status Service
 *
 * Read model for the status command/controllers: per-service stats
 * with history, top-level enabled, timestamp. Side-effect free by
 * default; `$advance`/`$recordHistory` opt into poll semantics. A
 * broken service is contained as an `error` row instead of hiding
 * the healthy ones.
 * Top-level `enabled` is the agreed per-service value, `null` when
 * services on different stores disagree, else the configured value.
 */
class CircuitBreakerStatusService
{
    /**
     * Read the status of every configured service.
     *
     * @param bool $advance Move timed-out open circuits to half-open while reading
     * @param bool $recordHistory Write state transitions to the history rows while reading
     * @param list<string>|null $onlyServices Restrict the read to these services; null reads all configured services
     * @return array{services: array<string, array<string, mixed>>, enabled: bool|null, timestamp: string}
     */
    public function readStatus(bool $advance = false, bool $recordHistory = false, ?array $onlyServices = null): array
    {
        $services = Configure::read('CrustumQueue.CircuitBreaker.services', []);
        $services = is_array($services) ? $services : [];

        if ($onlyServices !== null) {
            $onlyServices = array_map(static fn(mixed $name): string => (string)$name, $onlyServices);
            $services = array_filter(
                $services,
                static fn(mixed $name): bool => in_array((string)$name, $onlyServices, true),
                ARRAY_FILTER_USE_KEY,
            );
        }

        $data = [];
        $enabledValues = [];
        foreach ($services as $name => $serviceConfig) {
            $name = (string)$name;

            try {
                $breaker = new CircuitBreaker($name);
                $enabled = $this->enabledForCacheConfig($breaker->getCacheConfig());
                $enabledValues[] = $enabled;

                if ($advance) {
                    $breaker->isOpen();
                }

                $stats = $breaker->getStats();
                $tracker = new StateHistoryTracker($breaker->getCacheConfig());

                if ($recordHistory) {
                    $tracker->track($name, $stats['state']);
                }

                $data[$name] = array_merge($stats, [
                    'enabled' => $enabled,
                    'state_history' => $tracker->getHistory($name),
                ]);
            } catch (Throwable $throwable) {
                $data[$name] = [
                    'state' => 'error',
                    'error' => $throwable->getMessage(),
                    'enabled' => null,
                    'state_history' => [],
                ];
            }
        }

        return [
            'services' => $data,
            'enabled' => $this->aggregateEnabled($enabledValues),
            'timestamp' => DateTime::now()->format('H:i:s'),
        ];
    }

    /**
     * Failures are contained like `readStatus()`: empty on error.
     *
     * @param string $service
     * @return list<array{from: string, to: string, time: string}>
     */
    public function getHistory(string $service): array
    {
        try {
            $breaker = new CircuitBreaker($service);

            return (new StateHistoryTracker($breaker->getCacheConfig()))->getHistory($service);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Cache `{prefix}:enabled` wins; unreadable falls back to config.
     *
     * @param string $cacheConfig
     * @return bool
     */
    protected function enabledForCacheConfig(string $cacheConfig): bool
    {
        $prefix = (string)Configure::read('CrustumQueue.CircuitBreaker.cache.prefix', 'circuit-breaker');

        try {
            $cacheValue = Cache::read("{$prefix}:enabled", $cacheConfig);
        } catch (Throwable) {
            $cacheValue = null;
        }

        if ($cacheValue !== null) {
            return (bool)$cacheValue;
        }

        return (bool)Configure::read('CrustumQueue.CircuitBreaker.enabled', true);
    }

    /**
     * Agreed value, `null` on disagreement, configured when none read.
     *
     * @param list<bool> $enabledValues
     * @return bool|null
     */
    protected function aggregateEnabled(array $enabledValues): ?bool
    {
        $distinct = array_unique($enabledValues);
        if (count($distinct) === 1) {
            return $distinct[array_key_first($distinct)];
        }

        if ($distinct === []) {
            return (bool)Configure::read('CrustumQueue.CircuitBreaker.enabled', true);
        }

        return null;
    }
}

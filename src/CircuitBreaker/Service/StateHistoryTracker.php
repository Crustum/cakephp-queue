<?php
declare(strict_types=1);

namespace Crustum\Queue\CircuitBreaker\Service;

use Cake\Cache\Cache;
use Cake\Core\Configure;
use Cake\I18n\DateTime;
use Crustum\Queue\Limiter\Time;

/**
 * State History Tracker
 *
 * Records breaker state transitions per service in cache, keeping the
 * last 20. Rows carry their own expiry timestamp because Cake Cache
 * writes have no per-key TTL; expired rows read as absent.
 */
class StateHistoryTracker
{
    /**
     * @var int History retention in seconds (24 hours)
     */
    protected const RETENTION_SECONDS = 86400;

    /**
     * @var int Maximum history entries kept per service
     */
    protected const MAX_ENTRIES = 20;

    /**
     * @param string $cacheConfig Cake cache config name
     * @param string|null $prefix Cache key prefix, defaults to the configured breaker prefix
     */
    public function __construct(
        protected string $cacheConfig = 'default',
        protected ?string $prefix = null,
    ) {
        $this->prefix ??= (string)Configure::read('CrustumQueue.CircuitBreaker.cache.prefix', 'circuit-breaker');
    }

    /**
     * Record the current state when it differs from the last tracked one.
     *
     * @param string $service Service name
     * @param string $currentState Current breaker state value
     * @return void
     */
    public function track(string $service, string $currentState): void
    {
        $expiresAt = Time::now() + static::RETENTION_SECONDS;
        $lastState = $this->readState($service);

        if ($lastState !== null && $lastState !== $currentState) {
            $history = $this->getHistory($service);
            $history[] = [
                'from' => $lastState,
                'to' => $currentState,
                'time' => DateTime::now()->format('H:i:s'),
            ];
            $history = array_slice($history, -static::MAX_ENTRIES);

            Cache::write(
                $this->key("history:{$service}"),
                ['expires_at' => $expiresAt, 'entries' => $history],
                $this->cacheConfig,
            );
        }

        Cache::write(
            $this->key("last_state:{$service}"),
            ['state' => $currentState, 'expires_at' => $expiresAt],
            $this->cacheConfig,
        );
    }

    /**
     * Get the recorded transitions for a service, newest last.
     *
     * @param string $service Service name
     * @return list<array{from: string, to: string, time: string}>
     */
    public function getHistory(string $service): array
    {
        $row = Cache::read($this->key("history:{$service}"), $this->cacheConfig);
        if (!is_array($row) || !is_array($row['entries'] ?? null)) {
            return [];
        }

        if (isset($row['expires_at']) && (int)$row['expires_at'] <= Time::now()) {
            return [];
        }

        return array_values($row['entries']);
    }

    /**
     * Read the last tracked state, if its row is still live.
     *
     * @param string $service
     * @return string|null
     */
    protected function readState(string $service): ?string
    {
        $row = Cache::read($this->key("last_state:{$service}"), $this->cacheConfig);
        if (!is_array($row) || !is_string($row['state'] ?? null)) {
            return null;
        }

        if (isset($row['expires_at']) && (int)$row['expires_at'] <= Time::now()) {
            return null;
        }

        return $row['state'];
    }

    /**
     * Get the namespaced cache key for a suffix.
     *
     * @param string $suffix
     * @return string
     */
    protected function key(string $suffix): string
    {
        return "{$this->prefix}:status:{$suffix}";
    }
}

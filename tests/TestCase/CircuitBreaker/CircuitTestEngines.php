<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\CircuitBreaker;

use Cake\Core\Configure;
use Cake\Lock\Engine\FileLockEngine;
use Cake\Lock\Engine\RedisLockEngine;

/**
 * Cache/lock engine configs for circuit breaker tests.
 *
 * When `CRUSTUM_QUEUE_TEST_REDIS_DSN` is set and the server was
 * reachable at bootstrap (see tests/bootstrap.php), infrastructure
 * configs resolve to real Redis engines so the whole circuit suite
 * exercises Redis counter/lock semantics; otherwise they fall back
 * to Array cache + File lock. Scenario-specific engines (throwing,
 * interleaving, explicit File) are not built through this helper.
 */
class CircuitTestEngines
{
    /**
     * Parsed Redis connection parts from the configured test DSN.
     *
     * @return array{host: string, port: int, database: int}|null Null when Redis is not in use
     */
    public static function redisParts(): ?array
    {
        $dsn = Configure::read('CrustumQueue.TestRedisDsn');
        if (!is_string($dsn) || $dsn === '') {
            return null;
        }
        $parts = parse_url($dsn) ?: [];

        return [
            'host' => $parts['host'] ?? '127.0.0.1',
            'port' => (int)($parts['port'] ?? 6379),
            'database' => isset($parts['path']) ? (int)trim($parts['path'], '/') : 15,
        ];
    }

    /**
     * Cache config for a test pool: Redis when available (with a
     * random prefix suffix, so each test starts with a fresh keyspace
     * even though pools are recreated per test while server keys
     * persist), Array otherwise.
     *
     * @param string $prefix Cache key prefix
     * @param array<string, mixed> $overrides Extra engine config keys
     * @return array<string, mixed>
     */
    public static function cacheConfig(string $prefix, array $overrides = []): array
    {
        $redis = self::redisParts();
        if ($redis !== null) {
            return array_merge([
                'className' => 'Redis',
                'server' => $redis['host'],
                'port' => $redis['port'],
                'database' => $redis['database'],
                'prefix' => $prefix . bin2hex(random_bytes(4)) . '_',
            ], $overrides);
        }

        return array_merge([
            'className' => 'Array',
            'prefix' => $prefix,
        ], $overrides);
    }

    /**
     * Lock config for a test pool: Redis lock engine when available, File otherwise.
     *
     * @param string $prefix Lock key prefix
     * @param string $path File lock directory used by the fallback engine
     * @return array<string, mixed>
     */
    public static function lockConfig(string $prefix, string $path): array
    {
        $redis = self::redisParts();
        if ($redis !== null) {
            return [
                'className' => RedisLockEngine::class,
                'host' => $redis['host'],
                'port' => $redis['port'],
                'database' => $redis['database'],
                'prefix' => $prefix . bin2hex(random_bytes(4)) . '_',
                'timeout' => 2.5,
            ];
        }

        return [
            'className' => FileLockEngine::class,
            'path' => $path,
            'prefix' => $prefix,
        ];
    }
}

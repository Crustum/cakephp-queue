<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\CircuitBreaker;

use Cake\Cache\Engine\ArrayEngine;
use DateInterval;
use RuntimeException;

/**
 * Array cache engine whose probe ownership-token writes can be
 * made to throw, proving admission fails closed on token loss.
 */
class ThrowingTokenWriteCacheEngine extends ArrayEngine
{
    /**
     * @var bool When true, writes to the probe-acquired-at key throw
     */
    public static bool $failTokenWrite = false;

    /**
     * @param string $key Cache key
     * @param mixed $value Value to write
     * @param \DateInterval|int|null $ttl Expiry, null for the configured duration
     * @return bool
     */
    public function set(string $key, mixed $value, DateInterval|int|null $ttl = null): bool
    {
        if (static::$failTokenWrite && str_ends_with($key, ':probe-acquired-at')) {
            throw new RuntimeException('token write failed');
        }

        return parent::set($key, $value, $ttl);
    }
}

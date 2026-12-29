<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\CircuitBreaker;

use Cake\Cache\Engine\ArrayEngine;
use RuntimeException;

/**
 * Cache engine whose increment can be switched to failing, for
 * bookkeeping-error tests.
 */
class ThrowingIncrementCacheEngine extends ArrayEngine
{
    /**
     * @var bool
     */
    public static bool $failIncrement = false;

    /**
     * @param string $key Cache key
     * @param int $offset Increment offset
     * @return int|false
     */
    public function increment(string $key, int $offset = 1): int|false
    {
        if (static::$failIncrement) {
            throw new RuntimeException('cache increment failed');
        }

        return parent::increment($key, $offset);
    }
}

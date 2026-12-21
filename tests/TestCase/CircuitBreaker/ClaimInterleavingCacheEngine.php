<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\CircuitBreaker;

use Cake\Cache\Engine\ArrayEngine;
use Closure;

/**
 * Array cache engine with a one-shot hook inside the takeover-claim
 * read, for claim-steal race regression tests: the hook runs a second
 * contender to completion between the first contender's claim read
 * and its steal write.
 */
class ClaimInterleavingCacheEngine extends ArrayEngine
{
    /**
     * @var \Closure|null Invoked once inside the second `get()` of a `probe-takeover` key
     */
    public static ?Closure $onClaimGet = null;

    /**
     * @var bool
     */
    public static bool $fired = false;

    /**
     * @var int
     */
    public static int $claimGets = 0;

    /**
     * @return void
     */
    public static function resetHooks(): void
    {
        static::$onClaimGet = null;
        static::$fired = false;
        static::$claimGets = 0;
    }

    /**
     * @param string $key Cache key
     * @param mixed $default Default value when the key is missing
     * @return mixed
     */
    public function get(string $key, mixed $default = null): mixed
    {
        $value = parent::get($key, $default);

        if (str_contains($key, 'probe-takeover')) {
            static::$claimGets++;
        }

        if (
            !static::$fired &&
            static::$claimGets === 2 &&
            static::$onClaimGet instanceof Closure &&
            str_contains($key, 'probe-takeover')
        ) {
            static::$fired = true;
            (static::$onClaimGet)();
        }

        return $value;
    }
}

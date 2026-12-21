<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\CircuitBreaker;

use Cake\Cache\Engine\FileEngine;
use Closure;

/**
 * File cache engine with a one-shot hook inside the counter fallback
 * read, for non-atomic-increment regression tests: the hook runs
 * while the breaker holds (or should hold) the fallback lock between
 * its read and its write.
 */
class FallbackInterleavingFileEngine extends FileEngine
{
    /**
     * @var \Closure|null Invoked once inside the second `get()` of an `attempts:` key
     */
    public static ?Closure $onCounterGet = null;

    /**
     * @var bool
     */
    public static bool $fired = false;

    /**
     * @var int
     */
    public static int $attemptGets = 0;

    /**
     * @return void
     */
    public static function resetHooks(): void
    {
        static::$onCounterGet = null;
        static::$fired = false;
        static::$attemptGets = 0;
    }

    /**
     * @param string $key Cache key
     * @param mixed $default Default value when the key is missing
     * @return mixed
     */
    public function get(string $key, mixed $default = null): mixed
    {
        $value = parent::get($key, $default);

        if (str_contains($key, 'attempts:')) {
            static::$attemptGets++;
        }

        if (
            !static::$fired &&
            static::$attemptGets === 2 &&
            static::$onCounterGet instanceof Closure &&
            str_contains($key, 'attempts:')
        ) {
            static::$fired = true;
            (static::$onCounterGet)();
        }

        return $value;
    }
}

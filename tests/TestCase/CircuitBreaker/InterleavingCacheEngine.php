<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\CircuitBreaker;

use Cake\Cache\Engine\ArrayEngine;
use Closure;

/**
 * Array cache engine with one-shot interleaving hooks, for concurrency
 * regression tests: hooks run inside the first matching `get()` /
 * `increment()` call, simulating a second worker acting between the
 * first worker's read/increment and any follow-up write.
 */
class InterleavingCacheEngine extends ArrayEngine
{
    /**
     * @var \Closure|null Invoked once inside the first `get()` of a `:state` key
     */
    public static ?Closure $onFirstStateGet = null;

    /**
     * @var \Closure|null Invoked once inside the first `increment()` call, with the incremented key
     */
    public static ?Closure $onFirstIncrement = null;

    /**
     * @var \Closure|null Invoked once inside the first `get()` of an `:opened_at` key
     */
    public static ?Closure $onFirstOpenedAtGet = null;

    /**
     * @var \Closure|null Invoked once inside the first `delete()` of a `:probe-acquired-at` key
     */
    public static ?Closure $onFirstProbeAcquiredAtDelete = null;

    /**
     * @var \Closure|null Invoked once inside the first `get()` of a reverse candidate key
     */
    public static ?Closure $onFirstReverseGet = null;

    /**
     * @var \Closure|null Invoked once inside the first `get()` of a candidate key
     */
    public static ?Closure $onFirstCandidateGet = null;

    /**
     * @var \Closure|null Invoked inside the `get()` of a `:state` key when the counter reaches `$stateGetHookAt`
     */
    public static ?Closure $onStateGet = null;

    /**
     * @var int Which `:state` get fires `$onStateGet` (1-based)
     */
    public static int $stateGetHookAt = 1;

    /**
     * @var bool
     */
    protected bool $stateGetFired = false;

    /**
     * @var int
     */
    protected int $stateGets = 0;

    /**
     * @var bool
     */
    protected bool $probeDeleteFired = false;

    /**
     * @var bool
     */
    protected bool $reverseGetFired = false;

    /**
     * @var bool
     */
    protected bool $candidateGetFired = false;

    /**
     * @var bool
     */
    protected bool $incrementFired = false;

    /**
     * @var bool
     */
    protected bool $openedAtGetFired = false;

    /**
     * @return void
     */
    public static function resetHooks(): void
    {
        static::$onFirstStateGet = null;
        static::$onFirstIncrement = null;
        static::$onFirstOpenedAtGet = null;
        static::$onFirstProbeAcquiredAtDelete = null;
        static::$onFirstReverseGet = null;
        static::$onFirstCandidateGet = null;
        static::$onStateGet = null;
        static::$stateGetHookAt = 1;
    }

    /**
     * @param string $key Cache key
     * @param mixed $default Default value when the key is missing
     * @return mixed
     */
    public function get(string $key, mixed $default = null): mixed
    {
        $value = parent::get($key, $default);

        if (
            !$this->stateGetFired &&
            static::$onFirstStateGet instanceof Closure &&
            str_ends_with($key, ':state')
        ) {
            $this->stateGetFired = true;
            (static::$onFirstStateGet)();
        }

        if (
            !$this->openedAtGetFired &&
            static::$onFirstOpenedAtGet instanceof Closure &&
            str_ends_with($key, ':opened_at')
        ) {
            $this->openedAtGetFired = true;
            (static::$onFirstOpenedAtGet)();
        }

        if (str_ends_with($key, ':state')) {
            $this->stateGets++;
            if (
                static::$onStateGet instanceof Closure &&
                $this->stateGets === static::$stateGetHookAt
            ) {
                (static::$onStateGet)();
            }
        }

        if (
            !$this->reverseGetFired &&
            static::$onFirstReverseGet instanceof Closure &&
            str_contains($key, ':probe-candidate:')
        ) {
            $this->reverseGetFired = true;
            (static::$onFirstReverseGet)();
        }

        if (
            !$this->candidateGetFired &&
            static::$onFirstCandidateGet instanceof Closure &&
            str_ends_with($key, ':probe-candidate')
        ) {
            $this->candidateGetFired = true;
            (static::$onFirstCandidateGet)();
        }

        return $value;
    }

    /**
     * @param string $key Cache key
     * @return bool
     */
    public function delete(string $key): bool
    {
        $result = parent::delete($key);

        if (
            !$this->probeDeleteFired &&
            static::$onFirstProbeAcquiredAtDelete instanceof Closure &&
            str_ends_with($key, ':probe-acquired-at')
        ) {
            $this->probeDeleteFired = true;
            (static::$onFirstProbeAcquiredAtDelete)();
        }

        return $result;
    }

    /**
     * @param string $key Cache key
     * @param int $offset Increment offset
     * @return int|false
     */
    public function increment(string $key, int $offset = 1): int|false
    {
        $result = parent::increment($key, $offset);

        if (!$this->incrementFired && static::$onFirstIncrement instanceof Closure) {
            $this->incrementFired = true;
            (static::$onFirstIncrement)($key);
        }

        return $result;
    }
}

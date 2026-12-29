<?php
declare(strict_types=1);

namespace Crustum\Queue\Event;

use Cake\Event\EventInterface;
use Throwable;

/**
 * Registry for job-dispatch emission.
 *
 * Always emits Crustum/Queue.Job.pending|pushed via DefaultJobDispatchEmitter
 * so application listeners can observe dispatch. Optional host emitters are
 * called afterward for their own side effects — they do not replace the
 * plugin events.
 *
 * ```php
 * JobDispatchEmitters::set(new AppJobDispatchEmitter());
 * ```
 */
class JobDispatchEmitters
{
    /**
     * @var \Crustum\Queue\Event\JobDispatchEmitterInterface|null
     */
    protected static ?JobDispatchEmitterInterface $extra = null;

    /**
     * @var \Crustum\Queue\Event\JobDispatchEmitterInterface|null
     */
    protected static ?JobDispatchEmitterInterface $default = null;

    /**
     * Register an additional host emitter.
     *
     * Pass null to clear the extra emitter; plugin events still fire.
     *
     * @param \Crustum\Queue\Event\JobDispatchEmitterInterface|null $emitter Extra emitter
     * @return void
     */
    public static function set(?JobDispatchEmitterInterface $emitter): void
    {
        self::$extra = $emitter;
    }

    /**
     * Emit pending: plugin events first, then optional host emitter.
     *
     * Returns the dispatched event for the caller to act on. A
     * throwable from the plugin pending dispatch is held while the
     * host emitter runs, then the first throwable is rethrown.
     *
     * @param class-string $jobClass Job class
     * @param array<string, mixed> $data Job data
     * @param array<string, mixed> $config Queue configuration
     * @return \Cake\Event\EventInterface|null The dispatched pending event, or null when no event was returned
     */
    public static function emitPending(string $jobClass, array $data, array $config): ?EventInterface
    {
        $event = null;
        $throwable = null;
        try {
            $default = self::default();
            $event = $default instanceof DefaultJobDispatchEmitter
                ? $default->emitPendingEvent($jobClass, $data, $config)
                : null;
            if (!$event instanceof EventInterface) {
                $default->emitPending($jobClass, $data, $config);
            }
        } catch (Throwable $caught) {
            $throwable = $caught;
        }

        try {
            self::$extra?->emitPending($jobClass, $data, $config);
        } catch (Throwable $caught) {
            $throwable ??= $caught;
        }

        if ($throwable instanceof Throwable) {
            throw $throwable;
        }

        return $event;
    }

    /**
     * Emit pushed: plugin events first, then optional host emitter.
     *
     * A throwable from the plugin pushed dispatch is held while the
     * host emitter runs, then the first throwable is rethrown.
     *
     * @param class-string $jobClass Job class
     * @param array<string, mixed> $data Job data
     * @param array<string, mixed> $config Queue configuration
     * @return void
     */
    public static function emitPushed(string $jobClass, array $data, array $config): void
    {
        $throwable = null;
        try {
            self::default()->emitPushed($jobClass, $data, $config);
        } catch (Throwable $caught) {
            $throwable = $caught;
        }

        try {
            self::$extra?->emitPushed($jobClass, $data, $config);
        } catch (Throwable $caught) {
            $throwable ??= $caught;
        }

        if ($throwable instanceof Throwable) {
            throw $throwable;
        }
    }

    /**
     * Payload builder for plugin events (always DefaultJobDispatchEmitter).
     *
     * @return \Crustum\Queue\Event\JobDispatchEmitterInterface
     */
    public static function get(): JobDispatchEmitterInterface
    {
        return self::$default ??= new DefaultJobDispatchEmitter();
    }

    /**
     * Optional host emitter, if registered.
     *
     * @return \Crustum\Queue\Event\JobDispatchEmitterInterface|null
     */
    public static function extra(): ?JobDispatchEmitterInterface
    {
        return self::$extra;
    }

    /**
     * Clear the extra emitter (tests).
     *
     * @return void
     */
    public static function clear(): void
    {
        self::$extra = null;
        self::$default = null;
    }

    /**
     * @return \Crustum\Queue\Event\JobDispatchEmitterInterface
     */
    protected static function default(): JobDispatchEmitterInterface
    {
        return self::$default ??= new DefaultJobDispatchEmitter();
    }
}

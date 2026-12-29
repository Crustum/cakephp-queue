<?php
declare(strict_types=1);

namespace Crustum\Queue\Sync;

use Cake\Core\Configure;
use Crustum\Queue\Job\SyncSuppressibleInterface;

/**
 * Resolves whether a dispatch should run in-process (sync) or enqueue.
 *
 * Order: delay, then global Configure, then job suppress, then the
 * optional syncOnly allow-list, then sync when eligible. The global check
 * runs before the job suppress hook, so a throwing `suppressSync()` cannot
 * break async dispatch when sync was toggled off at runtime.
 *
 * Delayed jobs (dispatchLater / delay) always stay async.
 */
class SyncModeResolver
{
    /**
     * Resolve whether a dispatch should run in-process (sync) or enqueue.
     *
     * @param class-string $jobClass Job class
     * @param array<string, mixed> $data Job payload
     * @param array<string, mixed> $config Queue / dispatch configuration
     * @return array{sync: bool, reason: string, allowList: bool}
     */
    public static function resolve(string $jobClass, array $data, array $config): array
    {
        if (self::hasDelay($config)) {
            return self::result(false, 'delay');
        }

        if (!self::isGlobalSyncEnabled()) {
            return self::result(false, 'global_off');
        }

        if (
            is_a($jobClass, SyncSuppressibleInterface::class, true)
            && $jobClass::suppressSync($data)
        ) {
            return self::result(false, 'suppress');
        }

        $allowList = self::syncOnly();
        if ($allowList !== [] && !in_array(ltrim($jobClass, '\\'), $allowList, true)) {
            return self::result(false, 'allow_list_miss', true);
        }

        return self::result(true, 'global', $allowList !== []);
    }

    /**
     * Whether global sync is enabled.
     *
     * @return bool
     */
    public static function isGlobalSyncEnabled(): bool
    {
        $value = Configure::read('CrustumQueue.sync', false);

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * A single non-empty string is a one-entry list; entries are
     * matched with leading `\` trimmed. Other non-array values mean
     * no restriction.
     *
     * @return list<string>
     */
    public static function syncOnly(): array
    {
        $list = Configure::read('CrustumQueue.syncOnly', []);
        if (is_string($list)) {
            $list = $list === '' ? [] : [$list];
        }
        if (!is_array($list)) {
            return [];
        }

        $classes = [];
        foreach ($list as $class) {
            if (is_string($class)) {
                $normalized = ltrim($class, '\\');
                if ($normalized !== '') {
                    $classes[] = $normalized;
                }
            }
        }

        return $classes;
    }

    /**
     * Non-`int` and positive `int` delays stay async here, so
     * downstream validation rejects a mistyped value. A negative
     * `int` stays sync-eligible.
     *
     * @param array<string, mixed> $config Dispatch config
     * @return bool
     */
    protected static function hasDelay(array $config): bool
    {
        if (!array_key_exists('delay', $config) || $config['delay'] === null) {
            return false;
        }

        if (!is_int($config['delay'])) {
            return true;
        }

        return $config['delay'] > 0;
    }

    /**
     * Build a resolution result row.
     *
     * @param bool $sync Whether sync
     * @param string $reason Reason code
     * @param bool $allowList Whether allow-list was consulted
     * @return array{sync: bool, reason: string, allowList: bool}
     */
    protected static function result(bool $sync, string $reason, bool $allowList = false): array
    {
        return [
            'sync' => $sync,
            'reason' => $reason,
            'allowList' => $allowList,
        ];
    }
}

<?php
declare(strict_types=1);

namespace Crustum\Queue\Job;

use Cake\Queue\QueueManager;

/**
 * Unique Job Identity
 *
 * Determines whether a job class is unique under the legacy
 * `$shouldBeUnique` property, computes its `QueueManager::getUniqueId()`
 * identity, and resolves the unique cache key from queue config.
 */
class UniqueJobIdentity
{
    /**
     * Check whether the job class is unique.
     *
     * @param class-string $class Job class
     * @return bool
     */
    public static function isUnique(string $class): bool
    {
        return class_exists($class) && !empty($class::$shouldBeUnique);
    }

    /**
     * Compute the unique identity for a job dispatch.
     *
     * @param class-string $class Job class
     * @param string $method Job method
     * @param array<string, mixed> $data Job data
     * @param class-string|null $dtoClass DTO class recorded on the dispatch
     * @return string
     */
    public static function id(string $class, string $method, array $data, ?string $dtoClass): string
    {
        return QueueManager::getUniqueId($class, $method, $data, $dtoClass);
    }

    /**
     * Resolve the unique cache config name for a queue config.
     *
     * `QueueManager::setConfig()` derives this key only when the queue
     * config declares `uniqueCache`.
     *
     * @param string $configName Queue config name
     * @return string|null Cache config name, or null when not configured
     */
    public static function cacheKey(string $configName): ?string
    {
        $queueConfig = QueueManager::getConfig($configName) ?? [];
        $cacheKey = $queueConfig['uniqueCacheKey'] ?? null;

        return is_string($cacheKey) && $cacheKey !== '' ? $cacheKey : null;
    }
}

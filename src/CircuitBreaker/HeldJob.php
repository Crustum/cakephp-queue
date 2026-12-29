<?php
declare(strict_types=1);

namespace Crustum\Queue\CircuitBreaker;

use Cake\Queue\Job\Message;
use Cake\Queue\QueueManager;
use Crustum\Queue\Limiter\Time;
use Throwable;
use TypeError;

/**
 * Held Job
 *
 * The identity of a queued job as seen by the breaker. The unique id and
 * dispatch timestamp survive every release, which lets a recovery strategy
 * recognise the same job across cycles.
 */
class HeldJob
{
    /**
     * @param string $uuid Stable job identity
     * @param int $createdAt Dispatch timestamp
     * @param string $name Job class name
     */
    public function __construct(
        public readonly string $uuid,
        public readonly int $createdAt,
        public readonly string $name,
    ) {
    }

    /**
     * Uuid from `_uniqueId` metadata; without it, the payload unique
     * hash for a readable target. Timestamp from `_dispatchedAt`,
     * else now. An unreadable target yields the `unknown` name.
     *
     * @param \Cake\Queue\Job\Message $message
     * @return static|null Null when no stable identity is stored
     */
    public static function fromMessage(Message $message): ?static
    {
        $name = 'unknown';
        $target = null;
        try {
            $target = $message->getTarget();
            $name = $target[0];
        } catch (Throwable) {
        }

        $metadata = $message->getMetadata();

        $uuid = $metadata['_uniqueId'] ?? null;
        if (!is_string($uuid) || $uuid === '') {
            if ($target === null) {
                return null;
            }

            try {
                $argument = $message->getArgument();
                $uuid = QueueManager::getUniqueId(
                    $target[0],
                    $target[1],
                    is_array($argument) ? $argument : [],
                    $message->getDtoClass(),
                );
            } catch (Throwable) {
                return null;
            }
        }

        $dispatchedAt = $metadata['_dispatchedAt'] ?? null;
        $createdAt = is_numeric($dispatchedAt) ? (int)$dispatchedAt : Time::now();

        try {
            return new static($uuid, $createdAt, $name);
        } catch (TypeError) {
            return new static($uuid, $createdAt, 'unknown');
        }
    }
}

<?php
declare(strict_types=1);

namespace Crustum\Queue\CircuitBreaker\Consumption;

use Cake\Cache\Cache;
use Cake\Queue\Job\Message;
use Crustum\Queue\Job\UniqueJobIdentity;
use Enqueue\Consumption\Context\MessageResult;
use Enqueue\Consumption\MessageResultExtensionInterface;
use Throwable;

/**
 * Restore Parked Unique Extension
 *
 * Runs last, after unique-lock removal. A released delivery
 * (`cqReleased` or `breakerParked` marker, delayed copy already
 * re-pushed) gets its unique entry back for the whole wait.
 */
class RestoreParkedUniqueExtension implements MessageResultExtensionInterface
{
    /**
     * @param string|null $uniqueCacheKey Cake cache config name holding unique entries, if any
     */
    public function __construct(
        protected ?string $uniqueCacheKey = null,
    ) {
    }

    /**
     * @param \Enqueue\Consumption\Context\MessageResult $context Consumed message result
     * @return void
     */
    public function onResult(MessageResult $context): void
    {
        if ($this->uniqueCacheKey === null || $this->uniqueCacheKey === '') {
            return;
        }

        $message = $context->getMessage();

        try {
            if ($message->getProperty('cqReleased') !== true && $message->getProperty('breakerParked') !== true) {
                return;
            }
        } catch (Throwable) {
            return;
        }

        $jobMessage = new Message($message, $context->getContext());

        try {
            [$class, $method] = $jobMessage->getTarget();
        } catch (Throwable) {
            return;
        }

        if (!UniqueJobIdentity::isUnique($class)) {
            return;
        }

        $uniqueId = UniqueJobIdentity::id(
            $class,
            $method,
            (array)($jobMessage->getArgument() ?? []),
            $jobMessage->getDtoClass(),
        );

        try {
            Cache::add($uniqueId, true, $this->uniqueCacheKey);
        } catch (Throwable) {
        }
    }
}

<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\Sync;

use Interop\Queue\Context;
use Interop\Queue\Message as QueueMessage;
use Interop\Queue\Processor;
use RuntimeException;
use Throwable;

/**
 * Custom processor whose `process()` throws a pre-created instance,
 * for exception-identity assertions through the sync runner.
 */
class InstanceThrowingProcessor implements Processor
{
    /**
     * @var \Throwable|null Instance thrown by `process()`
     */
    public static ?Throwable $toThrow = null;

    /**
     * Accepts (and ignores) the logger/container constructor arguments
     * the sync runner passes when resolving by class name.
     */
    public function __construct()
    {
    }

    /**
     * @param \Interop\Queue\Message $message Queue message
     * @param \Interop\Queue\Context $context Queue context
     * @return string|object
     * @throws \Throwable The pre-created instance
     */
    public function process(QueueMessage $message, Context $context): string|object
    {
        throw self::$toThrow ?? new RuntimeException('instance processor boom');
    }
}

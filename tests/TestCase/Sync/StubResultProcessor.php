<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\Sync;

use Interop\Queue\Context;
use Interop\Queue\Message as QueueMessage;
use Interop\Queue\Processor;

/**
 * Custom processor returning a preset result, for sync outcome tests
 * (already-acknowledged, reject/requeue reasons).
 */
class StubResultProcessor implements Processor
{
    /**
     * @var string|object Result returned by the next `process()` call
     */
    public static string|object $resultToReturn = Processor::ACK;

    public function __construct()
    {
    }

    /**
     * @param \Interop\Queue\Message $message Queue message
     * @param \Interop\Queue\Context $context Queue context
     * @return string|object Processing result
     */
    public function process(QueueMessage $message, Context $context): string|object
    {
        return self::$resultToReturn;
    }
}

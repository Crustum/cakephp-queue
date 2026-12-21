<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\Sync;

use Crustum\Queue\Processor\MiddlewareProcessor;
use Interop\Queue\Context;
use Interop\Queue\Message as QueueMessage;
use Interop\Queue\Processor;

/**
 * Pure Interop processor with no constructor arguments for sync tests.
 *
 * It records every invocation and delegates to `MiddlewareProcessor` so
 * the job still runs through the normal processor path.
 */
class NoArgRecordingProcessor implements Processor
{
    /**
     * @var int Total invocations across all instances
     */
    public static int $calls = 0;

    /**
     * @var int Invocations on this instance
     */
    public int $instanceCalls = 0;

    /**
     * @param \Interop\Queue\Message $message Queue message
     * @param \Interop\Queue\Context $context Queue context
     * @return string|object Processing result
     */
    public function process(QueueMessage $message, Context $context): string|object
    {
        self::$calls++;
        $this->instanceCalls++;

        return (new MiddlewareProcessor())->process($message, $context);
    }
}

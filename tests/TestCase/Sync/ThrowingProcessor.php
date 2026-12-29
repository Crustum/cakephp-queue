<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\Sync;

use Interop\Queue\Context;
use Interop\Queue\Message as QueueMessage;
use Interop\Queue\Processor;
use RuntimeException;

/**
 * Custom processor whose constructor always fails.
 */
class ThrowingProcessor implements Processor
{
    /**
     * Always fails: misconfigured processors must surface, not fall back.
     */
    public function __construct()
    {
        throw new RuntimeException('processor ctor down');
    }

    /**
     * @param \Interop\Queue\Message $message Queue message
     * @param \Interop\Queue\Context $context Queue context
     * @return string|object
     */
    public function process(QueueMessage $message, Context $context): string|object
    {
        return Processor::ACK;
    }
}

<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\Sync;

use Cake\Event\EventDispatcherTrait;
use Crustum\Queue\Processor\MiddlewareProcessor;
use Interop\Queue\Context;
use Interop\Queue\Message as QueueMessage;
use Interop\Queue\Processor;

/**
 * Custom processor dispatching a custom event on its own event
 * manager before delegating to `MiddlewareProcessor`, for snapshot
 * tests of configured listeners on non-`Processor.message.*` events.
 */
class CustomEventDispatchingProcessor implements Processor
{
    use EventDispatcherTrait;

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
     * @return string|object Processing result
     */
    public function process(QueueMessage $message, Context $context): string|object
    {
        $this->dispatchEvent('Custom.sync.event');

        return (new MiddlewareProcessor())->process($message, $context);
    }
}

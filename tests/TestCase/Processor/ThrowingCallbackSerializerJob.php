<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\Processor;

use Cake\Queue\Job\Message;
use Crustum\Queue\Contract\CallbackSerializerInterface;
use Crustum\Queue\Contract\HasCallbackSerializer;
use LogicException;
use RuntimeException;

/**
 * Job whose static `callbackSerializer()` getter always throws.
 */
class ThrowingCallbackSerializerJob implements HasCallbackSerializer
{
    /**
     * @var list<array<string, mixed>>
     */
    public static array $executed = [];

    /**
     * @var bool Whether `execute()` throws after recording the call
     */
    public static bool $throw = false;

    /**
     * @param \Cake\Queue\Job\Message $message Queue message
     * @return string
     * @throws \RuntimeException When `$throw` is set
     */
    public function execute(Message $message): string
    {
        self::$executed[] = (array)$message->getArgument();

        if (self::$throw) {
            throw new RuntimeException('serializer getter job boom');
        }

        return 'serializer-getter-response';
    }

    /**
     * @return \Crustum\Queue\Contract\CallbackSerializerInterface|null
     * @throws \LogicException Always
     */
    public static function callbackSerializer(): ?CallbackSerializerInterface
    {
        throw new LogicException('serializer getter down');
    }
}

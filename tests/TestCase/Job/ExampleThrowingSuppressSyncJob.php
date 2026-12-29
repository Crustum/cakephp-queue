<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\Job;

use Cake\Queue\Job\JobInterface;
use Cake\Queue\Job\Message;
use Crustum\Queue\Job\DispatchableInterface;
use Crustum\Queue\Job\DispatchableTrait;
use Crustum\Queue\Job\SyncSuppressibleInterface;
use Interop\Queue\Processor;
use RuntimeException;

/**
 * Dispatchable job whose `suppressSync()` hook throws.
 *
 * Used to pin resolver ordering: with global sync off the hook must not
 * be consulted, so async dispatch keeps working.
 */
class ExampleThrowingSuppressSyncJob implements JobInterface, DispatchableInterface, SyncSuppressibleInterface
{
    use DispatchableTrait;

    /**
     * @var list<array<string, mixed>>
     */
    public static array $executed = [];

    /**
     * @param array<string, mixed> $data Job payload
     * @return bool
     */
    public static function suppressSync(array $data = []): bool
    {
        throw new RuntimeException('suppress boom');
    }

    /**
     * @param \Cake\Queue\Job\Message $message Queue message
     * @return string|null
     */
    public function execute(Message $message): ?string
    {
        self::$executed[] = (array)$message->getArgument();

        return Processor::ACK;
    }
}

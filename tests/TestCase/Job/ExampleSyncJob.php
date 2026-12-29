<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\Job;

use Cake\Queue\Job\JobInterface;
use Cake\Queue\Job\Message;
use Crustum\Queue\Job\DispatchableInterface;
use Crustum\Queue\Job\DispatchableTrait;
use Interop\Queue\Processor;
use RuntimeException;
use Throwable;

/**
 * Dispatchable job that records executions and can fail/reject.
 */
class ExampleSyncJob implements JobInterface, DispatchableInterface
{
    use DispatchableTrait;

    /**
     * @var list<array<string, mixed>>
     */
    public static array $executed = [];

    /**
     * @var string|null Processor::ACK|REJECT|REQUEUE or 'throw'
     */
    public static ?string $behavior = null;

    /**
     * @var int|null Transport attempts property seen on the last execution
     */
    public static ?int $lastAttempts = null;

    /**
     * @var \Throwable|null Pre-created instance thrown when behavior is `throw`
     */
    public static ?Throwable $throwable = null;

    /**
     * @param \Cake\Queue\Job\Message $message Queue message
     * @return string|null
     */
    public function execute(Message $message): ?string
    {
        self::$executed[] = (array)$message->getArgument();
        $attempts = $message->getOriginalMessage()->getProperty('attempts');
        self::$lastAttempts = is_numeric($attempts) ? (int)$attempts : null;

        return match (self::$behavior) {
            'throw' => throw self::$throwable ?? new RuntimeException('sync job boom'),
            Processor::REJECT => Processor::REJECT,
            Processor::REQUEUE => Processor::REQUEUE,
            default => Processor::ACK,
        };
    }
}

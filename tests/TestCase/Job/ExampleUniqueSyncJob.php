<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\Job;

use Cake\Queue\Job\JobInterface;
use Cake\Queue\Job\Message;
use Closure;
use Crustum\Queue\Job\DispatchableInterface;
use Crustum\Queue\Job\DispatchableTrait;
use Interop\Queue\Processor;
use RuntimeException;
use TypeError;

/**
 * Unique dispatchable job fixture for sync unique accounting tests.
 */
class ExampleUniqueSyncJob implements JobInterface, DispatchableInterface
{
    use DispatchableTrait;

    /**
     * @var bool
     */
    public static bool $shouldBeUnique = true;

    /**
     * @var list<array<string, mixed>>
     */
    public static array $executed = [];

    /**
     * @var string|null 'throw' to fail the execution
     */
    public static ?string $behavior = null;

    /**
     * @var bool Dispatch an identical copy once from inside execute()
     */
    public static bool $redispatchOnce = false;

    /**
     * @var \Closure|null Hook invoked inside execute()
     */
    public static ?Closure $executeHook = null;

    /**
     * @var array<string, mixed>|null Metadata seen on the last execution
     */
    public static ?array $lastMetadata = null;

    /**
     * @var class-string|null DTO class seen on the last execution
     */
    public static ?string $lastDtoClass = null;

    /**
     * @var int|null Transport expire seen on the last execution
     */
    public static ?int $lastExpire = null;

    /**
     * @param \Cake\Queue\Job\Message $message Queue message
     * @return string|null
     */
    public function execute(Message $message): ?string
    {
        $data = (array)$message->getArgument();
        self::$executed[] = $data;
        self::$lastMetadata = $message->getMetadata();
        self::$lastDtoClass = $message->getDtoClass();
        $expire = $message->getOriginalMessage()->getProperty('enqueue.expire');
        self::$lastExpire = is_numeric($expire) ? (int)$expire : null;

        if (self::$executeHook instanceof Closure) {
            (self::$executeHook)();
        }

        if (self::$redispatchOnce) {
            self::$redispatchOnce = false;
            static::dispatch($data);
        }

        if (self::$behavior === 'throw') {
            throw new RuntimeException('unique sync job boom');
        }

        if (self::$behavior === 'type-error') {
            throw new TypeError('unique sync job type boom');
        }

        return Processor::ACK;
    }
}

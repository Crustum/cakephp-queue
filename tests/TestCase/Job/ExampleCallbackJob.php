<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\Job;

use Cake\Queue\Job\Message;
use Enqueue\Consumption\Result;
use Interop\Queue\Processor;
use RuntimeException;
use Throwable;

/**
 * Plain callback style job for processor tests.
 *
 * Behavior is controlled through the static `$behavior` property:
 * `'throw'` throws, `'reject'` returns REJECT, `'requeue-result'`
 * returns a requeue `Result`, `'requeue-string'` returns the REQUEUE
 * string, `'custom'` returns a plain string payload, and null means
 * success with an ACK return.
 */
class ExampleCallbackJob
{
    /**
     * @var list<array<string, mixed>>
     */
    public static array $executed = [];

    /**
     * @var string|null Behavior control for `execute()`
     */
    public static ?string $behavior = null;

    /**
     * @var list<array{exception: \Throwable, data: array<string, mixed>}>
     */
    public static array $failedCalls = [];

    /**
     * @param \Cake\Queue\Job\Message $message Queue message
     * @return mixed Job return value
     */
    public function execute(Message $message): mixed
    {
        self::$executed[] = (array)$message->getArgument();

        return match (self::$behavior) {
            'throw' => throw new RuntimeException('callback job boom'),
            'reject' => Processor::REJECT,
            'requeue-result' => Result::requeue('please retry'),
            'requeue-string' => Processor::REQUEUE,
            'custom' => 'custom-response',
            default => Processor::ACK,
        };
    }

    /**
     * Duck typed failure hook used by `CallbackProcessor`.
     *
     * @param \Throwable $throwable The failure
     * @param array<string, mixed> $data Job payload
     * @return void
     */
    public function failed(Throwable $throwable, array $data): void
    {
        self::$failedCalls[] = [
            'exception' => $throwable,
            'data' => $data,
        ];
    }
}

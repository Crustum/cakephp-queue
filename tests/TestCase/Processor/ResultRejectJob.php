<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\Processor;

use Cake\Queue\Job\Message;
use Enqueue\Consumption\Result;

/**
 * Job returning a REJECT `Result` object instead of a string.
 */
class ResultRejectJob
{
    /**
     * @var list<array<string, mixed>>
     */
    public static array $executed = [];

    /**
     * @param \Cake\Queue\Job\Message $message Queue message
     * @return \Enqueue\Consumption\Result
     */
    public function execute(Message $message): Result
    {
        self::$executed[] = (array)$message->getArgument();

        return Result::reject('nope');
    }
}

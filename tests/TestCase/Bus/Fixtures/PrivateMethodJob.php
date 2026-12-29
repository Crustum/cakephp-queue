<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\Bus\Fixtures;

use Cake\Queue\Job\Message;
use Interop\Queue\Processor;

/**
 * Job whose `execute` method is private, so the terminal cannot
 * resolve a callable for it and rejects the message.
 */
class PrivateMethodJob
{
    /**
     * @var int Execution counter
     */
    public static int $executed = 0;

    /**
     * @param \Cake\Queue\Job\Message $message Queue message
     * @return string
     */
    private function execute(Message $message): string
    {
        self::$executed++;

        return Processor::ACK;
    }
}

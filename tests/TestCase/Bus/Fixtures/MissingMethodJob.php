<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\Bus\Fixtures;

use Cake\Queue\Job\Message;
use Interop\Queue\Processor;

/**
 * Plain job used with a nonexistent method name in target pairs.
 */
class MissingMethodJob
{
    /**
     * @var int Execution counter
     */
    public static int $executed = 0;

    /**
     * @param \Cake\Queue\Job\Message $message Queue message
     * @return string
     */
    public function execute(Message $message): string
    {
        self::$executed++;

        return Processor::ACK;
    }
}

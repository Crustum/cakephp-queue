<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\Bus\Fixtures;

use Cake\Queue\Job\Message;
use Interop\Queue\Processor;

/**
 * Job with an extra public method, for release-copy field tests.
 */
class CustomMethodJob
{
    /**
     * @param \Cake\Queue\Job\Message $message Queue message
     * @return string
     */
    public function execute(Message $message): string
    {
        return Processor::ACK;
    }

    /**
     * @param \Cake\Queue\Job\Message $message Queue message
     * @return string
     */
    public function customMethod(Message $message): string
    {
        return Processor::ACK;
    }
}

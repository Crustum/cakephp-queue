<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\Job;

use Cake\Queue\Job\JobInterface;
use Cake\Queue\Job\Message;

/**
 * Unique job fixture for unique-lock tests.
 */
class ExampleUniqueJob implements JobInterface
{
    /**
     * @var bool
     */
    public static bool $shouldBeUnique = true;

    /**
     * @param \Cake\Queue\Job\Message $message Queue message
     * @return string|null
     */
    public function execute(Message $message): ?string
    {
        return null;
    }
}

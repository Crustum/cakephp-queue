<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\Bus\Fixtures;

use Cake\Queue\Job\Message;
use Interop\Queue\Processor;

/**
 * Job whose protected `execute()` is reached through a public
 * `__call`, so the terminal can execute it as a callable.
 */
class ProtectedMagicMethodJob
{
    /**
     * @var int Execution counter
     */
    public static int $executed = 0;

    /**
     * @param \Cake\Queue\Job\Message $message Queue message
     * @return string
     */
    protected function execute(Message $message): string
    {
        self::$executed++;

        return Processor::ACK;
    }

    /**
     * @param string $name Called method name
     * @param array<int, mixed> $parameters Call arguments
     * @return mixed
     */
    public function __call(string $name, array $parameters): mixed
    {
        return $this->{$name}(...$parameters);
    }
}

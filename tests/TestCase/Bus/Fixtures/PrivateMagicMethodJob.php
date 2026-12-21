<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\Bus\Fixtures;

use Interop\Queue\Processor;

/**
 * Job whose private `execute()` is reached through a public
 * `__call`, so the terminal can execute it as a callable.
 */
class PrivateMagicMethodJob
{
    /**
     * @var int Execution counter
     */
    public static int $executed = 0;

    /**
     * @return string
     */
    private function execute(): string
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

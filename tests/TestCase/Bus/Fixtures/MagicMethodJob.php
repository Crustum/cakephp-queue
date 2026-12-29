<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\Bus\Fixtures;

use Interop\Queue\Processor;

/**
 * Job whose `execute()` is handled by `__call` instead of a declared method.
 */
class MagicMethodJob
{
    /**
     * @var int Execution counter
     */
    public static int $executed = 0;

    /**
     * @param string $name Called method name
     * @param array<int, mixed> $parameters Call arguments
     * @return string
     */
    public function __call(string $name, array $parameters): string
    {
        self::$executed++;

        return Processor::ACK;
    }
}

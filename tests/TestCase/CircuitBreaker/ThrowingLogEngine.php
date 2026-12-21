<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\CircuitBreaker;

use Cake\Log\Engine\ArrayLog;
use LogicException;
use Stringable;

/**
 * Log engine whose log() always throws, for reporter-failure tests.
 */
class ThrowingLogEngine extends ArrayLog
{
    /**
     * @param string $level Log level
     * @param string|\Stringable $message Log message
     * @param array<string, mixed> $context Log context
     * @return void
     */
    public function log($level, Stringable|string $message, array $context = []): void
    {
        throw new LogicException('reporter down');
    }
}

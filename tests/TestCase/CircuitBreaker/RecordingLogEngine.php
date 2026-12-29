<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\CircuitBreaker;

use Cake\Log\Engine\ArrayLog;
use Stringable;

/**
 * Log engine capturing records for report-path assertions.
 */
class RecordingLogEngine extends ArrayLog
{
    /**
     * @var list<array{level: string, message: string}>
     */
    public static array $records = [];

    /**
     * @param string $level Log level
     * @param string|\Stringable $message Log message
     * @param array<string, mixed> $context Log context
     * @return void
     */
    public function log($level, Stringable|string $message, array $context = []): void
    {
        static::$records[] = ['level' => (string)$level, 'message' => (string)$message];
    }
}

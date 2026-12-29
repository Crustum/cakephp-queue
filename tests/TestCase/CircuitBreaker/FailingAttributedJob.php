<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\CircuitBreaker;

use Cake\Queue\Job\JobInterface;
use Cake\Queue\Job\Message;
use Crustum\Queue\CircuitBreaker\Attribute\UseCircuitBreakerAttribute;
use RuntimeException;

/**
 * Attributed job that always fails, for same-service
 * attribute-plus-queue trip counting.
 */
#[UseCircuitBreakerAttribute('attr-service')]
class FailingAttributedJob implements JobInterface
{
    /**
     * @var list<array<string, mixed>>
     */
    public static array $executed = [];

    /**
     * @param \Cake\Queue\Job\Message $message Queue message
     * @return string|null
     */
    public function execute(Message $message): ?string
    {
        self::$executed[] = (array)$message->getArgument();

        throw new RuntimeException('attributed job failed');
    }
}

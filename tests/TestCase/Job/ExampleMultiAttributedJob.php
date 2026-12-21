<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\Job;

use Cake\Queue\Job\JobInterface;
use Cake\Queue\Job\Message;
use Crustum\Queue\CircuitBreaker\Attribute\UseCircuitBreakerAttribute;

/**
 * Job gated by two circuit-breaker attribute declarations.
 */
#[UseCircuitBreakerAttribute('attr-a')]
#[UseCircuitBreakerAttribute('attr-b')]
class ExampleMultiAttributedJob implements JobInterface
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

        return null;
    }
}

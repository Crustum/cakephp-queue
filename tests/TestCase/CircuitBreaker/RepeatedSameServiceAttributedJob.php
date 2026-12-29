<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\CircuitBreaker;

use Cake\Queue\Job\JobInterface;
use Cake\Queue\Job\Message;
use Crustum\Queue\CircuitBreaker\Attribute\UseCircuitBreakerAttribute;

/**
 * Job declaring the same circuit-breaker service twice; the
 * repeated declaration must collapse to the first.
 */
#[UseCircuitBreakerAttribute('repeat-service')]
#[UseCircuitBreakerAttribute('repeat-service', release: 99)]
class RepeatedSameServiceAttributedJob implements JobInterface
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

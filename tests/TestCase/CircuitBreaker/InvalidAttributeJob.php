<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\CircuitBreaker;

use Cake\Queue\Job\JobInterface;
use Cake\Queue\Job\Message;
use Crustum\Queue\CircuitBreaker\Attribute\UseCircuitBreakerAttribute;

/**
 * Job whose circuit-breaker attribute cannot be instantiated
 * (`release` is not an integer), proving attribute containment.
 */
#[UseCircuitBreakerAttribute('attr-service', release: 'abc')]
class InvalidAttributeJob implements JobInterface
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

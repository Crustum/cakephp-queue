<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\Job;

use Cake\Queue\Job\JobInterface;
use Cake\Queue\Job\Message;
use Crustum\Queue\Contract\MiddlewareAwareInterface;
use Crustum\Queue\Job\DispatchableInterface;
use Crustum\Queue\Job\DispatchableTrait;
use Crustum\Queue\Middleware\Skip;
use Interop\Queue\Processor;
use RuntimeException;

/**
 * Middleware-aware job for pipeline tests (plain JobInterface path).
 */
class ExampleMiddlewareJob implements JobInterface, DispatchableInterface, MiddlewareAwareInterface
{
    use DispatchableTrait;

    /**
     * @var list<array<string, mixed>>
     */
    public static array $executed = [];

    /**
     * @var bool
     */
    public static bool $skip = false;

    /**
     * @var string|null `'throw'` throws, Processor::REJECT and
     *  Processor::REQUEUE return the matching string, `'null'` returns
     *  null, null succeeds with an ACK return
     */
    public static ?string $behavior = null;

    /**
     * @param \Cake\Queue\Job\Message $message Queue message
     * @return string|null
     */
    public function execute(Message $message): ?string
    {
        self::$executed[] = (array)$message->getArgument();

        if (self::$behavior === 'throw') {
            throw new RuntimeException('middleware job boom');
        }

        return match (self::$behavior) {
            Processor::REJECT => Processor::REJECT,
            Processor::REQUEUE => Processor::REQUEUE,
            'null' => null,
            default => Processor::ACK,
        };
    }

    /**
     * @param \Cake\Queue\Job\Message $message Job message
     * @return list<\Crustum\Queue\Contract\MiddlewareInterface>
     */
    public function middleware(Message $message): array
    {
        if (!self::$skip) {
            return [];
        }

        return [Skip::when(true)];
    }
}

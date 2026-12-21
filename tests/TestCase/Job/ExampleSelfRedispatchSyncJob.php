<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\Job;

use Cake\Queue\Job\JobInterface;
use Cake\Queue\Job\Message;
use Crustum\Queue\Job\DispatchableInterface;
use Crustum\Queue\Job\DispatchableTrait;
use Interop\Queue\Processor;

/**
 * Non-unique dispatchable job that re-dispatches itself from `execute()`
 * while the payload depth is below `$maxDepth`.
 *
 * In sync mode each nested dispatch runs immediately (recursion); async
 * it would enqueue the next copy instead.
 */
class ExampleSelfRedispatchSyncJob implements JobInterface, DispatchableInterface
{
    use DispatchableTrait;

    /**
     * @var list<int>
     */
    public static array $depths = [];

    /**
     * @var int Deepest payload depth that still re-dispatches
     */
    public static int $maxDepth = 0;

    /**
     * @param \Cake\Queue\Job\Message $message Queue message
     * @return string|null
     */
    public function execute(Message $message): ?string
    {
        $data = (array)$message->getArgument();
        $depth = is_int($data['depth'] ?? null) ? $data['depth'] : 0;
        self::$depths[] = $depth;

        if ($depth < self::$maxDepth) {
            static::dispatch(['depth' => $depth + 1]);
        }

        return Processor::ACK;
    }
}

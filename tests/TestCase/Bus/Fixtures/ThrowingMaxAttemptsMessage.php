<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\Bus\Fixtures;

use Cake\Queue\Job\Message;
use LogicException;

/**
 * Message whose max-attempts read throws, so the fail-fast mark
 * itself fails.
 */
class ThrowingMaxAttemptsMessage extends Message
{
    /**
     * @return int|null
     * @throws \LogicException Always
     */
    public function getMaxAttempts(): ?int
    {
        throw new LogicException('mark down');
    }
}

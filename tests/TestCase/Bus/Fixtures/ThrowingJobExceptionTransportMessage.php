<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\Bus\Fixtures;

use Enqueue\Null\NullMessage;
use LogicException;

/**
 * Transport message whose `jobException` property write always
 * fails, so recording the job exception itself fails.
 */
class ThrowingJobExceptionTransportMessage extends NullMessage
{
    /**
     * @param string $name Property name
     * @param mixed $value Property value
     * @return void
     * @throws \LogicException For the `jobException` property
     */
    public function setProperty(string $name, mixed $value): void
    {
        if ($name === 'jobException') {
            throw new LogicException('jobException record down');
        }

        parent::setProperty($name, $value);
    }
}

<?php
declare(strict_types=1);

namespace Crustum\Queue\Job;

use Cake\Queue\Consumption\LimitAttemptsExtension;
use Cake\Queue\Job\Message;

/**
 * Fail Fast Marker
 *
 * Shared mark for fail-fast policies: jumps the transport attempts
 * property to the job max attempts so attempt limiting converts
 * the outcome to the regular failed path. Without a declared max
 * attempts the message is left untouched.
 */
class FailFastMarker
{
    /**
     * @param \Cake\Queue\Job\Message $message Job message
     * @return void
     */
    public static function mark(Message $message): void
    {
        $maxAttempts = $message->getMaxAttempts();
        if ($maxAttempts !== null) {
            $message->getOriginalMessage()->setProperty(
                LimitAttemptsExtension::ATTEMPTS_PROPERTY,
                $maxAttempts,
            );
        }
    }
}

<?php
declare(strict_types=1);

namespace Crustum\Queue\Contract;

/**
 * Retry Delay Aware Interface
 *
 * Implemented by exceptions that carry a preferred retry delay: a job
 * turning a provider response into an exception can tell the consume
 * side how long to wait before the released copy becomes available.
 * A `null` return means the exception has no delay preference and the
 * caller falls back to its own backoff configuration.
 */
interface RetryDelayAwareInterface
{
    /**
     * Get the retry delay requested by this exception.
     *
     * @return int|null Delay in seconds, or null when there is no preference
     */
    public function retryDelay(): ?int;
}

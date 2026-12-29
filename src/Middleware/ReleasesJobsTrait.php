<?php
declare(strict_types=1);

namespace Crustum\Queue\Middleware;

use Cake\Queue\Job\Message;
use Crustum\Queue\Job\JobReleaser;
use Interop\Queue\Processor;
use RuntimeException;

/**
 * Releases Jobs
 *
 * Shared deferral helper for job middleware. Delegates to
 * `JobReleaser`, so deferral preserves method, identity, stamps,
 * remaining expires, and frees the unique entry before re-push.
 * A skipped duplicate copy throws instead of acknowledging a copy
 * that was never accepted. Sync deferral throws: there is no later
 * in-process delivery.
 */
trait ReleasesJobsTrait
{
    /**
     * Re-push the job with a delay and acknowledge the current copy.
     *
     * @param object $job Job instance (unused, kept for call-site symmetry)
     * @param \Cake\Queue\Job\Message $message Job message
     * @param int $delay Seconds before the copy becomes available
     * @return string Always `Processor::ACK`
     * @throws \RuntimeException In sync mode (no later in-process), or when the released copy is skipped as a duplicate
     */
    protected function release(object $job, Message $message, int $delay = 0): string
    {
        $accepted = (new JobReleaser())->releaseMessage($message, $delay);
        if (!$accepted) {
            throw new RuntimeException(
                'Released copy was skipped as a duplicate unique job.',
            );
        }

        return Processor::ACK;
    }
}

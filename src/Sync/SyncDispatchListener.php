<?php
declare(strict_types=1);

namespace Crustum\Queue\Sync;

use Cake\Event\EventListenerInterface;
use Crustum\Queue\Event\JobPendingEvent;

/**
 * Records the sync decision on Crustum/Queue.Job.pending in both
 * outcomes, overwriting any earlier `sync` data; the trait acts on
 * it after the pending dispatch completes, so every pending
 * listener runs, including those after this one (priority 999).
 * `stopPropagation()` before this listener runs opts out of sync (no
 * decision recorded; the job queues async); a stop afterwards does
 * not undo the recorded decision. A throwing `suppressSync()`
 * propagates to the caller.
 */
class SyncDispatchListener implements EventListenerInterface
{
    /**
     * @inheritDoc
     */
    public function implementedEvents(): array
    {
        return [
            'Crustum/Queue.Job.pending' => [
                'callable' => 'onJobPending',
                'priority' => 999,
            ],
        ];
    }

    /**
     * Record the resolved sync decision on the event.
     *
     * @param \Crustum\Queue\Event\JobPendingEvent $event Pending event
     * @return void
     */
    public function onJobPending(JobPendingEvent $event): void
    {
        $payload = $event->getPayload();
        $jobClass = $payload['job'] ?? null;
        if (!is_string($jobClass) || !class_exists($jobClass)) {
            return;
        }

        $body = $payload['body'] ?? [];
        $data = [];
        if (is_array($body) && isset($body['args'][0]) && is_array($body['args'][0])) {
            $data = $body['args'][0];
        }

        $config = $event->getOptions();
        $resolution = SyncModeResolver::resolve($jobClass, $data, $config);
        $event->setData('sync', $resolution['sync']);
        $event->setResult([
            'sync' => $resolution['sync'],
            'resolution' => $resolution,
        ]);
    }
}

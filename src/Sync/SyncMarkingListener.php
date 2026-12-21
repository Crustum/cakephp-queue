<?php
declare(strict_types=1);

namespace Crustum\Queue\Sync;

use Cake\Event\EventInterface;
use Cake\Event\EventListenerInterface;

/**
 * Listener marking events with `sync => true` at the floor priority
 * (`PHP_INT_MIN`), so global listeners merged by Cake observe the
 * marker at ordinary priorities. Cake merges global handlers ahead
 * of local handlers within a bucket, so a global handler in the
 * floor bucket itself (or ahead of it) can still run first.
 *
 * Entries use method-string callables on purpose: Cake's detach path
 * (`EventManager::off()` with a listener) rebuilds first-class
 * callables and compares them loosely, so a method-string entry
 * detaches cleanly while a fresh closure per `implementedEvents()`
 * call would not match the attached one.
 */
readonly class SyncMarkingListener implements EventListenerInterface
{
    /**
     * Create the marking listener for the given event names.
     *
     * @param list<string> $names Event names to mark
     */
    public function __construct(
        protected array $names,
    ) {
    }

    /**
     * Mark every configured event name at the floor priority.
     *
     * @return array<string, mixed>
     */
    public function implementedEvents(): array
    {
        $events = [];
        foreach ($this->names as $name) {
            $events[$name] = [
                ['callable' => 'markSync', 'priority' => PHP_INT_MIN],
            ];
        }

        return $events;
    }

    /**
     * Set `sync => true` on the event.
     *
     * @param \Cake\Event\EventInterface<object> $event Event
     * @return void
     */
    public function markSync(EventInterface $event): void
    {
        $event->setData('sync', true);
    }
}

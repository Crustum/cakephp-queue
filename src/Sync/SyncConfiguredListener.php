<?php
declare(strict_types=1);

namespace Crustum\Queue\Sync;

/**
 * Sync handler listener rebuilt from the attach-time snapshot of the
 * configured `Queue.listener`: one marking handler at the floor
 * priority followed by each configured callable at its own snapshot
 * bucket priority (including string priorities), per event.
 *
 * `BusFactory` attaches those entries as separate Cake handlers on
 * the processor's manager, so global listeners interleave by
 * priority and every handler observes `sync === true`.
 */
readonly class SyncConfiguredListener extends SyncMarkingListener
{
    /**
     * Create the listener from snapshot entries and always-marked names.
     *
     * @param array<string, list<array{callable: mixed, priority: int|string}>> $configuredEntriesByEvent Configured handlers from the attach-time snapshot, per event
     * @param list<string> $names Processor.message.* event names that always carry marking
     */
    public function __construct(
        private array $configuredEntriesByEvent,
        array $names,
    ) {
        parent::__construct($names);
    }

    /**
     * Return marking-first handler entries per event.
     *
     * @return array<string, mixed>
     */
    public function implementedEvents(): array
    {
        $marking = ['callable' => 'markSync', 'priority' => PHP_INT_MIN];
        $events = [];
        foreach ($this->names as $name) {
            $events[$name] = [$marking, ...$this->floorPriorityEntries($this->configuredEntriesByEvent[$name] ?? [])];
        }
        foreach ($this->configuredEntriesByEvent as $name => $entries) {
            $events[$name] ??= [$marking, ...$this->floorPriorityEntries($entries)];
        }

        return $events;
    }

    /**
     * Raise string priorities Cake sorts ahead of the floor bucket
     * to the floor bucket, where the marking entry listed first in
     * each event still runs ahead of them.
     *
     * @param list<array{callable: mixed, priority: int|string}> $entries Snapshot handler entries
     * @return list<array{callable: mixed, priority: int|string}>
     */
    protected function floorPriorityEntries(array $entries): array
    {
        $normalized = [];
        foreach ($entries as $entry) {
            $priority = $entry['priority'];
            if (is_string($priority) && !is_numeric($priority) && strcmp($priority, (string)PHP_INT_MIN) < 0) {
                $entry['priority'] = PHP_INT_MIN;
            }
            $normalized[] = $entry;
        }

        return $normalized;
    }
}

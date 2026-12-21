<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\Sync;

use Cake\Event\EventInterface;
use Cake\Event\EventListenerInterface;

/**
 * Captures Processor.message.* events using the array handler forms
 * Cake accepts in `implementedEvents()`: a `callable`/`priority` config,
 * an array callable wrapped in a config, a bare Closure, and a list of
 * handlers for one event.
 *
 * Priority 5 runs ahead of Cake's default priority 10; the sync runner
 * must still mark `sync => true` before this listener observes events.
 */
class ArrayFormProcessorListener implements EventListenerInterface
{
    /**
     * @var list<array{name: string, sync: mixed}>
     */
    public static array $events = [];

    /**
     * @return void
     */
    public static function reset(): void
    {
        self::$events = [];
    }

    /**
     * @inheritDoc
     */
    public function implementedEvents(): array
    {
        return [
            'Processor.message.seen' => [
                // Array callable form on purpose (see rector.php skip): sync
                // listeners must accept it exactly like Cake's EventManager.
                'callable' => [$this, 'record'],
                'priority' => 5,
            ],
            'Processor.message.start' => [
                'callable' => 'record',
                'priority' => 5,
            ],
            'Processor.message.success' => [
                static function (EventInterface $event): void {
                    self::$events[] = [
                        'name' => $event->getName(),
                        'sync' => $event->getData('sync'),
                    ];
                },
                'record',
            ],
        ];
    }

    /**
     * @param \Cake\Event\EventInterface<object> $event Processor event
     * @return void
     */
    public function record(EventInterface $event): void
    {
        self::$events[] = [
            'name' => $event->getName(),
            'sync' => $event->getData('sync'),
        ];
    }
}

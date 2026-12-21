<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\Sync;

use Cake\Event\EventInterface;
use Cake\Event\EventListenerInterface;

/**
 * Captures Processor.message.* events for composite-delegate contract
 * tests: prioritised handler configs (exact order), a bare single
 * Closure entry (not in a list), and a bare-Closure-first handler list.
 */
class ListenerContractProcessorListener implements EventListenerInterface
{
    /**
     * @var list<array{label: string, name: string, sync: mixed}>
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
     * @param string $label Handler label
     * @param \Cake\Event\EventInterface<object> $event Processor event
     * @return void
     */
    protected static function capture(string $label, EventInterface $event): void
    {
        self::$events[] = [
            'label' => $label,
            'name' => $event->getName(),
            'sync' => $event->getData('sync'),
        ];
    }

    /**
     * @inheritDoc
     */
    public function implementedEvents(): array
    {
        return [
            'Processor.message.start' => [
                ['callable' => 'recordP20', 'priority' => 20],
                ['callable' => 'recordP10', 'priority' => 10],
                ['callable' => 'recordP1', 'priority' => 1],
            ],
            'Processor.message.seen' => static function (EventInterface $event): void {
                self::capture('bare-closure', $event);
            },
            'Processor.message.success' => [
                static function (EventInterface $event): void {
                    self::capture('closure', $event);
                },
                'recordDefault',
            ],
        ];
    }

    /**
     * @param \Cake\Event\EventInterface<object> $event Processor event
     * @return void
     */
    public function recordP20(EventInterface $event): void
    {
        self::capture('p20', $event);
    }

    /**
     * @param \Cake\Event\EventInterface<object> $event Processor event
     * @return void
     */
    public function recordP10(EventInterface $event): void
    {
        self::capture('p10', $event);
    }

    /**
     * @param \Cake\Event\EventInterface<object> $event Processor event
     * @return void
     */
    public function recordP1(EventInterface $event): void
    {
        self::capture('p1', $event);
    }

    /**
     * @param \Cake\Event\EventInterface<object> $event Processor event
     * @return void
     */
    public function recordDefault(EventInterface $event): void
    {
        self::capture('record', $event);
    }
}

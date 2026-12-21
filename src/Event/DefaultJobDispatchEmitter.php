<?php
declare(strict_types=1);

namespace Crustum\Queue\Event;

use Cake\Event\EventInterface;

/**
 * Default emitter: Crustum/Queue.Job.pending|pushed via EventDispatcher.
 */
class DefaultJobDispatchEmitter implements JobDispatchEmitterInterface
{
    /**
     * @param \Crustum\Queue\Event\EventDispatcher|null $dispatcher Dispatcher
     */
    public function __construct(
        protected ?EventDispatcher $dispatcher = null,
    ) {
    }

    /**
     * @inheritDoc
     */
    public function emitPending(string $jobClass, array $data, array $config): void
    {
        $this->emitPendingEvent($jobClass, $data, $config);
    }

    /**
     * Emit pending and return the dispatched event.
     *
     * @param class-string $jobClass Job class
     * @param array<string, mixed> $data Job data
     * @param array<string, mixed> $config Queue configuration
     * @return \Cake\Event\EventInterface<\Crustum\Queue\Event\JobPendingEvent> The dispatched pending event
     */
    public function emitPendingEvent(string $jobClass, array $data, array $config): EventInterface
    {
        $payload = $this->buildPayload($jobClass, $data, $config);

        return $this->dispatcher()->dispatchJobPending(
            $config['config'] ?? 'default',
            $config['queue'] ?? $config['config'] ?? 'default',
            $payload,
            $config,
        );
    }

    /**
     * @inheritDoc
     */
    public function emitPushed(string $jobClass, array $data, array $config): void
    {
        $payload = $this->buildPayload($jobClass, $data, $config);
        $this->dispatcher()->dispatchJobPushed(
            $config['config'] ?? 'default',
            $config['queue'] ?? $config['config'] ?? 'default',
            $payload,
            $config,
        );
    }

    /**
     * @inheritDoc
     */
    public function buildPayload(string $jobClass, array $data, array $config = []): array
    {
        $metadata = is_array($config['metadata'] ?? null) ? $config['metadata'] : [];
        $id = is_string($metadata['_uniqueId'] ?? null)
            ? $metadata['_uniqueId']
            : hash('sha256', $jobClass . '|' . json_encode($data));

        $dtoClass = $config['dtoClass'] ?? null;

        $payload = [
            'id' => $id,
            'job' => $jobClass,
            'body' => [
                'class' => [$jobClass, 'execute'],
                'args' => [$data],
            ],
            'metadata' => $metadata,
        ];
        if (is_string($dtoClass) && $dtoClass !== '') {
            $payload['dtoClass'] = $dtoClass;
        }

        return $payload;
    }

    /**
     * @return \Crustum\Queue\Event\EventDispatcher
     */
    protected function dispatcher(): EventDispatcher
    {
        return $this->dispatcher ??= EventDispatcher::instance();
    }
}

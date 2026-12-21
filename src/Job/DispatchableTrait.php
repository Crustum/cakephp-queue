<?php
declare(strict_types=1);

namespace Crustum\Queue\Job;

use Cake\Event\EventInterface;
use Cake\I18n\DateTime;
use Cake\Queue\Dto\DtoManager;
use Cake\Queue\QueueManager;
use Crustum\Queue\Event\JobDataMutators;
use Crustum\Queue\Event\JobDispatchEmitters;
use Crustum\Queue\QueuePlugin;
use Crustum\Queue\Sync\SyncJobRunner;
use Crustum\Queue\Sync\SyncModeResolver;

/**
 * Trait DispatchableTrait
 *
 * Provides static methods for self-dispatching jobs with queue configuration
 * and pending/pushed events (plugin events + optional host emitter).
 */
trait DispatchableTrait
{
    /**
     * Dispatch the job to the queue with the given data and optional overrides.
     *
     * When sync mode handles the dispatch, emits pushed (with sync => true) then
     * runs SyncJobRunner in-process and skips QueueManager::push.
     *
     * The trait's `$data` snapshot is authoritative in both modes:
     * pending payload mutations do not change what sync executes or
     * async queues. The recorded pending decision must also agree
     * with resolving this snapshot, so pending listeners mutating
     * the event payload, options, or `sync` flag cannot change
     * eligibility, while a plain `stopPropagation()` before the
     * decision listener records nothing and opts out. A `sync`
     * override is ignored: the trait owns that flag and sets it
     * only for the sync pushed event. A non-unique self-dispatch
     * from `execute()` recurses immediately in sync mode, and a
     * throwing `pushed` listener prevents sync execution
     * (releasing any unique claim) whereas async the job is
     * already queued. The sync listener is attached lazily here,
     * so runtime-enabled sync takes effect; resolution stays per
     * dispatch.
     *
     * DTO/command objects are serialized at entry (never mutated); the envelope
     * (tags, _uniqueId) travels in $config['metadata'], never inside $data.
     *
     * @param object|array<string, mixed> $data Job payload (array or DTO/command object)
     * @param array<string, mixed> $overrides Runtime configuration overrides
     * @return void
     */
    public static function dispatch(array|object $data = [], array $overrides = []): void
    {
        $config = array_merge(static::resolveQueueConfig(), $overrides);
        unset($config['sync']);

        $dtoClass = is_object($data) ? $data::class : null;
        if (is_object($data)) {
            $data = DtoManager::serialize($data);
        } elseif (array_key_exists('dtoClass', $config)) {
            $dtoClass = is_string($config['dtoClass']) && !empty($config['dtoClass'])
                ? $config['dtoClass']
                : null;
            unset($config['dtoClass']);
            if ($dtoClass !== null) {
                $config['dtoClass'] = $dtoClass;
            }
        }

        /** @var array<string, mixed> $data */

        $tags = is_array($data['tags'] ?? null) ? $data['tags'] : [];
        unset($data['tags']);
        unset($data['_uniqueId']);

        if (is_a(static::class, TaggableInterface::class, true)) {
            $taggableClass = static::class;
            $tags = static::mergeTags($tags, $taggableClass::createTags($data));
        }

        $metadata = is_array($config['metadata'] ?? null) ? $config['metadata'] : [];
        $metadataTags = is_array($metadata['tags'] ?? null) ? $metadata['tags'] : [];
        $metadata['tags'] = static::mergeTags(
            static::mergeTags($metadataTags, $tags),
            [static::class],
        );
        $metadata['_uniqueId'] ??= DateTime::now()->getTimestamp() . '-' . uniqid();
        $metadata['_dispatchedAt'] ??= DateTime::now()->getTimestamp();
        if (is_numeric($config['timeout'] ?? null)) {
            $metadata['timeout'] = (int)$config['timeout'];
        }
        $config['metadata'] = $metadata;

        if ($dtoClass !== null) {
            $config['dtoClass'] = $dtoClass;
        }

        $data = JobDataMutators::prepare(static::class, $data, $config);

        if (SyncModeResolver::isGlobalSyncEnabled()) {
            QueuePlugin::registerSyncListener();
        }

        $pendingEvent = static::emitJobPendingEvent($data, $config);
        $recordedSync = false;
        if ($pendingEvent instanceof EventInterface) {
            $recordedResult = $pendingEvent->getResult();
            $recordedSync = $pendingEvent->getData('sync') === true
                || (is_array($recordedResult) && ($recordedResult['sync'] ?? null) === true);
        }
        if ($recordedSync && SyncModeResolver::resolve(static::class, $data, $config)['sync'] === true) {
            $syncConfig = $config;
            $syncConfig['sync'] = true;
            SyncJobRunner::run(
                static::class,
                $data,
                $syncConfig,
                null,
                static function () use ($data, $syncConfig): void {
                    static::emitJobPushedEvent($data, $syncConfig);
                },
            );

            return;
        }

        $result = QueueManager::push(static::class, $data, $config);
        if (!$result->isSkipped()) {
            static::emitJobPushedEvent($data, $config);
        }
    }

    /**
     * Dispatch the job to the queue with a delay.
     *
     * @param object|array<string, mixed> $data Job payload (array or DTO/command object)
     * @param int $delaySeconds Delay in seconds
     * @param array<string, mixed> $overrides Runtime configuration overrides
     * @return void
     */
    public static function dispatchLater(array|object $data, int $delaySeconds, array $overrides = []): void
    {
        $overrides['delay'] = $delaySeconds;
        static::dispatch($data, $overrides);
    }

    /**
     * Resolve the queue configuration for the job.
     *
     * @return array<string, mixed>
     */
    protected static function resolveQueueConfig(): array
    {
        $defaultConfig = [
            'queue' => 'default',
            'config' => 'default',
            'maxAttempts' => 3,
            'retryDelay' => 60,
        ];

        if (is_a(static::class, ConfigurableInterface::class, true) && method_exists(static::class, 'getQueueConfig')) {
            return static::getQueueConfig();
        }

        return $defaultConfig;
    }

    /**
     * Emit a job pending event (before enqueue).
     *
     * @param array<string, mixed> $data Job data
     * @param array<string, mixed> $config Queue configuration
     * @return \Cake\Event\EventInterface<\Crustum\Queue\Event\JobPendingEvent>|null The dispatched pending event
     */
    protected static function emitJobPendingEvent(array $data, array $config): ?EventInterface
    {
        return JobDispatchEmitters::emitPending(static::class, $data, $config);
    }

    /**
     * Emit a job pushed event (after enqueue).
     *
     * @param array<string, mixed> $data Job data
     * @param array<string, mixed> $config Queue configuration
     * @return void
     */
    protected static function emitJobPushedEvent(array $data, array $config): void
    {
        JobDispatchEmitters::emitPushed(static::class, $data, $config);
    }

    /**
     * Build the payload for pending/pushed events.
     *
     * @param array<string, mixed> $data Job data
     * @return array<string, mixed>
     */
    protected static function buildEventPayload(array $data): array
    {
        return JobDispatchEmitters::get()->buildPayload(static::class, $data);
    }

    /**
     * Merge tag lists uniquely.
     *
     * @param array<int|string, mixed> $base Base tags
     * @param array<int|string, mixed> $extra Extra tags
     * @return array<int, string>
     */
    protected static function mergeTags(array $base, array $extra): array
    {
        $merged = [];
        foreach (array_merge($base, $extra) as $tag) {
            if (!is_string($tag)) {
                continue;
            }

            if ($tag === '') {
                continue;
            }

            $merged[$tag] = $tag;
        }

        return array_values($merged);
    }
}

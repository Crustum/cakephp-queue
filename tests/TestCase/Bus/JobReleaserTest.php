<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\Bus;

use ArrayObject;
use Cake\Cache\Cache;
use Cake\Cache\Engine\ArrayEngine;
use Cake\Log\Log;
use Cake\Queue\Bus\Envelope;
use Cake\Queue\Bus\Stamp\JobMessageStamp;
use Cake\Queue\Bus\Stamp\ReceivedStamp;
use Cake\Queue\Bus\StampInterface;
use Cake\Queue\Job\Message;
use Cake\Queue\QueueManager;
use Cake\Queue\TestSuite\QueueTrait;
use Cake\TestSuite\TestCase;
use Crustum\Queue\Job\JobReleaser;
use Crustum\Queue\Test\TestCase\Bus\Fixtures\ThrowingDeleteCacheEngine;
use Crustum\Queue\Test\TestCase\CircuitBreaker\ThrowingLogEngine;
use Crustum\Queue\Test\TestCase\Job\ExampleFailingJob;
use Crustum\Queue\Test\TestCase\Job\ExampleUniqueJob;
use Enqueue\Null\NullContext;
use Enqueue\Null\NullMessage;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use stdClass;

/**
 * JobReleaser Test Case
 */
class JobReleaserTest extends TestCase
{
    use QueueTrait;

    /**
     * @param mixed $target Target pair
     * @return \Cake\Queue\Job\Message
     */
    protected function messageFor(mixed $target): Message
    {
        $transport = new NullMessage((string)json_encode([
            'class' => $target,
            'args' => [['id' => 1]],
            'data' => ['id' => 1],
            'requeueOptions' => ['config' => 'default', 'queue' => 'default', 'priority' => null],
        ]));

        return new Message($transport, new NullContext());
    }

    /**
     * A string-but-nonexistent class surfaces the releaser's
     * documented `RuntimeException`, not Cake's `InvalidArgumentException`
     * from `QueueManager::push()`.
     *
     * @return void
     */
    public function testReleaseMessageWithMissingClassThrowsRuntimeException(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('malformed target');

        (new JobReleaser())->releaseMessage($this->messageFor(['Missing\Clazz', 'execute']), 5);
    }

    /**
     * An empty class string surfaces the same documented
     * `RuntimeException`.
     *
     * @return void
     */
    public function testReleaseMessageWithEmptyClassThrowsRuntimeException(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('malformed target');

        (new JobReleaser())->releaseMessage($this->messageFor(['', 'execute']), 5);
    }

    /**
     * A non-string pair surfaces the documented malformed-target
     * `RuntimeException` instead of a `TypeError`.
     *
     * @return void
     */
    public function testReleaseMessageWithNonStringPairThrowsRuntimeException(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('malformed target');

        (new JobReleaser())->releaseMessage($this->messageFor([123, 456]), 5);
    }

    /**
     * An associative target pair is validated before destructuring:
     * no undefined-key warnings, just the documented
     * malformed-target `RuntimeException`, and `cqReleased` unset.
     *
     * @return void
     */
    public function testReleaseMessageWithAssociativePairThrowsWithoutWarnings(): void
    {
        $warnings = [];
        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });

        try {
            (new JobReleaser())->releaseMessage(
                $this->messageFor(['class' => ExampleFailingJob::class, 'method' => 'execute']),
                5,
            );
            $this->fail('Expected a malformed-target RuntimeException.');
        } catch (RuntimeException $runtimeException) {
            $this->assertStringContainsString('malformed target', $runtimeException->getMessage());
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $warnings);
    }

    /**
     * A global-class target passes the releaser's own class check
     * but fails vendor push resolution: the leaked vendor
     * `InvalidArgumentException` is wrapped into the documented
     * `RuntimeException` (with previous), and `cqReleased` is unset.
     *
     * @return void
     */
    public function testReleaseMessageWithGlobalClassWrapsPushFailure(): void
    {
        $message = $this->messageFor([stdClass::class, 'execute']);

        try {
            (new JobReleaser())->releaseMessage($message, 5);
            $this->fail('Expected a RuntimeException wrapping the push failure.');
        } catch (RuntimeException $runtimeException) {
            $this->assertStringContainsString('could not push', $runtimeException->getMessage());
            $this->assertInstanceOf(InvalidArgumentException::class, $runtimeException->getPrevious());
        }

        $this->assertNull($message->getOriginalMessage()->getProperty('cqReleased'));
        $this->assertSame([], $this->getQueuedJobsByClass(stdClass::class));
    }

    /**
     * A sendable stamp whose `toArray()` throws fails inside push:
     * the throwable is wrapped into the documented
     * `RuntimeException` (with previous), and `cqReleased` is unset.
     *
     * @return void
     */
    public function testReleaseWithThrowingStampToArrayWrapsPushFailure(): void
    {
        $message = $this->messageFor([ExampleFailingJob::class, 'execute']);
        $stamp = new class implements StampInterface {
            /**
             * @return array<string, mixed>
             * @throws \LogicException Always
             */
            public function toArray(): array
            {
                throw new LogicException('toArray down');
            }

            /**
             * @param array<string, mixed> $data Stamp data
             * @return static
             */
            public static function fromArray(array $data): static
            {
                return new static();
            }
        };
        $envelope = new Envelope(new ArrayObject(['id' => 1]), [
            new JobMessageStamp($message),
            new ReceivedStamp('test'),
            $stamp,
        ]);

        try {
            (new JobReleaser())->release($envelope, 5);
            $this->fail('Expected a RuntimeException wrapping the push failure.');
        } catch (RuntimeException $runtimeException) {
            $this->assertStringContainsString('could not push', $runtimeException->getMessage());
            $previous = $runtimeException->getPrevious();
            $this->assertInstanceOf(LogicException::class, $previous);
            $this->assertSame('toArray down', $previous->getMessage());
        }

        $this->assertNull($message->getOriginalMessage()->getProperty('cqReleased'));
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleFailingJob::class));
    }

    /**
     * A target class whose autoloading throws surfaces the
     * documented malformed-target `RuntimeException`, not the
     * autoload throwable escaping the target check.
     *
     * @return void
     */
    public function testReleaseMessageWithThrowingAutoloadThrowsRuntimeException(): void
    {
        $loader = static function (string $class): void {
            if ($class === 'ThrowOnLoadReleaserJob') {
                throw new LogicException('autoload down');
            }
        };
        spl_autoload_register($loader);

        try {
            (new JobReleaser())->releaseMessage($this->messageFor(['ThrowOnLoadReleaserJob', 'execute']), 5);
            $this->fail('Expected a malformed-target RuntimeException.');
        } catch (RuntimeException $runtimeException) {
            $this->assertStringContainsString('malformed target', $runtimeException->getMessage());
        } finally {
            spl_autoload_unregister($loader);
        }
    }

    /**
     * An accepted release sets `cqReleased` on the consumed message
     * (only after push acceptance) and queues exactly one copy.
     *
     * @return void
     */
    public function testSuccessfulReleaseSetsCqReleasedAndQueuesCopy(): void
    {
        $message = $this->messageFor([ExampleFailingJob::class, 'execute']);

        $accepted = (new JobReleaser())->releaseMessage($message, 5);

        $this->assertTrue($accepted);
        $this->assertTrue($message->getOriginalMessage()->getProperty('cqReleased'));
        $this->assertCount(1, $this->getQueuedJobsByClass(ExampleFailingJob::class));
    }

    /**
     * A skipped-duplicate push leaves `cqReleased` unset on the
     * consumed message. The free step is stubbed out so the
     * queued unique entry still occupies the identity
     * when the released copy is pushed.
     *
     * @return void
     */
    public function testSkippedDuplicatePushLeavesCqReleasedUnset(): void
    {
        if (in_array('default', QueueManager::configured(), true)) {
            QueueManager::drop('default');
        }
        QueueManager::setConfig('default', [
            'url' => 'test:',
            'queue' => 'default',
            'uniqueCache' => [
                'className' => 'Array',
                'prefix' => 'test_bus_releaser_unique_',
            ],
        ]);

        try {
            $first = QueueManager::push([ExampleUniqueJob::class, 'execute'], ['id' => 1]);
            $this->assertFalse($first->isSkipped());

            $releaser = new class extends JobReleaser {
                /**
                 * @param string $class Job class
                 * @param string $method Job method
                 * @param array<string, mixed> $data Job data
                 * @param string|null $dtoClass DTO class recorded on the message
                 * @param string $configName Queue config name
                 * @return void
                 */
                public function freeUniqueEntry(
                    string $class,
                    string $method,
                    array $data,
                    ?string $dtoClass,
                    string $configName,
                ): void {
                }
            };
            $message = $this->messageFor([ExampleUniqueJob::class, 'execute']);

            $accepted = $releaser->releaseMessage($message, 5);

            $this->assertFalse($accepted);
            $this->assertNull($message->getOriginalMessage()->getProperty('cqReleased'));
            $this->assertCount(1, $this->getQueuedJobsByClass(ExampleUniqueJob::class));
        } finally {
            $uniqueCacheKey = 'Cake/Queue.queueUnique.default';
            if (in_array($uniqueCacheKey, Cache::configured(), true)) {
                Cache::drop($uniqueCacheKey);
            }
            if (in_array('default', QueueManager::configured(), true)) {
                QueueManager::drop('default');
            }
            QueueManager::setConfig('default', [
                'url' => 'null:',
                'queue' => 'default',
            ]);
        }
    }

    /**
     * Configure the `default` queue with a unique cache, returning
     * the derived unique cache config name for cleanup.
     *
     * @param string $uniqueCacheEngine Unique cache engine class
     * @return string
     */
    protected function configureUniqueDefaultQueue(string $uniqueCacheEngine = ArrayEngine::class): string
    {
        if (in_array('default', QueueManager::configured(), true)) {
            QueueManager::drop('default');
        }
        QueueManager::setConfig('default', [
            'url' => 'test:',
            'queue' => 'default',
            'uniqueCache' => [
                'className' => $uniqueCacheEngine,
                'prefix' => 'test_bus_releaser_unique_log_',
            ],
        ]);

        return 'Cake/Queue.queueUnique.default';
    }

    /**
     * Restore the `default` queue config after unique-queue tests.
     *
     * @param string $uniqueCacheKey Derived unique cache config name
     * @return void
     */
    protected function restoreDefaultQueue(string $uniqueCacheKey): void
    {
        if (in_array($uniqueCacheKey, Cache::configured(), true)) {
            Cache::drop($uniqueCacheKey);
        }
        if (in_array('default', QueueManager::configured(), true)) {
            QueueManager::drop('default');
        }
        QueueManager::setConfig('default', [
            'url' => 'null:',
            'queue' => 'default',
        ]);
    }

    /**
     * A throwing log engine cannot replace the documented
     * skipped-duplicate `RuntimeException` from `release()`.
     *
     * @return void
     */
    public function testReleaseWithSkippedDuplicateAndThrowingLogThrowsRuntimeDuplicate(): void
    {
        $uniqueCacheKey = $this->configureUniqueDefaultQueue();
        $previousLogConfig = Log::getConfig('default');
        Log::drop('default');
        Log::setConfig('default', ['className' => ThrowingLogEngine::class]);

        try {
            $first = QueueManager::push([ExampleUniqueJob::class, 'execute'], ['id' => 1]);
            $this->assertFalse($first->isSkipped());

            $releaser = new class extends JobReleaser {
                /**
                 * @param string $class Job class
                 * @param string $method Job method
                 * @param array<string, mixed> $data Job data
                 * @param string|null $dtoClass DTO class recorded on the message
                 * @param string $configName Queue config name
                 * @return void
                 */
                public function freeUniqueEntry(
                    string $class,
                    string $method,
                    array $data,
                    ?string $dtoClass,
                    string $configName,
                ): void {
                }
            };
            $message = $this->messageFor([ExampleUniqueJob::class, 'execute']);
            $envelope = new Envelope(new ArrayObject(['id' => 1]), [
                new JobMessageStamp($message),
                new ReceivedStamp('test'),
            ]);

            $releaser->release($envelope, 5);
            $this->fail('Expected a skipped-duplicate RuntimeException.');
        } catch (RuntimeException $runtimeException) {
            $this->assertStringContainsString('skipped as a duplicate', $runtimeException->getMessage());
        } finally {
            Log::drop('default');
            if (is_array($previousLogConfig)) {
                Log::setConfig('default', $previousLogConfig);
            }
            $this->restoreDefaultQueue($uniqueCacheKey);
        }
    }

    /**
     * A failing unique-entry free whose log write also fails
     * cannot abort the release: the copy is still pushed.
     *
     * @return void
     */
    public function testFreeUniqueEntryFailureWithThrowingLogStillPushes(): void
    {
        $uniqueCacheKey = $this->configureUniqueDefaultQueue(ThrowingDeleteCacheEngine::class);
        $previousLogConfig = Log::getConfig('default');
        Log::drop('default');
        Log::setConfig('default', ['className' => ThrowingLogEngine::class]);

        try {
            $accepted = (new JobReleaser())->releaseMessage(
                $this->messageFor([ExampleUniqueJob::class, 'execute']),
                5,
            );

            $this->assertTrue($accepted);
            $this->assertCount(1, $this->getQueuedJobsByClass(ExampleUniqueJob::class));
        } finally {
            Log::drop('default');
            if (is_array($previousLogConfig)) {
                Log::setConfig('default', $previousLogConfig);
            }
            $this->restoreDefaultQueue($uniqueCacheKey);
        }
    }
}

<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\CircuitBreaker;

use Cake\Cache\Cache;
use Cake\Queue\QueueManager;
use Cake\TestSuite\TestCase;
use Crustum\Queue\CircuitBreaker\Client\ParkAwareEnqueueClient;
use Crustum\Queue\Test\TestCase\Job\ExampleUniqueJob;
use Enqueue\Consumption\ChainExtension;
use Enqueue\Consumption\Context\MessageResult;
use Enqueue\Consumption\ExtensionInterface;
use Enqueue\Consumption\MessageResultExtensionInterface;
use Enqueue\Null\NullContext;
use Enqueue\Null\NullMessage;
use Interop\Queue\Consumer;
use Interop\Queue\Processor;
use InvalidArgumentException;
use Psr\Log\NullLogger;

/**
 * Park Aware Enqueue Client Test Case
 *
 * The client subclass appends the parked-unique restore extension after
 * whatever runtime chain the worker passes to `consume()`, so a parked
 * unique delivery keeps its lock for the whole park wait. The queue
 * connection name travels in the client `url` extensions section under
 * the `breaker_connection` key; the client reads it, removes it before
 * the parent config normalization, and derives the unique cache key
 * from the registered queue configuration.
 */
class ParkAwareEnqueueClientTest extends TestCase
{
    /**
     * @var string
     */
    protected string $connection = 'parked_unique_client';

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        if (in_array($this->connection, QueueManager::configured(), true)) {
            QueueManager::drop($this->connection);
        }

        QueueManager::setConfig($this->connection, [
            'url' => $this->clientUrl(),
            'clientClass' => ParkAwareEnqueueClient::class,
            'uniqueCache' => [
                'className' => 'Array',
                'prefix' => 'parked_unique_client_',
            ],
        ]);
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        if (in_array($this->connection, QueueManager::configured(), true)) {
            QueueManager::drop($this->connection);
        }

        $cacheKey = 'Cake/Queue.queueUnique.' . $this->connection;
        if (in_array($cacheKey, Cache::configured(), true)) {
            Cache::drop($cacheKey);
        }

        parent::tearDown();
    }

    /**
     * @return array<string, mixed>
     */
    protected function clientUrl(): array
    {
        return [
            'transport' => ['dsn' => 'null:'],
            'extensions' => ['breaker_connection' => $this->connection],
        ];
    }

    /**
     * @return string
     */
    protected function uniqueCacheKey(): string
    {
        return 'Cake/Queue.queueUnique.' . $this->connection;
    }

    /**
     * @return string
     */
    protected function uniqueId(): string
    {
        return QueueManager::getUniqueId(ExampleUniqueJob::class, 'execute', ['id' => 1], null);
    }

    /**
     * @return \Enqueue\Consumption\Context\MessageResult
     */
    protected function parkedMessageResult(): MessageResult
    {
        $body = [
            'class' => [ExampleUniqueJob::class, 'execute'],
            'args' => [['id' => 1]],
            'data' => ['id' => 1],
            'requeueOptions' => ['config' => 'default', 'priority' => null, 'queue' => 'default'],
        ];
        $message = new NullMessage((string)json_encode($body));
        $message->setProperty('breakerParked', true);

        return new MessageResult(
            new NullContext(),
            $this->createStub(Consumer::class),
            $message,
            Processor::ACK,
            time(),
            new NullLogger(),
        );
    }

    /**
     * Client test double exposing the chain builder of the subclass.
     *
     * @param string|array<string, mixed> $config Client config
     * @return \Crustum\Queue\CircuitBreaker\Client\ParkAwareEnqueueClient
     */
    protected function exposedClient(string|array $config): ParkAwareEnqueueClient
    {
        return new class ($config) extends ParkAwareEnqueueClient {
            /**
             * @param \Enqueue\Consumption\ExtensionInterface|null $runtimeExtension Runtime extension
             * @return \Enqueue\Consumption\ExtensionInterface
             */
            public function exposeChain(?ExtensionInterface $runtimeExtension = null): ExtensionInterface
            {
                return $this->withParkedUniqueRestore($runtimeExtension);
            }
        };
    }

    /**
     * @return void
     */
    public function testEngineBuildsParkAwareClientFromClientClass(): void
    {
        $client = QueueManager::engine($this->connection);

        $this->assertInstanceOf(ParkAwareEnqueueClient::class, $client);
    }

    /**
     * The restore extension runs after the runtime chain and restores the
     * entry into the cache pool derived from the named connection.
     *
     * @return void
     */
    public function testChainRestoresParkedEntryAfterRuntimeChain(): void
    {
        $cacheKey = $this->uniqueCacheKey();
        $uniqueId = $this->uniqueId();

        $probe = new class ($cacheKey, $uniqueId) implements MessageResultExtensionInterface {
            /**
             * @var bool|null
             */
            public ?bool $entrySeenOnCall = null;

            /**
             * @param string $cacheKey Unique cache config name
             * @param string $uniqueId Unique entry id
             */
            public function __construct(
                protected string $cacheKey,
                protected string $uniqueId,
            ) {
            }

            /**
             * @param \Enqueue\Consumption\Context\MessageResult $context Consumed message result
             * @return void
             */
            public function onResult(MessageResult $context): void
            {
                $this->entrySeenOnCall = (bool)Cache::read($this->uniqueId, $this->cacheKey);
            }
        };

        $client = $this->exposedClient($this->clientUrl());
        $chain = $client->exposeChain(new ChainExtension([$probe]));

        $chain->onResult($this->parkedMessageResult());

        $this->assertFalse($probe->entrySeenOnCall);
        $this->assertTrue(Cache::read($uniqueId, $cacheKey));
    }

    /**
     * Without a runtime extension the restore extension still runs.
     *
     * @return void
     */
    public function testChainWithoutRuntimeExtensionRestoresParkedEntry(): void
    {
        $client = $this->exposedClient($this->clientUrl());
        $chain = $client->exposeChain();

        $chain->onResult($this->parkedMessageResult());

        $this->assertTrue(Cache::read($this->uniqueId(), $this->uniqueCacheKey()));
    }

    /**
     * Without the connection key the restore stays disabled: a plain
     * string DSN client consumes parked deliveries without touching
     * the unique cache.
     *
     * @return void
     */
    public function testClientWithoutConnectionKeyDoesNotRestore(): void
    {
        $client = $this->exposedClient('null:');
        $chain = $client->exposeChain();

        $chain->onResult($this->parkedMessageResult());

        $this->assertNull(Cache::read($this->uniqueId(), $this->uniqueCacheKey()));
    }

    /**
     * A connection key naming no registered queue configuration fails
     * loudly at client build instead of silently disabling the restore.
     *
     * @return void
     */
    public function testUnknownConnectionKeyThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/no_such_connection_xyz/');

        new ParkAwareEnqueueClient([
            'transport' => ['dsn' => 'null:'],
            'extensions' => ['breaker_connection' => 'no_such_connection_xyz'],
        ]);
    }

    /**
     * A non-string connection key fails loudly at client build.
     *
     * @return void
     */
    public function testNonStringConnectionKeyThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/breaker_connection/');

        new ParkAwareEnqueueClient([
            'transport' => ['dsn' => 'null:'],
            'extensions' => ['breaker_connection' => 42],
        ]);
    }
}

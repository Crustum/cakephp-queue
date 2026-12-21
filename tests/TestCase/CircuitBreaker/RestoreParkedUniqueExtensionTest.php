<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\CircuitBreaker;

use Cake\Cache\Cache;
use Cake\Queue\QueueManager;
use Cake\TestSuite\TestCase;
use Crustum\Queue\CircuitBreaker\Consumption\RestoreParkedUniqueExtension;
use Crustum\Queue\Test\TestCase\Job\ExampleUniqueJob;
use Enqueue\Consumption\Context\MessageResult;
use Enqueue\Null\NullContext;
use Enqueue\Null\NullMessage;
use Interop\Queue\Consumer;
use Interop\Queue\Processor;
use Psr\Log\NullLogger;

/**
 * Restore Parked Unique Extension Test Case
 *
 * The consumption extension runs after the unique-lock removal
 * extension: a parked delivery (marker property set by the breaker
 * middleware) gets its unique entry back, so duplicates stay blocked
 * for the whole park wait.
 */
class RestoreParkedUniqueExtensionTest extends TestCase
{
    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        Cache::setConfig('test_unique_restore', CircuitTestEngines::cacheConfig('test_unique_restore_'));
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        Cache::drop('test_unique_restore');
        parent::tearDown();
    }

    /**
     * @param bool $parked Whether the breaker park marker is set
     * @return \Enqueue\Consumption\Context\MessageResult
     */
    protected function messageResult(bool $parked): MessageResult
    {
        $body = [
            'class' => [ExampleUniqueJob::class, 'execute'],
            'args' => [['id' => 1]],
            'data' => ['id' => 1],
            'requeueOptions' => ['config' => 'default', 'priority' => null, 'queue' => 'default'],
        ];
        $message = new NullMessage((string)json_encode($body));
        if ($parked) {
            $message->setProperty('breakerParked', true);
        }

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
     * @return string
     */
    protected function uniqueId(): string
    {
        return QueueManager::getUniqueId(ExampleUniqueJob::class, 'execute', ['id' => 1], null);
    }

    /**
     * @return void
     */
    public function testParkedDeliveryRestoresUniqueEntry(): void
    {
        $extension = new RestoreParkedUniqueExtension('test_unique_restore');

        $extension->onResult($this->messageResult(true));

        $this->assertTrue(Cache::read($this->uniqueId(), 'test_unique_restore'));
    }

    /**
     * @return void
     */
    public function testUnparkedDeliveryDoesNotRestoreUniqueEntry(): void
    {
        $extension = new RestoreParkedUniqueExtension('test_unique_restore');

        $extension->onResult($this->messageResult(false));

        $this->assertNull(Cache::read($this->uniqueId(), 'test_unique_restore'));
    }
}

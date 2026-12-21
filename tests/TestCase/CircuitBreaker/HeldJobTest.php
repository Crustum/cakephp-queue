<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\CircuitBreaker;

use Cake\I18n\DateTime;
use Cake\Queue\Job\Message;
use Cake\TestSuite\TestCase;
use Crustum\Queue\CircuitBreaker\HeldJob;
use Crustum\Queue\Test\TestCase\Job\ExampleFailingJob;
use Crustum\Queue\Test\TestCase\Middleware\MiddlewareTestTrait;
use Enqueue\Null\NullContext;
use Enqueue\Null\NullMessage;

/**
 * Held Job Test Case
 *
 * Identity comes from the per-dispatch `_uniqueId` stored in envelope
 * metadata; without it there is no stable identity (null), and identical
 * payloads from different dispatches never collapse into one another.
 */
class HeldJobTest extends TestCase
{
    use MiddlewareTestTrait;

    /**
     * @return void
     */
    public function testReturnsNullWithoutUniqueId(): void
    {
        // No stored identity and no readable target: no identity at all.
        // (With a readable target the payload hash fallback applies —
        // see testIdentityFallsBackToPayloadHashWithoutUniqueId.)
        $body = ['data' => ['id' => 1]];
        $message = new Message(
            new NullMessage((string)json_encode($body)),
            new NullContext(),
        );

        $this->assertNull(HeldJob::fromMessage($message));
    }

    /**
     * @return void
     */
    public function testReadsStoredIdentity(): void
    {
        $message = $this->buildMiddlewareMessage(
            ExampleFailingJob::class,
            ['id' => 1],
            false,
            ['_uniqueId' => 'job-1', '_dispatchedAt' => 1234],
        );

        $held = HeldJob::fromMessage($message);

        $this->assertInstanceOf(HeldJob::class, $held);
        $this->assertSame('job-1', $held->uuid);
        $this->assertSame(1234, $held->createdAt);
        $this->assertSame(ExampleFailingJob::class, $held->name);
    }

    /**
     * @return void
     */
    public function testReturnsNullWhenUniqueIdOnlyInData(): void
    {
        // A `_uniqueId` inside job data is not envelope identity and is
        // ignored as such; identity comes from the payload hash instead.
        $message = $this->buildMiddlewareMessage(
            ExampleFailingJob::class,
            ['id' => 1, '_uniqueId' => 'legacy-1', '_dispatchedAt' => 99],
        );

        $held = HeldJob::fromMessage($message);

        $this->assertInstanceOf(HeldJob::class, $held);
        $this->assertNotSame('legacy-1', $held->uuid);
        $this->assertNotSame(99, $held->createdAt);
    }

    /**
     * @return void
     */
    public function testCreatedAtDefaultsToNowWithoutDispatchedAt(): void
    {
        DateTime::setTestNow(new DateTime('2026-01-01 12:00:00'));
        try {
            $message = $this->buildMiddlewareMessage(
                ExampleFailingJob::class,
                ['id' => 1],
                false,
                ['_uniqueId' => 'job-no-date'],
            );

            $held = HeldJob::fromMessage($message);

            $this->assertInstanceOf(HeldJob::class, $held);
            $this->assertSame(DateTime::now()->getTimestamp(), $held->createdAt);
        } finally {
            DateTime::setTestNow();
        }
    }

    /**
     * @return void
     */
    public function testUnknownNameWhenTargetUnreadable(): void
    {
        $body = [
            'data' => ['id' => 1],
            'metadata' => ['_uniqueId' => 'job-no-target', '_dispatchedAt' => 4242],
        ];
        $message = new Message(
            new NullMessage((string)json_encode($body)),
            new NullContext(),
        );

        $held = HeldJob::fromMessage($message);

        $this->assertInstanceOf(HeldJob::class, $held);
        $this->assertSame('job-no-target', $held->uuid);
        $this->assertSame(4242, $held->createdAt);
        $this->assertSame('unknown', $held->name);
    }

    /**
     * A non-string target name counts as an unreadable target and
     * yields the unknown name with the stored identity intact.
     *
     * @return void
     */
    public function testUnknownNameWhenTargetNameIsNotString(): void
    {
        $body = [
            'class' => [123, 'execute'],
            'data' => ['id' => 1],
            'metadata' => ['_uniqueId' => 'job-tampered-target', '_dispatchedAt' => 4242],
        ];
        $message = new Message(
            new NullMessage((string)json_encode($body)),
            new NullContext(),
        );

        $held = HeldJob::fromMessage($message);

        $this->assertInstanceOf(HeldJob::class, $held);
        $this->assertSame('job-tampered-target', $held->uuid);
        $this->assertSame(4242, $held->createdAt);
        $this->assertSame('unknown', $held->name);
    }

    /**
     * Jobs dispatched without the trait carry no `_uniqueId`; identity
     * falls back to the payload hash, stable across parks of the same
     * payload and distinct across different payloads.
     *
     * @return void
     */
    public function testIdentityFallsBackToPayloadHashWithoutUniqueId(): void
    {
        $first = HeldJob::fromMessage($this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 1]));
        $second = HeldJob::fromMessage($this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 1]));
        $other = HeldJob::fromMessage($this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 2]));

        $this->assertInstanceOf(HeldJob::class, $first);
        $this->assertInstanceOf(HeldJob::class, $second);
        $this->assertInstanceOf(HeldJob::class, $other);
        $this->assertSame($first->uuid, $second->uuid);
        $this->assertNotSame($first->uuid, $other->uuid);
        $this->assertNotSame('', $first->uuid);
    }

    /**
     * @return void
     */
    public function testIdenticalPayloadsKeepDistinctIdentities(): void
    {
        $first = HeldJob::fromMessage($this->buildMiddlewareMessage(
            ExampleFailingJob::class,
            ['id' => 1],
            false,
            ['_uniqueId' => 'dispatch-a', '_dispatchedAt' => 1000],
        ));
        $second = HeldJob::fromMessage($this->buildMiddlewareMessage(
            ExampleFailingJob::class,
            ['id' => 1],
            false,
            ['_uniqueId' => 'dispatch-b', '_dispatchedAt' => 1000],
        ));

        $this->assertInstanceOf(HeldJob::class, $first);
        $this->assertInstanceOf(HeldJob::class, $second);
        $this->assertNotSame($first->uuid, $second->uuid);
    }
}

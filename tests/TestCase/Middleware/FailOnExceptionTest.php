<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\Middleware;

use Cake\Queue\Attribute\JobAttributeReader;
use Cake\Queue\Consumption\LimitAttemptsExtension;
use Cake\Queue\Job\Message;
use Cake\TestSuite\TestCase;
use Crustum\Queue\Middleware\FailOnException;
use Crustum\Queue\MiddlewareRunner;
use Crustum\Queue\Test\TestCase\Bus\Fixtures\ThrowingMaxAttemptsMessage;
use Crustum\Queue\Test\TestCase\Job\ExampleFailingJob;
use Enqueue\Null\NullContext;
use Enqueue\Null\NullMessage;
use Interop\Queue\Processor;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

/**
 * FailOnException Test Case
 */
class FailOnExceptionTest extends TestCase
{
    use MiddlewareTestTrait;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        ExampleFailingJob::$maxAttempts = 1;
        JobAttributeReader::clearCache();
    }

    /**
     * @return void
     */
    public function testMatchedExceptionBumpsAttemptsAndRethrows(): void
    {
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 1]);
        $job = new ExampleFailingJob();

        try {
            MiddlewareRunner::run(
                $job,
                $message,
                static function (): string {
                    throw new RuntimeException('fatal');
                },
                [new FailOnException([RuntimeException::class])],
            );
            $this->fail('Expected RuntimeException.');
        } catch (RuntimeException $runtimeException) {
            $this->assertSame('fatal', $runtimeException->getMessage());
        }

        $this->assertSame(
            ExampleFailingJob::$maxAttempts,
            $message->getOriginalMessage()->getProperty(LimitAttemptsExtension::ATTEMPTS_PROPERTY),
        );
    }

    /**
     * @return void
     */
    public function testUnmatchedExceptionRethrowsWithoutBump(): void
    {
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 2]);
        $job = new ExampleFailingJob();

        try {
            MiddlewareRunner::run(
                $job,
                $message,
                static function (): string {
                    throw new InvalidArgumentException('retryable');
                },
                [new FailOnException([RuntimeException::class])],
            );
            $this->fail('Expected InvalidArgumentException.');
        } catch (InvalidArgumentException $invalidArgumentException) {
            $this->assertSame('retryable', $invalidArgumentException->getMessage());
        }

        $this->assertNull(
            $message->getOriginalMessage()->getProperty(LimitAttemptsExtension::ATTEMPTS_PROPERTY),
        );
    }

    /**
     * @return void
     */
    public function testClosureCallbackAndPassThrough(): void
    {
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 3]);
        $job = new ExampleFailingJob();
        $seen = [];

        $result = MiddlewareRunner::run(
            $job,
            $message,
            static fn(object $job, Message $message): string => Processor::ACK,
            [new FailOnException(static function (object $e, object $job) use (&$seen): bool {
                $seen[] = $e::class;

                return true;
            })],
        );

        $this->assertSame(Processor::ACK, $result);
        $this->assertSame([], $seen);
    }

    /**
     * A throwing callback cannot mask the job exception: the
     * original throwable propagates instead of the callback
     * throwable, and no fail-fast mark is applied.
     *
     * @return void
     */
    public function testThrowingCallbackRethrowsOriginalWithoutMark(): void
    {
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 4]);
        $middleware = new FailOnException(
            static fn(): bool => throw new LogicException('callback down'),
        );

        try {
            MiddlewareRunner::run(
                new ExampleFailingJob(),
                $message,
                static function (): string {
                    throw new RuntimeException('fatal');
                },
                [$middleware],
            );
            $this->fail('Expected RuntimeException.');
        } catch (RuntimeException $runtimeException) {
            $this->assertSame('fatal', $runtimeException->getMessage());
        }

        $this->assertNull(
            $message->getOriginalMessage()->getProperty(LimitAttemptsExtension::ATTEMPTS_PROPERTY),
        );
    }

    /**
     * A failing fail-fast mark cannot mask the job exception: the
     * original throwable propagates instead of the mark throwable.
     *
     * @return void
     */
    public function testThrowingMarkRethrowsOriginal(): void
    {
        $transport = new NullMessage((string)json_encode([
            'class' => [ExampleFailingJob::class, 'execute'],
            'args' => [['id' => 5]],
            'data' => ['id' => 5],
            'requeueOptions' => ['config' => 'default', 'queue' => 'default', 'priority' => null],
        ]));
        $message = new ThrowingMaxAttemptsMessage($transport, new NullContext());
        $middleware = new FailOnException([RuntimeException::class]);

        try {
            MiddlewareRunner::run(
                new ExampleFailingJob(),
                $message,
                static function (): string {
                    throw new RuntimeException('fatal');
                },
                [$middleware],
            );
            $this->fail('Expected RuntimeException.');
        } catch (RuntimeException $runtimeException) {
            $this->assertSame('fatal', $runtimeException->getMessage());
        }
    }

    /**
     * Invalid exception lists are rejected at construction instead
     * of silently never matching.
     *
     * @return void
     */
    public function testInvalidExceptionListsThrowAtConstruction(): void
    {
        foreach ([[123], ['Missing\Clazz'], []] as $list) {
            try {
                new FailOnException($list);
                $this->fail('Expected InvalidArgumentException for list: ' . json_encode($list));
            } catch (InvalidArgumentException $invalid) {
                $this->assertStringContainsString('FailOnException exception list', $invalid->getMessage());
            }
        }
    }
}

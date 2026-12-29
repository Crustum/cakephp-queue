<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\Bus;

use ArrayObject;
use Cake\Event\EventInterface;
use Cake\Event\EventManager;
use Cake\Log\Log;
use Cake\Queue\Attribute\JobAttributeReader;
use Cake\Queue\Bus\BusMiddlewareInterface;
use Cake\Queue\Bus\BusProcessor;
use Cake\Queue\Bus\BusStackInterface;
use Cake\Queue\Bus\Envelope;
use Cake\Queue\Bus\MessageBus;
use Cake\Queue\Bus\Middleware\ProcessorAdapterMiddleware;
use Cake\Queue\Bus\Stamp\HandledStamp;
use Cake\Queue\Bus\Stamp\JobMessageStamp;
use Cake\Queue\Bus\Stamp\ReceivedStamp;
use Cake\Queue\Consumption\LimitAttemptsExtension;
use Cake\Queue\Job\Message;
use Cake\TestSuite\TestCase;
use Crustum\Queue\Bus\Middleware\FailOnExceptionMiddleware;
use Crustum\Queue\Test\TestCase\Bus\Fixtures\ThrowingJobExceptionTransportMessage;
use Crustum\Queue\Test\TestCase\Bus\Fixtures\ThrowingMaxAttemptsMessage;
use Crustum\Queue\Test\TestCase\CircuitBreaker\TestStamp;
use Crustum\Queue\Test\TestCase\CircuitBreaker\ThrowingLogEngine;
use Crustum\Queue\Test\TestCase\Job\ExampleFailingJob;
use Crustum\Queue\Test\TestCase\Middleware\MiddlewareTestTrait;
use Enqueue\Consumption\Context\MessageResult;
use Enqueue\Consumption\Result;
use Enqueue\Null\NullContext;
use Enqueue\Null\NullMessage;
use Interop\Queue\Consumer;
use Interop\Queue\Context;
use Interop\Queue\Message as QueueMessage;
use Interop\Queue\Processor;
use Interop\Queue\Queue;
use InvalidArgumentException;
use LogicException;
use Psr\Log\NullLogger;
use RuntimeException;
use Throwable;

/**
 * FailOnExceptionMiddleware Test Case
 */
class FailOnExceptionMiddlewareTest extends TestCase
{
    use MiddlewareTestTrait;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        ExampleFailingJob::$maxAttempts = 3;
        JobAttributeReader::clearCache();
    }

    /**
     * @param \Cake\Queue\Job\Message $message Job message
     * @return \Cake\Queue\Bus\Envelope
     */
    protected function envelopeFor(Message $message): Envelope
    {
        return new Envelope(new ArrayObject((array)$message->getArgument()), [
            new JobMessageStamp($message),
            new ReceivedStamp('test'),
        ]);
    }

    /**
     * @param mixed $result Handled result returned by the terminal
     * @param \Throwable|null $throwable Exception thrown by the terminal instead of returning
     * @param \Throwable|null $jobException Recorded job exception set on the transport message
     * @return \Cake\Queue\Bus\BusMiddlewareInterface
     */
    protected function terminal(mixed $result = null, ?Throwable $throwable = null, ?Throwable $jobException = null): BusMiddlewareInterface
    {
        return new class ($result, $throwable, $jobException) implements BusMiddlewareInterface {
            /**
             * @param mixed $result Handled result
             * @param \Throwable|null $throwable Exception to throw
             * @param \Throwable|null $jobException Recorded job exception to set
             */
            public function __construct(
                protected mixed $result,
                protected ?Throwable $throwable,
                protected ?Throwable $jobException,
            ) {
            }

            /**
             * @param \Cake\Queue\Bus\Envelope $envelope Envelope
             * @param \Cake\Queue\Bus\BusStackInterface $stack Stack
             * @return \Cake\Queue\Bus\Envelope
             * @throws \Throwable Configured throwable
             */
            public function handle(Envelope $envelope, BusStackInterface $stack): Envelope
            {
                if ($this->jobException instanceof Throwable) {
                    $message = $envelope->getLastStamp(JobMessageStamp::class)?->getMessage();
                    $message?->getOriginalMessage()->setProperty('jobException', $this->jobException);
                }

                if ($this->throwable instanceof Throwable) {
                    throw $this->throwable;
                }

                return $envelope->withStamp(new HandledStamp($this->result));
            }
        };
    }

    /**
     * @return void
     */
    public function testHandledRequeueWithMatchingExceptionListMarksAttemptsAndKeepsOutcome(): void
    {
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 1]);
        $middleware = new FailOnExceptionMiddleware([RuntimeException::class]);
        $bus = new MessageBus([
            $middleware,
            $this->terminal(result: Processor::REQUEUE, jobException: new RuntimeException('boom')),
        ]);

        $finished = $bus->handle($this->envelopeFor($message));

        $this->assertSame(Processor::REQUEUE, $finished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertSame(3, $message->getOriginalMessage()->getProperty('attempts'));
    }

    /**
     * @return void
     */
    public function testHandledRequeueWithoutJobExceptionPassesThroughUnmarked(): void
    {
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 2]);
        $bus = new MessageBus([
            new FailOnExceptionMiddleware(static fn(): bool => true),
            $this->terminal(result: Result::requeue('again')),
        ]);

        $finished = $bus->handle($this->envelopeFor($message));

        $this->assertSame(Processor::REQUEUE, $finished->getLastStamp(HandledStamp::class)?->getResult()->getStatus());
        $this->assertNull($message->getOriginalMessage()->getProperty('attempts'));
    }

    /**
     * @return void
     */
    public function testHandledAckPassesThroughUnmarked(): void
    {
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 3]);
        $bus = new MessageBus([
            new FailOnExceptionMiddleware(static fn(): bool => true),
            $this->terminal(result: Processor::ACK, jobException: new RuntimeException('ignored')),
        ]);

        $finished = $bus->handle($this->envelopeFor($message));

        $this->assertSame(Processor::ACK, $finished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertNull($message->getOriginalMessage()->getProperty('attempts'));
    }

    /**
     * @return void
     */
    public function testClosureReceivesThrowableEnvelopeAndMessage(): void
    {
        $seen = null;
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 4]);
        $middleware = new FailOnExceptionMiddleware(
            static function (Throwable $throwable, Envelope $envelope, Message $jobMessage) use (&$seen): bool {
                $seen = [$throwable->getMessage(), $envelope, $jobMessage];

                return true;
            },
        );
        $bus = new MessageBus([
            $middleware,
            $this->terminal(result: Processor::REQUEUE, jobException: new RuntimeException('boom')),
        ]);

        $bus->handle($this->envelopeFor($message));

        $this->assertSame('boom', $seen[0]);
        $this->assertInstanceOf(Envelope::class, $seen[1]);
        $this->assertSame($message, $seen[2]);
        $this->assertSame(3, $message->getOriginalMessage()->getProperty('attempts'));
    }

    /**
     * The handled-branch callback receives the finished envelope,
     * including stamps added downstream of the incoming envelope.
     *
     * @return void
     */
    public function testHandledCallbackReceivesFinishedEnvelopeWithDownstreamStamps(): void
    {
        $seenStamps = null;
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 13]);
        $middleware = new FailOnExceptionMiddleware(
            static function (Throwable $throwable, Envelope $envelope, Message $jobMessage) use (&$seenStamps): bool {
                $seenStamps = [];
                foreach ($envelope->getStamp(TestStamp::class) as $stamp) {
                    $seenStamps[] = $stamp->getValue();
                }

                return true;
            },
        );
        $terminal = new class implements BusMiddlewareInterface {
            /**
             * @param \Cake\Queue\Bus\Envelope $envelope Envelope
             * @param \Cake\Queue\Bus\BusStackInterface $stack Stack
             * @return \Cake\Queue\Bus\Envelope
             */
            public function handle(Envelope $envelope, BusStackInterface $stack): Envelope
            {
                $jobMessage = $envelope->getLastStamp(JobMessageStamp::class)?->getMessage();
                $jobMessage?->getOriginalMessage()->setProperty('jobException', new RuntimeException('boom'));

                return $envelope
                    ->withStamp(new TestStamp('downstream'))
                    ->withStamp(new HandledStamp(Processor::REQUEUE));
            }
        };
        $envelope = new Envelope(new ArrayObject((array)$message->getArgument()), [
            new JobMessageStamp($message),
            new ReceivedStamp('test'),
            new TestStamp('incoming'),
        ]);

        (new MessageBus([$middleware, $terminal]))->handle($envelope);

        $this->assertSame(['incoming', 'downstream'], $seenStamps);
        $this->assertSame(3, $message->getOriginalMessage()->getProperty('attempts'));
    }

    /**
     * @return void
     */
    public function testThrownMatchingExceptionMarksAttemptsAndReturnsRequeueOutcome(): void
    {
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 5]);
        $original = new RuntimeException('kaboom');
        $bus = new MessageBus([
            new FailOnExceptionMiddleware(static fn(): bool => true),
            $this->terminal(throwable: $original),
        ]);

        $finished = $bus->handle($this->envelopeFor($message));

        $result = $finished->getLastStamp(HandledStamp::class)?->getResult();
        $this->assertInstanceOf(Result::class, $result);
        $this->assertSame(Processor::REQUEUE, $result->getStatus());
        $this->assertSame(3, $message->getOriginalMessage()->getProperty('attempts'));
        $this->assertSame($original, $message->getOriginalMessage()->getProperty('jobException'));
    }

    /**
     * @return void
     */
    public function testThrownUnmatchedExceptionRethrowsWithoutMark(): void
    {
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 6]);
        $original = new RuntimeException('kaboom');
        $bus = new MessageBus([
            new FailOnExceptionMiddleware(static fn(): bool => false),
            $this->terminal(throwable: $original),
        ]);

        try {
            $bus->handle($this->envelopeFor($message));
            $this->fail('Expected the original exception to propagate.');
        } catch (RuntimeException $caught) {
            $this->assertSame($original, $caught);
        }

        $this->assertNull($message->getOriginalMessage()->getProperty('attempts'));
    }

    /**
     * @return void
     */
    public function testMissingJobMessageStampPassesThrough(): void
    {
        $bus = new MessageBus([
            new FailOnExceptionMiddleware(static fn(): bool => true),
            $this->terminal(result: Processor::ACK),
        ]);
        $envelope = new Envelope(new ArrayObject([]), [new ReceivedStamp('test')]);

        $finished = $bus->handle($envelope);

        $this->assertSame(Processor::ACK, $finished->getLastStamp(HandledStamp::class)?->getResult());
    }

    /**
     * End to end through the vendor consume path: a throwing custom
     * processor behind `ProcessorAdapterMiddleware` must surface as a
     * requeue result carrying the fail-fast mark, so
     * `LimitAttemptsExtension` converts it to the reject + failed path
     * instead of the throw bubbling out of `BusProcessor` and losing
     * the mark.
     *
     * @return void
     */
    public function testThrownCustomProcessorFailFastReachesFailedPath(): void
    {
        $processor = new class implements Processor {
            /**
             * @param \Interop\Queue\Message $message Queue message
             * @param \Interop\Queue\Context $context Queue context
             * @return string|object
             * @throws \RuntimeException Always
             */
            public function process(QueueMessage $message, Context $context): string|object
            {
                throw new RuntimeException('custom processor boom');
            }
        };
        $bus = new MessageBus([
            new FailOnExceptionMiddleware([RuntimeException::class]),
            new ProcessorAdapterMiddleware($processor),
        ]);
        $busProcessor = new BusProcessor($bus);
        $transport = new NullMessage((string)json_encode([
            'class' => [ExampleFailingJob::class, 'execute'],
            'args' => [['id' => 7]],
            'data' => ['id' => 7],
            'requeueOptions' => ['config' => 'default', 'queue' => 'default', 'priority' => null],
        ]));
        $transport->setProperty('attempts', 1);

        $result = $busProcessor->process($transport, new NullContext());

        $this->assertSame(Processor::REQUEUE, (string)$result);
        $this->assertSame(3, $transport->getProperty('attempts'));
        $jobException = $transport->getProperty('jobException');
        $this->assertInstanceOf(RuntimeException::class, $jobException);
        $this->assertSame('custom processor boom', $jobException->getMessage());

        $failed = 0;
        $onFailed = static function (EventInterface $event) use (&$failed): void {
            $failed++;
        };
        EventManager::instance()->on('Consumption.LimitAttemptsExtension.failed', $onFailed);

        $consumer = new class implements Consumer {
            /**
             * @return \Interop\Queue\Queue
             */
            public function getQueue(): Queue
            {
                throw new LogicException('Consumer queue is not used by the exhausted-attempts path.');
            }

            /**
             * @param int $timeout Timeout in milliseconds
             * @return \Interop\Queue\Message|null
             */
            public function receive(int $timeout = 0): ?QueueMessage
            {
                return null;
            }

            /**
             * @return \Interop\Queue\Message|null
             */
            public function receiveNoWait(): ?QueueMessage
            {
                return null;
            }

            /**
             * @param \Interop\Queue\Message $message Queue message
             * @return void
             */
            public function acknowledge(QueueMessage $message): void
            {
            }

            /**
             * @param \Interop\Queue\Message $message Queue message
             * @param bool $requeue Whether to requeue
             * @return void
             */
            public function reject(QueueMessage $message, bool $requeue = false): void
            {
            }
        };

        try {
            $messageResult = new MessageResult(
                new NullContext(),
                $consumer,
                $transport,
                $result,
                time(),
                new NullLogger(),
            );
            (new LimitAttemptsExtension())->onResult($messageResult);
        } finally {
            EventManager::instance()->off('Consumption.LimitAttemptsExtension.failed', $onFailed);
        }

        $this->assertSame(Processor::REJECT, (string)$messageResult->getResult());
        $this->assertSame(1, $failed);
    }

    /**
     * A truthy non-bool callback result marks in both branches,
     * matching the Skip/Release `(bool)` contract.
     *
     * @return void
     */
    public function testTruthyNonBoolCallbackMarksInBothBranches(): void
    {
        $handledMessage = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 9]);
        $handledBus = new MessageBus([
            new FailOnExceptionMiddleware(static fn(Throwable $throwable): mixed => 1),
            $this->terminal(Processor::REQUEUE, jobException: new RuntimeException('x')),
        ]);
        $handledBus->handle($this->envelopeFor($handledMessage));
        $this->assertSame(3, $handledMessage->getOriginalMessage()->getProperty('attempts'));

        $thrownMessage = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 10]);
        $thrownBus = new MessageBus([
            new FailOnExceptionMiddleware(static fn(Throwable $throwable): mixed => 1),
            $this->terminal(throwable: new RuntimeException('orig')),
        ]);
        $finished = $thrownBus->handle($this->envelopeFor($thrownMessage));

        $result = $finished->getLastStamp(HandledStamp::class)?->getResult();
        $status = $result instanceof Result ? $result->getStatus() : (string)$result;
        $this->assertSame(Processor::REQUEUE, $status);
        $this->assertSame(3, $thrownMessage->getOriginalMessage()->getProperty('attempts'));
    }

    /**
     * A throwing callback in the handled branch is contained: the
     * finished outcome passes through unchanged, without the mark.
     *
     * @return void
     */
    public function testThrowingCallbackHandledPassesThroughUnchanged(): void
    {
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 11]);
        $bus = new MessageBus([
            new FailOnExceptionMiddleware(static fn(Throwable $throwable): bool => throw new LogicException('callback down')),
            $this->terminal(Processor::REQUEUE, jobException: new RuntimeException('x')),
        ]);

        $finished = $bus->handle($this->envelopeFor($message));

        $result = $finished->getLastStamp(HandledStamp::class)?->getResult();
        $status = $result instanceof Result ? $result->getStatus() : (string)$result;
        $this->assertSame(Processor::REQUEUE, $status);
        $this->assertNull($message->getOriginalMessage()->getProperty('attempts'));
    }

    /**
     * A throwing callback in the thrown branch is contained: the
     * original exception becomes a plain requeue outcome (recorded,
     * unmarked) instead of the callback error replacing it.
     *
     * @return void
     */
    public function testThrowingCallbackThrownRequeuesOriginalWithoutMark(): void
    {
        $message = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 12]);
        $bus = new MessageBus([
            new FailOnExceptionMiddleware(static fn(Throwable $throwable): bool => throw new LogicException('callback down')),
            $this->terminal(throwable: new RuntimeException('orig')),
        ]);

        $finished = $bus->handle($this->envelopeFor($message));

        $result = $finished->getLastStamp(HandledStamp::class)?->getResult();
        $status = $result instanceof Result ? $result->getStatus() : (string)$result;
        $this->assertSame(Processor::REQUEUE, $status);

        $jobException = $message->getOriginalMessage()->getProperty('jobException');
        $this->assertInstanceOf(RuntimeException::class, $jobException);
        $this->assertSame('orig', $jobException->getMessage());
        $this->assertNull($message->getOriginalMessage()->getProperty('attempts'));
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
                new FailOnExceptionMiddleware($list);
                $this->fail('Expected InvalidArgumentException for list: ' . json_encode($list));
            } catch (InvalidArgumentException $invalid) {
                $this->assertStringContainsString('FailOnExceptionMiddleware exception list', $invalid->getMessage());
            }
        }
    }

    /**
     * Build a transport message for an arbitrary target pair.
     *
     * @param mixed $target Target pair
     * @return \Enqueue\Null\NullMessage
     */
    protected function transportForTarget(mixed $target): NullMessage
    {
        $transport = new NullMessage((string)json_encode([
            'class' => $target,
            'args' => [['id' => 20]],
            'data' => ['id' => 20],
            'requeueOptions' => ['config' => 'default', 'queue' => 'default', 'priority' => null],
        ]));
        $transport->setProperty('attempts', 1);

        return $transport;
    }

    /**
     * @return \Interop\Queue\Processor Processor that always throws
     */
    protected function throwingAdapterProcessor(): Processor
    {
        return new class implements Processor {
            /**
             * @param \Interop\Queue\Message $message Queue message
             * @param \Interop\Queue\Context $context Queue context
             * @return string|object
             * @throws \RuntimeException Always
             */
            public function process(QueueMessage $message, Context $context): string|object
            {
                throw new RuntimeException('adapter boom');
            }
        };
    }

    /**
     * @return \Interop\Queue\Processor Processor returning a requeue outcome
     */
    protected function requeueReturningAdapterProcessor(): Processor
    {
        return new class implements Processor {
            /**
             * @param \Interop\Queue\Message $message Queue message
             * @param \Interop\Queue\Context $context Queue context
             * @return string
             */
            public function process(QueueMessage $message, Context $context): string
            {
                $message->setProperty('jobException', new RuntimeException('adapter job exc'));

                return Processor::REQUEUE;
            }
        };
    }

    /**
     * Poison targets behind a throwing custom processor: the mark
     * is skipped (the target is not a valid executable pair), the
     * thrown match still converts to a requeue outcome with the
     * original throwable recorded, and attempts stay unchanged.
     *
     * @return void
     */
    public function testPoisonMarkSkippedBehindThrowingAdapter(): void
    {
        foreach ([[123, 456], 'not-a-pair', ['Missing\Clazz', 'execute']] as $target) {
            $bus = new MessageBus([
                new FailOnExceptionMiddleware([RuntimeException::class]),
                new ProcessorAdapterMiddleware($this->throwingAdapterProcessor()),
            ]);
            $transport = $this->transportForTarget($target);

            $result = (new BusProcessor($bus))->process($transport, new NullContext());

            $label = 'target: ' . json_encode($target);
            $this->assertSame(Processor::REQUEUE, (string)$result, $label);
            $this->assertSame(1, $transport->getProperty('attempts'), $label);
            $jobException = $transport->getProperty('jobException');
            $this->assertInstanceOf(RuntimeException::class, $jobException, $label);
            $this->assertSame('adapter boom', $jobException->getMessage(), $label);
        }
    }

    /**
     * Poison targets behind a requeue-returning custom processor:
     * the handled outcome passes through unmarked and unthrown.
     *
     * @return void
     */
    public function testPoisonMarkSkippedBehindRequeueReturningAdapter(): void
    {
        foreach ([[123, 456], 'not-a-pair', ['Missing\Clazz', 'execute']] as $target) {
            $bus = new MessageBus([
                new FailOnExceptionMiddleware([RuntimeException::class]),
                new ProcessorAdapterMiddleware($this->requeueReturningAdapterProcessor()),
            ]);
            $transport = $this->transportForTarget($target);

            $result = (new BusProcessor($bus))->process($transport, new NullContext());

            $label = 'target: ' . json_encode($target);
            $this->assertSame(Processor::REQUEUE, (string)$result, $label);
            $this->assertSame(1, $transport->getProperty('attempts'), $label);
            $jobException = $transport->getProperty('jobException');
            $this->assertInstanceOf(RuntimeException::class, $jobException, $label);
            $this->assertSame('adapter job exc', $jobException->getMessage(), $label);
        }
    }

    /**
     * A throwing fail-fast mark is contained in both branches: the
     * handled outcome passes through and the thrown match still
     * converts to a requeue with the original throwable, without
     * the mark throwable replacing either.
     *
     * @return void
     */
    public function testThrowingMarkIsContainedInBothBranches(): void
    {
        $handledMessage = new ThrowingMaxAttemptsMessage($this->transportForTarget([ExampleFailingJob::class, 'execute']), new NullContext());
        $handledBus = new MessageBus([
            new FailOnExceptionMiddleware([RuntimeException::class]),
            $this->terminal(Processor::REQUEUE, jobException: new RuntimeException('orig-handled')),
        ]);
        $handledFinished = $handledBus->handle($this->envelopeFor($handledMessage));

        $this->assertSame(Processor::REQUEUE, $handledFinished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertSame(1, $handledMessage->getOriginalMessage()->getProperty('attempts'));

        $thrownMessage = new ThrowingMaxAttemptsMessage($this->transportForTarget([ExampleFailingJob::class, 'execute']), new NullContext());
        $original = new RuntimeException('orig-thrown');
        $thrownBus = new MessageBus([
            new FailOnExceptionMiddleware([RuntimeException::class]),
            $this->terminal(throwable: $original),
        ]);
        $thrownFinished = $thrownBus->handle($this->envelopeFor($thrownMessage));

        $thrownResult = $thrownFinished->getLastStamp(HandledStamp::class)?->getResult();
        $thrownStatus = $thrownResult instanceof Result ? $thrownResult->getStatus() : (string)$thrownResult;
        $this->assertSame(Processor::REQUEUE, $thrownStatus);
        $this->assertSame($original, $thrownMessage->getOriginalMessage()->getProperty('jobException'));
        $this->assertSame(1, $thrownMessage->getOriginalMessage()->getProperty('attempts'));
    }

    /**
     * A failing `jobException` record cannot escape the thrown
     * branch: matched and callback-failure outcomes still convert
     * to a requeue, and the record throwable replaces neither.
     *
     * @return void
     */
    public function testThrowingJobExceptionRecordIsContainedInThrownBranch(): void
    {
        $transport = new ThrowingJobExceptionTransportMessage((string)json_encode([
            'class' => [ExampleFailingJob::class, 'execute'],
            'args' => [['id' => 23]],
            'data' => ['id' => 23],
            'requeueOptions' => ['config' => 'default', 'queue' => 'default', 'priority' => null],
        ]));
        $transport->setProperty('attempts', 1);
        $matchedMessage = new Message($transport, new NullContext());
        $original = new RuntimeException('orig-record');
        $matchedBus = new MessageBus([
            new FailOnExceptionMiddleware(static fn(): bool => true),
            $this->terminal(throwable: $original),
        ]);
        $matchedFinished = $matchedBus->handle($this->envelopeFor($matchedMessage));

        $matchedResult = $matchedFinished->getLastStamp(HandledStamp::class)?->getResult();
        $matchedStatus = $matchedResult instanceof Result ? $matchedResult->getStatus() : (string)$matchedResult;
        $this->assertSame(Processor::REQUEUE, $matchedStatus);
        $this->assertSame(3, $transport->getProperty('attempts'));

        $callbackTransport = new ThrowingJobExceptionTransportMessage((string)json_encode([
            'class' => [ExampleFailingJob::class, 'execute'],
            'args' => [['id' => 24]],
            'data' => ['id' => 24],
            'requeueOptions' => ['config' => 'default', 'queue' => 'default', 'priority' => null],
        ]));
        $callbackTransport->setProperty('attempts', 1);
        $callbackMessage = new Message($callbackTransport, new NullContext());
        $callbackBus = new MessageBus([
            new FailOnExceptionMiddleware(
                static fn(Throwable $throwable): bool => throw new LogicException('callback down'),
            ),
            $this->terminal(throwable: new RuntimeException('orig-callback-record')),
        ]);
        $callbackFinished = $callbackBus->handle($this->envelopeFor($callbackMessage));

        $callbackResult = $callbackFinished->getLastStamp(HandledStamp::class)?->getResult();
        $callbackStatus = $callbackResult instanceof Result ? $callbackResult->getStatus() : (string)$callbackResult;
        $this->assertSame(Processor::REQUEUE, $callbackStatus);
        $this->assertSame(1, $callbackTransport->getProperty('attempts'));
    }

    /**
     * A throwing log engine cannot escape callback containment: in
     * both branches the contained outcome keeps the original
     * throwable and no logger throwable escapes.
     *
     * @return void
     */
    public function testThrowingLogEngineDoesNotEscapeCallbackContainment(): void
    {
        $previousLogConfig = Log::getConfig('default');
        Log::drop('default');
        Log::setConfig('default', ['className' => ThrowingLogEngine::class]);

        try {
            $middleware = new FailOnExceptionMiddleware(
                static fn(Throwable $throwable): bool => throw new LogicException('callback down'),
            );
            $handledMessage = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 21]);
            $handledBus = new MessageBus([
                $middleware,
                $this->terminal(Processor::REQUEUE, jobException: new RuntimeException('orig-handled')),
            ]);
            $handledFinished = $handledBus->handle($this->envelopeFor($handledMessage));

            $thrownMessage = $this->buildMiddlewareMessage(ExampleFailingJob::class, ['id' => 22]);
            $original = new RuntimeException('orig-thrown');
            $thrownBus = new MessageBus([
                $middleware,
                $this->terminal(throwable: $original),
            ]);
            $thrownFinished = $thrownBus->handle($this->envelopeFor($thrownMessage));
        } finally {
            Log::drop('default');
            if (is_array($previousLogConfig)) {
                Log::setConfig('default', $previousLogConfig);
            }
        }

        $handledResult = $handledFinished->getLastStamp(HandledStamp::class)?->getResult();
        $handledStatus = $handledResult instanceof Result ? $handledResult->getStatus() : (string)$handledResult;
        $this->assertSame(Processor::REQUEUE, $handledStatus);
        $this->assertNull($handledMessage->getOriginalMessage()->getProperty('attempts'));

        $thrownResult = $thrownFinished->getLastStamp(HandledStamp::class)?->getResult();
        $thrownStatus = $thrownResult instanceof Result ? $thrownResult->getStatus() : (string)$thrownResult;
        $this->assertSame(Processor::REQUEUE, $thrownStatus);
        $this->assertSame($original, $thrownMessage->getOriginalMessage()->getProperty('jobException'));
    }
}

<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\Processor;

use Cake\Container\ContainerInterface;
use Cake\Event\EventInterface;
use Cake\Queue\Job\Message;
use Cake\TestSuite\TestCase;
use Closure;
use Crustum\Queue\Contract\CallbackSerializerInterface;
use Crustum\Queue\Contract\HasCallbackSerializer;
use Crustum\Queue\Processor\CallbackProcessor;
use Crustum\Queue\Test\TestCase\Job\ExampleCallbackJob;
use Crustum\Queue\Test\TestCase\Job\ExampleCallbackSerializerJob;
use Enqueue\Consumption\Result;
use Enqueue\Null\NullContext;
use Enqueue\Null\NullMessage;
use Interop\Queue\Processor;
use LogicException;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Psr\Log\NullLogger;
use RuntimeException;
use Stringable;
use Throwable;

/**
 * CallbackProcessor Test Case
 *
 * Direct `process()` characterization tests: invalid target, success,
 * explicit reject, requeue `Result`, thrown exception with the duck
 * typed `failed()` hook, and payload then and catch callbacks packed
 * with a stub serializer.
 */
class CallbackProcessorTest extends TestCase
{
    /**
     * @var list<mixed> Responses recorded by the good payload callback
     */
    public static array $payloadThenCalls = [];

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        ExampleCallbackJob::$executed = [];
        ExampleCallbackJob::$behavior = null;
        ExampleCallbackJob::$failedCalls = [];
        ExampleCallbackSerializerJob::$executed = [];
        ExampleCallbackSerializerJob::$behavior = null;
        ExampleCallbackSerializerJob::$thenCalls = [];
        ExampleCallbackSerializerJob::$catchCalls = [];
        ExampleCallbackSerializerJob::$failedCalls = [];
        ThrowingCallbackSerializerJob::$executed = [];
        ThrowingCallbackSerializerJob::$throw = false;
        ResultRejectJob::$executed = [];
        self::$payloadThenCalls = [];
    }

    /**
     * @return void
     */
    public function testProcessRejectsInvalidTarget(): void
    {
        $processor = new CallbackProcessor(new NullLogger());
        $events = [];
        $exceptionEvents = [];
        $this->captureProcessorEvents($processor, $events, $exceptionEvents);

        $result = $processor->process(
            new NullMessage(json_encode(['args' => [['id' => 61]]])),
            new NullContext(),
        );

        $this->assertSame(Processor::REJECT, $result);
        $this->assertContains('Processor.message.seen', $events);
        $this->assertContains('Processor.message.invalid', $events);
        $this->assertSame([], ExampleCallbackJob::$executed);
    }

    /**
     * @return void
     */
    public function testProcessAcksOnSuccess(): void
    {
        $processor = new CallbackProcessor(new NullLogger());
        $events = [];
        $exceptionEvents = [];
        $this->captureProcessorEvents($processor, $events, $exceptionEvents);

        $result = $processor->process(
            $this->transportMessage(ExampleCallbackJob::class, ['id' => 62]),
            new NullContext(),
        );

        $this->assertSame(Processor::ACK, $result);
        $this->assertCount(1, ExampleCallbackJob::$executed);
        $this->assertSame(['id' => 62], ExampleCallbackJob::$executed[0]);
        $this->assertContains('Processor.message.seen', $events);
        $this->assertContains('Processor.message.start', $events);
        $this->assertContains('Processor.message.success', $events);
        $this->assertSame([], ExampleCallbackJob::$failedCalls);
    }

    /**
     * @return void
     */
    public function testProcessAcksOnNonProtocolReturn(): void
    {
        ExampleCallbackJob::$behavior = 'custom';
        $processor = new CallbackProcessor(new NullLogger());
        $events = [];
        $exceptionEvents = [];
        $this->captureProcessorEvents($processor, $events, $exceptionEvents);

        $result = $processor->process(
            $this->transportMessage(ExampleCallbackJob::class, ['id' => 63]),
            new NullContext(),
        );

        $this->assertSame(Processor::ACK, $result);
        $this->assertContains('Processor.message.success', $events);
    }

    /**
     * @return void
     */
    public function testProcessRejectsOnExplicitReject(): void
    {
        ExampleCallbackJob::$behavior = 'reject';
        $processor = new CallbackProcessor(new NullLogger());
        $events = [];
        $exceptionEvents = [];
        $this->captureProcessorEvents($processor, $events, $exceptionEvents);

        $result = $processor->process(
            $this->transportMessage(ExampleCallbackJob::class, ['id' => 64]),
            new NullContext(),
        );

        $this->assertSame(Processor::REJECT, $result);
        $this->assertCount(1, ExampleCallbackJob::$executed);
        $this->assertContains('Processor.message.reject', $events);
        $this->assertNotContains('Processor.message.success', $events);
        $this->assertSame([], ExampleCallbackJob::$failedCalls);
    }

    /**
     * @return void
     */
    public function testProcessRequeuesOnRequeueResult(): void
    {
        ExampleCallbackJob::$behavior = 'requeue-result';
        $processor = new CallbackProcessor(new NullLogger());
        $events = [];
        $exceptionEvents = [];
        $this->captureProcessorEvents($processor, $events, $exceptionEvents);

        $result = $processor->process(
            $this->transportMessage(ExampleCallbackJob::class, ['id' => 65]),
            new NullContext(),
        );

        $this->assertSame(Processor::REQUEUE, $result);
        $this->assertCount(1, ExampleCallbackJob::$executed);
        $this->assertContains('Processor.message.failure', $events);
        $this->assertNotContains('Processor.message.success', $events);
        $this->assertSame([], ExampleCallbackJob::$failedCalls);
    }

    /**
     * @return void
     */
    public function testProcessRequeuesOnException(): void
    {
        ExampleCallbackJob::$behavior = 'throw';
        $processor = new CallbackProcessor(new NullLogger());
        $events = [];
        $exceptionEvents = [];
        $this->captureProcessorEvents($processor, $events, $exceptionEvents);
        $transport = $this->transportMessage(ExampleCallbackJob::class, ['id' => 66]);

        $result = $processor->process($transport, new NullContext());

        $this->assertInstanceOf(Result::class, $result);
        $this->assertSame(Processor::REQUEUE, $result->getStatus());
        $jobException = $transport->getProperty('jobException');
        $this->assertInstanceOf(RuntimeException::class, $jobException);
        $this->assertSame('callback job boom', $jobException->getMessage());
        $this->assertCount(1, ExampleCallbackJob::$executed);
        $this->assertContains('Processor.message.exception', $events);
        $this->assertCount(1, $exceptionEvents);
        $this->assertSame($jobException, $exceptionEvents[0]['exception']);

        $this->assertCount(1, ExampleCallbackJob::$failedCalls);
        $failedCall = ExampleCallbackJob::$failedCalls[0];
        $this->assertSame($jobException, $failedCall['exception']);
        $this->assertSame(['id' => 66], $failedCall['data']);
    }

    /**
     * @return void
     */
    public function testPayloadThenCallbackRunsOnSuccess(): void
    {
        $processor = new CallbackProcessor(new NullLogger());
        $data = [
            'id' => 67,
            'then' => ['then-packed'],
            'catch' => ['catch-packed'],
        ];

        $result = $processor->process(
            $this->transportMessage(ExampleCallbackSerializerJob::class, $data),
            new NullContext(),
        );

        $this->assertSame(Processor::ACK, $result);
        $this->assertSame(['serializer-job-response'], ExampleCallbackSerializerJob::$thenCalls);
        $this->assertSame([], ExampleCallbackSerializerJob::$catchCalls);
        $this->assertSame([], ExampleCallbackSerializerJob::$failedCalls);
    }

    /**
     * @return void
     */
    public function testPayloadCatchCallbackRunsOnException(): void
    {
        ExampleCallbackSerializerJob::$behavior = 'throw';
        $processor = new CallbackProcessor(new NullLogger());
        $data = [
            'id' => 68,
            'then' => ['then-packed'],
            'catch' => ['catch-packed'],
        ];

        $result = $processor->process(
            $this->transportMessage(ExampleCallbackSerializerJob::class, $data),
            new NullContext(),
        );

        $this->assertInstanceOf(Result::class, $result);
        $this->assertSame(Processor::REQUEUE, $result->getStatus());
        $this->assertSame([], ExampleCallbackSerializerJob::$thenCalls);
        $this->assertCount(1, ExampleCallbackSerializerJob::$catchCalls);
        $caught = ExampleCallbackSerializerJob::$catchCalls[0];
        $this->assertInstanceOf(RuntimeException::class, $caught);
        $this->assertSame('serializer job boom', $caught->getMessage());

        $this->assertCount(1, ExampleCallbackSerializerJob::$failedCalls);
        $this->assertSame($caught, ExampleCallbackSerializerJob::$failedCalls[0]['exception']);
        $this->assertInstanceOf(Throwable::class, $caught);
    }

    /**
     * A throwing `callbackSerializer()` getter on the success path
     * degrades to the default serializer: the job already ran, so
     * the ACK is returned instead of the getter throwable escaping.
     *
     * @return void
     */
    public function testThrowingSerializerGetterStillAcksOnSuccess(): void
    {
        $processor = new CallbackProcessor(new NullLogger());

        $result = $processor->process(
            $this->transportMessage(ThrowingCallbackSerializerJob::class, ['id' => 69]),
            new NullContext(),
        );

        $this->assertSame(Processor::ACK, $result);
        $this->assertCount(1, ThrowingCallbackSerializerJob::$executed);
    }

    /**
     * A throwing `callbackSerializer()` getter on the failure path
     * degrades to the default serializer: the requeue outcome keeps
     * the original job throwable instead of the getter throwable.
     *
     * @return void
     */
    public function testThrowingSerializerGetterKeepsOriginalOnFailure(): void
    {
        ThrowingCallbackSerializerJob::$throw = true;
        $processor = new CallbackProcessor(new NullLogger());
        $transport = $this->transportMessage(ThrowingCallbackSerializerJob::class, ['id' => 70]);

        $result = $processor->process($transport, new NullContext());

        $this->assertInstanceOf(Result::class, $result);
        $this->assertSame(Processor::REQUEUE, $result->getStatus());
        $jobException = $transport->getProperty('jobException');
        $this->assertInstanceOf(RuntimeException::class, $jobException);
        $this->assertSame('serializer getter job boom', $jobException->getMessage());
        $this->assertCount(1, ThrowingCallbackSerializerJob::$executed);
    }

    /**
     * A `Result` with REJECT status is honored symmetrically to the
     * REJECT string: reject event, no success path (and therefore
     * no `then` callbacks).
     *
     * @return void
     */
    public function testProcessRejectsOnRejectResult(): void
    {
        $processor = new CallbackProcessor(new NullLogger());
        $events = [];
        $exceptionEvents = [];
        $this->captureProcessorEvents($processor, $events, $exceptionEvents);

        $result = $processor->process(
            $this->transportMessage(ResultRejectJob::class, ['id' => 71]),
            new NullContext(),
        );

        $this->assertSame(Processor::REJECT, $result);
        $this->assertCount(1, ResultRejectJob::$executed);
        $this->assertContains('Processor.message.reject', $events);
        $this->assertNotContains('Processor.message.success', $events);
    }

    /**
     * Deliberate divergence, pinned: a bare `REQUEUE` string return
     * is ACKed as success here, unlike the vendor handler which
     * requeues it.
     *
     * @return void
     */
    public function testProcessAcksOnRequeueStringReturn(): void
    {
        ExampleCallbackJob::$behavior = 'requeue-string';
        $processor = new CallbackProcessor(new NullLogger());
        $events = [];
        $exceptionEvents = [];
        $this->captureProcessorEvents($processor, $events, $exceptionEvents);

        $result = $processor->process(
            $this->transportMessage(ExampleCallbackJob::class, ['id' => 72]),
            new NullContext(),
        );

        $this->assertSame(Processor::ACK, $result);
        $this->assertCount(1, ExampleCallbackJob::$executed);
        $this->assertContains('Processor.message.success', $events);
        $this->assertNotContains('Processor.message.failure', $events);
    }

    /**
     * A `seen` listener may rewrite the raw payload into a valid
     * shape: the parsed body is refreshed before resolution, so
     * the rewritten target executes instead of rejecting.
     *
     * @return void
     */
    public function testSeenListenerRewriteIsHonored(): void
    {
        $processor = new CallbackProcessor(new NullLogger());
        $processor->getEventManager()->on(
            'Processor.message.seen',
            static function (EventInterface $event): void {
                $queueMessage = $event->getData('queueMessage');
                $body = json_decode($queueMessage->getBody(), true);
                $body['class'] = [ExampleCallbackJob::class, 'execute'];
                $body['data'] = ['id' => 999];
                $queueMessage->setBody((string)json_encode($body));
            },
        );

        $result = $processor->process(
            new NullMessage((string)json_encode(['legacy' => true, 'args' => [['id' => 1]]])),
            new NullContext(),
        );

        $this->assertSame(Processor::ACK, $result);
        $this->assertSame([['id' => 999]], ExampleCallbackJob::$executed);
    }

    /**
     * A throwing error logger cannot escape `then` callback
     * containment: the successful job still ACKs.
     *
     * @return void
     */
    public function testThrowingErrorLoggerDoesNotEscapeThenContainment(): void
    {
        $job = $this->payloadCallbackJob();
        $processor = $this->payloadProcessor($job, $this->throwingErrorLogger());

        $result = $processor->process(
            $this->transportMessage(ExampleCallbackJob::class, [
                'id' => 73,
                'then' => ['then-packed'],
            ]),
            new NullContext(),
        );

        $this->assertSame(Processor::ACK, $result);
        $this->assertSame(1, $job->executed);
    }

    /**
     * A throwing error logger, `failed()` hook, and catch
     * callback cannot mask the original job exception: the
     * requeue outcome keeps it recorded.
     *
     * @return void
     */
    public function testThrowingErrorLoggerAndFailedHookKeepOriginalOnFailure(): void
    {
        $job = $this->payloadCallbackJob();
        $job->behavior = 'throw';
        $job->failHookThrows = true;
        $processor = $this->payloadProcessor($job, $this->throwingErrorLogger());
        $transport = $this->transportMessage(ExampleCallbackJob::class, [
            'id' => 74,
            'catch' => ['catch-packed'],
        ]);

        $result = $processor->process($transport, new NullContext());

        $this->assertInstanceOf(Result::class, $result);
        $this->assertSame(Processor::REQUEUE, $result->getStatus());
        $jobException = $transport->getProperty('jobException');
        $this->assertInstanceOf(RuntimeException::class, $jobException);
        $this->assertSame('orig payload boom', $jobException->getMessage());
        $this->assertSame(1, $job->executed);
    }

    /**
     * A serializer whose `unpack()` throws for one entry does not
     * break the lifecycle: the bad entry is skipped, later
     * entries still run, and the terminal outcome is unchanged
     * in both branches.
     *
     * @return void
     */
    public function testUnpackFailureSkipsItemAndKeepsLifecycle(): void
    {
        $job = $this->payloadCallbackJob();
        $processor = $this->payloadProcessor($job);

        $result = $processor->process(
            $this->transportMessage(ExampleCallbackJob::class, [
                'id' => 75,
                'then' => ['bad-packed', 'good-packed'],
            ]),
            new NullContext(),
        );

        $this->assertSame(Processor::ACK, $result);
        $this->assertSame([null], self::$payloadThenCalls);

        $job->behavior = 'throw';
        $transport = $this->transportMessage(ExampleCallbackJob::class, [
            'id' => 76,
            'catch' => ['bad-packed'],
        ]);
        $failureResult = $processor->process($transport, new NullContext());

        $this->assertInstanceOf(Result::class, $failureResult);
        $this->assertSame(Processor::REQUEUE, $failureResult->getStatus());
        $jobException = $transport->getProperty('jobException');
        $this->assertInstanceOf(RuntimeException::class, $jobException);
        $this->assertSame('orig payload boom', $jobException->getMessage());
    }

    /**
     * Build a logger whose error level always throws.
     *
     * @return \Psr\Log\LoggerInterface
     */
    protected function throwingErrorLogger(): LoggerInterface
    {
        return new class extends AbstractLogger {
            /**
             * @param mixed $level Log level
             * @param string|\Stringable $message Log message
             * @param array<string, mixed> $context Log context
             * @return void
             * @throws \LogicException At error level
             */
            public function log($level, string|Stringable $message, array $context = []): void
            {
                if ((string)$level === LogLevel::ERROR) {
                    throw new LogicException('logger error down');
                }
            }
        };
    }

    /**
     * Build a processor whose container always returns the given
     * job instance.
     *
     * @param object $job Job instance to return
     * @param \Psr\Log\LoggerInterface|null $logger Logger instance
     * @return \Crustum\Queue\Processor\CallbackProcessor
     */
    protected function payloadProcessor(object $job, ?LoggerInterface $logger = null): CallbackProcessor
    {
        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturn(true);
        $container->method('get')->willReturn($job);

        return new CallbackProcessor($logger ?? new NullLogger(), $container);
    }

    /**
     * Build an anonymous payload-callback job: its serializer
     * throws for `bad-packed` entries, returns throwing callbacks
     * for other packed entries except `good-packed` (which records
     * into `CallbackProcessorTest::$payloadThenCalls`), and its
     * `failed()` hook throws when `$failHookThrows` is set.
     *
     * @return object Anonymous job instance
     */
    protected function payloadCallbackJob(): object
    {
        return new class implements HasCallbackSerializer {
            /**
             * @var int Execution counter
             */
            public int $executed = 0;

            /**
             * @var string|null `'throw'` throws from `execute()`
             */
            public ?string $behavior = null;

            /**
             * @var bool Whether the `failed()` hook throws
             */
            public bool $failHookThrows = false;

            /**
             * @param \Cake\Queue\Job\Message $message Queue message
             * @return mixed Job return value
             * @throws \RuntimeException When `$behavior` is `'throw'`
             */
            public function execute(Message $message): mixed
            {
                $this->executed++;

                if ($this->behavior === 'throw') {
                    throw new RuntimeException('orig payload boom');
                }

                return Processor::ACK;
            }

            /**
             * @param \Throwable $throwable The failure
             * @param array<string, mixed> $data Job payload
             * @return void
             * @throws \LogicException When `$failHookThrows` is set
             */
            public function failed(Throwable $throwable, array $data): void
            {
                if ($this->failHookThrows) {
                    throw new LogicException('failed hook down');
                }
            }

            /**
             * @return \Crustum\Queue\Contract\CallbackSerializerInterface Stub serializer instance
             */
            public static function callbackSerializer(): CallbackSerializerInterface
            {
                return new class implements CallbackSerializerInterface {
                    /**
                     * @param \Closure $callback Callback to pack
                     * @return string Packed callback marker
                     */
                    public function pack(Closure $callback): string
                    {
                        return 'packed';
                    }

                    /**
                     * @param string $payload Packed callback
                     * @return callable Unpacked callback
                     * @throws \LogicException For `bad-packed` entries and as the packed callback
                     */
                    public function unpack(string $payload): callable
                    {
                        if ($payload === 'bad-packed') {
                            throw new LogicException('unpack down');
                        }
                        if ($payload === 'good-packed') {
                            return static function (mixed $response = null): void {
                                CallbackProcessorTest::$payloadThenCalls[] = $response;
                            };
                        }

                        return static function (): never {
                            throw new LogicException('payload callback down');
                        };
                    }
                };
            }
        };
    }

    /**
     * Build a transport message for direct processor tests.
     *
     * @param class-string $jobClass Job class
     * @param array<string, mixed> $data Job data
     * @return \Enqueue\Null\NullMessage Transport message
     */
    protected function transportMessage(string $jobClass, array $data): NullMessage
    {
        return new NullMessage((string)json_encode([
            'class' => [$jobClass, 'execute'],
            'args' => [$data],
            'data' => $data,
        ]));
    }

    /**
     * Record processor lifecycle events and exception event payloads.
     *
     * @param \Crustum\Queue\Processor\CallbackProcessor $processor Processor
     * @param list<string> $events Event names, filled by reference
     * @param list<array<string, mixed>> $exceptionEvents Exception payloads, filled by reference
     * @return void
     */
    protected function captureProcessorEvents(
        CallbackProcessor $processor,
        array &$events,
        array &$exceptionEvents,
    ): void {
        $names = [
            'Processor.message.seen',
            'Processor.message.start',
            'Processor.message.success',
            'Processor.message.reject',
            'Processor.message.failure',
            'Processor.message.exception',
            'Processor.message.invalid',
        ];

        foreach ($names as $name) {
            $processor->getEventManager()->on(
                $name,
                static function (EventInterface $event) use (&$events, &$exceptionEvents): void {
                    $events[] = $event->getName();
                    if ($event->getName() === 'Processor.message.exception') {
                        $exceptionEvents[] = [
                            'exception' => $event->getData('exception'),
                            'message' => $event->getData('message'),
                        ];
                    }
                },
            );
        }
    }
}

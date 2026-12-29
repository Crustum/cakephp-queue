<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\Job;

use Cake\Container\ContainerInterface;
use Cake\Event\EventInterface;
use Cake\Queue\Job\Message;
use Cake\Queue\TestSuite\QueueTrait;
use Cake\TestSuite\TestCase;
use Crustum\Queue\Contract\MiddlewareInterface;
use Crustum\Queue\Middleware\Skip;
use Crustum\Queue\MiddlewareRunner;
use Crustum\Queue\Processor\MiddlewareProcessor;
use Enqueue\Consumption\Result;
use Enqueue\Null\NullContext;
use Enqueue\Null\NullMessage;
use Interop\Queue\Processor;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * Job middleware pipeline tests (Phase 0 POC).
 *
 * Proves the shared `MiddlewareRunner` core + `Skip` guard + thin
 * `MiddlewareProcessor` (resolve-once shape) + `MiddlewareJob` base.
 */
class MiddlewareTest extends TestCase
{
    use QueueTrait;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        ExampleMiddlewareJob::$executed = [];
        ExampleMiddlewareJob::$skip = false;
        ExampleMiddlewareJob::$behavior = null;
        ExampleMiddlewareBaseJob::$executed = [];
        ExampleMiddlewareBaseJob::$skip = false;
        ExampleCallbackJob::$executed = [];
        ExampleCallbackJob::$behavior = null;
        ExampleCallbackJob::$failedCalls = [];
    }

    /**
     * @return void
     */
    public function testRunnerPreservesOnionOrder(): void
    {
        $order = [];
        $message = $this->buildMessage(ExampleMiddlewareJob::class, ['id' => 1]);
        $job = new ExampleMiddlewareJob();

        $result = MiddlewareRunner::run(
            $job,
            $message,
            static function (object $job, Message $message) use (&$order): string {
                $order[] = 'core';

                return Processor::ACK;
            },
            [
                new class ($order) implements MiddlewareInterface {
                    /**
                     * @param list<string> $order Call log
                     */
                    public function __construct(protected array &$order)
                    {
                    }

                    public function handle(object $job, Message $message, callable $next): mixed
                    {
                        $this->order[] = 'first-before';

                        $result = $next($job, $message);

                        $this->order[] = 'first-after';

                        return $result;
                    }
                },
                new class ($order) implements MiddlewareInterface {
                    /**
                     * @param list<string> $order Call log
                     */
                    public function __construct(protected array &$order)
                    {
                    }

                    public function handle(object $job, Message $message, callable $next): mixed
                    {
                        $this->order[] = 'second-before';

                        $result = $next($job, $message);

                        $this->order[] = 'second-after';

                        return $result;
                    }
                },
            ],
        );

        $this->assertSame(Processor::ACK, $result);
        $this->assertSame(
            ['first-before', 'second-before', 'core', 'second-after', 'first-after'],
            $order,
        );
    }

    /**
     * @return void
     */
    public function testSkipWhenSkipsWithoutCallingNext(): void
    {
        $message = $this->buildMessage(ExampleMiddlewareJob::class, ['id' => 2]);
        $job = new ExampleMiddlewareJob();
        $nextCalled = false;

        $result = MiddlewareRunner::run(
            $job,
            $message,
            static function () use (&$nextCalled): string {
                $nextCalled = true;

                return Processor::ACK;
            },
            [Skip::when(true)],
        );

        $this->assertSame(Processor::ACK, $result);
        $this->assertFalse($nextCalled);
    }

    /**
     * @return void
     */
    public function testSkipUnlessAndCallableConditions(): void
    {
        $message = $this->buildMessage(ExampleMiddlewareJob::class, ['dry_run' => true]);
        $job = new ExampleMiddlewareJob();
        $calls = 0;
        $core = static function () use (&$calls): string {
            $calls++;

            return Processor::ACK;
        };

        MiddlewareRunner::run($job, $message, $core, [Skip::unless(true)]);
        $this->assertSame(1, $calls);

        MiddlewareRunner::run($job, $message, $core, [Skip::unless(false)]);
        $this->assertSame(1, $calls);

        MiddlewareRunner::run(
            $job,
            $message,
            $core,
            [Skip::when(
                static fn(object $job, Message $message): bool => $message->getArgument('dry_run') === true,
            )],
        );
        $this->assertSame(1, $calls);
    }

    /**
     * POC test (§7 Phase 0): push asserted via QueueTrait, execution spy
     * asserts `execute()` never ran, processor result is ACK.
     *
     * @return void
     */
    public function testProcessorSkipsMiddlewareJobAndAcks(): void
    {
        ExampleMiddlewareJob::$skip = true;
        ExampleMiddlewareJob::dispatch(['id' => 42]);

        $this->assertJobQueued(ExampleMiddlewareJob::class);

        $processor = new MiddlewareProcessor(new NullLogger());
        $result = $processor->process(
            new NullMessage(json_encode($this->messageBody(ExampleMiddlewareJob::class, ['id' => 42]))),
            new NullContext(),
        );

        $this->assertSame(Processor::ACK, $result);
        $this->assertSame([], ExampleMiddlewareJob::$executed);
    }

    /**
     * @return void
     */
    public function testProcessorRunsJobWithoutMiddleware(): void
    {
        ExampleMiddlewareJob::dispatch(['id' => 7]);

        $this->assertJobQueued(ExampleMiddlewareJob::class);

        $processor = new MiddlewareProcessor(new NullLogger());
        $result = $processor->process(
            new NullMessage(json_encode($this->messageBody(ExampleMiddlewareJob::class, ['id' => 7]))),
            new NullContext(),
        );

        $this->assertSame(Processor::ACK, $result);
        $this->assertCount(1, ExampleMiddlewareJob::$executed);
        $this->assertSame(7, ExampleMiddlewareJob::$executed[0]['id']);
    }

    /**
     * @return void
     */
    public function testMiddlewareJobBaseSkipsAndRuns(): void
    {
        ExampleMiddlewareBaseJob::$skip = true;
        ExampleMiddlewareBaseJob::dispatch(['id' => 1]);

        $this->assertJobQueued(ExampleMiddlewareBaseJob::class);

        $processor = new MiddlewareProcessor(new NullLogger());
        $result = $processor->process(
            new NullMessage(json_encode($this->messageBody(ExampleMiddlewareBaseJob::class, ['id' => 1]))),
            new NullContext(),
        );

        $this->assertSame(Processor::ACK, $result);
        $this->assertSame([], ExampleMiddlewareBaseJob::$executed);

        ExampleMiddlewareBaseJob::$skip = false;
        $result = $processor->process(
            new NullMessage(json_encode($this->messageBody(ExampleMiddlewareBaseJob::class, ['id' => 2]))),
            new NullContext(),
        );

        $this->assertSame(Processor::ACK, $result);
        $this->assertCount(1, ExampleMiddlewareBaseJob::$executed);
        $this->assertSame(2, ExampleMiddlewareBaseJob::$executed[0]['id']);
    }

    /**
     * @return void
     */
    public function testProcessorRejectsInvalidTarget(): void
    {
        $processor = new MiddlewareProcessor(new NullLogger());
        $events = [];
        $exceptionEvents = [];
        $this->captureProcessorEvents($processor, $events, $exceptionEvents);

        $result = $processor->process(
            new NullMessage(json_encode(['args' => [['id' => 51]]])),
            new NullContext(),
        );

        $this->assertSame(Processor::REJECT, $result);
        $this->assertContains('Processor.message.seen', $events);
        $this->assertContains('Processor.message.invalid', $events);
        $this->assertSame([], ExampleMiddlewareJob::$executed);
    }

    /**
     * @return void
     */
    public function testProcessorRejectsJobReturningReject(): void
    {
        ExampleMiddlewareJob::$behavior = Processor::REJECT;
        $processor = new MiddlewareProcessor(new NullLogger());
        $events = [];
        $exceptionEvents = [];
        $this->captureProcessorEvents($processor, $events, $exceptionEvents);

        $result = $processor->process(
            $this->transportMessage(ExampleMiddlewareJob::class, ['id' => 52]),
            new NullContext(),
        );

        $this->assertSame(Processor::REJECT, $result);
        $this->assertCount(1, ExampleMiddlewareJob::$executed);
        $this->assertContains('Processor.message.start', $events);
        $this->assertContains('Processor.message.reject', $events);
        $this->assertNotContains('Processor.message.success', $events);
    }

    /**
     * @return void
     */
    public function testProcessorRequeuesJobReturningRequeueString(): void
    {
        ExampleMiddlewareJob::$behavior = Processor::REQUEUE;
        $processor = new MiddlewareProcessor(new NullLogger());
        $events = [];
        $exceptionEvents = [];
        $this->captureProcessorEvents($processor, $events, $exceptionEvents);

        $result = $processor->process(
            $this->transportMessage(ExampleMiddlewareJob::class, ['id' => 53]),
            new NullContext(),
        );

        $this->assertSame(Processor::REQUEUE, $result);
        $this->assertCount(1, ExampleMiddlewareJob::$executed);
        $this->assertContains('Processor.message.failure', $events);
        $this->assertNotContains('Processor.message.success', $events);
    }

    /**
     * @return void
     */
    public function testProcessorRequeuesJobReturningRequeueResult(): void
    {
        ExampleCallbackJob::$behavior = 'requeue-result';
        $processor = new MiddlewareProcessor(new NullLogger());
        $events = [];
        $exceptionEvents = [];
        $this->captureProcessorEvents($processor, $events, $exceptionEvents);

        $result = $processor->process(
            $this->transportMessage(ExampleCallbackJob::class, ['id' => 54]),
            new NullContext(),
        );

        $this->assertSame(Processor::REQUEUE, $result);
        $this->assertCount(1, ExampleCallbackJob::$executed);
        $this->assertContains('Processor.message.failure', $events);
        $this->assertNotContains('Processor.message.success', $events);
    }

    /**
     * @return void
     */
    public function testProcessorRequeuesWhenJobThrows(): void
    {
        ExampleMiddlewareJob::$behavior = 'throw';
        $processor = new MiddlewareProcessor(new NullLogger());
        $events = [];
        $exceptionEvents = [];
        $this->captureProcessorEvents($processor, $events, $exceptionEvents);
        $transport = $this->transportMessage(ExampleMiddlewareJob::class, ['id' => 55]);

        $result = $processor->process($transport, new NullContext());

        $this->assertInstanceOf(Result::class, $result);
        $this->assertSame(Processor::REQUEUE, $result->getStatus());
        $jobException = $transport->getProperty('jobException');
        $this->assertInstanceOf(RuntimeException::class, $jobException);
        $this->assertSame('middleware job boom', $jobException->getMessage());
        $this->assertCount(1, ExampleMiddlewareJob::$executed);
        $this->assertContains('Processor.message.exception', $events);
        $this->assertCount(1, $exceptionEvents);
        $this->assertSame($jobException, $exceptionEvents[0]['exception']);
    }

    /**
     * @return void
     */
    public function testProcessorAcksJobReturningNull(): void
    {
        ExampleMiddlewareJob::$behavior = 'null';
        $processor = new MiddlewareProcessor(new NullLogger());
        $events = [];
        $exceptionEvents = [];
        $this->captureProcessorEvents($processor, $events, $exceptionEvents);

        $result = $processor->process(
            $this->transportMessage(ExampleMiddlewareJob::class, ['id' => 56]),
            new NullContext(),
        );

        $this->assertSame(Processor::ACK, $result);
        $this->assertCount(1, ExampleMiddlewareJob::$executed);
        $this->assertContains('Processor.message.success', $events);
    }

    /**
     * The processor resolves the job instance once per message:
     * validation and execution share the same instance instead of
     * constructing a discarded copy first.
     *
     * @return void
     */
    public function testProcessorResolvesJobOncePerMessage(): void
    {
        $job = $this->anonymousJob(Processor::ACK);
        $gets = 0;
        $processor = $this->processorWithJob($job, $gets);

        $result = $processor->process(
            $this->transportMessage(ExampleMiddlewareJob::class, ['id' => 57]),
            new NullContext(),
        );

        $this->assertSame(Processor::ACK, $result);
        $this->assertSame(1, $gets);
        $this->assertSame(1, $job->executed);
    }

    /**
     * A non-string, non-object job return is rejected like the
     * vendor result mapping instead of requeueing forever as a
     * processor `TypeError`.
     *
     * @return void
     */
    public function testProcessorRejectsNonProtocolReturn(): void
    {
        $job = $this->anonymousJob(123);
        $gets = 0;
        $processor = $this->processorWithJob($job, $gets);

        $result = $processor->process(
            $this->transportMessage(ExampleMiddlewareJob::class, ['id' => 58]),
            new NullContext(),
        );

        $this->assertSame(Processor::REJECT, $result);
        $this->assertSame(1, $gets);
        $this->assertSame(1, $job->executed);
    }

    /**
     * Direct `processMessage()` calls map a non-protocol return
     * to REJECT instead of throwing a return-type `TypeError`.
     *
     * @return void
     */
    public function testProcessMessageRejectsNonProtocolReturn(): void
    {
        $job = $this->anonymousJob(123);
        $gets = 0;
        $processor = $this->processorWithJob($job, $gets);
        $message = $this->buildMessage(ExampleMiddlewareJob::class, ['id' => 59]);

        $result = $processor->processMessage($message);

        $this->assertSame(Processor::REJECT, $result);
        $this->assertSame(1, $gets);
        $this->assertSame(1, $job->executed);
    }

    /**
     * Build a processor whose container always returns the given
     * job instance, counting `get()` calls by reference.
     *
     * @param object $job Job instance to return
     * @param int $gets Container `get()` call count, filled by reference
     * @return \Crustum\Queue\Processor\MiddlewareProcessor
     */
    protected function processorWithJob(object $job, int &$gets): MiddlewareProcessor
    {
        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturn(true);
        $container->method('get')->willReturnCallback(
            static function () use ($job, &$gets): object {
                $gets++;

                return $job;
            },
        );

        return new MiddlewareProcessor(new NullLogger(), $container);
    }

    /**
     * Build an anonymous job returning the given value and
     * counting its own executions.
     *
     * @param mixed $returnValue Value returned from `execute()`
     * @return object Anonymous job instance
     */
    protected function anonymousJob(mixed $returnValue): object
    {
        return new class ($returnValue) {
            /**
             * @var int Execution counter
             */
            public int $executed = 0;

            /**
             * @param mixed $returnValue Value returned from `execute()`
             */
            public function __construct(
                private mixed $returnValue,
            ) {
            }

            /**
             * @param \Cake\Queue\Job\Message $message Queue message
             * @return mixed Configured return value
             */
            public function execute(Message $message): mixed
            {
                $this->executed++;

                return $this->returnValue;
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
        return new NullMessage(json_encode($this->messageBody($jobClass, $data)));
    }

    /**
     * Record processor lifecycle events and exception event payloads.
     *
     * @param \Crustum\Queue\Processor\MiddlewareProcessor $processor Processor
     * @param list<string> $events Event names, filled by reference
     * @param list<array<string, mixed>> $exceptionEvents Exception payloads, filled by reference
     * @return void
     */
    protected function captureProcessorEvents(
        MiddlewareProcessor $processor,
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

    /**
     * Build a live `Message` for direct runner tests.
     *
     * @param class-string $jobClass Job class
     * @param array<string, mixed> $data Job data
     * @return \Cake\Queue\Job\Message
     */
    protected function buildMessage(string $jobClass, array $data): Message
    {
        return new Message(
            new NullMessage(json_encode($this->messageBody($jobClass, $data))),
            new NullContext(),
        );
    }

    /**
     * Build a queue body in the same shape `SyncJobRunner` uses.
     *
     * @param class-string $jobClass Job class
     * @param array<string, mixed> $data Job data
     * @return array<string, mixed>
     */
    protected function messageBody(string $jobClass, array $data): array
    {
        return [
            'class' => [$jobClass, 'execute'],
            'args' => [$data],
            'data' => $data,
        ];
    }
}

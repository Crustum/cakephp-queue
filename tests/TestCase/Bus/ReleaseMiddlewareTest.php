<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\Bus;

use ArrayObject;
use Cake\Queue\Bus\BusMiddlewareInterface;
use Cake\Queue\Bus\BusProcessor;
use Cake\Queue\Bus\BusStackInterface;
use Cake\Queue\Bus\Envelope;
use Cake\Queue\Bus\MessageBus;
use Cake\Queue\Bus\Middleware\HandlerMiddleware;
use Cake\Queue\Bus\Stamp\HandledStamp;
use Cake\Queue\Bus\Stamp\JobMessageStamp;
use Cake\Queue\Bus\Stamp\ReceivedStamp;
use Cake\Queue\Bus\StampInterface;
use Cake\Queue\Job\Message;
use Cake\Queue\TestSuite\QueueTrait;
use Cake\TestSuite\TestCase;
use Crustum\Queue\Bus\Middleware\ReleaseMiddleware;
use Crustum\Queue\Job\MiddlewareJob;
use Crustum\Queue\Test\TestCase\Bus\Fixtures\MissingMethodJob;
use Crustum\Queue\Test\TestCase\Bus\Fixtures\PrivateMethodJob;
use Crustum\Queue\Test\TestCase\Job\ExampleMiddlewareJob;
use Crustum\Queue\Test\TestCase\Middleware\MiddlewareTestTrait;
use Enqueue\Null\NullContext;
use Enqueue\Null\NullMessage;
use Interop\Queue\Processor;
use RuntimeException;
use stdClass;

/**
 * ReleaseMiddleware Test Case
 */
class ReleaseMiddlewareTest extends TestCase
{
    use MiddlewareTestTrait;
    use QueueTrait;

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
     * @return \Cake\Queue\Bus\BusMiddlewareInterface
     */
    protected function terminal(): BusMiddlewareInterface
    {
        return new class implements BusMiddlewareInterface {
            /**
             * @var bool
             */
            public bool $called = false;

            /**
             * @param \Cake\Queue\Bus\Envelope $envelope Envelope
             * @param \Cake\Queue\Bus\BusStackInterface $stack Stack
             * @return \Cake\Queue\Bus\Envelope
             */
            public function handle(Envelope $envelope, BusStackInterface $stack): Envelope
            {
                $this->called = true;

                return $envelope->withStamp(new HandledStamp('next'));
            }
        };
    }

    /**
     * @return void
     */
    public function testWhenTrueParksDelayedCopyAndAcks(): void
    {
        $terminal = $this->terminal();
        $bus = new MessageBus([ReleaseMiddleware::when(true, releaseAfter: 30), $terminal]);
        $message = $this->buildMiddlewareMessage(ExampleMiddlewareJob::class, ['id' => 1]);

        $finished = $bus->handle($this->envelopeFor($message));

        $this->assertSame(Processor::ACK, $finished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertFalse($terminal->called);
        $this->assertJobQueuedWithDelay(ExampleMiddlewareJob::class, 30);
    }

    /**
     * @return void
     */
    public function testClosureConditionReadsEnvelopeAndMessage(): void
    {
        $terminal = $this->terminal();
        $middleware = ReleaseMiddleware::when(
            static function (Envelope $envelope, Message $message): bool {
                return $message->getArgument('defer') === true
                    && $envelope->getLastStamp(ReceivedStamp::class) instanceof StampInterface;
            },
            releaseAfter: 15,
        );
        $bus = new MessageBus([$middleware, $terminal]);

        $finished = $bus->handle($this->envelopeFor(
            $this->buildMiddlewareMessage(ExampleMiddlewareJob::class, ['defer' => true]),
        ));

        $this->assertSame(Processor::ACK, $finished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertFalse($terminal->called);
        $this->assertJobQueuedWithDelay(ExampleMiddlewareJob::class, 15);
    }

    /**
     * @return void
     */
    public function testWhenFalseCallsNextWithoutParking(): void
    {
        $terminal = $this->terminal();
        $bus = new MessageBus([ReleaseMiddleware::when(false, releaseAfter: 30), $terminal]);
        $message = $this->buildMiddlewareMessage(ExampleMiddlewareJob::class, ['id' => 2]);

        $finished = $bus->handle($this->envelopeFor($message));

        $this->assertSame('next', $finished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertTrue($terminal->called);
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleMiddlewareJob::class));
    }

    /**
     * @return void
     */
    public function testUnlessInvertsCondition(): void
    {
        $terminal = $this->terminal();
        $bus = new MessageBus([ReleaseMiddleware::unless(false, releaseAfter: 10), $terminal]);
        $message = $this->buildMiddlewareMessage(ExampleMiddlewareJob::class, ['id' => 3]);

        $finished = $bus->handle($this->envelopeFor($message));

        $this->assertSame(Processor::ACK, $finished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertFalse($terminal->called);
        $this->assertJobQueuedWithDelay(ExampleMiddlewareJob::class, 10);
    }

    /**
     * @return void
     */
    public function testSyncReleaseThrows(): void
    {
        $terminal = $this->terminal();
        $bus = new MessageBus([ReleaseMiddleware::when(true, releaseAfter: 30), $terminal]);
        $message = $this->buildMiddlewareMessage(ExampleMiddlewareJob::class, ['id' => 4], sync: true);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('sync mode');

        $bus->handle($this->envelopeFor($message));
    }

    /**
     * @return void
     */
    public function testMissingJobMessageStampPassesThroughWithoutParking(): void
    {
        $terminal = $this->terminal();
        $bus = new MessageBus([ReleaseMiddleware::when(true, releaseAfter: 30), $terminal]);
        $envelope = new Envelope(new ArrayObject([]), [new ReceivedStamp('test')]);

        $finished = $bus->handle($envelope);

        $this->assertSame('next', $finished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertTrue($terminal->called);
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleMiddlewareJob::class));
    }

    /**
     * A matching condition on a poison message (non-string target
     * pair) passes to the terminal instead of failing the release
     * with a `TypeError` from the releaser's typed parameters.
     *
     * @return void
     */
    public function testPoisonMessageReachesTerminalInsteadOfRelease(): void
    {
        $terminal = $this->terminal();
        $bus = new MessageBus([ReleaseMiddleware::when(true, releaseAfter: 30), $terminal]);

        $transport = new NullMessage((string)json_encode([
            'class' => [123, 456],
            'args' => [['id' => 5]],
            'data' => ['id' => 5],
            'requeueOptions' => ['config' => 'default', 'queue' => 'default', 'priority' => null],
        ]));
        $message = new Message($transport, new NullContext());

        $finished = $bus->handle($this->envelopeFor($message));

        $this->assertSame('next', $finished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertTrue($terminal->called);
        $this->assertSame([], $this->getQueuedJobsByClass(ExampleMiddlewareJob::class));
    }

    /**
     * The condition is not invoked for poison messages: a closure
     * that reads the target through a `string`-typed helper never
     * runs, and the terminal rejects instead of the condition
     * throwable requeueing the message pre-terminal.
     *
     * @return void
     */
    public function testConditionNotInvokedOnPoisonMessages(): void
    {
        foreach ([[123, 456], 'not-a-pair'] as $target) {
            $invoked = false;
            $condition = static function (Envelope $envelope, Message $message) use (&$invoked): bool {
                $invoked = true;
                $read = static fn(string $class): bool => $class !== '';

                return $read($message->getTarget()[0]);
            };
            $bus = new MessageBus([
                ReleaseMiddleware::when($condition, releaseAfter: 5),
                new HandlerMiddleware(),
            ]);
            $transport = new NullMessage((string)json_encode([
                'class' => $target,
                'args' => [['id' => 6]],
                'data' => ['id' => 6],
                'requeueOptions' => ['config' => 'default', 'queue' => 'default', 'priority' => null],
            ]));

            $result = (new BusProcessor($bus))->process($transport, new NullContext());

            $label = 'target: ' . json_encode($target);
            $this->assertSame(Processor::REJECT, (string)$result, $label);
            $this->assertFalse($invoked, $label);
            $this->assertSame([], $this->getQueuedJobsByClass(ExampleMiddlewareJob::class), $label);
        }
    }

    /**
     * Targets that exist but are not executable reach the terminal
     * and are rejected instead of queueing a delayed copy.
     *
     * @return void
     */
    public function testNotExecutableTargetsReachTerminalRejectWithoutQueueing(): void
    {
        $targets = [
            [MissingMethodJob::class, 'nope'],
            [MiddlewareJob::class, 'execute'],
            [PrivateMethodJob::class, 'execute'],
            [stdClass::class, 'nope'],
        ];
        foreach ($targets as $target) {
            MissingMethodJob::$executed = 0;
            PrivateMethodJob::$executed = 0;
            $bus = new MessageBus([
                ReleaseMiddleware::when(true, releaseAfter: 5),
                new HandlerMiddleware(),
            ]);
            $transport = new NullMessage((string)json_encode([
                'class' => $target,
                'args' => [['id' => 7]],
                'data' => ['id' => 7],
                'requeueOptions' => ['config' => 'default', 'queue' => 'default', 'priority' => null],
            ]));

            $result = (new BusProcessor($bus))->process($transport, new NullContext());

            $label = 'target: ' . json_encode($target);
            $this->assertSame(Processor::REJECT, (string)$result, $label);
            $this->assertSame([], $this->getQueuedJobsByClass($target[0]), $label);
            $this->assertSame(0, MissingMethodJob::$executed, $label);
            $this->assertSame(0, PrivateMethodJob::$executed, $label);
        }
    }
}

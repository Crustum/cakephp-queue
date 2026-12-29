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
use Cake\Queue\Job\Message;
use Cake\TestSuite\TestCase;
use Crustum\Queue\Bus\Middleware\ActivationMiddleware;
use Crustum\Queue\Bus\Middleware\SkipMiddleware;
use Crustum\Queue\Contract\MiddlewareInterface;
use Crustum\Queue\Job\MiddlewareJob;
use Crustum\Queue\Test\TestCase\Bus\Fixtures\MagicMethodJob;
use Crustum\Queue\Test\TestCase\Bus\Fixtures\MissingMethodJob;
use Crustum\Queue\Test\TestCase\Bus\Fixtures\PrivateMagicMethodJob;
use Crustum\Queue\Test\TestCase\Bus\Fixtures\PrivateMethodJob;
use Crustum\Queue\Test\TestCase\Bus\Fixtures\ProtectedMagicMethodJob;
use Crustum\Queue\Test\TestCase\Job\ExampleMiddlewareJob;
use Crustum\Queue\Test\TestCase\Middleware\MiddlewareTestTrait;
use Enqueue\Null\NullContext;
use Enqueue\Null\NullMessage;
use Interop\Queue\Processor;
use LogicException;
use stdClass;

/**
 * SkipMiddleware Test Case
 */
class SkipMiddlewareTest extends TestCase
{
    use MiddlewareTestTrait;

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
     * @param object $terminal Terminal stub recording calls
     * @return \Cake\Queue\Bus\MessageBus
     */
    protected function busWith(object $terminal): MessageBus
    {
        return new MessageBus([$terminal]);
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
    public function testWhenTrueSkipsWithoutCallingNext(): void
    {
        $terminal = $this->terminal();
        $middleware = SkipMiddleware::when(true);
        $bus = new MessageBus([$middleware, $terminal]);
        $message = $this->buildMiddlewareMessage(ExampleMiddlewareJob::class, ['id' => 1]);

        $finished = $bus->handle($this->envelopeFor($message));

        $this->assertSame(Processor::ACK, $finished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertFalse($terminal->called);
    }

    /**
     * @return void
     */
    public function testClosureConditionReadsMessageArgument(): void
    {
        $terminal = $this->terminal();
        $middleware = SkipMiddleware::when(
            static fn(Envelope $envelope, Message $message): bool => $message->getArgument('dry_run') === true,
        );
        $bus = new MessageBus([$middleware, $terminal]);

        $skipped = $bus->handle($this->envelopeFor(
            $this->buildMiddlewareMessage(ExampleMiddlewareJob::class, ['dry_run' => true]),
        ));
        $this->assertSame(Processor::ACK, $skipped->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertFalse($terminal->called);

        $ran = $bus->handle($this->envelopeFor(
            $this->buildMiddlewareMessage(ExampleMiddlewareJob::class, ['dry_run' => false]),
        ));
        $this->assertSame('next', $ran->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertTrue($terminal->called);
    }

    /**
     * @return void
     */
    public function testUnlessInvertsCondition(): void
    {
        $terminal = $this->terminal();
        $middleware = SkipMiddleware::unless(
            static fn(Envelope $envelope, Message $message): bool => $message->getArgument('run_skipped') === true,
        );
        $bus = new MessageBus([$middleware, $terminal]);
        $message = $this->buildMiddlewareMessage(ExampleMiddlewareJob::class, ['run_skipped' => false]);

        $finished = $bus->handle($this->envelopeFor($message));

        $this->assertSame(Processor::ACK, $finished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertFalse($terminal->called);
    }

    /**
     * @param mixed $target Poison target pair
     * @return \Enqueue\Null\NullMessage
     */
    protected function poisonTransport(mixed $target): NullMessage
    {
        return new NullMessage((string)json_encode([
            'class' => $target,
            'args' => [['id' => 99]],
            'data' => ['id' => 99],
            'requeueOptions' => ['config' => 'default', 'queue' => 'default', 'priority' => null],
        ]));
    }

    /**
     * Poison messages pass to the terminal (which rejects them)
     * instead of being silently skipped to ACK, both directly and
     * when `SkipMiddleware` is wrapped by `ActivationMiddleware`.
     *
     * @return void
     */
    public function testPoisonMessageReachesTerminalThroughBusProcessor(): void
    {
        $targets = [
            [123, 456],
            [null, null],
            ['Missing\\Clazz', 'execute'],
            ['', 'execute'],
            'not-a-pair',
            ['only-one'],
            [[ExampleMiddlewareJob::class], 'execute'],
            [ExampleMiddlewareJob::class, 123],
            [MiddlewareInterface::class, 'handle'],
        ];
        foreach ($targets as $target) {
            foreach (['skip', 'activation'] as $stackKind) {
                $spy = new class implements BusMiddlewareInterface {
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

                        return $stack->next()->handle($envelope, $stack);
                    }
                };
                $guard = $stackKind === 'skip'
                    ? SkipMiddleware::when(true)
                    : new ActivationMiddleware(
                        new SkipMiddleware(true),
                        static fn(Envelope $envelope, Message $message): bool => true,
                    );
                $bus = new MessageBus([$guard, $spy, new HandlerMiddleware()]);

                $result = (new BusProcessor($bus))->process($this->poisonTransport($target), new NullContext());

                $label = $stackKind . ' target: ' . json_encode($target);
                $this->assertSame(Processor::REJECT, (string)$result, $label);
                $this->assertTrue($spy->called, $label);
            }
        }
    }

    /**
     * A target whose method is handled by `__call` is executable for
     * the terminal, so guards apply to it like any declared method:
     * a truthy skip ACKs without executing, and without the guard
     * the terminal executes through `__call`.
     *
     * @return void
     */
    public function testMagicMethodTargetIsGuardedLikeExecutableTarget(): void
    {
        MagicMethodJob::$executed = 0;
        $bus = new MessageBus([SkipMiddleware::when(true), new HandlerMiddleware()]);

        $result = (new BusProcessor($bus))->process($this->poisonTransport([MagicMethodJob::class, 'execute']), new NullContext());

        $this->assertSame(Processor::ACK, (string)$result);
        $this->assertSame(0, MagicMethodJob::$executed);

        $bus = new MessageBus([new HandlerMiddleware()]);
        $result = (new BusProcessor($bus))->process($this->poisonTransport([MagicMethodJob::class, 'execute']), new NullContext());

        $this->assertSame(Processor::ACK, (string)$result);
        $this->assertSame(1, MagicMethodJob::$executed);
    }

    /**
     * The condition is not invoked for poison messages: a closure
     * that reads the target through a `string`-typed helper never
     * runs on `[123,456]` or `'not-a-pair'`, and the terminal
     * rejects the message instead of a condition throwable
     * requeueing it pre-terminal.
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
            $bus = new MessageBus([SkipMiddleware::when($condition), new HandlerMiddleware()]);

            $result = (new BusProcessor($bus))->process($this->poisonTransport($target), new NullContext());

            $label = 'target: ' . json_encode($target);
            $this->assertSame(Processor::REJECT, (string)$result, $label);
            $this->assertFalse($invoked, $label);
        }
    }

    /**
     * Targets that exist but are not executable (missing method,
     * abstract class, private method, `stdClass` without the method)
     * reach the terminal and are rejected instead of being ACKed
     * by a truthy skip condition.
     *
     * @return void
     */
    public function testNotExecutableTargetsReachTerminalReject(): void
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
            $bus = new MessageBus([SkipMiddleware::when(true), new HandlerMiddleware()]);

            $result = (new BusProcessor($bus))->process($this->poisonTransport($target), new NullContext());

            $label = 'target: ' . json_encode($target);
            $this->assertSame(Processor::REJECT, (string)$result, $label);
            $this->assertSame(0, MissingMethodJob::$executed, $label);
            $this->assertSame(0, PrivateMethodJob::$executed, $label);
        }
    }

    /**
     * A declared private or protected method handled by a public
     * `__call` is executable for the terminal, so the guard applies
     * to it like any declared public method: a truthy skip ACKs
     * without executing, and without the guard the terminal
     * executes through `__call`.
     *
     * @return void
     */
    public function testMagicHandledNonPublicMethodIsGuardedLikeExecutableTarget(): void
    {
        $targets = [
            [PrivateMagicMethodJob::class, 'execute'],
            [ProtectedMagicMethodJob::class, 'execute'],
        ];
        foreach ($targets as $target) {
            PrivateMagicMethodJob::$executed = 0;
            ProtectedMagicMethodJob::$executed = 0;

            $bus = new MessageBus([SkipMiddleware::when(true), new HandlerMiddleware()]);
            $result = (new BusProcessor($bus))->process($this->poisonTransport($target), new NullContext());

            $label = 'target: ' . json_encode($target);
            $this->assertSame(Processor::ACK, (string)$result, $label);
            $this->assertSame(0, PrivateMagicMethodJob::$executed, $label);
            $this->assertSame(0, ProtectedMagicMethodJob::$executed, $label);

            $bus = new MessageBus([new HandlerMiddleware()]);
            $result = (new BusProcessor($bus))->process($this->poisonTransport($target), new NullContext());

            $this->assertSame(Processor::ACK, (string)$result, $label);
            $this->assertSame(1, PrivateMagicMethodJob::$executed + ProtectedMagicMethodJob::$executed, $label);
        }
    }

    /**
     * A target class whose autoloading throws reaches the terminal
     * and is rejected instead of requeueing pre-terminal with the
     * autoload throwable as the job exception.
     *
     * @return void
     */
    public function testThrowingAutoloadTargetReachesTerminalReject(): void
    {
        $loader = static function (string $class): void {
            if ($class === 'ThrowOnLoadSkipJob') {
                throw new LogicException('autoload down');
            }
        };
        spl_autoload_register($loader);

        try {
            $bus = new MessageBus([SkipMiddleware::when(true), new HandlerMiddleware()]);
            $result = (new BusProcessor($bus))->process(
                $this->poisonTransport(['ThrowOnLoadSkipJob', 'execute']),
                new NullContext(),
            );
        } finally {
            spl_autoload_unregister($loader);
        }

        $this->assertSame(Processor::REJECT, (string)$result);
    }

    /**
     * @return void
     */
    public function testMissingJobMessageStampPassesThrough(): void
    {
        $terminal = $this->terminal();
        $bus = new MessageBus([SkipMiddleware::when(true), $terminal]);
        $envelope = new Envelope(new ArrayObject([]), [new ReceivedStamp('test')]);

        $finished = $bus->handle($envelope);

        $this->assertSame('next', $finished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertTrue($terminal->called);
    }
}

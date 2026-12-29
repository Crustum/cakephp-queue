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
use Crustum\Queue\Test\TestCase\Job\ExampleMiddlewareJob;
use Crustum\Queue\Test\TestCase\Middleware\MiddlewareTestTrait;
use Enqueue\Null\NullContext;
use Enqueue\Null\NullMessage;
use Interop\Queue\Processor;

/**
 * ActivationMiddleware Test Case
 */
class ActivationMiddlewareTest extends TestCase
{
    use MiddlewareTestTrait;

    /**
     * @return \Cake\Queue\Bus\Envelope
     */
    protected function envelope(): Envelope
    {
        $message = $this->buildMiddlewareMessage(ExampleMiddlewareJob::class, ['id' => 1]);

        return $this->envelopeFor($message);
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
     * @return void
     */
    public function testPredicateTrueCallsInner(): void
    {
        $inner = new class implements BusMiddlewareInterface {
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

                return $envelope->withStamp(new HandledStamp('inner'));
            }
        };
        $terminal = new class implements BusMiddlewareInterface {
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

        $middleware = new ActivationMiddleware(
            $inner,
            static fn(Envelope $envelope, Message $message): bool => true,
        );
        $bus = new MessageBus([$middleware, $terminal]);

        $finished = $bus->handle($this->envelope());

        $this->assertSame('inner', $finished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertTrue($inner->called);
        $this->assertFalse($terminal->called);
    }

    /**
     * @return void
     */
    public function testPredicateFalseCallsNext(): void
    {
        $inner = new class implements BusMiddlewareInterface {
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

                return $envelope->withStamp(new HandledStamp('inner'));
            }
        };
        $terminal = new class implements BusMiddlewareInterface {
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

        $middleware = new ActivationMiddleware(
            $inner,
            static fn(Envelope $envelope, Message $message): bool => false,
        );
        $bus = new MessageBus([$middleware, $terminal]);

        $finished = $bus->handle($this->envelope());

        $this->assertSame('next', $finished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertFalse($inner->called);
        $this->assertTrue($terminal->called);
    }

    /**
     * @return void
     */
    public function testMissingJobMessageStampPassesThroughWithoutPredicate(): void
    {
        $inner = new class implements BusMiddlewareInterface {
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

                return $envelope->withStamp(new HandledStamp('inner'));
            }
        };
        $terminal = new class implements BusMiddlewareInterface {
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
        $invoked = false;

        $middleware = new ActivationMiddleware(
            $inner,
            static function (Envelope $envelope, Message $message) use (&$invoked): bool {
                $invoked = true;

                return true;
            },
        );
        $bus = new MessageBus([$middleware, $terminal]);
        $envelope = new Envelope(new ArrayObject([]), [
            new ReceivedStamp('test'),
        ]);

        $finished = $bus->handle($envelope);

        $this->assertSame('next', $finished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertFalse($invoked);
        $this->assertFalse($inner->called);
        $this->assertTrue($terminal->called);
    }

    /**
     * A truthy non-bool predicate result activates the inner
     * middleware, like the other bus conditions cast to bool.
     *
     * @return void
     */
    public function testTruthyNonBoolPredicateActivatesInner(): void
    {
        $inner = new class implements BusMiddlewareInterface {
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
        $terminal = new class implements BusMiddlewareInterface {
            /**
             * @param \Cake\Queue\Bus\Envelope $envelope Envelope
             * @param \Cake\Queue\Bus\BusStackInterface $stack Stack
             * @return \Cake\Queue\Bus\Envelope
             */
            public function handle(Envelope $envelope, BusStackInterface $stack): Envelope
            {
                return $envelope->withStamp(new HandledStamp('next'));
            }
        };

        $middleware = new ActivationMiddleware(
            $inner,
            static fn(Envelope $envelope, Message $message): int => 1,
        );
        $bus = new MessageBus([$middleware, $terminal]);

        $finished = $bus->handle($this->envelope());

        $this->assertTrue($inner->called);
        $this->assertSame('next', $finished->getLastStamp(HandledStamp::class)?->getResult());
    }

    /**
     * Composition with a real inner middleware that calls next:
     * activated, `SkipMiddleware` acknowledges without reaching the
     * terminal; not activated, the envelope passes straight through.
     *
     * @return void
     */
    public function testCompositionWithRealSkipMiddleware(): void
    {
        $terminal = new class implements BusMiddlewareInterface {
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

        $activated = new ActivationMiddleware(
            new SkipMiddleware(true),
            static fn(Envelope $envelope, Message $message): bool => true,
        );
        $finished = (new MessageBus([$activated, $terminal]))->handle($this->envelope());
        $this->assertSame(Processor::ACK, $finished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertFalse($terminal->called);

        $deactivated = new ActivationMiddleware(
            new SkipMiddleware(true),
            static fn(Envelope $envelope, Message $message): bool => false,
        );
        $finished = (new MessageBus([$deactivated, $terminal]))->handle($this->envelope());
        $this->assertSame('next', $finished->getLastStamp(HandledStamp::class)?->getResult());
        $this->assertTrue($terminal->called);
    }

    /**
     * Poison messages pass straight to the next middleware without
     * invoking the predicate: a predicate that reads the target
     * through a `string`-typed helper never runs on `[123,456]` or
     * `'not-a-pair'`, and the terminal rejects the message.
     *
     * @return void
     */
    public function testPredicateNotInvokedOnPoisonMessages(): void
    {
        foreach ([[123, 456], 'not-a-pair'] as $target) {
            $invoked = false;
            $predicate = static function (Envelope $envelope, Message $message) use (&$invoked): bool {
                $invoked = true;
                $read = static fn(string $class): bool => $class !== '';

                return $read($message->getTarget()[0]);
            };
            $guard = new ActivationMiddleware(new SkipMiddleware(true), $predicate);
            $bus = new MessageBus([$guard, new HandlerMiddleware()]);
            $transport = new NullMessage((string)json_encode([
                'class' => $target,
                'args' => [['id' => 2]],
                'data' => ['id' => 2],
                'requeueOptions' => ['config' => 'default', 'queue' => 'default', 'priority' => null],
            ]));

            $result = (new BusProcessor($bus))->process($transport, new NullContext());

            $label = 'target: ' . json_encode($target);
            $this->assertSame(Processor::REJECT, (string)$result, $label);
            $this->assertFalse($invoked, $label);
        }
    }
}

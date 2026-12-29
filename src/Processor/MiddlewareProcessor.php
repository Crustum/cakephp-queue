<?php
declare(strict_types=1);

namespace Crustum\Queue\Processor;

use Cake\Container\ContainerInterface;
use Cake\Queue\Job\JobExecutionTrait;
use Cake\Queue\Job\Message;
use Closure;
use Enqueue\Consumption\Result;
use Interop\Queue\Context;
use Interop\Queue\Message as QueueMessage;
use Interop\Queue\Processor as InteropProcessor;
use Override;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * Middleware Processor
 *
 * Direct `Interop\Queue\Processor` implementation for plain queues.
 * Pipeline wiring lives in `RunsMiddlewareTrait`: this class only
 * resolves once and maps the result. On the consume bus it runs behind
 * `ProcessorAdapterMiddleware` as the configured custom processor.
 *
 * Wiring (one config line, worker + sync pick it up automatically):
 *
 * ```php
 * 'Queue' => ['default' => [
 *     'processor' => \Crustum\Queue\Processor\MiddlewareProcessor::class,
 * ]],
 * ```
 */
class MiddlewareProcessor implements InteropProcessor
{
    use JobExecutionTrait;
    use RunsMiddlewareTrait;

    protected ?LoggerInterface $logger = null;

    protected ?ContainerInterface $container = null;

    /**
     * @param \Psr\Log\LoggerInterface|null $logger Logger instance
     * @param \Cake\Container\ContainerInterface|null $container DI container instance
     */
    public function __construct(?LoggerInterface $logger = null, ?ContainerInterface $container = null)
    {
        $this->logger = $logger ?: new NullLogger();
        $this->container = $container;
    }

    /**
     * @param \Interop\Queue\Message $message Message
     * @param \Interop\Queue\Context $context Context
     * @return object|string with __toString method implemented
     */
    #[Override]
    public function process(QueueMessage $message, Context $context): string|object
    {
        return $this->runJob(new Message($message, $context, $this->container));
    }

    /**
     * Run the job with middleware around the resolved instance.
     *
     * The job is resolved once per message and the same instance
     * is shared by callable validation and execution, so transient
     * container bindings never construct a discarded copy first.
     * Lifecycle events and result mapping match the vendor job
     * execution flow: `seen` listeners may rewrite the payload
     * before resolution, an unresolvable callable is rejected, a
     * thrown job exception requeues with the throwable recorded,
     * `null` and `ACK` succeed, `REJECT` and non-protocol returns
     * reject, and every other return requeues.
     *
     * @param \Cake\Queue\Job\Message $jobMessage Job message
     * @return object|string with __toString method implemented
     */
    public function runJob(Message $jobMessage): string|object
    {
        $this->dispatchEvent('Processor.message.seen', [
            'queueMessage' => $jobMessage->getOriginalMessage(),
        ]);
        $jobMessage->refreshParsedBody();

        try {
            $job = $this->resolveMiddlewareJob($jobMessage, $this->container);
            [, $method] = $jobMessage->getTarget();
            $target = [$job, $method];
            assert(is_callable($target));
            $callable = Closure::fromCallable($target);
        } catch (Throwable) {
            $this->logger()->debug('Invalid callable for message. Rejecting message from queue.');
            $this->dispatchEvent('Processor.message.invalid', ['message' => $jobMessage]);

            return InteropProcessor::REJECT;
        }

        $startTime = microtime(true) * 1000;
        $this->dispatchEvent('Processor.message.start', ['message' => $jobMessage]);

        try {
            $response = $this->runWithMiddleware(
                $job,
                $jobMessage,
                static fn(object $job, Message $message): mixed => $callable($message),
            );
        } catch (Throwable $throwable) {
            try {
                $jobMessage->getOriginalMessage()->setProperty('jobException', $throwable);
            } catch (Throwable) {
            }

            $this->logger()->debug(sprintf('Message encountered exception: %s', $throwable->getMessage()));
            $this->dispatchEvent('Processor.message.exception', [
                'message' => $jobMessage,
                'exception' => $throwable,
                'duration' => (int)((microtime(true) * 1000) - $startTime),
            ]);

            return Result::requeue('Exception occurred while processing message');
        }

        $duration = (int)((microtime(true) * 1000) - $startTime);

        if ($response === null || $response === InteropProcessor::ACK) {
            $this->logger()->debug('Message processed successfully');
            $this->dispatchEvent('Processor.message.success', [
                'message' => $jobMessage,
                'duration' => $duration,
            ]);

            return InteropProcessor::ACK;
        }

        if (
            $response === InteropProcessor::REJECT
            || (!is_string($response) && !is_object($response))
        ) {
            $this->logger()->debug('Message processed with rejection');
            $this->dispatchEvent('Processor.message.reject', [
                'message' => $jobMessage,
                'duration' => $duration,
            ]);

            return InteropProcessor::REJECT;
        }

        $this->logger()->debug('Message processed with failure, requeuing');
        $this->dispatchEvent('Processor.message.failure', [
            'message' => $jobMessage,
            'duration' => $duration,
        ]);

        return InteropProcessor::REQUEUE;
    }

    /**
     * Execute the job message directly through its middleware stack.
     *
     * A `null` result becomes `ACK`; a non-string, non-object
     * result becomes `REJECT` instead of escaping as a return-type
     * failure. Resolution and validation errors propagate to the
     * caller, unlike the `runJob()` entry point which rejects
     * unresolvable callables.
     *
     * @param \Cake\Queue\Job\Message $message Job message
     * @return object|string with __toString method implemented
     */
    public function processMessage(Message $message): string|object
    {
        [, $method] = $message->getTarget();
        $job = $this->resolveMiddlewareJob($message, $this->container);
        $target = [$job, $method];
        assert(is_callable($target));
        $callable = Closure::fromCallable($target);
        $result = $this->runWithMiddleware(
            $job,
            $message,
            static fn(object $job, Message $message): mixed => $callable($message),
        );

        if ($result === null) {
            return InteropProcessor::ACK;
        }

        if (!is_string($result) && !is_object($result)) {
            return InteropProcessor::REJECT;
        }

        return $result;
    }
}

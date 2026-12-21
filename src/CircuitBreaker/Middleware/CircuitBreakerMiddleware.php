<?php
declare(strict_types=1);

namespace Crustum\Queue\CircuitBreaker\Middleware;

use Cake\Cache\Cache;
use Cake\Core\Configure;
use Cake\Event\Event;
use Cake\Event\EventManager;
use Cake\Http\Client\Response as ClientResponse;
use Cake\Log\Log;
use Cake\Queue\Bus\BusMiddlewareInterface;
use Cake\Queue\Bus\BusStackInterface;
use Cake\Queue\Bus\Envelope;
use Cake\Queue\Bus\PhaseEnum;
use Cake\Queue\Bus\Stamp\HandledStamp;
use Cake\Queue\Bus\Stamp\JobMessageStamp;
use Cake\Queue\Bus\StampInterface;
use Cake\Queue\Job\Message;
use Cake\Queue\Listener\FailedJobsListener;
use Crustum\Queue\CircuitBreaker\Attribute\UseCircuitBreakerAttribute;
use Crustum\Queue\CircuitBreaker\CircuitBreaker;
use Crustum\Queue\CircuitBreaker\Contract\JobAwareRecoveryStrategyInterface;
use Crustum\Queue\CircuitBreaker\Exception\HttpResponseException;
use Crustum\Queue\CircuitBreaker\HeldJob;
use Crustum\Queue\Job\JobReleaser;
use Crustum\Queue\Limiter\Time;
use Enqueue\Consumption\Result;
use Interop\Queue\Processor as InteropProcessor;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use RuntimeException;
use Throwable;

/**
 * Circuit Breaker Middleware
 *
 * Per-service consume guard: closed runs, open holds via delayed
 * re-push, half-open admits one probe. Bookkeeping errors are
 * logged/swallowed and never change the outcome; in sync mode a
 * held job is ACKed without running (no later delivery exists).
 */
class CircuitBreakerMiddleware implements BusMiddlewareInterface
{
    /**
     * @var bool True for attribute-created instances (skip resolution)
     */
    protected bool $fromAttribute = false;

    /**
     * @var \Crustum\Queue\Job\JobReleaser|null Injected job releaser (tests, DI)
     */
    protected ?JobReleaser $releaser = null;

    /**
     * @param string $service Service name
     * @param int|null $release Hold delay in seconds
     * @param int|null $window Tumbling window in seconds
     * @param string $cacheConfig Cake cache config backing the breaker state
     * @param string $lockConfig Cake lock config backing the locks
     */
    public function __construct(
        protected string $service,
        protected ?int $release = null,
        protected ?int $window = null,
        protected string $cacheConfig = 'default',
        protected string $lockConfig = 'default',
    ) {
    }

    /**
     * Attribute stages nest outside this queue-level stage,
     * outermost first; the innermost stage is this service. A
     * queue-level stage whose service an attribute stage already
     * gated passes straight through: gating again would self-hold
     * its probe and falsely close the circuit.
     *
     * @param \Cake\Queue\Bus\Envelope $envelope
     * @param \Cake\Queue\Bus\BusStackInterface $stack
     * @return \Cake\Queue\Bus\Envelope
     */
    public function handle(Envelope $envelope, BusStackInterface $stack): Envelope
    {
        if (PhaseEnum::fromEnvelope($envelope) === PhaseEnum::Dispatch) {
            return $stack->next()->handle($envelope, $stack);
        }

        if (!$this->fromAttribute) {
            $attributeMiddlewares = $this->resolveAttributeMiddlewares($envelope);
            if ($attributeMiddlewares !== []) {
                $handledServices = array_map(
                    static fn(CircuitBreakerMiddleware $middleware): string => $middleware->service,
                    $attributeMiddlewares,
                );
                $chain = new AttributeMiddlewareStack(
                    array_slice($attributeMiddlewares, 1),
                    function (Envelope $env, BusStackInterface $realStack) use ($handledServices): Envelope {
                        if (in_array($this->service, $handledServices, true)) {
                            return $realStack->next()->handle($env, $realStack);
                        }

                        return $this->handleInternal($env, $realStack);
                    },
                    $stack,
                );

                return $attributeMiddlewares[0]->handle($envelope, $chain);
            }
        }

        return $this->handleInternal($envelope, $stack);
    }

    /**
     * Repeated attributes collapse to the first declaration. A
     * broken attribute is reported/skipped async (queue stage still
     * applies), rethrown in sync mode.
     *
     * @param \Cake\Queue\Bus\Envelope $envelope
     * @return list<\Crustum\Queue\CircuitBreaker\Middleware\CircuitBreakerMiddleware>
     */
    protected function resolveAttributeMiddlewares(Envelope $envelope): array
    {
        $message = $envelope->getLastStamp(JobMessageStamp::class)?->getMessage();
        if (!$message instanceof Message) {
            return [];
        }

        try {
            [$class] = $message->getTarget();
        } catch (Throwable) {
            return [];
        }

        if (!class_exists($class)) {
            return [];
        }

        $middlewares = [];
        $seenServices = [];
        foreach ((new ReflectionClass($class))->getAttributes(UseCircuitBreakerAttribute::class) as $attribute) {
            try {
                $instance = $attribute->newInstance();
            } catch (Throwable $throwable) {
                if ($this->isSync($message)) {
                    throw $throwable;
                }

                $this->reportWithoutThrowing($throwable);

                continue;
            }

            if (isset($seenServices[$instance->service])) {
                continue;
            }
            $seenServices[$instance->service] = true;

            $middleware = new static(
                $instance->service,
                $instance->release,
                $instance->window,
                $this->cacheConfig,
                $this->lockConfig,
            );
            $middleware->fromAttribute = true;
            $middlewares[] = $middleware;
        }

        return $middlewares;
    }

    /**
     * Handle the envelope for this instance's own service.
     *
     * @param \Cake\Queue\Bus\Envelope $envelope
     * @param \Cake\Queue\Bus\BusStackInterface $stack
     * @return \Cake\Queue\Bus\Envelope
     */
    protected function handleInternal(Envelope $envelope, BusStackInterface $stack): Envelope
    {
        if (!$this->isEnabled()) {
            return $stack->next()->handle($envelope, $stack);
        }

        $message = $envelope->getLastStamp(JobMessageStamp::class)?->getMessage();
        $breaker = null;

        try {
            $breaker = $this->createBreaker($message);
            $held = $message instanceof Message ? HeldJob::fromMessage($message) : null;
            $admission = $this->admit($breaker, $held);
        } catch (Throwable $throwable) {
            if ($this->isSync($message)) {
                throw $throwable;
            }

            $this->reportWithoutThrowing($throwable);
            $admission = 'hold';
        }

        if ($admission === 'hold') {
            if ($this->isSync($message)) {
                return $envelope->withStamp(new HandledStamp(InteropProcessor::ACK));
            }

            try {
                $released = $this->releaseHeldJob(
                    $envelope,
                    $message,
                    $breaker?->getReleaseDelay() ?? $this->fallbackReleaseDelay(),
                );
            } catch (Throwable $throwable) {
                $this->reportWithoutThrowing($throwable);

                throw $throwable;
            }

            if (!$released) {
                return $envelope->withStamp(new HandledStamp(InteropProcessor::REJECT));
            }

            return $envelope->withStamp(new HandledStamp(InteropProcessor::ACK));
        }

        if (!$breaker instanceof CircuitBreaker) {
            throw new RuntimeException('CircuitBreakerMiddleware requires a constructed breaker to run a job.');
        }

        try {
            $finished = $stack->next()->handle($envelope, $stack);
        } catch (Throwable $throwable) {
            try {
                $this->recordFailureOutcome($breaker, $throwable);
            } catch (Throwable $bookkeepingError) {
                $this->reportWithoutThrowing($bookkeepingError);
            }

            throw $throwable;
        }

        $this->recordOutcome($breaker, $admission === 'probe', $finished, $message);

        return $finished;
    }

    /**
     * A metadata `timeout` (stamped by `DispatchableTrait`) raises
     * the probe TTL; a body `timeout` is a fallback for hand-built
     * messages.
     *
     * @param \Cake\Queue\Job\Message|null $message
     * @return \Crustum\Queue\CircuitBreaker\CircuitBreaker
     */
    protected function createBreaker(?Message $message = null): CircuitBreaker
    {
        $jobTimeout = null;
        if ($message instanceof Message) {
            $timeout = $message->getMetadata()['timeout']
                ?? $message->getParsedBody()['timeout']
                ?? null;
            $jobTimeout = is_numeric($timeout) ? (int)$timeout : null;
        }

        return new CircuitBreaker(
            $this->service,
            $this->window,
            $this->release,
            $jobTimeout,
            $this->cacheConfig,
            $this->lockConfig,
        );
    }

    /**
     * Admit the job as hold, probe, or run.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
     * @param \Crustum\Queue\CircuitBreaker\HeldJob|null $held Held job
     * @return string
     */
    protected function admit(CircuitBreaker $breaker, ?HeldJob $held): string
    {
        if ($breaker->isOpen()) {
            $this->observeHeldJob($breaker, $held);

            return 'hold';
        }

        if ($breaker->isHalfOpen()) {
            if ($this->allowsAttempt($breaker, $held)) {
                return 'probe';
            }

            $this->observeHeldJob($breaker, $held);

            return 'hold';
        }

        return 'run';
    }

    /**
     * REJECT is neither success nor failure (a probe still frees its
     * slot; the rejected job's oldest-job candidacy is forgotten too
     * when the job is the current candidate, because a rejected
     * dispatch will not return and must not block the next probe
     * until the candidate TTL expires). REQUEUE without a job
     * exception counts the attempt only, via an exempt synthetic
     * exception. Missing/unrecognized means no outcome was produced:
     * counts as a failure.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker
     * @param bool $probe
     * @param \Cake\Queue\Bus\Envelope $finished
     * @param \Cake\Queue\Job\Message|null $message
     * @return void
     */
    protected function recordOutcome(
        CircuitBreaker $breaker,
        bool $probe,
        Envelope $finished,
        ?Message $message,
    ): void {
        $stamp = $finished->getLastStamp(HandledStamp::class);
        $result = $stamp?->getResult();

        if ($this->isFailureResult($result)) {
            try {
                $exception = $this->jobException($message) ?? $this->uncountedRequeueException();
                $this->recordFailureOutcome($breaker, $exception);
            } catch (Throwable $throwable) {
                $this->reportWithoutThrowing($throwable);
            }

            return;
        }

        if ($this->isSuccessResult($result)) {
            try {
                $breaker->recordSuccess();
            } catch (Throwable $throwable) {
                $this->reportWithoutThrowing($throwable);
            }

            return;
        }

        if (!$this->isRecognizedResult($stamp instanceof StampInterface, $result)) {
            try {
                $this->recordFailureOutcome(
                    $breaker,
                    new RuntimeException('Consume pipeline produced no recognisable outcome.'),
                );
            } catch (Throwable $throwable) {
                $this->reportWithoutThrowing($throwable);
            }

            return;
        }

        if ($probe) {
            try {
                $breaker->discardProbe();
            } catch (Throwable $throwable) {
                $this->reportWithoutThrowing($throwable);
            }

            $strategy = $breaker->getRecoveryStrategy();
            if ($strategy instanceof JobAwareRecoveryStrategyInterface) {
                try {
                    $heldJob = $message instanceof Message ? HeldJob::fromMessage($message) : null;
                    $candidate = $strategy->candidate($breaker);
                    if (
                        $heldJob instanceof HeldJob
                        && $candidate !== null
                        && $candidate['uuid'] === $heldJob->uuid
                    ) {
                        $strategy->forgetCandidate($breaker);
                    }
                } catch (Throwable $throwable) {
                    $this->reportWithoutThrowing($throwable);
                }
            }
        }
    }

    /**
     * Check whether a stamped result is one of the known bus statuses.
     *
     * @param bool $hasStamp
     * @param object|string|null $result
     * @return bool
     */
    protected function isRecognizedResult(bool $hasStamp, object|string|null $result): bool
    {
        if (!$hasStamp) {
            return false;
        }

        return in_array(
            $this->resultStatus($result),
            [
                InteropProcessor::ACK,
                InteropProcessor::REJECT,
                InteropProcessor::REQUEUE,
                Result::ALREADY_ACKNOWLEDGED,
            ],
            true,
        );
    }

    /**
     * Excluded 429 status: the breaker counts the attempt only.
     * Failing jobs must throw so the classifier sees `jobException`.
     *
     * @return \Crustum\Queue\CircuitBreaker\Exception\HttpResponseException
     */
    protected function uncountedRequeueException(): HttpResponseException
    {
        return HttpResponseException::fromResponse(
            new ClientResponse(['HTTP/1.1 429 Too Many Requests'], ''),
        );
    }

    /**
     * The breaker notifies the strategy on finish; no second call.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker
     * @param \Throwable|null $exception
     * @return void
     */
    protected function recordFailureOutcome(CircuitBreaker $breaker, ?Throwable $exception): void
    {
        $breaker->recordFailure($exception);
    }

    /**
     * Check whether a handler result counts as failure.
     *
     * @param object|string|null $result
     * @return bool
     */
    protected function isFailureResult(object|string|null $result): bool
    {
        return $this->resultStatus($result) === InteropProcessor::REQUEUE;
    }

    /**
     * Check whether a handler result counts as success.
     *
     * @param object|string|null $result
     * @return bool
     */
    protected function isSuccessResult(object|string|null $result): bool
    {
        return $this->resultStatus($result) === InteropProcessor::ACK;
    }

    /**
     * String and `Result` forms judge identically; REJECT in either
     * form stays uncounted.
     *
     * @param object|string|null $result
     * @return string|null
     */
    protected function resultStatus(object|string|null $result): ?string
    {
        if ($result instanceof Result) {
            return $result->getStatus();
        }

        return is_string($result) ? $result : null;
    }

    /**
     * Get the job exception recorded on the transport message, if any.
     *
     * @param \Cake\Queue\Job\Message|null $message
     * @return \Throwable|null
     */
    protected function jobException(?Message $message): ?Throwable
    {
        if (!$message instanceof Message) {
            return null;
        }

        try {
            $exception = $message->getOriginalMessage()->getProperty('jobException');
        } catch (Throwable) {
            return null;
        }

        return $exception instanceof Throwable ? $exception : null;
    }

    /**
     * Budget/deadline ride in metadata (transport properties are not
     * carried by `QueueManager::push()`); past either, the job dies
     * via the failed path instead of a copy.
     *
     * @param \Cake\Queue\Bus\Envelope $envelope
     * @param \Cake\Queue\Job\Message|null $message
     * @param int $delay
     * @return bool True when a copy was released, false when budget exhausted
     * @throws \RuntimeException Without a job message, or in sync mode
     */
    protected function releaseHeldJob(Envelope $envelope, ?Message $message, int $delay): bool
    {
        if (!$message instanceof Message) {
            throw new RuntimeException(
                'CircuitBreakerMiddleware cannot release an envelope without a JobMessageStamp.',
            );
        }

        $this->releaser()->assertNotSync($message);

        [$class, $method] = $message->getTarget();
        $requeue = $message->getParsedBody()['requeueOptions'] ?? [];
        $dtoClass = $message->getDtoClass();
        $metadata = $message->getMetadata();
        unset($metadata['stamps']);
        $configName = is_string($requeue['config'] ?? null) ? $requeue['config'] : 'default';
        $data = (array)($message->getArgument() ?? []);

        $now = Time::now();
        $releaseCountRaw = $metadata['_breakerParkCount'] ?? 0;
        $releaseCount = is_numeric($releaseCountRaw) ? (int)$releaseCountRaw : 0;

        try {
            $transportAttempts = $message->getOriginalMessage()->getProperty('attempts', 0);
        } catch (Throwable) {
            $transportAttempts = 0;
        }
        $releaseCount = max($releaseCount, is_numeric($transportAttempts) ? (int)$transportAttempts : 0) + 1;

        $maxAttempts = null;
        try {
            $maxAttempts = $message->getMaxAttempts();
        } catch (Throwable) {
        }
        $effectiveMaxAttempts = $maxAttempts ?? 1;

        $deadlineRaw = $metadata['_breakerParkDeadline'] ?? null;
        $deadline = is_numeric($deadlineRaw) ? (int)$deadlineRaw : null;
        if ($deadline === null) {
            try {
                $transportExpire = $message->getOriginalMessage()->getProperty('enqueue.expire');
            } catch (Throwable) {
                $transportExpire = null;
            }
            if (is_numeric($transportExpire) && (int)$transportExpire > 0) {
                $deadline = $now + (int)$transportExpire;
            }
        }

        $deadlineElapsed = $deadline !== null && $deadline <= $now;
        $budgetExhausted = $deadlineElapsed
            || ($effectiveMaxAttempts > 0 && $releaseCount > $effectiveMaxAttempts);
        if ($budgetExhausted) {
            $this->releaser()->freeUniqueEntry($class, $method, $data, $dtoClass, $configName);
            $this->recordReleaseDeath(
                $message,
                $deadlineElapsed
                    ? 'Circuit breaker release deadline elapsed.'
                    : 'Circuit breaker release budget exhausted.',
            );

            return false;
        }

        $metadataOverrides = ['_breakerParkCount' => $releaseCount];
        if ($deadline !== null) {
            $metadataOverrides['_breakerParkDeadline'] = $deadline;
        }

        $accepted = $this->releaser()->releaseMessage(
            $message,
            $delay,
            $envelope,
            $metadataOverrides,
            $deadline !== null ? $deadline - $now : null,
        );
        if (!$accepted) {
            $this->reportWithoutThrowing(new RuntimeException(
                'Circuit breaker released copy was skipped as a duplicate unique job.',
            ));
        }

        return true;
    }

    /**
     * No breaker constructed: middleware arg, then service
     * `release`, then the configured default.
     *
     * @return int
     */
    protected function fallbackReleaseDelay(): int
    {
        if ($this->release !== null) {
            return max(0, $this->release);
        }

        $services = Configure::read('CrustumQueue.CircuitBreaker.services', []);
        $serviceRelease = is_array($services) ? ($services[$this->service]['release'] ?? null) : null;
        if (is_numeric($serviceRelease)) {
            return max(0, (int)$serviceRelease);
        }

        $defaultRelease = Configure::read('CrustumQueue.CircuitBreaker.default_release', 10);

        return max(0, is_numeric($defaultRelease) ? (int)$defaultRelease : 10);
    }

    /**
     * @return \Crustum\Queue\Job\JobReleaser
     */
    protected function releaser(): JobReleaser
    {
        return $this->releaser ??= new JobReleaser();
    }

    /**
     * Same failed path as attempt exhaustion: failed event fires
     * and the failed job is stored when enabled.
     *
     * @param \Cake\Queue\Job\Message $message
     * @param string $reason
     * @return void
     */
    protected function recordReleaseDeath(Message $message, string $reason): void
    {
        $logger = Log::engine('default');
        $event = new Event(
            'Consumption.LimitAttemptsExtension.failed',
            $message,
            [
                'exception' => $reason,
                'logger' => $logger instanceof LoggerInterface ? $logger : null,
            ],
        );

        try {
            EventManager::instance()->dispatch($event);
        } catch (Throwable $throwable) {
            $this->reportWithoutThrowing($throwable);
        }

        try {
            (new FailedJobsListener())->storeFailedJob($event);
        } catch (Throwable $throwable) {
            $this->reportWithoutThrowing($throwable);
        }
    }

    /**
     * Observe a held job for candidate election.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
     * @param \Crustum\Queue\CircuitBreaker\HeldJob|null $held Held job
     * @return void
     */
    protected function observeHeldJob(CircuitBreaker $breaker, ?HeldJob $held): void
    {
        $strategy = $breaker->getRecoveryStrategy();
        if ($held instanceof HeldJob && $strategy instanceof JobAwareRecoveryStrategyInterface) {
            try {
                $strategy->observeHeldJob($breaker, $held);
            } catch (Throwable $throwable) {
                $this->reportWithoutThrowing($throwable);
            }
        }
    }

    /**
     * Check whether a probe may run.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
     * @param \Crustum\Queue\CircuitBreaker\HeldJob|null $held Held job
     * @return bool
     */
    protected function allowsAttempt(CircuitBreaker $breaker, ?HeldJob $held): bool
    {
        $strategy = $breaker->getRecoveryStrategy();
        if ($held instanceof HeldJob && $strategy instanceof JobAwareRecoveryStrategyInterface) {
            return $strategy->allowsAttemptFor($breaker, $held);
        }

        return $strategy->allowsAttempt($breaker);
    }

    /**
     * Check whether breaker protection applies.
     *
     * @return bool
     */
    protected function isEnabled(): bool
    {
        $prefix = (string)Configure::read('CrustumQueue.CircuitBreaker.cache.prefix', 'circuit-breaker');

        try {
            $cacheValue = Cache::read("{$prefix}:enabled", $this->resolvedCacheConfig());
        } catch (Throwable $throwable) {
            $this->reportWithoutThrowing($throwable);
            $cacheValue = null;
        }

        if ($cacheValue !== null) {
            return (bool)$cacheValue;
        }

        $configured = Configure::read('CrustumQueue.CircuitBreaker.enabled', true);

        return (bool)$configured;
    }

    /**
     * Constructor precedence; the kill-switch reads the same store
     * as the state it gates.
     *
     * @return string
     */
    protected function resolvedCacheConfig(): string
    {
        if ($this->cacheConfig !== 'default') {
            return $this->cacheConfig;
        }

        $services = Configure::read('CrustumQueue.CircuitBreaker.services', []);
        $serviceConfig = is_array($services) ? ($services[$this->service] ?? null) : null;
        $serviceCacheConfig = is_array($serviceConfig) ? ($serviceConfig['cache_config'] ?? null) : null;

        return is_string($serviceCacheConfig) ? $serviceCacheConfig : CircuitBreaker::CACHE_CONFIG;
    }

    /**
     * Check whether the message runs in sync mode.
     *
     * @param \Cake\Queue\Job\Message|null $message
     * @return bool
     */
    protected function isSync(?Message $message): bool
    {
        if (!$message instanceof Message) {
            return false;
        }

        try {
            return $message->getOriginalMessage()->getProperty('sync') === true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Report without changing the job outcome.
     *
     * @param \Throwable $throwable Reporting error
     * @return void
     */
    protected function reportWithoutThrowing(Throwable $throwable): void
    {
        try {
            Log::error($throwable->getMessage(), ['exception' => $throwable]);
        } catch (Throwable) {
        }
    }
}

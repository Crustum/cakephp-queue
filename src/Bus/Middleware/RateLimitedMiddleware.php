<?php
declare(strict_types=1);

namespace Crustum\Queue\Bus\Middleware;

use Cake\Queue\Bus\BusMiddlewareInterface;
use Cake\Queue\Bus\BusStackInterface;
use Cake\Queue\Bus\Envelope;
use Cake\Queue\Bus\Stamp\HandledStamp;
use Cake\Queue\Bus\Stamp\JobMessageStamp;
use Cake\Queue\Job\Message;
use Closure;
use Crustum\Queue\Bus\EnvelopeOutcomeTrait;
use Crustum\Queue\Job\JobReleaser;
use Crustum\Queue\Limiter\Limit;
use Crustum\Queue\Limiter\RateLimiter;
use Crustum\Queue\Limiter\Time;
use Crustum\Queue\Limiter\Unlimited;
use DateInterval;
use DateTimeInterface;
use Interop\Queue\Processor as InteropProcessor;
use InvalidArgumentException;

/**
 * Rate Limited Middleware
 *
 * Named-limiter admission gate as consume bus middleware. Over
 * budget releases or drops by policy. Under budget hits every limit
 * and runs downstream. Deferral throws in sync mode through `JobReleaser`.
 *
 * Bus resolvers are a separate registry from `RateLimiter`: a name
 * registered only there, or an invalid/empty resolver return, is a
 * logged REJECT. `Unlimited` list entries are skipped; a name in
 * neither registry passes silently (legacy parity). Resolver/infra
 * failures propagate (BusProcessor requeues, throwable recorded);
 * the hit loop is not failure-atomic.
 */
class RateLimitedMiddleware implements BusMiddlewareInterface
{
    use EnvelopeOutcomeTrait;

    /**
     * @var int|null Explicit deferral in seconds (`null` uses limiter availability)
     */
    protected ?int $releaseAfter = null;

    /**
     * @var bool Defer on exceeded limit (`false` drops instead)
     */
    protected bool $shouldRelease = true;

    /**
     * @var array<string, \Closure(\Cake\Queue\Bus\Envelope, \Cake\Queue\Job\Message): mixed> Named limit resolvers
     */
    protected array $resolvers = [];

    /**
     * @var \Crustum\Queue\Limiter\RateLimiter|null Injected counter limiter (tests, DI)
     */
    protected ?RateLimiter $limiter = null;

    /**
     * @param string $limiterName Named limiter guarded by this middleware
     * @param string $cacheConfig Cake cache config backing the counters
     * @param \Crustum\Queue\Job\JobReleaser|null $releaser Job releaser, created lazily when omitted
     */
    public function __construct(
        protected string $limiterName,
        protected string $cacheConfig = 'default',
        protected ?JobReleaser $releaser = null,
    ) {
    }

    /**
     * Register a named limiter resolver on this instance.
     *
     * The resolver receives the envelope and the job message and
     * returns a `Limit`, an `Unlimited`, or a list of `Limit`.
     *
     * @param string $name Limiter name
     * @param \Closure(\Cake\Queue\Bus\Envelope, \Cake\Queue\Job\Message): mixed $resolver Resolver returning the limit definition
     * @return static
     */
    public function setLimiter(string $name, Closure $resolver): static
    {
        $this->resolvers[$name] = $resolver;

        return $this;
    }

    /**
     * Inject the counter limiter (tests, DI).
     *
     * @param \Crustum\Queue\Limiter\RateLimiter $limiter Limiter
     * @return static
     */
    public function setRateLimiter(RateLimiter $limiter): static
    {
        $this->limiter = $limiter;

        return $this;
    }

    /**
     * Set the deferral on exceeded limit.
     *
     * @param \DateTimeInterface|\DateInterval|int $releaseAfter Deferral
     * @return static
     */
    public function setReleaseAfter(DateTimeInterface|DateInterval|int $releaseAfter): static
    {
        $this->releaseAfter = Time::secondsUntil($releaseAfter);

        return $this;
    }

    /**
     * Drop the job on exceeded limit instead of deferring it.
     *
     * @return static
     */
    public function disableRelease(): static
    {
        $this->shouldRelease = false;

        return $this;
    }

    /**
     * Handle the envelope.
     *
     * @param \Cake\Queue\Bus\Envelope $envelope Envelope to handle
     * @param \Cake\Queue\Bus\BusStackInterface $stack Stack to resolve the next middleware
     * @return \Cake\Queue\Bus\Envelope
     */
    public function handle(Envelope $envelope, BusStackInterface $stack): Envelope
    {
        $message = $envelope->getLastStamp(JobMessageStamp::class)?->getMessage();
        if (!$message instanceof Message) {
            return $stack->next()->handle($envelope, $stack);
        }

        if ($this->validTarget($message) === null) {
            return $stack->next()->handle($envelope, $stack);
        }

        $resolver = $this->resolvers[$this->limiterName] ?? null;
        if (!$resolver instanceof Closure) {
            if ($this->limiter instanceof RateLimiter && $this->limiter->hasLimiter($this->limiterName)) {
                $exception = new InvalidArgumentException(sprintf(
                    'Limiter `%s` is registered on the injected %s, but bus resolvers are separate: '
                    . 'register it on this middleware via `setLimiter()` instead.',
                    $this->limiterName,
                    RateLimiter::class,
                ));
                $this->logErrorThrowable($exception);

                return $envelope->withStamp(new HandledStamp(InteropProcessor::REJECT));
            }

            return $stack->next()->handle($envelope, $stack);
        }

        $response = $resolver($envelope, $message);
        if ($response instanceof Unlimited) {
            return $stack->next()->handle($envelope, $stack);
        }

        if ($response === []) {
            $exception = new InvalidArgumentException(sprintf(
                'Limiter `%s` must resolve to %s, %s, or a non-empty list of %s; got `%s`.',
                $this->limiterName,
                Limit::class,
                Unlimited::class,
                Limit::class,
                get_debug_type($response),
            ));
            $this->logErrorThrowable($exception);

            return $envelope->withStamp(new HandledStamp(InteropProcessor::REJECT));
        }

        $limits = is_array($response) ? array_values($response) : [$response];
        foreach ($limits as $limit) {
            if (!$limit instanceof Limit) {
                $exception = new InvalidArgumentException(sprintf(
                    'Limiter `%s` must resolve to %s, %s, or a list of %s; got `%s`.',
                    $this->limiterName,
                    Limit::class,
                    Unlimited::class,
                    Limit::class,
                    get_debug_type($limit),
                ));
                $this->logErrorThrowable($exception);

                return $envelope->withStamp(new HandledStamp(InteropProcessor::REJECT));
            }
        }

        $limits = array_values(array_filter(
            $limits,
            static fn(Limit $limit): bool => !$limit instanceof Unlimited,
        ));
        if ($limits === []) {
            return $stack->next()->handle($envelope, $stack);
        }

        $limits = $this->applyDuplicateKeyFallback($limits);

        return $this->handleLimits($envelope, $stack, $limits);
    }

    /**
     * Give duplicated limit keys collision-free fallback keys.
     *
     * Matches the `RateLimiter::getLimiter()` wrapper: keys occurring
     * more than once in one resolution are replaced by the limit
     * fallback key, so distinct limits do not share one counter.
     * Identical duplicates (same key, max attempts and decay, hence
     * the same fallback key) get an occurrence suffix from the second
     * one on, so they never share a counter either. A final
     * uniqueness pass over the *assigned* keys suffixes any remaining
     * collision — a generated fallback can equal an explicit key —
     * by occurrence until every counter key is distinct.
     *
     * Limits are cloned first so shared instances cannot share a key.
     *
     * @param list<\Crustum\Queue\Limiter\Limit> $limits Resolved limits
     * @return list<\Crustum\Queue\Limiter\Limit> Cloned limits with fallback keys applied
     */
    protected function applyDuplicateKeyFallback(array $limits): array
    {
        $limits = array_map(
            static fn(Limit $limit): Limit => clone $limit,
            $limits,
        );

        $counts = [];
        foreach ($limits as $limit) {
            $key = (string)$limit->getKey();
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }

        $seen = [];
        foreach ($limits as $limit) {
            $key = (string)$limit->getKey();
            if (($counts[$key] ?? 0) > 1) {
                $seen[$key] = ($seen[$key] ?? 0) + 1;
                $fallback = $limit->getFallbackKey();
                $limit->setKey($seen[$key] === 1 ? $fallback : $fallback . ':' . $seen[$key]);
            }
        }

        $finalSeen = [];
        foreach ($limits as $limit) {
            $key = (string)$limit->getKey();
            $candidate = $key;
            $occurrence = 1;
            while (isset($finalSeen[$candidate])) {
                $occurrence++;
                $candidate = $key . ':' . $occurrence;
            }
            if ($candidate !== $key) {
                $limit->setKey($candidate);
            }
            $finalSeen[$candidate] = true;
        }

        return $limits;
    }

    /**
     * Release over-budget envelopes, hit and forward under-budget ones.
     *
     * @param \Cake\Queue\Bus\Envelope $envelope Envelope to handle
     * @param \Cake\Queue\Bus\BusStackInterface $stack Stack to resolve the next middleware
     * @param list<\Crustum\Queue\Limiter\Limit> $limits Resolved limits
     * @return \Cake\Queue\Bus\Envelope
     */
    protected function handleLimits(Envelope $envelope, BusStackInterface $stack, array $limits): Envelope
    {
        $limiter = $this->limiter();

        foreach ($limits as $limit) {
            $key = $this->counterKey($limit);
            if ($limiter->isLimited($key, $limit->getMaxAttempts())) {
                if (!$this->shouldRelease) {
                    return $envelope->withStamp(new HandledStamp(InteropProcessor::ACK));
                }

                $delay = $this->releaseAfter ?? $limiter->getAvailableIn($key) + 3;
                $this->releaser()->release($envelope, $delay);

                return $envelope->withStamp(new HandledStamp(InteropProcessor::ACK));
            }
        }

        foreach ($limits as $limit) {
            $limiter->hit($this->counterKey($limit), $limit->getDecaySeconds());
        }

        return $stack->next()->handle($envelope, $stack);
    }

    /**
     * @return \Crustum\Queue\Limiter\RateLimiter
     */
    protected function limiter(): RateLimiter
    {
        return $this->limiter ??= new RateLimiter($this->cacheConfig);
    }

    /**
     * @return \Crustum\Queue\Job\JobReleaser
     */
    protected function releaser(): JobReleaser
    {
        return $this->releaser ??= new JobReleaser();
    }

    /**
     * Build the length-prefixed counter key, so name/key splits such
     * as `sendin`+`gemails` vs `sending`+`emails` cannot collide.
     *
     * @param \Crustum\Queue\Limiter\Limit $limit Limit definition
     * @return string
     */
    protected function counterKey(Limit $limit): string
    {
        return md5(strlen($this->limiterName) . ':' . $this->limiterName . $limit->getKey());
    }
}

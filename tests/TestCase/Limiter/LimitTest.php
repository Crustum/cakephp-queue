<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\Limiter;

use Cake\Cache\Cache;
use Cake\I18n\DateTime;
use Cake\Queue\Job\Message;
use Cake\TestSuite\TestCase;
use Crustum\Queue\Limiter\GlobalLimit;
use Crustum\Queue\Limiter\Limit;
use Crustum\Queue\Limiter\RateLimiter;
use Crustum\Queue\Limiter\Unlimited;
use stdClass;

/**
 * Limit Test Case
 */
class LimitTest extends TestCase
{
    /**
     * @return void
     */
    public function testFactories(): void
    {
        $this->assertSame([60, 1], $this->pair(Limit::perSecond(60)));
        $this->assertSame([100, 60], $this->pair(Limit::perMinute(100)));
        $this->assertSame([100, 300], $this->pair(Limit::perMinutes(5, 100)));
        $this->assertSame([500, 3600], $this->pair(Limit::perHour(500)));
        $this->assertSame([1000, 86400], $this->pair(Limit::perDay(1000)));
        $this->assertInstanceOf(Unlimited::class, Limit::none());
    }

    /**
     * @return void
     */
    public function testFluentConfiguration(): void
    {
        $limit = Limit::perMinute(100)->setKey('emails');

        $this->assertSame('emails', $limit->getKey());
        $this->assertSame(100, $limit->getMaxAttempts());
        $this->assertSame(60, $limit->getDecaySeconds());
        $this->assertSame('emails:attempts:100:decay:60', $limit->getFallbackKey());
    }

    /**
     * @return void
     */
    public function testGlobalAndUnlimited(): void
    {
        $global = new GlobalLimit(10, 30);

        $this->assertSame('', $global->getKey());
        $this->assertSame('attempts:10:decay:30', $global->getFallbackKey());

        $unlimited = new Unlimited();

        $this->assertSame(PHP_INT_MAX, $unlimited->getMaxAttempts());
    }

    /**
     * @return void
     */
    public function testRegistryAppliesFallbackKeysToDuplicates(): void
    {
        $limiter = new RateLimiter('default');
        $limiter->setLimiter('sending', static fn(): array => [
            Limit::perMinute(100)->setKey('emails'),
            Limit::perMinute(10)->setKey('emails'),
        ]);

        $resolver = $limiter->getLimiter('sending');
        $this->assertNotNull($resolver);

        [$first, $second] = $resolver(new stdClass(), $this->createStub(Message::class));

        $this->assertSame('emails:attempts:100:decay:60', $first->getKey());
        $this->assertSame('emails:attempts:10:decay:60:2', $second->getKey());
    }

    /**
     * A generated fallback colliding with an explicit limit key equal
     * to it is suffixed by the final uniqueness pass, so every limit
     * in the resolution keeps a distinct counter key.
     *
     * @return void
     */
    public function testRegistryFallbackCollisionWithExplicitKeyGetsDistinctKeys(): void
    {
        $limiter = new RateLimiter('default');
        $limiter->setLimiter('sending', static fn(): array => [
            Limit::perMinute(1)->setKey('emails'),
            Limit::perMinute(1)->setKey('emails'),
            Limit::perMinute(1)->setKey('emails:attempts:1:decay:60'),
        ]);

        $resolver = $limiter->getLimiter('sending');
        $this->assertNotNull($resolver);

        $limits = $resolver(new stdClass(), $this->createStub(Message::class));
        $keys = array_map(static fn(Limit $limit): string => (string)$limit->getKey(), $limits);

        $this->assertSame([
            'emails:attempts:1:decay:60',
            'emails:attempts:1:decay:60:2',
            'emails:attempts:1:decay:60:3',
        ], $keys);
    }

    /**
     * The registry wrapper clones limits before applying fallback
     * keys: the same instance returned twice keeps distinct keys
     * per entry, and the resolver's instance is never mutated.
     *
     * @return void
     */
    public function testRegistryClonesSharedLimitInstanceBeforeFallbackKeys(): void
    {
        $shared = Limit::perMinute(5)->setKey('emails');
        $limiter = new RateLimiter('default');
        $limiter->setLimiter(
            'sending',
            static function () use ($shared): array {
                return [$shared, $shared];
            },
        );

        $resolver = $limiter->getLimiter('sending');
        $this->assertNotNull($resolver);

        [$first, $second] = $resolver(new stdClass(), $this->createStub(Message::class));

        $this->assertSame('emails', $shared->getKey());
        $this->assertSame('emails:attempts:5:decay:60', $first->getKey());
        $this->assertSame('emails:attempts:5:decay:60:2', $second->getKey());
        $this->assertNotSame($first, $second);
    }

    /**
     * After a decay window expires while its timer entry still
     * lives in cache, fresh hits start a new window: the timer is
     * refreshed instead of staying at the expired timestamp, so
     * the new window limits again instead of resetting forever.
     *
     * @return void
     */
    public function testTimerRefreshesAfterWindowExpiry(): void
    {
        Cache::setConfig('test_limit_window', [
            'className' => 'Array',
            'prefix' => 'test_limit_window_',
            'duration' => '+3600 seconds',
        ]);
        $limiter = new RateLimiter('test_limit_window');
        $key = 'window-refresh';

        try {
            DateTime::setTestNow(new DateTime('2026-01-01 00:00:00'));
            for ($i = 0; $i < 3; $i++) {
                $limiter->hit($key, 60);
            }
            $this->assertTrue($limiter->isLimited($key, 3));

            DateTime::setTestNow(new DateTime('2026-01-01 00:01:01'));
            $this->assertFalse($limiter->isLimited($key, 3));

            for ($i = 0; $i < 3; $i++) {
                $limiter->hit($key, 60);
            }
            $this->assertSame(60, $limiter->getAvailableIn($key));
            $this->assertTrue($limiter->isLimited($key, 3));
            $this->assertSame(3, $limiter->getAttempts($key));
        } finally {
            DateTime::setTestNow();
            Cache::drop('test_limit_window');
        }
    }

    /**
     * Get the `[maxAttempts, decaySeconds]` pair.
     *
     * @param \Crustum\Queue\Limiter\Limit $limit Limit definition
     * @return array{int, int}
     */
    protected function pair(Limit $limit): array
    {
        return [$limit->getMaxAttempts(), $limit->getDecaySeconds()];
    }
}

<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\CircuitBreaker;

use Cake\Cache\Cache;
use Cake\I18n\DateTime;
use Cake\TestSuite\TestCase;
use Crustum\Queue\CircuitBreaker\Service\StateHistoryTracker;

/**
 * State History Tracker Test Case
 */
class StateHistoryTrackerTest extends TestCase
{
    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        Cache::setConfig('test_breaker_history', CircuitTestEngines::cacheConfig('test_breaker_history_'));
        DateTime::setTestNow(new DateTime('2026-01-01 00:00:00'));
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        DateTime::setTestNow();
        Cache::drop('test_breaker_history');
        parent::tearDown();
    }

    /**
     * Alternating transitions beyond the retention cap keep only the
     * newest 20 entries, with the newest transition retained last.
     *
     * @return void
     */
    public function testHistoryCappedAtTwentyEntries(): void
    {
        $tracker = new StateHistoryTracker('test_breaker_history');

        $tracker->track('history-service', 'closed');
        for ($i = 0; $i < 25; $i++) {
            $tracker->track('history-service', $i % 2 === 0 ? 'open' : 'closed');
        }

        $history = $tracker->getHistory('history-service');

        $this->assertCount(20, $history);
        $last = $history[19];
        $this->assertSame('closed', $last['from']);
        $this->assertSame('open', $last['to']);
    }
}

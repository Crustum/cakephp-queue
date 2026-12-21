<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\Sync;

use Cake\Core\Configure;
use Cake\TestSuite\TestCase;
use Crustum\Queue\Sync\SyncModeResolver;
use Crustum\Queue\Test\TestCase\Job\ExampleDispatchableJob;
use Crustum\Queue\Test\TestCase\Job\ExampleSyncJob;
use Crustum\Queue\Test\TestCase\Job\ExampleSyncSuppressJob;
use Crustum\Queue\Test\TestCase\Job\ExampleThrowingSuppressSyncJob;
use RuntimeException;

/**
 * SyncModeResolver unit tests.
 *
 * The `reason` codes are part of the resolver's public return contract
 * (`array{sync, reason, allowList}`); dispatch-level behavior for each
 * outcome is covered by SyncDispatchTest.
 */
class SyncModeResolverTest extends TestCase
{
    /**
     * @return void
     */
    protected function tearDown(): void
    {
        Configure::write('CrustumQueue.sync', false);
        Configure::write('CrustumQueue.syncOnly', []);
        parent::tearDown();
    }

    /**
     * @return void
     */
    public function testGlobalOff(): void
    {
        Configure::write('CrustumQueue.sync', false);
        $result = SyncModeResolver::resolve(ExampleSyncJob::class, [], ['config' => 'default']);
        $this->assertFalse($result['sync']);
        $this->assertSame('global_off', $result['reason']);
    }

    /**
     * @return void
     */
    public function testGlobalOn(): void
    {
        Configure::write('CrustumQueue.sync', true);
        $result = SyncModeResolver::resolve(ExampleSyncJob::class, [], ['config' => 'default']);
        $this->assertTrue($result['sync']);
        $this->assertSame('global', $result['reason']);
    }

    /**
     * @return void
     */
    public function testSuppress(): void
    {
        Configure::write('CrustumQueue.sync', true);
        $result = SyncModeResolver::resolve(ExampleSyncSuppressJob::class, [], ['config' => 'default']);
        $this->assertFalse($result['sync']);
        $this->assertSame('suppress', $result['reason']);
    }

    /**
     * @return void
     */
    public function testDelayStaysAsync(): void
    {
        Configure::write('CrustumQueue.sync', true);
        $result = SyncModeResolver::resolve(
            ExampleSyncJob::class,
            [],
            ['config' => 'default', 'delay' => 15],
        );
        $this->assertFalse($result['sync']);
        $this->assertSame('delay', $result['reason']);
    }

    /**
     * Negative delay is not `> 0`, so the resolver is sync-eligible
     * (`reason='global'`); downstream `Dispatch` validation then
     * rejects it (pinned full-path in SyncDispatchTest).
     *
     * @return void
     */
    public function testNegativeDelayIsSyncEligible(): void
    {
        Configure::write('CrustumQueue.sync', true);
        $result = SyncModeResolver::resolve(
            ExampleSyncJob::class,
            [],
            ['config' => 'default', 'delay' => -5],
        );
        $this->assertTrue($result['sync']);
        $this->assertSame('global', $result['reason']);
    }

    /**
     * Delay is checked first, even ahead of the global switch.
     *
     * @return void
     */
    public function testDelayPrecedenceOverGlobalOff(): void
    {
        Configure::write('CrustumQueue.sync', false);
        $result = SyncModeResolver::resolve(
            ExampleSyncJob::class,
            [],
            ['config' => 'default', 'delay' => 15],
        );
        $this->assertFalse($result['sync']);
        $this->assertSame('delay', $result['reason']);
    }

    /**
     * @return void
     */
    public function testAllowListMiss(): void
    {
        Configure::write('CrustumQueue.sync', true);
        Configure::write('CrustumQueue.syncOnly', [ExampleSyncSuppressJob::class]);
        $result = SyncModeResolver::resolve(ExampleSyncJob::class, [], ['config' => 'default']);
        $this->assertFalse($result['sync']);
        $this->assertSame('allow_list_miss', $result['reason']);
        $this->assertTrue($result['allowList']);
    }

    /**
     * @return void
     */
    public function testAllowListHit(): void
    {
        Configure::write('CrustumQueue.sync', true);
        Configure::write('CrustumQueue.syncOnly', [ExampleSyncJob::class]);
        $result = SyncModeResolver::resolve(ExampleSyncJob::class, [], ['config' => 'default']);
        $this->assertTrue($result['sync']);
        $this->assertSame('global', $result['reason']);
        $this->assertTrue($result['allowList']);
    }

    /**
     * A throwing `suppressSync()` must not be consulted when global sync
     * is off, so async dispatch keeps working after a runtime toggle.
     *
     * @return void
     */
    public function testThrowingSuppressIgnoredWhenGlobalOff(): void
    {
        Configure::write('CrustumQueue.sync', false);
        $result = SyncModeResolver::resolve(ExampleThrowingSuppressSyncJob::class, [], ['config' => 'default']);
        $this->assertFalse($result['sync']);
        $this->assertSame('global_off', $result['reason']);
    }

    /**
     * With global sync on, a throwing `suppressSync()` is a job author
     * bug and surfaces to the caller.
     *
     * @return void
     */
    public function testThrowingSuppressSurfacesWhenGlobalOn(): void
    {
        Configure::write('CrustumQueue.sync', true);

        try {
            SyncModeResolver::resolve(ExampleThrowingSuppressSyncJob::class, [], ['config' => 'default']);
            $this->fail('Expected the suppress hook exception to surface.');
        } catch (RuntimeException $exception) {
            $this->assertSame('suppress boom', $exception->getMessage());
        }
    }

    /**
     * Delay is checked before the suppress hook: a delayed dispatch
     * stays async without consulting a throwing `suppressSync()`,
     * even with global sync on.
     *
     * @return void
     */
    public function testDelayPrecedenceOverThrowingSuppress(): void
    {
        Configure::write('CrustumQueue.sync', true);
        $result = SyncModeResolver::resolve(
            ExampleThrowingSuppressSyncJob::class,
            [],
            ['config' => 'default', 'delay' => 15],
        );
        $this->assertFalse($result['sync']);
        $this->assertSame('delay', $result['reason']);
    }

    /**
     * A single-string `syncOnly` configuration is treated as a
     * one-entry allow-list: the named job syncs, every other job
     * misses the list instead of syncing unrestricted.
     *
     * @return void
     */
    public function testSyncOnlySingleStringTreatedAsOneEntryList(): void
    {
        Configure::write('CrustumQueue.sync', true);
        Configure::write('CrustumQueue.syncOnly', ExampleSyncJob::class);

        $hit = SyncModeResolver::resolve(ExampleSyncJob::class, [], ['config' => 'default']);
        $this->assertTrue($hit['sync']);
        $this->assertTrue($hit['allowList']);

        $miss = SyncModeResolver::resolve(ExampleDispatchableJob::class, [], ['config' => 'default']);
        $this->assertFalse($miss['sync']);
        $this->assertSame('allow_list_miss', $miss['reason']);
    }

    /**
     * A leading-backslash fully qualified class name in `syncOnly`
     * matches the plain job class name.
     *
     * @return void
     */
    public function testSyncOnlyLeadingBackslashNormalized(): void
    {
        Configure::write('CrustumQueue.sync', true);
        Configure::write('CrustumQueue.syncOnly', ['\\' . ExampleSyncJob::class]);

        $result = SyncModeResolver::resolve(ExampleSyncJob::class, [], ['config' => 'default']);
        $this->assertTrue($result['sync']);
        $this->assertSame('global', $result['reason']);
        $this->assertTrue($result['allowList']);
    }

    /**
     * A malformed (non-int) delay is never sync-eligible: cast-free
     * detection reports it as delayed, so the push path rejects the
     * mistyped value instead of running the job now.
     *
     * @return void
     */
    public function testMalformedDelayIsNeverSyncEligible(): void
    {
        Configure::write('CrustumQueue.sync', true);

        foreach (['abc', '15', 0.5, -0.5, true] as $delay) {
            $result = SyncModeResolver::resolve(
                ExampleSyncJob::class,
                [],
                ['config' => 'default', 'delay' => $delay],
            );
            $this->assertFalse($result['sync'], var_export($delay, true));
            $this->assertSame('delay', $result['reason'], var_export($delay, true));
        }
    }

    /**
     * The suppress hook runs before the allow-list: a suppressible
     * job reports `suppress` even when it is not on the allow-list.
     *
     * @return void
     */
    public function testSuppressPrecedenceOverAllowListMiss(): void
    {
        Configure::write('CrustumQueue.sync', true);
        Configure::write('CrustumQueue.syncOnly', [ExampleSyncJob::class]);
        $result = SyncModeResolver::resolve(ExampleSyncSuppressJob::class, [], ['config' => 'default']);
        $this->assertFalse($result['sync']);
        $this->assertSame('suppress', $result['reason']);
    }
}

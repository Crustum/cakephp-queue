<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\CircuitBreaker;

use Cake\Cache\Cache;
use Cake\Core\Configure;
use Cake\I18n\DateTime;
use Cake\TestSuite\TestCase;
use Crustum\Queue\CircuitBreaker\CircuitBreaker;
use Redis;
use RuntimeException;
use Throwable;

/**
 * Circuit breaker over a real Redis cache + lock store.
 *
 * Runs only when `CRUSTUM_QUEUE_TEST_REDIS_DSN` is set (phpunit.xml
 * defaults it to a local Redis db 15) and the redis extension plus a
 * reachable server are present; otherwise the test skips with the
 * reason. Two breaker instances over the same Redis configs stand in
 * for two worker processes sharing the store, and the cross-process
 * test below spawns two real worker processes contending for the
 * probe slot over the same Redis store.
 */
class RedisIntegrationTest extends TestCase
{
    /**
     * @var string Unique service name for this test run
     */
    protected string $service = '';

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        if (!extension_loaded('redis')) {
            $this->markTestSkipped('The redis extension is unavailable.');
        }
        $dsn = Configure::read('CrustumQueue.TestRedisDsn');
        if (!is_string($dsn) || $dsn === '') {
            $this->markTestSkipped('CRUSTUM_QUEUE_TEST_REDIS_DSN is not set.');
        }
        $parts = parse_url($dsn) ?: [];
        $redis = new Redis();
        try {
            $reachable = $redis->connect($parts['host'] ?? '127.0.0.1', (int)($parts['port'] ?? 6379), 1.0);
        } catch (Throwable) {
            $reachable = false;
        }
        if (!$reachable) {
            $this->markTestSkipped('Redis server is not reachable at the configured DSN.');
        }

        Cache::clear('test_redis');
        $this->service = 'redis-it-' . uniqid();
        Configure::write("CrustumQueue.CircuitBreaker.services.{$this->service}", [
            'threshold' => 50,
            'timeout' => 60,
            'min_requests' => 2,
            'window' => 60,
            'release' => 10,
            'cache_config' => 'test_redis',
            'counters_cache_config' => 'test_redis',
            'lock_config' => 'test_redis_lock',
        ]);
        DateTime::setTestNow(new DateTime('2026-01-01 00:00:00'));
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        DateTime::setTestNow();
        if ($this->service !== '') {
            Configure::delete("CrustumQueue.CircuitBreaker.services.{$this->service}");
            Cache::clear('test_redis');
            $workerDir = TMP . 'redis_workers_' . $this->service;
            foreach (glob($workerDir . DS . '*') ?: [] as $workerFile) {
                unlink($workerFile);
            }
            if (is_dir($workerDir)) {
                rmdir($workerDir);
            }
        }

        parent::tearDown();
    }

    /**
     * @return void
     */
    public function testTwoInstancesShareStateProbeSlotAndOutcomeOverRedis(): void
    {
        $first = new CircuitBreaker($this->service);
        $second = new CircuitBreaker($this->service);

        $first->recordFailure(new RuntimeException('one'));
        $first->recordFailure(new RuntimeException('two'));

        $this->assertTrue($second->isOpen(), 'second instance sees the open circuit from Redis state');
        $this->assertSame(2, $second->getStats()['failures'], 'window counters are shared over Redis');

        DateTime::setTestNow(new DateTime('2026-01-01 00:01:01'));
        $this->assertFalse($second->isOpen(), 'timed-out open circuit transitions on read');
        $this->assertTrue($second->isHalfOpen());

        $this->assertTrue($first->getRecoveryStrategy()->allowsAttempt($first), 'first instance takes the probe slot');
        $this->assertFalse($second->getRecoveryStrategy()->allowsAttempt($second), 'second instance cannot take the held probe slot');

        $first->recordSuccess();

        $this->assertTrue($second->isClosed(), 'probe success recorded over Redis closes the circuit for both instances');
    }

    /**
     * Two real worker processes race for the half-open probe slot over
     * the shared Redis store: exactly one is admitted, its success
     * closes the circuit, and the parent process observes the close.
     *
     * @return void
     */
    public function testCrossProcessProbeRaceAdmitsExactlyOneWorkerOverRedis(): void
    {
        if (!function_exists('proc_open')) {
            $this->markTestSkipped('proc_open is unavailable.');
        }

        $first = new CircuitBreaker($this->service);
        $first->recordFailure(new RuntimeException('one'));
        $first->recordFailure(new RuntimeException('two'));
        $this->assertTrue($first->isOpen());

        $now = '2026-01-01 00:01:01';
        $dir = TMP . 'redis_workers_' . $this->service;
        mkdir($dir, 0777, true);
        $script = __DIR__ . '/RedisProbeWorker.php';
        $env = getenv();
        $env['CRUSTUM_QUEUE_TEST_REDIS_DSN'] = (string)Configure::read('CrustumQueue.TestRedisDsn');

        $processes = [];
        foreach (['a', 'b'] as $suffix) {
            $pipes = [];
            $process = proc_open(
                [PHP_BINARY, $script, $this->service, $now, $dir . DS . 'result_' . $suffix],
                [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
                $pipes,
                null,
                $env,
            );
            $this->assertIsResource($process);
            fclose($pipes[0]);
            $processes[] = [$process, $pipes, $dir . DS . 'result_' . $suffix];
        }
        foreach ($processes as [$process, $pipes]) {
            stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
        }

        $results = [
            trim((string)file_get_contents($dir . DS . 'result_a')),
            trim((string)file_get_contents($dir . DS . 'result_b')),
        ];
        sort($results);
        $this->assertSame(['acquired', 'denied'], $results, 'exactly one worker process holds the probe slot');
        $this->assertDirectoryExists($dir);
        $done = array_values(array_filter(
            [$dir . DS . 'result_a.done', $dir . DS . 'result_b.done'],
            file_exists(...),
        ));
        $this->assertCount(1, $done, 'only the admitted worker recorded the probe success');

        DateTime::setTestNow(new DateTime($now));
        $this->assertTrue((new CircuitBreaker($this->service))->isClosed(), 'parent process observes the cross-process close');
    }
}

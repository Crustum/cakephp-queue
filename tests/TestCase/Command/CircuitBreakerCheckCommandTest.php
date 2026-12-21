<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\Command;

use Cake\Cache\Cache;
use Cake\Cache\Engine\NullEngine as NullCacheEngine;
use Cake\Console\ConsoleIo;
use Cake\Console\TestSuite\StubConsoleOutput;
use Cake\Core\Configure;
use Cake\I18n\DateTime;
use Cake\Lock\Engine\NullLockEngine;
use Cake\Lock\Lock;
use Cake\Lock\LockRegistry;
use Cake\TestSuite\TestCase;
use Crustum\Queue\CircuitBreaker\CircuitBreaker;
use Crustum\Queue\CircuitBreaker\Service\CircuitBreakerCacheConfigValidator;
use Crustum\Queue\Command\CircuitBreakerCheckCommand;
use Crustum\Queue\QueuePlugin;
use Crustum\Queue\Test\TestCase\CircuitBreaker\CircuitTestEngines;

/**
 * Circuit Breaker Check Command Test Case
 *
 * The check command validates the cache configs backing breaker
 * state and window counters against the configured services:
 * counters need a finite duration at least the longest window,
 * state a duration at least the longest timeout. Error-level
 * problems fail the command; engine warnings do not.
 */
class CircuitBreakerCheckCommandTest extends TestCase
{
    /**
     * @var \Cake\Console\TestSuite\StubConsoleOutput
     */
    protected StubConsoleOutput $out;

    /**
     * @var \Cake\Console\TestSuite\StubConsoleOutput
     */
    protected StubConsoleOutput $err;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        Cache::setConfig('test_breaker_check_state', CircuitTestEngines::cacheConfig('test_breaker_check_state_', ['duration' => '+24 hours']));
        Cache::setConfig('test_breaker_check_counters', CircuitTestEngines::cacheConfig('test_breaker_check_counters_', ['duration' => '+1 hour']));
        Lock::setConfig('test_breaker_check_lock', CircuitTestEngines::lockConfig('breaker_check_', TMP . 'locks_breaker_check_test' . DS));

        $this->writeService();

        $this->out = new StubConsoleOutput();
        $this->err = new StubConsoleOutput();
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        foreach (['test_breaker_check_state', 'test_breaker_check_counters'] as $config) {
            if (in_array($config, Cache::configured(), true)) {
                Cache::drop($config);
            }
        }
        foreach (['test_breaker_check_lock', 'test_breaker_check_null_lock'] as $config) {
            if (in_array($config, Lock::configured(), true)) {
                Lock::drop($config);
            }
        }
        Lock::setRegistry(new LockRegistry());
        Configure::delete('CrustumQueue.CircuitBreaker');

        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $overrides Service config overrides
     * @return void
     */
    protected function writeService(array $overrides = []): void
    {
        Configure::write('CrustumQueue.CircuitBreaker.services', [
            'stripe-check' => array_merge([
                'threshold' => 50,
                'timeout' => 60,
                'min_requests' => 2,
                'window' => 60,
                'cache_config' => 'test_breaker_check_state',
                'counters_cache_config' => 'test_breaker_check_counters',
                'lock_config' => 'test_breaker_check_lock',
            ], $overrides),
        ]);
    }

    /**
     * @param list<string> $argv Command argv
     * @return \Cake\Console\ConsoleIo
     */
    protected function io(array $argv = []): ConsoleIo
    {
        $this->out->clear();
        $this->err->clear();

        return new ConsoleIo($this->out, $this->err);
    }

    /**
     * @return array<string, mixed>
     */
    protected function decodeJsonOutput(): array
    {
        $decoded = json_decode(implode("\n", $this->out->messages()), true);
        $this->assertIsArray($decoded);

        return $decoded;
    }

    /**
     * @return void
     */
    public function testCheckPassesWithValidDurations(): void
    {
        $code = (new CircuitBreakerCheckCommand())->run(['--json'], $this->io());
        $decoded = $this->decodeJsonOutput();

        $this->assertSame(CircuitBreakerCheckCommand::CODE_SUCCESS, $code);
        $this->assertTrue($decoded['ok']);
        $this->assertSame(['stripe-check'], $decoded['services']);
    }

    /**
     * @return void
     */
    public function testCheckFailsWhenCountersDurationShorterThanWindow(): void
    {
        Cache::drop('test_breaker_check_counters');
        Cache::setConfig('test_breaker_check_counters', [
            'className' => 'Array',
            'prefix' => 'test_breaker_check_counters_',
            'duration' => '+10 seconds',
        ]);

        $code = (new CircuitBreakerCheckCommand())->run(['--json'], $this->io());
        $decoded = $this->decodeJsonOutput();

        $this->assertSame(CircuitBreakerCheckCommand::CODE_ERROR, $code);
        $this->assertFalse($decoded['ok']);
        $this->assertStringContainsString('shorter than the longest window', implode("\n", $this->out->messages()));
    }

    /**
     * @return void
     */
    public function testCheckFailsWhenConfigIsMissing(): void
    {
        $this->writeService(['counters_cache_config' => 'missing_check_counters']);

        $code = (new CircuitBreakerCheckCommand())->run([], $this->io());

        $this->assertSame(CircuitBreakerCheckCommand::CODE_ERROR, $code);
        $this->assertStringContainsString('is not registered', implode("\n", $this->err->messages()));
    }

    /**
     * @return void
     */
    public function testCheckWarnsButPassesWithFileCountersEngine(): void
    {
        Cache::drop('test_breaker_check_counters');
        Cache::setConfig('test_breaker_check_counters', [
            'className' => 'File',
            'prefix' => 'test_breaker_check_counters_',
            'path' => TMP . 'cache_breaker_check_file' . DS,
            'serialize' => true,
            'duration' => '+1 hour',
        ]);

        $code = (new CircuitBreakerCheckCommand())->run(['--json'], $this->io());
        $decoded = $this->decodeJsonOutput();

        $this->assertSame(CircuitBreakerCheckCommand::CODE_SUCCESS, $code);
        $this->assertTrue($decoded['ok']);

        $counters = null;
        foreach ($decoded['configs'] as $row) {
            if (($row['role'] ?? null) === 'counters') {
                $counters = $row;
            }
        }
        $this->assertNotNull($counters);
        $this->assertSame('warning', $counters['problems'][0]['level'] ?? null);
    }

    /**
     * @return void
     */
    public function testCheckUnknownServiceFails(): void
    {
        $code = (new CircuitBreakerCheckCommand())->run(['nope'], $this->io());

        $this->assertSame(CircuitBreakerCheckCommand::CODE_ERROR, $code);
        $this->assertStringContainsString('is not configured', implode("\n", $this->err->messages()));
    }

    /**
     * The validator itself reports an explicitly named unknown service
     * as an error instead of falling through to the plugin defaults.
     *
     * @return void
     */
    public function testValidatorUnknownServiceIsError(): void
    {
        $result = (new CircuitBreakerCacheConfigValidator())->validate('missing');

        $this->assertFalse($result['ok']);
        $this->assertSame([], $result['services']);
        $this->assertSame([], $result['configs']);
        $this->assertCount(1, $result['problems']);
        $this->assertSame('missing', $result['problems'][0]['service']);
        $this->assertSame('error', $result['problems'][0]['level']);
    }

    /**
     * Out-of-range numeric service settings fail the check instead of
     * being silently cast by the breaker constructor.
     *
     * @return void
     */
    public function testCheckFailsOnOutOfRangeNumericSettings(): void
    {
        $cases = [
            'threshold' => ['threshold' => 0],
            'threshold above 100' => ['threshold' => 101],
            'min_requests' => ['min_requests' => 0],
            'timeout' => ['timeout' => 0],
            'release' => ['release' => -1],
            'probe_lock_ttl' => ['probe_lock_ttl' => 0],
            'peak_hours_start' => ['peak_hours_start' => 24],
            'peak_hours_end' => ['peak_hours_end' => -1],
        ];

        foreach ($cases as $label => $overrides) {
            $this->writeService($overrides);

            $code = (new CircuitBreakerCheckCommand())->run(['--json'], $this->io());
            $decoded = $this->decodeJsonOutput();

            $this->assertSame(CircuitBreakerCheckCommand::CODE_ERROR, $code, $label);
            $this->assertFalse($decoded['ok'], $label);
            $messages = implode("\n", array_column($decoded['problems'] ?? [], 'message'));
            $this->assertStringContainsString(array_key_first($overrides), $messages, $label);
        }
    }

    /**
     * Boundary values of every numeric range pass validation.
     *
     * @return void
     */
    public function testCheckPassesOnNumericRangeBoundaries(): void
    {
        $this->writeService([
            'threshold' => 100,
            'timeout' => 1,
            'min_requests' => 1,
            'release' => 0,
            'peak_hours_start' => 0,
            'peak_hours_end' => 23,
        ]);

        $code = (new CircuitBreakerCheckCommand())->run(['--json'], $this->io());
        $decoded = $this->decodeJsonOutput();

        $this->assertSame(CircuitBreakerCheckCommand::CODE_SUCCESS, $code);
        $this->assertTrue($decoded['ok']);
        $this->assertSame([], $decoded['problems'] ?? []);
    }

    /**
     * An invalid base threshold must fail even inside peak hours when
     * the peak threshold is valid: the resolved (peak-dependent)
     * threshold alone would mask it until off-peak.
     *
     * @return void
     */
    public function testCheckFailsOnPeakMaskedInvalidBaseThreshold(): void
    {
        DateTime::setTestNow(new DateTime('2026-01-01 12:00:00'));

        try {
            $this->writeService([
                'threshold' => 0,
                'peak_hours_threshold' => 50,
                'peak_hours_start' => 0,
                'peak_hours_end' => 23,
            ]);

            $code = (new CircuitBreakerCheckCommand())->run(['--json'], $this->io());
            $decoded = $this->decodeJsonOutput();

            $this->assertSame(CircuitBreakerCheckCommand::CODE_ERROR, $code);
            $this->assertFalse($decoded['ok']);
            $messages = implode("\n", array_column($decoded['problems'] ?? [], 'message'));
            $this->assertStringContainsString('threshold', $messages);
        } finally {
            DateTime::setTestNow();
        }
    }

    /**
     * The required state duration covers every state-config key
     * lifetime — timeout (60s), probe TTL (65s default) and candidate
     * TTL (`timeout + 3*release` = 90s here) — not only the timeout.
     *
     * @return void
     */
    public function testValidatorStateRequiredCoversProbeAndCandidateLifetimes(): void
    {
        Cache::setConfig('test_breaker_check_state60', [
            'className' => 'Array',
            'prefix' => 'test_breaker_check_state60_',
            'duration' => '+60 seconds',
        ]);

        try {
            $this->writeService([
                'timeout' => 60,
                'release' => 10,
                'cache_config' => 'test_breaker_check_state60',
            ]);

            $result = (new CircuitBreakerCacheConfigValidator())->validate('stripe-check');

            $stateRow = null;
            foreach ($result['configs'] as $row) {
                if (($row['role'] ?? '') === 'state') {
                    $stateRow = $row;
                }
            }

            $this->assertNotNull($stateRow);
            $this->assertGreaterThanOrEqual(90, (int)$stateRow['required']);
            $this->assertFalse($stateRow['ok']);
        } finally {
            Cache::drop('test_breaker_check_state60');
        }
    }

    /**
     * With no services configured, an invalid `default_min_requests`
     * must still fail: breakers built from the defaults would trip on
     * the first failure.
     *
     * @return void
     */
    public function testCheckFailsOnInvalidDefaultMinRequestsWithoutServices(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker.services', []);
        Configure::write('CrustumQueue.CircuitBreaker.default_min_requests', 0);

        $code = (new CircuitBreakerCheckCommand())->run(['--json'], $this->io());
        $decoded = $this->decodeJsonOutput();

        $this->assertSame(CircuitBreakerCheckCommand::CODE_ERROR, $code);
        $this->assertFalse($decoded['ok']);
        $messages = implode("\n", array_column($decoded['problems'] ?? [], 'message'));
        $this->assertStringContainsString('default_min_requests', $messages);
    }

    /**
     * A service relying on the default window must fail when
     * `default_window` is out of range, exactly like a service that
     * sets `window` itself.
     *
     * @return void
     */
    public function testCheckFailsOnInvalidDefaultWindowForServiceRelyingOnDefault(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker.default_window', 0);
        Configure::write('CrustumQueue.CircuitBreaker.services', [
            'stripe-check' => [
                'threshold' => 50,
                'timeout' => 60,
                'min_requests' => 2,
                'cache_config' => 'test_breaker_check_state',
                'counters_cache_config' => 'test_breaker_check_counters',
                'lock_config' => 'test_breaker_check_lock',
            ],
        ]);

        $code = (new CircuitBreakerCheckCommand())->run(['--json'], $this->io());
        $decoded = $this->decodeJsonOutput();

        $this->assertSame(CircuitBreakerCheckCommand::CODE_ERROR, $code);
        $this->assertFalse($decoded['ok']);
        $messages = implode("\n", array_column($decoded['problems'] ?? [], 'message'));
        $this->assertStringContainsString('`window`', $messages);
    }

    /**
     * An invalid base threshold is reported once, not duplicated by
     * the resolved-threshold and raw-threshold checks.
     *
     * @return void
     */
    public function testThresholdProblemReportedOnceForInvalidBaseThreshold(): void
    {
        $this->writeService(['threshold' => 0]);

        $result = (new CircuitBreakerCacheConfigValidator())->validate('stripe-check');

        $thresholdProblems = array_values(array_filter(
            $result['problems'],
            static fn(array $problem): bool => str_contains((string)$problem['message'], '`threshold`'),
        ));

        $this->assertCount(1, $thresholdProblems);
        $this->assertFalse($result['ok']);
    }

    /**
     * A non-numeric threshold is reported once (by the raw check),
     * not also by the resolved check against its `(int)` cast.
     *
     * @return void
     */
    public function testThresholdProblemReportedOnceForNonNumericThreshold(): void
    {
        $this->writeService(['threshold' => 'garbage']);

        $result = (new CircuitBreakerCacheConfigValidator())->validate('stripe-check');

        $thresholdProblems = array_values(array_filter(
            $result['problems'],
            static fn(array $problem): bool => str_contains((string)$problem['message'], '`threshold`'),
        ));

        $this->assertCount(1, $thresholdProblems, json_encode($thresholdProblems));
        $this->assertFalse($result['ok']);
    }

    /**
     * A resolved lock config that is not registered fails the
     * check, including the implicit Cake Lock `'default'` a service
     * without `lock_config` relies on.
     *
     * @return void
     */
    public function testCheckFailsWhenLockConfigIsMissing(): void
    {
        $this->writeService(['lock_config' => 'missing_check_lock']);

        $code = (new CircuitBreakerCheckCommand())->run(['--json'], $this->io());
        $decoded = $this->decodeJsonOutput();

        $this->assertSame(CircuitBreakerCheckCommand::CODE_ERROR, $code);
        $this->assertFalse($decoded['ok']);
        $this->assertStringContainsString('missing_check_lock', implode("\n", $this->out->messages()));
        $this->assertStringContainsString('is not registered', implode("\n", $this->out->messages()));
    }

    /**
     * A service without `lock_config` resolves to the dedicated
     * plugin lock config: the check fails while that name is
     * unregistered and passes once the plugin registration supplies
     * it. Cake Lock `'default'` is never involved.
     *
     * @return void
     */
    public function testCheckLockFallbackIsDedicatedPluginConfig(): void
    {
        if (in_array(CircuitBreaker::LOCK_CONFIG, Lock::configured(), true)) {
            Lock::drop(CircuitBreaker::LOCK_CONFIG);
        }
        Lock::setRegistry(new LockRegistry());
        $this->writeService(['lock_config' => null]);

        try {
            $code = (new CircuitBreakerCheckCommand())->run(['--json'], $this->io());
            $decoded = $this->decodeJsonOutput();

            $this->assertSame(CircuitBreakerCheckCommand::CODE_ERROR, $code);
            $this->assertFalse($decoded['ok']);
            $this->assertStringContainsString(
                CircuitBreaker::LOCK_CONFIG,
                implode("\n", $this->out->messages()),
            );

            QueuePlugin::registerCircuitBreakerLockConfig();
            $this->assertNotContains('default', Lock::configured());

            $code = (new CircuitBreakerCheckCommand())->run(['--json'], $this->io());
            $decoded = $this->decodeJsonOutput();

            $this->assertSame(CircuitBreakerCheckCommand::CODE_SUCCESS, $code);
            $this->assertTrue($decoded['ok']);
        } finally {
            if (in_array(CircuitBreaker::LOCK_CONFIG, Lock::configured(), true)) {
                Lock::drop(CircuitBreaker::LOCK_CONFIG);
            }
            Lock::setRegistry(new LockRegistry());
        }
    }

    /**
     * `NullLockEngine` provides no exclusion, so a lock config using
     * it fails the check.
     *
     * @return void
     */
    public function testCheckFailsWithNullLockEngine(): void
    {
        Lock::setConfig('test_breaker_check_null_lock', [
            'className' => NullLockEngine::class,
        ]);
        $this->writeService(['lock_config' => 'test_breaker_check_null_lock']);

        $code = (new CircuitBreakerCheckCommand())->run(['--json'], $this->io());
        $decoded = $this->decodeJsonOutput();

        $this->assertSame(CircuitBreakerCheckCommand::CODE_ERROR, $code);
        $this->assertFalse($decoded['ok']);
        $this->assertStringContainsString('null lock engine', implode("\n", $this->out->messages()));
    }

    /**
     * Empty-string cache names are reported as problems instead of
     * being silently resolved to the plugin defaults.
     *
     * @return void
     */
    public function testCheckFailsOnEmptyCacheNames(): void
    {
        foreach (['cache_config', 'counters_cache_config', 'lock_config'] as $key) {
            $this->writeService([$key => '']);

            $code = (new CircuitBreakerCheckCommand())->run(['--json'], $this->io());
            $decoded = $this->decodeJsonOutput();

            $this->assertSame(CircuitBreakerCheckCommand::CODE_ERROR, $code, $key);
            $this->assertFalse($decoded['ok'], $key);
            $this->assertStringContainsString('empty', implode("\n", $this->out->messages()), $key);
        }
    }

    /**
     * Unknown service with `--json` still emits a parseable JSON
     * error payload on stdout.
     *
     * @return void
     */
    public function testCheckJsonUnknownServiceEmitsJsonErrorPayload(): void
    {
        $code = (new CircuitBreakerCheckCommand())->run(['nope-svc', '--json'], $this->io());
        $decoded = $this->decodeJsonOutput();

        $this->assertSame(CircuitBreakerCheckCommand::CODE_ERROR, $code);
        $this->assertFalse($decoded['ok']);
        $this->assertSame('nope-svc', $decoded['problems'][0]['service']);
        $this->assertStringContainsString('is not configured', (string)$decoded['problems'][0]['message']);
    }

    /**
     * Duration requirements use the runtime's effective casts for
     * non-numeric settings (probe TTL casts to its floor of 1,
     * release casts to 0) instead of substitute defaults, while the
     * raw settings are still flagged.
     *
     * @return void
     */
    public function testValidatorDurationMathUsesEffectiveCastsForNonNumericSettings(): void
    {
        $this->writeService([
            'timeout' => 10,
            'release' => 'abc',
            'probe_lock_ttl' => 'abc',
        ]);

        $result = (new CircuitBreakerCacheConfigValidator())->validate('stripe-check');

        $this->assertFalse($result['ok']);
        $messages = implode("\n", array_column($result['problems'] ?? [], 'message'));
        $this->assertStringContainsString('`release`', $messages);
        $this->assertStringContainsString('`probe_lock_ttl`', $messages);

        $stateRow = null;
        foreach ($result['configs'] as $row) {
            if (($row['role'] ?? '') === 'state') {
                $stateRow = $row;
            }
        }
        $this->assertNotNull($stateRow);
        // max(timeout 10, probe TTL cast 1, 10 + 3*release cast 0) = 10,
        // not the old substitute computation max(10, 65, 40) = 65.
        $this->assertSame(10, (int)$stateRow['required']);
    }

    /**
     * A local (Array) state engine gets the same local-engine
     * warning the counters role already had, without failing.
     *
     * @return void
     */
    public function testCheckWarnsOnLocalStateEngine(): void
    {
        if (in_array('test_breaker_check_state', Cache::configured(), true)) {
            Cache::drop('test_breaker_check_state');
        }
        Cache::setConfig('test_breaker_check_state', [
            'className' => 'Array',
            'prefix' => 'test_breaker_check_state_',
            'duration' => '+24 hours',
        ]);

        $code = (new CircuitBreakerCheckCommand())->run(['--json'], $this->io());
        $decoded = $this->decodeJsonOutput();

        $this->assertSame(CircuitBreakerCheckCommand::CODE_SUCCESS, $code);
        $this->assertTrue($decoded['ok']);

        $stateRow = null;
        foreach ($decoded['configs'] as $row) {
            if (($row['role'] ?? '') === 'state') {
                $stateRow = $row;
            }
        }
        $this->assertNotNull($stateRow);
        $warnings = array_values(array_filter(
            $stateRow['problems'] ?? [],
            static fn(array $problem): bool => ($problem['level'] ?? '') === 'warning',
        ));
        $this->assertNotSame([], $warnings);
        $this->assertStringContainsString('local', (string)$warnings[0]['message']);
    }

    /**
     * APCu `duration 0` means never expire, so an APCu state config
     * with duration 0 is exempt from the duration error like
     * Redis/Memcached. Skipped where the APCu extension is absent.
     *
     * @return void
     */
    public function testCheckAllowsApcuStateDurationZero(): void
    {
        if (!extension_loaded('apcu')) {
            $this->markTestSkipped('APCu extension unavailable; ApcuEngine duration semantics cannot be exercised here.');
        }

        Cache::setConfig('test_breaker_check_apcu', [
            'className' => 'Apcu',
            'prefix' => 'test_breaker_check_apcu_',
            'duration' => 0,
        ]);

        try {
            $this->writeService(['cache_config' => 'test_breaker_check_apcu']);

            $result = (new CircuitBreakerCacheConfigValidator())->validate('stripe-check');

            $stateRow = null;
            foreach ($result['configs'] as $row) {
                if (($row['role'] ?? '') === 'state') {
                    $stateRow = $row;
                }
            }
            $this->assertNotNull($stateRow);
            $this->assertTrue($stateRow['ok'], json_encode($stateRow['problems'] ?? []));
        } finally {
            Cache::drop('test_breaker_check_apcu');
        }
    }

    /**
     * A boolean timeout carries a numeric requirement in the
     * breaker constructor, so the check fails on it.
     *
     * @return void
     */
    public function testCheckFailsOnBooleanTimeout(): void
    {
        $this->writeService(['timeout' => true]);

        $code = (new CircuitBreakerCheckCommand())->run(['--json'], $this->io());
        $decoded = $this->decodeJsonOutput();

        $this->assertSame(CircuitBreakerCheckCommand::CODE_ERROR, $code);
        $this->assertFalse($decoded['ok']);
        $messages = implode("\n", array_column($decoded['problems'] ?? [], 'message'));
        $this->assertStringContainsString('`timeout`', $messages);
    }

    /**
     * The null cache engine stores nothing, so a state or counters
     * config on it fails the check.
     *
     * @return void
     */
    public function testCheckFailsWithNullCacheEngine(): void
    {
        Cache::setConfig('test_breaker_check_nullcache', [
            'className' => NullCacheEngine::class,
            'prefix' => 'test_breaker_check_nullcache_',
        ]);

        try {
            $this->writeService([
                'cache_config' => 'test_breaker_check_nullcache',
                'counters_cache_config' => 'test_breaker_check_nullcache',
            ]);

            $code = (new CircuitBreakerCheckCommand())->run(['--json'], $this->io());
            $decoded = $this->decodeJsonOutput();

            $this->assertSame(CircuitBreakerCheckCommand::CODE_ERROR, $code);
            $this->assertFalse($decoded['ok']);
            $this->assertStringContainsString('null engine', implode("\n", $this->out->messages()));
        } finally {
            Cache::drop('test_breaker_check_nullcache');
        }
    }

    /**
     * A short lock engine name resolves through the lock registry
     * classname resolution and passes the check.
     *
     * @return void
     */
    public function testCheckPassesWithShortLockEngineName(): void
    {
        Lock::setConfig('test_breaker_check_lockalias', [
            'className' => 'File',
            'path' => TMP . 'locks_breaker_check_test' . DS,
            'prefix' => 'breaker_check_alias_',
        ]);

        try {
            $this->writeService(['lock_config' => 'test_breaker_check_lockalias']);

            $code = (new CircuitBreakerCheckCommand())->run(['--json'], $this->io());
            $decoded = $this->decodeJsonOutput();

            $this->assertSame(CircuitBreakerCheckCommand::CODE_SUCCESS, $code);
            $this->assertTrue($decoded['ok']);
        } finally {
            if (in_array('test_breaker_check_lockalias', Lock::configured(), true)) {
                Lock::drop('test_breaker_check_lockalias');
            }
            Lock::setRegistry(new LockRegistry());
        }
    }

    /**
     * With no services configured, the default breaker lock config
     * carries a check row and fails while unregistered.
     *
     * @return void
     */
    public function testCheckFailsWhenDefaultLockMissingWithoutServices(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker.services', []);
        if (in_array(CircuitBreaker::LOCK_CONFIG, Lock::configured(), true)) {
            Lock::drop(CircuitBreaker::LOCK_CONFIG);
        }
        Lock::setRegistry(new LockRegistry());

        try {
            $code = (new CircuitBreakerCheckCommand())->run(['--json'], $this->io());
            $decoded = $this->decodeJsonOutput();

            $this->assertSame(CircuitBreakerCheckCommand::CODE_ERROR, $code);
            $this->assertFalse($decoded['ok']);
            $output = implode("\n", $this->out->messages());
            $this->assertStringContainsString(CircuitBreaker::LOCK_CONFIG, $output);
            $this->assertStringContainsString('is not registered', $output);
        } finally {
            QueuePlugin::registerCircuitBreakerLockConfig();
            Lock::setRegistry(new LockRegistry());
        }
    }

    /**
     * Check with `--json` and an invalid UTF-8 service name emits
     * a parseable JSON error payload.
     *
     * @return void
     */
    public function testCheckJsonWithInvalidUtf8ServiceEmitsErrorPayload(): void
    {
        $code = (new CircuitBreakerCheckCommand())->run(["\xFF\xFEsvc", '--json'], $this->io());
        $decoded = $this->decodeJsonOutput();

        $this->assertSame(CircuitBreakerCheckCommand::CODE_ERROR, $code);
        $this->assertFalse($decoded['ok']);
        $this->assertStringContainsString(
            'is not configured',
            (string)($decoded['problems'][0]['message'] ?? ''),
        );
    }
}

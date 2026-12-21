<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\CircuitBreaker;

use Cake\Core\Configure;
use Cake\I18n\DateTime;
use Cake\TestSuite\TestCase;
use Crustum\Queue\CircuitBreaker\ThresholdCalculator;

/**
 * Threshold Calculator Test Case
 */
class ThresholdCalculatorTest extends TestCase
{
    /**
     * @return void
     */
    protected function tearDown(): void
    {
        DateTime::setTestNow();
        Configure::delete('CrustumQueue.CircuitBreaker');
        parent::tearDown();
    }

    /**
     * @return void
     */
    public function testDefaultsWithoutConfig(): void
    {
        Configure::delete('CrustumQueue.CircuitBreaker');
        DateTime::setTestNow(new DateTime('2026-01-01 12:00:00'));

        $this->assertSame(50, ThresholdCalculator::for('stripe'));

        $config = ThresholdCalculator::getConfig('stripe');
        $this->assertSame(50, $config['threshold']);
        $this->assertSame(60, $config['timeout']);
        $this->assertSame(10, $config['min_requests']);
        $this->assertTrue($config['is_peak_hours']);
    }

    /**
     * @return void
     */
    public function testPeakWindowAppliesWithoutPeakThreshold(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker', [
            'default_threshold' => 50,
            'services' => [
                'stripe' => ['threshold' => 40],
            ],
        ]);

        DateTime::setTestNow(new DateTime('2026-01-01 12:00:00'));
        $this->assertSame(40, ThresholdCalculator::for('stripe'));
        $this->assertTrue(ThresholdCalculator::getConfig('stripe')['is_peak_hours']);

        DateTime::setTestNow(new DateTime('2026-01-01 20:00:00'));
        $this->assertSame(40, ThresholdCalculator::for('stripe'));
        $this->assertFalse(ThresholdCalculator::getConfig('stripe')['is_peak_hours']);
    }

    /**
     * @return void
     */
    public function testMidnightIsOutsideDefaultPeakWindow(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker', [
            'default_threshold' => 50,
            'services' => [
                'stripe' => ['threshold' => 40],
            ],
        ]);

        DateTime::setTestNow(new DateTime('2026-01-01 00:00:00'));
        $this->assertFalse(ThresholdCalculator::getConfig('stripe')['is_peak_hours']);
        $this->assertSame(40, ThresholdCalculator::for('stripe'));
    }

    /**
     * @return void
     */
    public function testDefaultPeakWindowWhenOnlyPeakThresholdSet(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker', [
            'default_threshold' => 50,
            'services' => [
                'stripe' => ['peak_hours_threshold' => 70],
            ],
        ]);

        DateTime::setTestNow(new DateTime('2026-01-01 12:00:00'));
        $this->assertSame(70, ThresholdCalculator::for('stripe'));

        DateTime::setTestNow(new DateTime('2026-01-01 20:00:00'));
        $this->assertSame(50, ThresholdCalculator::for('stripe'));
    }

    /**
     * @return void
     */
    public function testNullDefaultThresholdFallsBackToFifty(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker', [
            'default_threshold' => null,
            'services' => [
                'stripe' => ['peak_hours_threshold' => 70],
            ],
        ]);

        DateTime::setTestNow(new DateTime('2026-01-01 12:00:00'));
        $this->assertSame(70, ThresholdCalculator::for('stripe'));

        DateTime::setTestNow(new DateTime('2026-01-01 20:00:00'));
        $this->assertSame(50, ThresholdCalculator::for('stripe'));
    }

    /**
     * @return void
     */
    public function testNonArrayServiceConfigIsIgnored(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker', [
            'default_threshold' => 50,
            'services' => [
                'stripe' => 'not-a-config',
            ],
        ]);

        DateTime::setTestNow(new DateTime('2026-01-01 12:00:00'));
        $this->assertSame(50, ThresholdCalculator::for('stripe'));

        $config = ThresholdCalculator::getConfig('stripe');
        $this->assertSame(50, $config['threshold']);
        $this->assertSame(60, $config['timeout']);
        $this->assertSame(10, $config['min_requests']);
    }

    /**
     * @return void
     */
    public function testServiceOverridesAndPeakHours(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker', [
            'default_threshold' => 50,
            'default_timeout' => 60,
            'default_min_requests' => 10,
            'services' => [
                'stripe' => [
                    'threshold' => 40,
                    'timeout' => 30,
                    'min_requests' => 5,
                    'peak_hours_threshold' => 70,
                    'peak_hours_start' => 9,
                    'peak_hours_end' => 17,
                ],
            ],
        ]);

        DateTime::setTestNow(new DateTime('2026-01-01 10:00:00'));
        $this->assertSame(70, ThresholdCalculator::for('stripe'));

        $config = ThresholdCalculator::getConfig('stripe');
        $this->assertSame(70, $config['threshold']);
        $this->assertSame(30, $config['timeout']);
        $this->assertSame(5, $config['min_requests']);
        $this->assertTrue($config['is_peak_hours']);

        DateTime::setTestNow(new DateTime('2026-01-01 20:00:00'));
        $this->assertSame(40, ThresholdCalculator::for('stripe'));
    }

    /**
     * @return void
     */
    public function testOvernightPeakWindow(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker', [
            'default_threshold' => 50,
            'services' => [
                'nightly' => [
                    'threshold' => 40,
                    'peak_hours_threshold' => 80,
                    'peak_hours_start' => 22,
                    'peak_hours_end' => 6,
                ],
            ],
        ]);

        DateTime::setTestNow(new DateTime('2026-01-01 23:00:00'));
        $this->assertSame(80, ThresholdCalculator::for('nightly'));

        DateTime::setTestNow(new DateTime('2026-01-01 12:00:00'));
        $this->assertSame(40, ThresholdCalculator::for('nightly'));
    }

    /**
     * @return void
     */
    public function testPeakBoundaryHours(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker', [
            'default_threshold' => 50,
            'services' => [
                'stripe' => [
                    'threshold' => 40,
                    'peak_hours_threshold' => 70,
                    'peak_hours_start' => 9,
                    'peak_hours_end' => 17,
                ],
            ],
        ]);

        DateTime::setTestNow(new DateTime('2026-01-01 08:59:00'));
        $this->assertSame(40, ThresholdCalculator::for('stripe'));

        DateTime::setTestNow(new DateTime('2026-01-01 09:00:00'));
        $this->assertSame(70, ThresholdCalculator::for('stripe'));

        DateTime::setTestNow(new DateTime('2026-01-01 17:00:00'));
        $this->assertSame(70, ThresholdCalculator::for('stripe'));

        DateTime::setTestNow(new DateTime('2026-01-01 18:00:00'));
        $this->assertSame(40, ThresholdCalculator::for('stripe'));
    }

    /**
     * @return void
     */
    public function testOvernightBoundaries(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker', [
            'default_threshold' => 50,
            'services' => [
                'nightly' => [
                    'threshold' => 40,
                    'peak_hours_threshold' => 80,
                    'peak_hours_start' => 22,
                    'peak_hours_end' => 6,
                ],
            ],
        ]);

        DateTime::setTestNow(new DateTime('2026-01-01 21:59:00'));
        $this->assertSame(40, ThresholdCalculator::for('nightly'));

        DateTime::setTestNow(new DateTime('2026-01-01 22:00:00'));
        $this->assertSame(80, ThresholdCalculator::for('nightly'));

        DateTime::setTestNow(new DateTime('2026-01-02 06:00:00'));
        $this->assertSame(80, ThresholdCalculator::for('nightly'));

        DateTime::setTestNow(new DateTime('2026-01-02 07:00:00'));
        $this->assertSame(40, ThresholdCalculator::for('nightly'));
    }

    /**
     * @return void
     */
    public function testDefaultThresholdFromConfigure(): void
    {
        Configure::write('CrustumQueue.CircuitBreaker', [
            'default_threshold' => 30,
            'default_timeout' => 45,
            'default_min_requests' => 7,
            'services' => [
                'defaulted' => [
                    'timeout' => 30,
                    'min_requests' => 10,
                ],
            ],
        ]);
        DateTime::setTestNow(new DateTime('2026-01-01 12:00:00'));

        $this->assertSame(30, ThresholdCalculator::for('defaulted'));

        $config = ThresholdCalculator::getConfig('defaulted');
        $this->assertSame(30, $config['threshold']);
        $this->assertSame(30, $config['timeout']);
        $this->assertSame(10, $config['min_requests']);
    }
}

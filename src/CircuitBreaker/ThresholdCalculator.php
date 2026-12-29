<?php
declare(strict_types=1);

namespace Crustum\Queue\CircuitBreaker;

use Cake\Core\Configure;
use Cake\I18n\DateTime;

/**
 * Threshold Calculator
 *
 * Resolves the failure threshold for a service, with peak-hours support.
 * Explicit service values win, then the configured defaults, then hardcoded
 * fallbacks, so the breaker works with no config loaded at all.
 */
class ThresholdCalculator
{
    /**
     * Get the failure threshold for a service.
     *
     * @param string $service Service name
     * @return int Failure rate percentage that trips the circuit
     */
    public static function for(string $service): int
    {
        $serviceConfig = static::serviceConfig($service);
        $threshold = $serviceConfig['threshold']
            ?? Configure::read('CrustumQueue.CircuitBreaker.default_threshold', 50);

        if (!isset($serviceConfig['peak_hours_threshold'])) {
            return (int)$threshold;
        }

        return static::isPeakHours($serviceConfig)
            ? (int)$serviceConfig['peak_hours_threshold']
            : (int)$threshold;
    }

    /**
     * Get the resolved breaker settings for a service.
     *
     * @param string $service Service name
     * @return array{threshold: int, timeout: int, min_requests: int, is_peak_hours: bool}
     */
    public static function getConfig(string $service): array
    {
        $serviceConfig = static::serviceConfig($service);

        return [
            'threshold' => static::for($service),
            'timeout' => (int)($serviceConfig['timeout']
                ?? Configure::read('CrustumQueue.CircuitBreaker.default_timeout', 60)),
            'min_requests' => (int)($serviceConfig['min_requests']
                ?? Configure::read('CrustumQueue.CircuitBreaker.default_min_requests', 10)),
            'is_peak_hours' => static::isPeakHours($serviceConfig),
        ];
    }

    /**
     * Read the service block from config.
     *
     * @param string $service Service name
     * @return array<string, mixed>
     */
    protected static function serviceConfig(string $service): array
    {
        $services = Configure::read('CrustumQueue.CircuitBreaker.services', []);
        if (!is_array($services)) {
            return [];
        }

        $config = $services[$service] ?? [];

        return is_array($config) ? $config : [];
    }

    /**
     * Check whether the current hour falls inside the peak window.
     *
     * @param array<string, mixed> $config Service config
     * @return bool
     */
    protected static function isPeakHours(array $config): bool
    {
        $hour = DateTime::now()->hour;
        $start = (int)($config['peak_hours_start'] ?? 9);
        $end = (int)($config['peak_hours_end'] ?? 17);

        if ($start <= $end) {
            return $hour >= $start && $hour <= $end;
        }

        return $hour >= $start || $hour <= $end;
    }
}

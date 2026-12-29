<?php
declare(strict_types=1);

/**
 * Crustum Queue plugin configuration (Cake Configure style).
 *
 * Loaded as Configure key "CrustumQueue".
 * Publish to the application with: bin/cake manifest install --plugin Crustum/Queue
 */
return [
    'CrustumQueue' => [
        /**
         * When true, eligible jobs run in-process (no QueueManager::push).
         * SyncDispatchListener is attached only when this is true.
         */
        'sync' => filter_var(env('CRUSTUM_QUEUE_SYNC', false), FILTER_VALIDATE_BOOLEAN),

        /**
         * Optional allow-list of job classes (`list<class-string>`) when
         * sync is on. Empty = all jobs eligible (except
         * SyncSuppressibleInterface opt-outs).
         */
        'syncOnly' => [
            // \App\Job\CriticalPathJob::class,
        ],

        /**
         * Circuit breaker defaults and per-service overrides.
         *
         * Cascade: constructor args, then service block, then
         * `default_*`. `'default'` state/lock args are a sentinel;
         * locks resolve to `crustum_circuit_breaker_lock` (plugin
         * FileLock, single-process only), never Cake `'default'`
         * unless set explicitly. Resolved locks must exclude
         * (never `NullLockEngine`); empty names are rejected.
         */
        'CircuitBreaker' => [
            /**
             * Global toggle. When false, jobs run without breaker protection.
             */
            'enabled' => filter_var(env('CRUSTUM_QUEUE_CIRCUIT_BREAKER_ENABLED', true), FILTER_VALIDATE_BOOLEAN),

            /**
             * Defaults: failure rate % to trip, seconds before half-open,
             * minimum requests before evaluating, release delay in seconds,
             * probe lock TTL, tumbling window in seconds.
             */
            'default_threshold' => 50,
            'default_timeout' => 60,
            'default_min_requests' => 10,
            'default_release' => 10,
            'default_probe_lock_ttl' => 65,
            'default_window' => 60,

            /**
             * Per-service overrides (`array<string, array<string, mixed>>`).
             * Keys: threshold, timeout, min_requests, release,
             * probe_lock_ttl, window, peak_hours_threshold,
             * peak_hours_start/end (0-23, end inclusive),
             * failure_classifier, recovery_strategy, cache_config,
             * counters_cache_config, lock_config.
             */
            'services' => [
                // 'stripe' => [
                //     'threshold' => 50,
                //     'timeout' => 30,
                //     'min_requests' => 5,
                //     'release' => 10,
                //     'window' => 300,
                //     'peak_hours_threshold' => 60,
                //     'peak_hours_start' => 9,
                //     'peak_hours_end' => 17,
                //     'failure_classifier' => \App\CircuitBreaker\StripeFailureClassifier::class,
                //     'recovery_strategy' => \App\CircuitBreaker\StripeRecoveryStrategy::class,
                // ],
            ],

            /**
             * Cache key prefix; change when apps share one cache store.
             * State/counters use two configs (no per-key TTL in Cake):
             * the plugin registers `circuit_breaker` (+24h) and
             * `circuit_breaker_counters` (+1h, covers the longest
             * window) on File when undefined. Production: redefine
             * both on a shared Redis/Memcached/APCu engine.
             */
            'cache' => [
                'prefix' => env('CRUSTUM_QUEUE_CIRCUIT_BREAKER_CACHE_PREFIX', 'circuit-breaker'),
            ],
        ],
    ],
];

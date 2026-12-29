<?php
declare(strict_types=1);

namespace Crustum\Queue\CircuitBreaker\Attribute;

use Attribute;

/**
 * Use Circuit Breaker Attribute
 *
 * Repeatable: several attributes gate one job by several services,
 * outermost first, before the queue-level middleware.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
class UseCircuitBreakerAttribute
{
    /**
     * @param string $service Breaker service name
     * @param int|null $release Hold delay override in seconds
     * @param int|null $window Tumbling window override in seconds
     */
    public function __construct(
        public readonly string $service,
        public readonly ?int $release = null,
        public readonly ?int $window = null,
    ) {
    }
}

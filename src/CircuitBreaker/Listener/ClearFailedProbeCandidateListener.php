<?php
declare(strict_types=1);

namespace Crustum\Queue\CircuitBreaker\Listener;

use Cake\Container\ContainerInterface;
use Cake\Core\Configure;
use Cake\Event\EventInterface;
use Cake\Event\EventListenerInterface;
use Cake\Log\Log;
use Cake\Queue\Job\Message;
use Crustum\Queue\CircuitBreaker\CircuitBreaker;
use Crustum\Queue\CircuitBreaker\HeldJob;
use Crustum\Queue\CircuitBreaker\Strategy\OldestJobProbeStrategy;
use Crustum\Queue\ContainerRegistry;
use Throwable;

/**
 * Clear Failed Probe Candidate Listener
 *
 * A job that fails for good never returns through the middleware:
 * if it was the elected probe, drop the election at once. Services
 * without the oldest-job strategy return before any cache access.
 * Container id strategies pass to breaker resolution, and the
 * resolved instance carries the final oldest-job check.
 */
class ClearFailedProbeCandidateListener implements EventListenerInterface
{
    /**
     * @return array<string, string>
     */
    public function implementedEvents(): array
    {
        return [
            'Consumption.LimitAttemptsExtension.failed' => 'handle',
            'Processor.message.invalid' => 'handle',
            'Processor.message.reject' => 'handle',
        ];
    }

    /**
     * Clear the candidate when the failed job was elected.
     *
     * @param \Cake\Event\EventInterface<object> $event Failed event
     * @return void
     */
    public function handle(EventInterface $event): void
    {
        try {
            $subject = $event->getSubject();
            if (!$subject instanceof Message) {
                return;
            }

            $held = HeldJob::fromMessage($subject);
            if (!$held instanceof HeldJob) {
                return;
            }

            $services = Configure::read('CrustumQueue.CircuitBreaker.services', []);
            if (!is_array($services)) {
                return;
            }

            foreach ($services as $name => $serviceConfig) {
                if (
                    !is_array($serviceConfig)
                    || !$this->isOldestStrategy($serviceConfig['recovery_strategy'] ?? null)
                ) {
                    continue;
                }

                try {
                    $breaker = new CircuitBreaker((string)$name);
                    $strategy = $breaker->getRecoveryStrategy();
                    if (!$strategy instanceof OldestJobProbeStrategy) {
                        continue;
                    }

                    $candidate = $strategy->candidate($breaker);
                    if ($candidate === null || $candidate['uuid'] !== $held->uuid) {
                        continue;
                    }

                    OldestJobProbeStrategy::forget(
                        $this->prefixFor($breaker),
                        (string)$name,
                        $held->uuid,
                        $breaker->getCacheConfig(),
                        $breaker->getLockConfig(),
                    );
                } catch (Throwable $throwable) {
                    try {
                        Log::error($throwable->getMessage(), ['exception' => $throwable]);
                    } catch (Throwable) {
                    }
                }
            }
        } catch (Throwable $throwable) {
            try {
                Log::error($throwable->getMessage(), ['exception' => $throwable]);
            } catch (Throwable) {
            }
        }
    }

    /**
     * Cache key prefix the breaker namespaces its keys with.
     *
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker
     * @return string
     */
    protected function prefixFor(CircuitBreaker $breaker): string
    {
        return (string)Configure::read(
            'CrustumQueue.CircuitBreaker.cache.prefix',
            'circuit-breaker',
        );
    }

    /**
     * Check whether a configured recovery strategy belongs to the
     * oldest-job probe family. Container ids pass this pre-filter
     * and the resolved instance check in `handle()` decides.
     *
     * @param mixed $strategy
     * @return bool
     */
    protected function isOldestStrategy(mixed $strategy): bool
    {
        if ($strategy instanceof OldestJobProbeStrategy) {
            return true;
        }

        if (!is_string($strategy)) {
            return false;
        }

        if (is_a($strategy, OldestJobProbeStrategy::class, true)) {
            return true;
        }

        $container = ContainerRegistry::getInstance();
        if (!$container instanceof ContainerInterface) {
            return false;
        }

        try {
            return $container->has($strategy);
        } catch (Throwable) {
            return false;
        }
    }
}

<?php
declare(strict_types=1);

namespace Crustum\Queue\Command;

use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Cake\Core\Configure;
use Crustum\Queue\CircuitBreaker\CircuitBreaker;
use Crustum\Queue\CircuitBreaker\CircuitStateEnum;
use Crustum\Queue\CircuitBreaker\TransitionResultEnum;
use Throwable;

/**
 * Circuit Breaker Close Command
 *
 * Manually closes the breaker for a service.
 */
class CircuitBreakerCloseCommand extends Command
{
    /**
     * @return string
     */
    public static function defaultName(): string
    {
        return 'circuit_breaker close';
    }

    /**
     * @return string
     */
    public static function getDescription(): string
    {
        return 'Manually close circuit breaker.';
    }

    /**
     * @param \Cake\Console\ConsoleOptionParser $parser Parser
     * @return \Cake\Console\ConsoleOptionParser
     */
    protected function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        $parser = parent::buildOptionParser($parser);
        $parser
            ->setDescription(static::getDescription())
            ->addArgument('service', [
                'help' => 'Service name.',
                'required' => true,
            ]);

        return $parser;
    }

    /**
     * @param \Cake\Console\Arguments $args Arguments
     * @param \Cake\Console\ConsoleIo $io Console IO
     * @return int|null
     */
    public function execute(Arguments $args, ConsoleIo $io): ?int
    {
        $service = (string)$args->getArgument('service');
        $configured = array_keys((array)Configure::read('CrustumQueue.CircuitBreaker.services', []));

        if (!in_array($service, $configured, true)) {
            $io->error("Service '{$service}' is not configured in config/crustum_queue.php");

            return static::CODE_ERROR;
        }

        try {
            $breaker = new CircuitBreaker($service);
            $result = $breaker->transitionManually(CircuitStateEnum::Closed);
        } catch (Throwable $throwable) {
            $io->error($throwable->getMessage());

            return static::CODE_ERROR;
        }
        if ($result === TransitionResultEnum::LockUnavailable) {
            $io->error("Circuit breaker for {$service} could not be closed: a state transition is in progress.");

            return static::CODE_ERROR;
        }

        if ($result === TransitionResultEnum::Unchanged) {
            $io->out("Circuit breaker for {$service} was already closed.");

            return static::CODE_SUCCESS;
        }

        $io->out("Circuit breaker for {$service} has been manually closed.");

        return static::CODE_SUCCESS;
    }
}

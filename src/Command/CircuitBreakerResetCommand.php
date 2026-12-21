<?php
declare(strict_types=1);

namespace Crustum\Queue\Command;

use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Cake\Core\Configure;
use Crustum\Queue\CircuitBreaker\CircuitBreaker;
use Throwable;

/**
 * Circuit Breaker Reset Command
 *
 * Resets one or all configured breakers to closed. Every service
 * receives a reset attempt; failures report per service and the
 * command exits with an error when any reset fails.
 */
class CircuitBreakerResetCommand extends Command
{
    /**
     * @return string
     */
    public static function defaultName(): string
    {
        return 'circuit_breaker reset';
    }

    /**
     * @return string
     */
    public static function getDescription(): string
    {
        return 'Reset circuit breakers to closed state.';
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
                'help' => 'Service name. Omit for all configured services.',
                'required' => false,
            ]);

        return $parser;
    }

    /**
     * Run the reset command.
     *
     * @param \Cake\Console\Arguments $args Arguments
     * @param \Cake\Console\ConsoleIo $io Console IO
     * @return int|null
     */
    public function execute(Arguments $args, ConsoleIo $io): ?int
    {
        $service = $args->getArgument('service');
        $configured = array_keys((array)Configure::read('CrustumQueue.CircuitBreaker.services', []));

        if (is_string($service) && $service !== '') {
            if (!in_array($service, $configured, true)) {
                $io->error("Service '{$service}' is not configured in config/crustum_queue.php");

                return static::CODE_ERROR;
            }

            $services = [$service];
        } else {
            $services = array_map(static fn($name): string => (string)$name, $configured);
        }

        if ($services === []) {
            $io->warning('No services configured in config/crustum_queue.php');

            return static::CODE_SUCCESS;
        }

        $failed = false;
        foreach ($services as $name) {
            try {
                (new CircuitBreaker($name))->reset();
            } catch (Throwable $throwable) {
                $io->error($throwable->getMessage());
                $failed = true;

                continue;
            }
            $io->out("Circuit breaker {$name} has been reset to closed state");
        }

        return $failed ? static::CODE_ERROR : static::CODE_SUCCESS;
    }
}

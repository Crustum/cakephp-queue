<?php
declare(strict_types=1);

namespace Crustum\Queue\Command;

use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Cake\Core\Configure;
use Crustum\Queue\CircuitBreaker\Service\CircuitBreakerCacheConfigValidator;

/**
 * Circuit Breaker Check Command
 *
 * Validates that the cache configs backing breaker state and window
 * counters are registered and long-lived enough for the configured
 * services, and that each resolved lock config is registered with a
 * non-null engine. Exits with an error code when any config has an
 * error-level problem, so it can gate deployments.
 */
class CircuitBreakerCheckCommand extends Command
{
    /**
     * @return string
     */
    public static function defaultName(): string
    {
        return 'circuit_breaker check';
    }

    /**
     * @return string
     */
    public static function getDescription(): string
    {
        return 'Validate circuit breaker cache configuration.';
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
                'help' => 'Service name. Omit to check the cache configs of all configured services.',
                'required' => false,
            ])
            ->addOption('json', [
                'help' => 'Output JSON.',
                'boolean' => true,
                'default' => false,
            ]);

        return $parser;
    }

    /**
     * Run the check command.
     *
     * @param \Cake\Console\Arguments $args Arguments
     * @param \Cake\Console\ConsoleIo $io Console IO
     * @return int|null
     */
    public function execute(Arguments $args, ConsoleIo $io): ?int
    {
        $service = $args->getArgument('service');
        $service = is_string($service) && $service !== '' ? $service : null;

        if ($service !== null) {
            $configured = array_keys((array)Configure::read('CrustumQueue.CircuitBreaker.services', []));
            if (!in_array($service, $configured, true)) {
                $message = "Service '{$service}' is not configured in config/crustum_queue.php";
                if ($args->getOption('json')) {
                    $io->out(json_encode(
                        [
                            'ok' => false,
                            'services' => [],
                            'configs' => [],
                            'problems' => [[
                                'service' => $service,
                                'level' => 'error',
                                'message' => $message,
                            ]],
                        ],
                        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE,
                    ));
                } else {
                    $io->error($message);
                }

                return static::CODE_ERROR;
            }
        }

        $result = (new CircuitBreakerCacheConfigValidator())->validate($service);

        if ($args->getOption('json')) {
            $io->out(json_encode(
                $result,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE,
            ));
        } else {
            $this->renderTable($io, $result['configs']);
            $this->renderProblems($io, $result['configs']);
            $this->renderServiceProblems($io, $result['problems']);
        }

        return $result['ok'] ? static::CODE_SUCCESS : static::CODE_ERROR;
    }

    /**
     * Render the per-config validation table.
     *
     * @param \Cake\Console\ConsoleIo $io
     * @param list<array<string, mixed>> $configs
     * @return void
     */
    protected function renderTable(ConsoleIo $io, array $configs): void
    {
        $rows = [];
        foreach ($configs as $row) {
            $rows[] = [
                (string)($row['config'] ?? ''),
                (string)($row['role'] ?? ''),
                $this->shortName((string)($row['engine'] ?? '')),
                isset($row['duration']) ? (int)$row['duration'] . 's' : '-',
                ($row['required'] ?? 0) . 's',
                !empty($row['ok']) ? 'OK' : 'ERROR',
            ];
        }

        $io->helper('Table')->output([
            ['Config', 'Role', 'Engine', 'Duration', 'Required', 'Status'],
            ...$rows,
        ]);
    }

    /**
     * Render validation problems below the table.
     *
     * @param \Cake\Console\ConsoleIo $io
     * @param list<array<string, mixed>> $configs
     * @return void
     */
    protected function renderProblems(ConsoleIo $io, array $configs): void
    {
        foreach ($configs as $row) {
            foreach ((array)($row['problems'] ?? []) as $problem) {
                $line = sprintf(
                    '%s (%s): %s',
                    (string)($row['config'] ?? ''),
                    (string)($row['role'] ?? ''),
                    (string)($problem['message'] ?? ''),
                );
                if (($problem['level'] ?? '') === 'warning') {
                    $io->warning($line);
                } else {
                    $io->error($line);
                }
            }
        }
    }

    /**
     * Render the per-service numeric setting problems.
     *
     * @param \Cake\Console\ConsoleIo $io
     * @param list<array<string, mixed>> $problems
     * @return void
     */
    protected function renderServiceProblems(ConsoleIo $io, array $problems): void
    {
        foreach ($problems as $problem) {
            if (($problem['level'] ?? '') === 'warning') {
                $io->warning((string)($problem['message'] ?? ''));
            } else {
                $io->error((string)($problem['message'] ?? ''));
            }
        }
    }

    /**
     * Short class name without the namespace.
     *
     * @param string $class
     * @return string
     */
    protected function shortName(string $class): string
    {
        if ($class === '') {
            return '-';
        }

        $pos = strrpos($class, '\\');

        return $pos === false ? $class : substr($class, $pos + 1);
    }
}

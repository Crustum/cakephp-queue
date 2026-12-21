<?php
declare(strict_types=1);

namespace Crustum\Queue\Command;

use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Cake\Core\Configure;
use Crustum\Queue\CircuitBreaker\Service\CircuitBreakerStatusService;
use Crustum\Queue\Limiter\Time;

/**
 * Circuit Breaker Status Command
 *
 * Displays breaker state for one or all configured services.
 */
class CircuitBreakerStatusCommand extends Command
{
    /**
     * @return string
     */
    public static function defaultName(): string
    {
        return 'circuit_breaker status';
    }

    /**
     * @return string
     */
    public static function getDescription(): string
    {
        return 'Display the status of circuit breakers.';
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
            ])
            ->addOption('json', [
                'help' => 'Output JSON.',
                'boolean' => true,
                'default' => false,
            ]);

        return $parser;
    }

    /**
     * Run the status command.
     *
     * @param \Cake\Console\Arguments $args Arguments
     * @param \Cake\Console\ConsoleIo $io Console IO
     * @return int|null
     */
    public function execute(Arguments $args, ConsoleIo $io): ?int
    {
        $services = $this->resolveServices($args, $io, (bool)$args->getOption('json'));
        if ($services === null) {
            return static::CODE_ERROR;
        }

        if ($services === []) {
            return static::CODE_SUCCESS;
        }

        $status = (new CircuitBreakerStatusService())->readStatus(onlyServices: $services);
        $payload = [];
        foreach ($services as $service) {
            $row = $status['services'][(string)$service] ?? null;
            if ($row === null) {
                continue;
            }

            $payload[] = array_merge(['service' => (string)$service], $row);
        }

        if ($args->getOption('json')) {
            $io->out(json_encode(
                [
                    'services' => $payload,
                    'circuit_breaker_enabled' => $status['enabled'],
                    'timestamp' => $status['timestamp'],
                ],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE,
            ));

            return static::CODE_SUCCESS;
        }

        $this->renderTable($io, $payload);

        return static::CODE_SUCCESS;
    }

    /**
     * Null for an explicitly named unknown service (error, never a
     * silent no-op); empty when nothing is configured, with a JSON
     * payload in JSON mode and a warning otherwise. `$json` selects
     * a JSON error payload over plain text.
     *
     * @param \Cake\Console\Arguments $args
     * @param \Cake\Console\ConsoleIo $io
     * @param bool $json
     * @return list<string>|null
     */
    protected function resolveServices(Arguments $args, ConsoleIo $io, bool $json = false): ?array
    {
        $configured = array_keys((array)Configure::read('CrustumQueue.CircuitBreaker.services', []));
        $service = $args->getArgument('service');

        if (is_string($service) && $service !== '') {
            if (!in_array($service, $configured, true)) {
                $message = "Service '{$service}' is not configured in config/crustum_queue.php";
                if ($json) {
                    $io->out(json_encode(
                        [
                            'services' => [],
                            'circuit_breaker_enabled' => null,
                            'timestamp' => gmdate('H:i:s', Time::now()),
                            'error' => $message,
                        ],
                        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE,
                    ));
                } else {
                    $io->error($message);
                }

                return null;
            }

            return [$service];
        }

        if ($configured === []) {
            if ($json) {
                $io->out(json_encode(
                    [
                        'services' => [],
                        'circuit_breaker_enabled' => (bool)Configure::read(
                            'CrustumQueue.CircuitBreaker.enabled',
                            true,
                        ),
                        'timestamp' => gmdate('H:i:s', Time::now()),
                    ],
                    JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE,
                ));
            } else {
                $io->warning('No services configured in config/crustum_queue.php');
            }

            return [];
        }

        return array_map(static fn($name): string => (string)$name, $configured);
    }

    /**
     * Render the status table.
     *
     * @param \Cake\Console\ConsoleIo $io Console IO
     * @param list<array<string, mixed>> $payload Rows
     * @return void
     */
    protected function renderTable(ConsoleIo $io, array $payload): void
    {
        $rows = [];
        foreach ($payload as $service) {
            if (($service['state'] ?? null) === 'error') {
                $error = $service['error'] ?? null;
                $rows[] = [
                    (string)($service['service'] ?? ''),
                    'ERROR',
                    '-',
                    '-',
                    '-',
                    '-',
                    '-',
                    '-',
                    is_string($error) && $error !== '' ? $error : '-',
                ];

                continue;
            }

            $rows[] = [
                (string)($service['service'] ?? ''),
                strtoupper((string)($service['state'] ?? '')),
                number_format((float)($service['failure_rate'] ?? 0), 1) . '%',
                (string)($service['attempts'] ?? 0),
                (string)($service['failures'] ?? 0),
                ($service['threshold'] ?? 0) . '%',
                ($service['timeout'] ?? 0) . 's',
                ($service['window'] ?? 0) . 's',
                $this->describeProbe($service['probe_candidate'] ?? null),
            ];
        }

        $io->helper('Table')->output([
            ['Service', 'State', 'Failure Rate', 'Requests', 'Failures', 'Threshold', 'Timeout', 'Window', 'Probe'],
            ...$rows,
        ]);
    }

    /**
     * Describe the probe candidate.
     *
     * @param mixed $candidate Candidate row
     * @return string
     */
    protected function describeProbe(mixed $candidate): string
    {
        if (!is_array($candidate) || !is_string($candidate['uuid'] ?? null)) {
            return '-';
        }

        $name = (string)($candidate['name'] ?? 'unknown');
        $short = str_contains($name, '\\') ? substr((string)strrchr($name, '\\'), 1) : $name;
        $age = max(0, Time::now() - (int)($candidate['created_at'] ?? Time::now()));

        return "{$short} ({$age}s old)";
    }
}

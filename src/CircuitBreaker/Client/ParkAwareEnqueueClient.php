<?php
declare(strict_types=1);

namespace Crustum\Queue\CircuitBreaker\Client;

use Cake\Queue\Client\EnqueueClient;
use Cake\Queue\QueueManager;
use Crustum\Queue\CircuitBreaker\Consumption\RestoreParkedUniqueExtension;
use Enqueue\Consumption\ChainExtension;
use Enqueue\Consumption\ExtensionInterface;
use InvalidArgumentException;
use Override;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Park Aware Enqueue Client
 *
 * Appends the parked-unique restore after the runtime consumption
 * chain, so it always runs after unique-lock removal. The client
 * gets only the connection `url`, never its name: the name travels
 * in `extensions.breaker_connection`, read and removed here before
 * parent normalization. Without it, restore stays disabled.
 */
class ParkAwareEnqueueClient extends EnqueueClient
{
    /**
     * Url extensions key holding the queue connection name.
     *
     * @var string
     */
    protected const CONNECTION_KEY = 'breaker_connection';

    /**
     * @var string|null Cake cache config for unique entries, if configured
     */
    protected ?string $uniqueCacheKey = null;

    /**
     * @param array<string, mixed>|string $config DSN string or ['transport'=>..., 'client'=>..., 'extensions'=>...]
     * @param \Psr\Log\LoggerInterface|null $logger Logger instance
     * @param \Psr\Container\ContainerInterface|null $container PSR-11 container
     * @throws \InvalidArgumentException When the connection key is present but invalid or unknown
     */
    public function __construct(
        string|array $config,
        ?LoggerInterface $logger = null,
        ?ContainerInterface $container = null,
    ) {
        $connection = null;
        if (is_array($config)) {
            $extensions = $config['extensions'] ?? null;
            if (is_array($extensions) && array_key_exists(self::CONNECTION_KEY, $extensions)) {
                $connection = $extensions[self::CONNECTION_KEY];
                unset($config['extensions'][self::CONNECTION_KEY]);
                if (!is_string($connection) || trim($connection) === '') {
                    throw new InvalidArgumentException(sprintf(
                        'Client config `extensions.%s` must be a non-empty string queue connection name.',
                        self::CONNECTION_KEY,
                    ));
                }
            }
        }

        parent::__construct($config, $logger, $container);

        if ($connection !== null) {
            $queueConfig = QueueManager::getConfig($connection);
            if ($queueConfig === null) {
                throw new InvalidArgumentException(sprintf('Queue config `%s` not found.', $connection));
            }
            $uniqueCacheKey = $queueConfig['uniqueCacheKey'] ?? null;
            $this->uniqueCacheKey = is_string($uniqueCacheKey) && $uniqueCacheKey !== ''
                ? $uniqueCacheKey
                : null;
        }
    }

    /**
     * Consume messages with the parked-unique restore extension appended after the given runtime consumption chain.
     *
     * @param \Enqueue\Consumption\ExtensionInterface|null $runtimeExtension
     * @return void
     */
    #[Override]
    public function consume(?ExtensionInterface $runtimeExtension = null): void
    {
        parent::consume($this->withParkedUniqueRestore($runtimeExtension));
    }

    /**
     * Wrap the runtime chain so the restore runs strictly last.
     *
     * @param \Enqueue\Consumption\ExtensionInterface|null $runtimeExtension
     * @return \Enqueue\Consumption\ExtensionInterface
     */
    protected function withParkedUniqueRestore(?ExtensionInterface $runtimeExtension = null): ExtensionInterface
    {
        $extensions = [];
        if ($runtimeExtension instanceof ExtensionInterface) {
            $extensions[] = $runtimeExtension;
        }
        $extensions[] = new RestoreParkedUniqueExtension($this->uniqueCacheKey);

        return new ChainExtension($extensions);
    }
}

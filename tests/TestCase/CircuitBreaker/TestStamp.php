<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\CircuitBreaker;

use Cake\Queue\Bus\StampInterface;
use InvalidArgumentException;

/**
 * Test stamp for bus envelope tests.
 */
final readonly class TestStamp implements StampInterface
{
    /**
     * @param string $value Stamp value
     */
    public function __construct(
        private string $value,
    ) {
    }

    /**
     * @return string
     */
    public function getValue(): string
    {
        return $this->value;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['type' => 'TestStamp', 'v' => 1, 'value' => $this->value];
    }

    /**
     * @param array<string, mixed> $data Serialized stamp row
     * @return static
     */
    public static function fromArray(array $data): static
    {
        if (!isset($data['value']) || !is_string($data['value']) || $data['value'] === '') {
            throw new InvalidArgumentException('TestStamp requires a non-empty string `value`.');
        }

        return new self($data['value']);
    }
}

<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\Job;

use Cake\Queue\Job\Message;
use Closure;
use Crustum\Queue\Contract\CallbackSerializerInterface;
use Crustum\Queue\Contract\HasCallbackSerializer;
use Crustum\Queue\Job\DispatchableInterface;
use Crustum\Queue\Job\DispatchableTrait;
use RuntimeException;
use Throwable;

/**
 * Plain job with a stub callback serializer for payload callback tests.
 *
 * The stub serializer maps the packed strings `'then-packed'` and
 * `'catch-packed'` to closures that record their argument in the static
 * `$thenCalls` and `$catchCalls` lists. Any other payload is undecodable
 * and unpacks to null, mirroring the corrupt entry handling in
 * `QueuedCallbackTest`.
 *
 * DispatchableTrait is included so sync-mode tests can dispatch the job
 * through the round-trip runner with a `CallbackProcessor` queue config.
 */
class ExampleCallbackSerializerJob implements HasCallbackSerializer, DispatchableInterface
{
    use DispatchableTrait;

    /**
     * @var list<array<string, mixed>>
     */
    public static array $executed = [];

    /**
     * @var string|null `'throw'` throws, null returns a custom payload string
     */
    public static ?string $behavior = null;

    /**
     * @var list<mixed>
     */
    public static array $thenCalls = [];

    /**
     * @var list<\Throwable>
     */
    public static array $catchCalls = [];

    /**
     * @var list<array{exception: \Throwable, data: array<string, mixed>}>
     */
    public static array $failedCalls = [];

    /**
     * @param \Cake\Queue\Job\Message $message Queue message
     * @return mixed Job return value
     */
    public function execute(Message $message): mixed
    {
        self::$executed[] = (array)$message->getArgument();

        if (self::$behavior === 'throw') {
            throw new RuntimeException('serializer job boom');
        }

        return 'serializer-job-response';
    }

    /**
     * Duck typed failure hook used by `CallbackProcessor`.
     *
     * @param \Throwable $throwable The failure
     * @param array<string, mixed> $data Job payload
     * @return void
     */
    public function failed(Throwable $throwable, array $data): void
    {
        self::$failedCalls[] = [
            'exception' => $throwable,
            'data' => $data,
        ];
    }

    /**
     * @return \Crustum\Queue\Contract\CallbackSerializerInterface|null Stub serializer instance
     */
    public static function callbackSerializer(): ?CallbackSerializerInterface
    {
        return new class implements CallbackSerializerInterface {
            public function pack(Closure $callback): string
            {
                return 'packed';
            }

            public function unpack(string $payload): ?callable
            {
                if ($payload === 'then-packed') {
                    return static function (mixed $response = null): void {
                        ExampleCallbackSerializerJob::$thenCalls[] = $response;
                    };
                }

                if ($payload === 'catch-packed') {
                    return static function (mixed $throwable = null): void {
                        ExampleCallbackSerializerJob::$catchCalls[] = $throwable;
                    };
                }

                return null;
            }
        };
    }
}

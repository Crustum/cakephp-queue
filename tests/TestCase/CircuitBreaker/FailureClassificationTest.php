<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\CircuitBreaker;

use Cake\Cache\Cache;
use Cake\Container\Container;
use Cake\Core\Configure;
use Cake\Http\Client as CakeHttpClient;
use Cake\Http\Client\Exception\ClientException as HttpClientException;
use Cake\Http\Client\Exception\NetworkException;
use Cake\Http\Client\Exception\RequestException as HttpRequestException;
use Cake\Http\Client\Request as ClientRequest;
use Cake\Http\Client\Response as ClientResponse;
use Cake\Lock\Lock;
use Cake\Lock\LockRegistry;
use Cake\TestSuite\TestCase;
use Crustum\Queue\CircuitBreaker\CircuitBreaker;
use Crustum\Queue\CircuitBreaker\Classifier\DefaultFailureClassifier;
use Crustum\Queue\CircuitBreaker\Contract\FailureClassifierInterface;
use Crustum\Queue\CircuitBreaker\Exception\HttpResponseException;
use Crustum\Queue\ContainerRegistry;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use RuntimeException;
use stdClass;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Throwable;

/**
 * Failure Classification Test Case
 *
 * HTTP status rules through response-carrying exceptions (the shape
 * HTTP client exceptions expose), plus container-resolved custom
 * classifiers.
 */
class FailureClassificationTest extends TestCase
{
    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        Cache::setConfig('test_breaker_classify', CircuitTestEngines::cacheConfig('test_breaker_classify_'));
        Lock::setConfig('test_breaker_classify_lock', CircuitTestEngines::lockConfig('breaker_classify_', TMP . 'locks_breaker_classify_test' . DS));
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        ContainerRegistry::clear();
        Cache::drop('test_breaker_classify');
        Lock::drop('test_breaker_classify_lock');
        Lock::setRegistry(new LockRegistry());
        Configure::delete('CrustumQueue.CircuitBreaker');
        parent::tearDown();
    }

    /**
     * @param string $service Service name
     * @param array<string, mixed> $overrides Service config overrides
     * @return \Crustum\Queue\CircuitBreaker\CircuitBreaker
     */
    protected function breakerFor(string $service, array $overrides = []): CircuitBreaker
    {
        $base = [
            'threshold' => 50,
            'timeout' => 60,
            'min_requests' => 5,
            'window' => 60,
            'release' => 10,
            'cache_config' => 'test_breaker_classify', 'counters_cache_config' => 'test_breaker_classify',
            'lock_config' => 'test_breaker_classify_lock',
        ];
        Configure::write("CrustumQueue.CircuitBreaker.services.{$service}", $overrides + $base);

        return new CircuitBreaker($service);
    }

    /**
     * Exception carrying an HTTP response, the shape HTTP client
     * exceptions expose to the classifier.
     *
     * @param int $status HTTP status code
     * @return \RuntimeException
     */
    protected function httpException(int $status): RuntimeException
    {
        $response = new readonly class ($status) {
            /**
             * @param int $status HTTP status code
             */
            public function __construct(
                private int $status,
            ) {
            }

            /**
             * @return int
             */
            public function getStatusCode(): int
            {
                return $this->status;
            }
        };

        return new class ('HTTP error', $response) extends RuntimeException {
            /**
             * @param string $message Error message
             * @param object $response HTTP response fixture
             */
            public function __construct(
                string $message,
                private readonly object $response,
            ) {
                parent::__construct($message);
            }

            /**
             * @return object
             */
            public function getResponse(): object
            {
                return $this->response;
            }
        };
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function excludedStatusProvider(): iterable
    {
        return [
            '429 rate limited' => [429],
            '401 unauthorized' => [401],
            '403 forbidden' => [403],
        ];
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function countedStatusProvider(): iterable
    {
        return [
            '400 bad request' => [400],
            '404 not found' => [404],
            '500 server error' => [500],
            '503 unavailable' => [503],
        ];
    }

    /**
     * @param int $status HTTP status code
     * @return void
     */
    #[DataProvider('excludedStatusProvider')]
    public function testExcludedStatusesDoNotCount(int $status): void
    {
        $breaker = $this->breakerFor('classify-service');

        for ($i = 0; $i < 5; $i++) {
            $breaker->recordFailure($this->httpException($status));
        }

        $this->assertTrue($breaker->isClosed());
        $stats = $breaker->getStats();
        $this->assertSame(0, $stats['failures']);
        $this->assertSame(5, $stats['attempts']);
    }

    /**
     * @param int $status HTTP status code
     * @return void
     */
    #[DataProvider('countedStatusProvider')]
    public function testCountedStatusesTrip(int $status): void
    {
        $breaker = $this->breakerFor('classify-service');

        for ($i = 0; $i < 5; $i++) {
            $breaker->recordFailure($this->httpException($status));
        }

        $this->assertTrue($breaker->isOpen());
        $this->assertSame(5, $breaker->getStats()['failures']);
    }

    /**
     * @return void
     */
    public function testGenericExceptionCounts(): void
    {
        $breaker = $this->breakerFor('classify-service');

        for ($i = 0; $i < 5; $i++) {
            $breaker->recordFailure(new RuntimeException('Something went wrong'));
        }

        $this->assertTrue($breaker->isOpen());
    }

    /**
     * @return void
     */
    public function testFailureWithoutExceptionCounts(): void
    {
        $breaker = $this->breakerFor('classify-service');

        for ($i = 0; $i < 5; $i++) {
            $breaker->recordFailure();
        }

        $this->assertTrue($breaker->isOpen());
        $this->assertSame(5, $breaker->getStats()['failures']);
    }

    /**
     * @return void
     */
    public function testCustomClassifierFromContainerCountsEverything(): void
    {
        $classifier = new class implements FailureClassifierInterface {
            /**
             * @param \Throwable $exception Caught error
             * @return bool
             */
            public function shouldCount(Throwable $exception): bool
            {
                return true;
            }
        };

        $container = new Container();
        $container->addShared('test-custom-classifier', static fn(): object => $classifier);
        ContainerRegistry::setInstance($container);

        $breaker = $this->breakerFor('custom-classifier-service', [
            'failure_classifier' => 'test-custom-classifier',
        ]);

        for ($i = 0; $i < 5; $i++) {
            $breaker->recordFailure($this->httpException(429));
        }

        $this->assertTrue($breaker->isOpen());
        $this->assertSame(5, $breaker->getStats()['failures']);
    }

    /**
     * @return void
     */
    public function testExtendedDefaultClassifier(): void
    {
        $classifier = new class extends DefaultFailureClassifier {
            /**
             * @param \Throwable $exception Caught error
             * @return bool
             */
            public function shouldCount(Throwable $exception): bool
            {
                $response = method_exists($exception, 'getResponse') ? $exception->getResponse() : null;
                if (is_object($response) && method_exists($response, 'getStatusCode') && $response->getStatusCode() === 404) {
                    return false;
                }

                return parent::shouldCount($exception);
            }
        };

        $container = new Container();
        $container->addShared('test-extended-classifier', static fn(): object => $classifier);
        ContainerRegistry::setInstance($container);

        $breaker = $this->breakerFor('extended-classifier-service', [
            'failure_classifier' => 'test-extended-classifier',
        ]);

        for ($i = 0; $i < 5; $i++) {
            $breaker->recordFailure($this->httpException(404));
        }

        $this->assertTrue($breaker->isClosed());
        $this->assertSame(0, $breaker->getStats()['failures']);

        $breaker->reset();

        for ($i = 0; $i < 5; $i++) {
            $breaker->recordFailure($this->httpException(500));
        }

        $this->assertTrue($breaker->isOpen());
    }

    /**
     * @return void
     */
    public function testBadClassifierThrows(): void
    {
        try {
            $this->breakerFor('bad-classifier-instance', [
                'failure_classifier' => new stdClass(),
            ]);
            $this->fail('Expected InvalidArgumentException.');
        } catch (InvalidArgumentException $invalidArgumentException) {
            $this->assertStringContainsString('failure_classifier', $invalidArgumentException->getMessage());
        }

        try {
            $this->breakerFor('bad-classifier-string', [
                'failure_classifier' => 'Missing\\ClassifierClass',
            ]);
            $this->fail('Expected InvalidArgumentException.');
        } catch (InvalidArgumentException $invalidArgumentException) {
            $this->assertStringContainsString('failure_classifier', $invalidArgumentException->getMessage());
        }
    }

    /**
     * Exception carrying a real Cake HttpClient response, via the shipped
     * response-carrying exception type.
     *
     * @param int $status HTTP status code
     * @return \Crustum\Queue\CircuitBreaker\Exception\HttpResponseException
     */
    protected function cakeResponseException(int $status): HttpResponseException
    {
        $response = new ClientResponse(["HTTP/1.1 {$status} Status"], '');

        return HttpResponseException::fromResponse($response);
    }

    /**
     * Cake HttpClient is the first-class client: a job checks the client
     * response with `HttpResponseException::throwIfFailed()` (the client
     * itself never throws on status), and the classifier excludes 429
     * while counting 500.
     *
     * @return void
     */
    public function testHttpClientResponseExcludes429AndCounts500(): void
    {
        CakeHttpClient::clearMockResponses();
        CakeHttpClient::addMockResponse(
            'GET',
            'https://example.com/api/limited',
            new ClientResponse(['HTTP/1.1 429 Too Many Requests'], ''),
        );
        CakeHttpClient::addMockResponse(
            'GET',
            'https://example.com/api/broken',
            new ClientResponse(['HTTP/1.1 500 Internal Server Error'], ''),
        );

        try {
            $client = new CakeHttpClient();

            $breaker429 = $this->breakerFor('cake-429-service');
            for ($i = 0; $i < 5; $i++) {
                try {
                    HttpResponseException::throwIfFailed($client->get('https://example.com/api/limited'));
                    $this->fail('Expected HttpResponseException for the 429 response.');
                } catch (HttpResponseException $exception) {
                    $this->assertSame(429, $exception->getStatusCode());
                    $breaker429->recordFailure($exception);
                }
            }
            $this->assertTrue($breaker429->isClosed());
            $this->assertSame(0, $breaker429->getStats()['failures']);
            $this->assertSame(5, $breaker429->getStats()['attempts']);

            $breaker500 = $this->breakerFor('cake-500-service');
            for ($i = 0; $i < 5; $i++) {
                try {
                    HttpResponseException::throwIfFailed($client->get('https://example.com/api/broken'));
                    $this->fail('Expected HttpResponseException for the 500 response.');
                } catch (HttpResponseException $exception) {
                    $breaker500->recordFailure($exception);
                }
            }
            $this->assertTrue($breaker500->isOpen());
            $this->assertSame(5, $breaker500->getStats()['failures']);
        } finally {
            CakeHttpClient::clearMockResponses();
        }
    }

    /**
     * @return void
     */
    public function testThrowIfFailedReturnsOkResponse(): void
    {
        $response = new ClientResponse(['HTTP/1.1 200 OK'], '{"ok":true}');

        $this->assertSame($response, HttpResponseException::throwIfFailed($response));
    }

    /**
     * @return void
     */
    public function testSymfonyTooManyRequestsDoesNotCount(): void
    {
        if (!class_exists(TooManyRequestsHttpException::class, false)) {
            require __DIR__ . '/Fixtures/TooManyRequestsHttpException.php';
        }

        $exceptionClass = TooManyRequestsHttpException::class;
        $classifier = new DefaultFailureClassifier();
        $this->assertFalse($classifier->shouldCount(new $exceptionClass('Too many requests')));

        $breaker = $this->breakerFor('symfony-429-service');
        for ($i = 0; $i < 5; $i++) {
            $breaker->recordFailure(new $exceptionClass('Too many requests'));
        }
        $this->assertTrue($breaker->isClosed());
        $this->assertSame(0, $breaker->getStats()['failures']);
        $this->assertSame(5, $breaker->getStats()['attempts']);
    }

    /**
     * Second-level shape: a response exposing only `status()`, carried
     * on a public `response` property.
     *
     * @return void
     */
    public function testStatusOnlyResponseShapeExcludes403(): void
    {
        $response = new readonly class {
            /**
             * @return int
             */
            public function status(): int
            {
                return 403;
            }
        };
        $exception = new class ($response) extends RuntimeException {
            /**
             * @param object $response Response fixture
             */
            public function __construct(
                public readonly object $response,
            ) {
                parent::__construct('forbidden');
            }
        };

        $classifier = new DefaultFailureClassifier();

        $this->assertFalse($classifier->shouldCount($exception));
    }

    /**
     * @return void
     */
    public function testCakeTransportExceptionsCount(): void
    {
        $classifier = new DefaultFailureClassifier();
        $request = new ClientRequest('https://example.com');

        $this->assertTrue($classifier->shouldCount(new NetworkException('connection failed', $request)));
        $this->assertTrue($classifier->shouldCount(new HttpClientException('cannot parse response')));
        $this->assertTrue($classifier->shouldCount(new HttpRequestException('invalid request', $request)));

        $breaker = $this->breakerFor('cake-network-service');
        for ($i = 0; $i < 5; $i++) {
            $breaker->recordFailure(new NetworkException('connection failed', $request));
        }
        $this->assertTrue($breaker->isOpen());
    }

    /**
     * @return void
     */
    public function testWrappedCauseKeepsExcludedStatus(): void
    {
        $breaker = $this->breakerFor('cake-wrapped-service');
        $wrapped = new RuntimeException('stripe call failed', 0, $this->cakeResponseException(429));

        for ($i = 0; $i < 5; $i++) {
            $breaker->recordFailure($wrapped);
        }

        $this->assertTrue($breaker->isClosed());
        $this->assertSame(0, $breaker->getStats()['failures']);
        $this->assertSame(5, $breaker->getStats()['attempts']);
    }

    /**
     * Chain boundaries are pinned: the walk inspects at most 10
     * throwables counting the outermost, so a 429 wrapped 9 times
     * (10th throwable) is excluded while 10 and 11 wraps count. The
     * outermost response always wins over deeper causes.
     *
     * @return void
     */
    public function testClassifierChainDepthBoundariesAndOutermostResponseWins(): void
    {
        $classifier = new DefaultFailureClassifier();
        $wrap = static function (Throwable $inner, int $wrappers): Throwable {
            $current = $inner;
            for ($i = 0; $i < $wrappers; $i++) {
                $current = new RuntimeException('wrap' . $i, 0, $current);
            }

            return $current;
        };

        $this->assertFalse($classifier->shouldCount($wrap($this->cakeResponseException(429), 9)));
        $this->assertTrue($classifier->shouldCount($wrap($this->cakeResponseException(429), 10)));
        $this->assertTrue($classifier->shouldCount($wrap($this->cakeResponseException(429), 11)));

        $outer500 = HttpResponseException::fromResponse(
            new ClientResponse(['HTTP/1.1 500 Internal Server Error'], ''),
            null,
            $this->cakeResponseException(429),
        );
        $this->assertTrue($classifier->shouldCount($outer500));

        $outer429 = HttpResponseException::fromResponse(
            new ClientResponse(['HTTP/1.1 429 Too Many Requests'], ''),
            null,
            $this->cakeResponseException(500),
        );
        $this->assertFalse($classifier->shouldCount($outer429));
    }

    /**
     * @return void
     */
    public function testPublicResponsePropertyShapeExcludes403(): void
    {
        $response = new ClientResponse(['HTTP/1.1 403 Forbidden'], '');
        $exception = new class ($response) extends RuntimeException {
            /**
             * @param \Cake\Http\Client\Response $response Cake response
             */
            public function __construct(
                public readonly ClientResponse $response,
            ) {
                parent::__construct('forbidden');
            }
        };

        $classifier = new DefaultFailureClassifier();

        $this->assertFalse($classifier->shouldCount($exception));
    }

    /**
     * A configured classifier class with a required constructor
     * dependency is built by the container, as container resolution normally does.
     *
     * @return void
     */
    public function testClassifierWithDependencyResolvesFromContainer(): void
    {
        ContainerRegistry::setInstance(new Container());

        $breaker = $this->breakerFor('classifier-dep-service', [
            'failure_classifier' => ClassifierWithDependency::class,
        ]);

        $breaker->recordFailure(new RuntimeException('boom'));
        $this->assertSame(1, $breaker->getStats()['failures']);
    }

    /**
     * A container factory failure for a configured classifier alias
     * surfaces as a configuration error naming the configured id.
     *
     * @return void
     */
    public function testContainerFactoryFailureSurfacesAsInvalidArgument(): void
    {
        $container = new Container();
        $container->add('test-throwing-classifier', static function (): object {
            throw new RuntimeException('factory boom');
        });
        ContainerRegistry::setInstance($container);

        try {
            $this->breakerFor('throwing-factory-classifier-service', [
                'failure_classifier' => 'test-throwing-classifier',
            ]);
            $this->fail('Expected InvalidArgumentException.');
        } catch (InvalidArgumentException $invalidArgumentException) {
            $this->assertStringContainsString('test-throwing-classifier', $invalidArgumentException->getMessage());
            $this->assertStringContainsString('factory boom', $invalidArgumentException->getMessage());
        }
    }

    /**
     * A container-built classifier whose dependency cannot be
     * supplied in the required type surfaces as a configuration
     * error.
     *
     * @return void
     */
    public function testContainerBuiltDependencyMismatchSurfacesAsInvalidArgument(): void
    {
        $container = new Container();
        $container->add(NullLogger::class, static fn(): object => new stdClass());
        ContainerRegistry::setInstance($container);

        try {
            $this->breakerFor('mismatch-dependency-classifier-service', [
                'failure_classifier' => ClassifierWithDependency::class,
            ]);
            $this->fail('Expected InvalidArgumentException.');
        } catch (InvalidArgumentException $invalidArgumentException) {
            $this->assertStringContainsString(
                ClassifierWithDependency::class,
                $invalidArgumentException->getMessage(),
            );
        }
    }

    /**
     * A throwing `getResponse()` accessor must not break classification:
     * the public response property is the fallback.
     *
     * @return void
     */
    public function testThrowingGetResponseFallsBackToResponseProperty(): void
    {
        $response = new ClientResponse(['HTTP/1.1 403 Forbidden'], '');
        $exception = new class ($response) extends RuntimeException {
            /**
             * @param \Cake\Http\Client\Response $response Cake response
             */
            public function __construct(
                public readonly ClientResponse $response,
            ) {
                parent::__construct('forbidden');
            }

            /**
             * @return mixed
             */
            public function getResponse(): mixed
            {
                throw new RuntimeException('accessor down');
            }
        };

        $classifier = new DefaultFailureClassifier();

        $this->assertFalse($classifier->shouldCount($exception));
    }

    /**
     * A `getResponse()` carrying no status falls through to the
     * public response property status.
     *
     * @return void
     */
    public function testStatuslessGetResponseFallsBackToResponseProperty(): void
    {
        $response = new ClientResponse(['HTTP/1.1 403 Forbidden'], '');
        $exception = new class ($response) extends RuntimeException {
            /**
             * @param \Cake\Http\Client\Response $response Cake response
             */
            public function __construct(
                public readonly ClientResponse $response,
            ) {
                parent::__construct('forbidden');
            }

            /**
             * @return \stdClass
             */
            public function getResponse(): stdClass
            {
                return new stdClass();
            }
        };

        $classifier = new DefaultFailureClassifier();

        $this->assertFalse($classifier->shouldCount($exception));
    }

    /**
     * A response whose status accessor throws must not break
     * classification either: the failure counts (fail-closed) instead
     * of the exception escaping `shouldCount()`.
     *
     * @return void
     */
    public function testThrowingStatusAccessorCountsAsFailure(): void
    {
        $response = new class {
            /**
             * @return int
             */
            public function getStatusCode(): int
            {
                throw new RuntimeException('status accessor down');
            }
        };
        $exception = new class ('HTTP error', $response) extends RuntimeException {
            /**
             * @param string $message Error message
             * @param object $response HTTP response fixture
             */
            public function __construct(
                string $message,
                private readonly object $response,
            ) {
                parent::__construct($message);
            }

            /**
             * @return object
             */
            public function getResponse(): object
            {
                return $this->response;
            }
        };

        $classifier = new DefaultFailureClassifier();

        $this->assertTrue($classifier->shouldCount($exception));
    }

    /**
     * When `getStatusCode()` throws, classification falls through to
     * the `status()` accessor instead of giving up: a 429 exposed only
     * through the fallback shape still exempts the failure.
     *
     * @return void
     */
    public function testThrowingGetStatusCodeFallsThroughToStatus(): void
    {
        $response = new class {
            /**
             * @return int
             */
            public function getStatusCode(): int
            {
                throw new RuntimeException('primary accessor down');
            }

            /**
             * @return int
             */
            public function status(): int
            {
                return 429;
            }
        };
        $exception = new class ('HTTP error', $response) extends RuntimeException {
            /**
             * @param string $message Error message
             * @param object $response HTTP response fixture
             */
            public function __construct(
                string $message,
                private readonly object $response,
            ) {
                parent::__construct($message);
            }

            /**
             * @return object
             */
            public function getResponse(): object
            {
                return $this->response;
            }
        };

        $classifier = new DefaultFailureClassifier();

        $this->assertFalse($classifier->shouldCount($exception));
    }

    /**
     * A response exposing only a throwing `status()` accessor counts
     * as a failure (fail-closed) instead of escaping `shouldCount()`.
     *
     * @return void
     */
    public function testThrowingStatusOnlyAccessorCountsAsFailure(): void
    {
        $response = new class {
            /**
             * @return int
             */
            public function status(): int
            {
                throw new RuntimeException('status accessor down');
            }
        };
        $exception = new class ('HTTP error', $response) extends RuntimeException {
            /**
             * @param string $message Error message
             * @param object $response HTTP response fixture
             */
            public function __construct(
                string $message,
                private readonly object $response,
            ) {
                parent::__construct($message);
            }

            /**
             * @return object
             */
            public function getResponse(): object
            {
                return $this->response;
            }
        };

        $classifier = new DefaultFailureClassifier();

        $this->assertTrue($classifier->shouldCount($exception));
    }

    /**
     * A `getStatusCode()` returning null or a non-numeric value must
     * fall through to `status()`, not cast to 0 and count as failure.
     *
     * @return void
     */
    public function testNonNumericGetStatusCodeFallsThroughToStatus(): void
    {
        $classifier = new DefaultFailureClassifier();

        $nullResponse = new class {
            /**
             * @return int|null
             */
            public function getStatusCode(): ?int
            {
                return null;
            }

            /**
             * @return int
             */
            public function status(): int
            {
                return 429;
            }
        };
        $nullException = new class ('HTTP error', $nullResponse) extends RuntimeException {
            /**
             * @param string $message Error message
             * @param object $response HTTP response fixture
             */
            public function __construct(
                string $message,
                private readonly object $response,
            ) {
                parent::__construct($message);
            }

            /**
             * @return object
             */
            public function getResponse(): object
            {
                return $this->response;
            }
        };

        $this->assertFalse($classifier->shouldCount($nullException));

        $garbageResponse = new class {
            /**
             * @return string
             */
            public function getStatusCode(): string
            {
                return 'unknown';
            }

            /**
             * @return int
             */
            public function status(): int
            {
                return 401;
            }
        };
        $garbageException = new class ('HTTP error', $garbageResponse) extends RuntimeException {
            /**
             * @param string $message Error message
             * @param object $response HTTP response fixture
             */
            public function __construct(
                string $message,
                private readonly object $response,
            ) {
                parent::__construct($message);
            }

            /**
             * @return object
             */
            public function getResponse(): object
            {
                return $this->response;
            }
        };

        $this->assertFalse($classifier->shouldCount($garbageException));
    }
}

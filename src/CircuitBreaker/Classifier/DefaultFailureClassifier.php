<?php
declare(strict_types=1);

namespace Crustum\Queue\CircuitBreaker\Classifier;

use Crustum\Queue\CircuitBreaker\Contract\FailureClassifierInterface;
use Throwable;

/**
 * Default Failure Classifier
 *
 * Statuses 429/401/403 never count; everything else counts. Status
 * is read duck-typed from `getResponse()` or a public `response`
 * (`getStatusCode()`, then `status()`), so Cake, Guzzle/PSR-7 and
 * Symfony too-many-requests (by class name) exceptions all apply.
 * The previous chain is walked (max 10, outermost first response
 * wins); transport failures with no response count.
 */
class DefaultFailureClassifier implements FailureClassifierInterface
{
    /**
     * @var list<int> HTTP status codes that never count as failures
     */
    public const EXCLUDED_STATUS_CODES = [429, 401, 403];

    /**
     * Check whether the error counts as a breaker failure.
     *
     * @param \Throwable $exception
     * @return bool False for excluded HTTP statuses, true otherwise
     */
    public function shouldCount(Throwable $exception): bool
    {
        $status = $this->statusOf($exception);

        return $status === null || !in_array($status, self::EXCLUDED_STATUS_CODES, true);
    }

    /**
     * HTTP status carried by the exception or its cause chain, if any.
     *
     * @param \Throwable $exception
     * @return int|null
     */
    protected function statusOf(Throwable $exception): ?int
    {
        for ($current = $exception, $depth = 0; $current instanceof Throwable && $depth < 10; $current = $current->getPrevious(), $depth++) {
            if (is_a($current, 'Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException')) {
                return 429;
            }

            $status = $this->responseStatusOf($current);
            if ($status !== null) {
                return $status;
            }
        }

        return null;
    }

    /**
     * HTTP status carried directly by one exception, if it exposes a response.
     *
     * @param \Throwable $exception
     * @return int|null
     */
    protected function responseStatusOf(Throwable $exception): ?int
    {
        $responses = [];
        if (method_exists($exception, 'getResponse')) {
            try {
                $response = $exception->getResponse();
                if (is_object($response)) {
                    $responses[] = $response;
                }
            } catch (Throwable) {
            }
        }

        $propertyResponse = get_object_vars($exception)['response'] ?? null;
        if (is_object($propertyResponse) && $propertyResponse !== ($responses[0] ?? null)) {
            $responses[] = $propertyResponse;
        }

        foreach ($responses as $response) {
            $status = $this->statusFromResponse($response);
            if ($status !== null) {
                return $status;
            }
        }

        return null;
    }

    /**
     * HTTP status carried by one response object, if it exposes one.
     *
     * @param object $response Response object
     * @return int|null
     */
    protected function statusFromResponse(object $response): ?int
    {
        if (method_exists($response, 'getStatusCode')) {
            try {
                $statusCode = $response->getStatusCode();
                if (is_numeric($statusCode)) {
                    return (int)$statusCode;
                }
            } catch (Throwable) {
            }
        }

        if (method_exists($response, 'status')) {
            try {
                $status = $response->status();

                return is_numeric($status) ? (int)$status : null;
            } catch (Throwable) {
                return null;
            }
        }

        return null;
    }
}

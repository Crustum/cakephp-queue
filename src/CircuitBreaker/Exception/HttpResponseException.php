<?php
declare(strict_types=1);

namespace Crustum\Queue\CircuitBreaker\Exception;

use Crustum\Queue\Contract\RetryDelayAwareInterface;
use Crustum\Queue\Limiter\Time;
use DateTimeImmutable;
use DateTimeZone;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

/**
 * Http Response Exception
 *
 * Cake's Http Client never throws on 4xx/5xx, so jobs turn failed
 * responses into this exception via `throwIfFailed()`. The carried
 * response lets `DefaultFailureClassifier` apply its status rules.
 */
class HttpResponseException extends RuntimeException implements RetryDelayAwareInterface
{
    /**
     * @var int Maximum Retry-After delay (30 days) in seconds
     */
    public const MAX_RETRY_DELAY = 2592000;

    /**
     * @param \Psr\Http\Message\ResponseInterface $response HTTP response carried by this exception
     * @param string|null $message Exception message, defaults to the status line
     * @param \Throwable|null $previous Previous exception
     */
    public function __construct(
        public readonly ResponseInterface $response,
        ?string $message = null,
        ?Throwable $previous = null,
    ) {
        $statusCode = $response->getStatusCode();
        if ($message === null || $message === '') {
            $message = trim(sprintf('HTTP %d %s', $statusCode, $response->getReasonPhrase()));
        }

        parent::__construct($message, $statusCode, $previous);
    }

    /**
     * Build the exception from an HTTP response.
     *
     * @param \Psr\Http\Message\ResponseInterface $response
     * @param string|null $message
     * @param \Throwable|null $previous
     * @return static
     */
    public static function fromResponse(
        ResponseInterface $response,
        ?string $message = null,
        ?Throwable $previous = null,
    ): static {
        return new static($response, $message, $previous);
    }

    /**
     * Return the response when it succeeded (2xx/3xx), throw otherwise.
     *
     * @param \Psr\Http\Message\ResponseInterface $response
     * @return \Psr\Http\Message\ResponseInterface The same response, when successful
     * @throws static When the response status is not 2xx/3xx
     */
    public static function throwIfFailed(ResponseInterface $response): ResponseInterface
    {
        $isOk = method_exists($response, 'isOk')
            ? (bool)$response->isOk()
            : $response->getStatusCode() >= 200 && $response->getStatusCode() <= 399;

        if (!$isOk) {
            throw new static($response);
        }

        return $response;
    }

    /**
     * Get the carried HTTP response.
     *
     * @return \Psr\Http\Message\ResponseInterface
     */
    public function getResponse(): ResponseInterface
    {
        return $this->response;
    }

    /**
     * Get the carried HTTP status code.
     *
     * @return int
     */
    public function getStatusCode(): int
    {
        return $this->response->getStatusCode();
    }

    /**
     * Digits (optional `-`, max 9) are seconds, clamped 0..30 days;
     * longer is rejected (an `(int)` cast would overflow with a
     * warning). Strict HTTP dates (all three forms) with a matching
     * weekday convert to remaining seconds (past = 0); PHP silently
     * shifts a mismatched weekday, so only an exact reformat match
     * counts. Anything else, incl. duplicates, yields null. Uses
     * `Time::now()`.
     *
     * @return int|null Delay in seconds, or null when there is no preference
     */
    public function retryDelay(): ?int
    {
        $value = trim($this->response->getHeaderLine('Retry-After'));
        if ($value === '') {
            return null;
        }

        $digits = str_starts_with($value, '-') ? substr($value, 1) : $value;
        if ($digits !== '' && ctype_digit($digits)) {
            if (strlen($digits) > 9) {
                return null;
            }

            return min(self::MAX_RETRY_DELAY, max(0, (int)$value));
        }

        $timestamp = $this->httpDateTimestamp($value);
        if ($timestamp === null) {
            return null;
        }

        $now = Time::now();

        return $timestamp > $now ? min(self::MAX_RETRY_DELAY, $timestamp - $now) : 0;
    }

    /**
     * Parse a strict HTTP date, or null when the value matches no form.
     *
     * @param string $value
     * @return int|null Unix timestamp
     */
    protected function httpDateTimestamp(string $value): ?int
    {
        $gmt = new DateTimeZone('GMT');
        foreach (['D, d M Y H:i:s \G\M\T', 'l, d-M-y H:i:s \G\M\T', 'D M j H:i:s Y'] as $format) {
            $date = DateTimeImmutable::createFromFormat($format, $value, $gmt);
            if ($date === false) {
                continue;
            }

            $errors = DateTimeImmutable::getLastErrors();
            if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
                continue;
            }

            $reformatted = preg_replace('/\s+/', ' ', $date->format($format));
            $normalized = preg_replace('/\s+/', ' ', $value);
            if ($reformatted !== $normalized) {
                continue;
            }

            return $date->getTimestamp();
        }

        return null;
    }
}

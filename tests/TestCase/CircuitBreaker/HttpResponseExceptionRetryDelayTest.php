<?php
declare(strict_types=1);

namespace Crustum\Queue\Test\TestCase\CircuitBreaker;

use Cake\Http\Client\Response as ClientResponse;
use Cake\I18n\DateTime;
use Cake\TestSuite\TestCase;
use Crustum\Queue\CircuitBreaker\Exception\HttpResponseException;
use Crustum\Queue\Contract\RetryDelayAwareInterface;

/**
 * HttpResponseException Retry Delay Test Case
 */
class HttpResponseExceptionRetryDelayTest extends TestCase
{
    /**
     * @param string|null $retryAfter Header value, when present
     * @return \Crustum\Queue\CircuitBreaker\Exception\HttpResponseException
     */
    protected function exceptionWithRetryAfter(?string $retryAfter): HttpResponseException
    {
        $lines = ['HTTP/1.1 429 Too Many Requests'];
        if ($retryAfter !== null) {
            $lines[] = 'Retry-After: ' . $retryAfter;
        }

        return HttpResponseException::fromResponse(new ClientResponse($lines, ''));
    }

    /**
     * @return void
     */
    public function testSecondsHeaderReturnsInt(): void
    {
        $exception = $this->exceptionWithRetryAfter('120');

        $this->assertInstanceOf(RetryDelayAwareInterface::class, $exception);
        $this->assertSame(120, $exception->retryDelay());
    }

    /**
     * @return void
     */
    public function testHttpDateHeaderReturnsPositiveDiff(): void
    {
        $date = gmdate('D, d M Y H:i:s', time() + 120) . ' GMT';
        $exception = $this->exceptionWithRetryAfter($date);

        $delay = $exception->retryDelay();
        $this->assertNotNull($delay);
        $this->assertGreaterThanOrEqual(118, $delay);
        $this->assertLessThanOrEqual(120, $delay);
    }

    /**
     * @return void
     */
    public function testPastHttpDateReturnsZero(): void
    {
        $date = gmdate('D, d M Y H:i:s', time() - 60) . ' GMT';
        $exception = $this->exceptionWithRetryAfter($date);

        $this->assertSame(0, $exception->retryDelay());
    }

    /**
     * @return void
     */
    public function testMissingHeaderReturnsNull(): void
    {
        $exception = $this->exceptionWithRetryAfter(null);

        $this->assertNull($exception->retryDelay());
    }

    /**
     * @return void
     */
    public function testUnparseableHeaderReturnsNull(): void
    {
        $exception = $this->exceptionWithRetryAfter('not-a-date');

        $this->assertNull($exception->retryDelay());
    }

    /**
     * @return void
     */
    public function testNegativeSecondsClampToZero(): void
    {
        $exception = $this->exceptionWithRetryAfter('-5');

        $this->assertSame(0, $exception->retryDelay());
    }

    /**
     * `strtotime()`-parseable garbage is not an HTTP date and must not
     * become a delay.
     *
     * @return void
     */
    public function testSignedAndRelativeGarbageReturnsNull(): void
    {
        $this->assertNull($this->exceptionWithRetryAfter('+120')->retryDelay());
        $this->assertNull($this->exceptionWithRetryAfter('tomorrow')->retryDelay());
    }

    /**
     * HTTP-date diffs are computed against the frozen test clock
     * (`Time::now()`), not the real wall clock.
     *
     * @return void
     */
    public function testHttpDateUsesFrozenClock(): void
    {
        DateTime::setTestNow(new DateTime('2026-01-01 00:00:00'));

        try {
            $date = gmdate('D, d M Y H:i:s', strtotime('2026-01-01 00:00:00 UTC') + 120) . ' GMT';

            $this->assertSame(120, $this->exceptionWithRetryAfter($date)->retryDelay());
        } finally {
            DateTime::setTestNow();
        }
    }

    /**
     * An over-long digit string must not overflow the int cast
     * (huge delays with a PHP warning): it yields no preference.
     *
     * @return void
     */
    public function testOverflowingDigitsReturnNull(): void
    {
        $this->assertNull($this->exceptionWithRetryAfter('99999999999999999999999')->retryDelay());
    }

    /**
     * Digit delays are clamped to a sane maximum (30 days) so a
     * 9-digit value cannot park a job for decades.
     *
     * @return void
     */
    public function testDigitDelaysClampToThirtyDays(): void
    {
        $this->assertSame(2592000, $this->exceptionWithRetryAfter('999999999')->retryDelay());
        $this->assertSame(2592000, $this->exceptionWithRetryAfter('2592001')->retryDelay());
        $this->assertSame(2592000, $this->exceptionWithRetryAfter('2592000')->retryDelay());
        $this->assertSame(120, $this->exceptionWithRetryAfter('120')->retryDelay());
    }

    /**
     * A far-future HTTP-date is clamped to the same maximum as
     * digit values, instead of parking a job for decades.
     *
     * @return void
     */
    public function testFarFutureHttpDateClampsToMaximum(): void
    {
        DateTime::setTestNow(new DateTime('2026-01-01 00:00:00'));

        try {
            $timestamp = strtotime('2126-01-01 00:00:00 UTC');
            $this->assertNotFalse($timestamp);
            $date = gmdate('D, d M Y H:i:s', $timestamp) . ' GMT';

            $this->assertSame(
                HttpResponseException::MAX_RETRY_DELAY,
                $this->exceptionWithRetryAfter($date)->retryDelay(),
            );
        } finally {
            DateTime::setTestNow();
        }
    }

    /**
     * A weekday token that disagrees with the calendar date is
     * rejected (null) instead of shifting the date by up to six
     * days; only the correct weekday for 2026-01-01 (Thursday)
     * yields the intended delay, for every wrong weekday.
     *
     * @return void
     */
    public function testWrongWeekdayHttpDateReturnsNullForEveryOffset(): void
    {
        DateTime::setTestNow(new DateTime('2026-01-01 00:00:00'));

        try {
            $this->assertSame(120, $this->exceptionWithRetryAfter('Thu, 01 Jan 2026 00:02:00 GMT')->retryDelay());
            foreach (['Fri', 'Sat', 'Sun', 'Mon', 'Tue', 'Wed'] as $weekday) {
                $this->assertNull(
                    $this->exceptionWithRetryAfter($weekday . ', 01 Jan 2026 00:02:00 GMT')->retryDelay(),
                    $weekday,
                );
            }
        } finally {
            DateTime::setTestNow();
        }
    }

    /**
     * Digit boundaries: 9 digits clamp, 10 digits (positive or
     * negative) reject as null, and a 9-digit negative clamps to 0.
     *
     * @return void
     */
    public function testRetryAfterDigitBoundaries(): void
    {
        $this->assertSame(2592000, $this->exceptionWithRetryAfter('999999999')->retryDelay());
        $this->assertNull($this->exceptionWithRetryAfter('1000000000')->retryDelay());
        $this->assertNull($this->exceptionWithRetryAfter('-9999999999')->retryDelay());
        $this->assertSame(0, $this->exceptionWithRetryAfter('-999999999')->retryDelay());
    }

    /**
     * Lowercase `gmt`, an impossible calendar date, and duplicate
     * `Retry-After` headers are not valid single HTTP dates: null.
     *
     * @return void
     */
    public function testLowercaseGmtInvalidDateAndDuplicatesReturnNull(): void
    {
        DateTime::setTestNow(new DateTime('2026-01-01 00:00:00'));

        try {
            $this->assertNull($this->exceptionWithRetryAfter('Thu, 01 Jan 2026 00:02:00 gmt')->retryDelay());
            $this->assertNull($this->exceptionWithRetryAfter('Thu, 30 Feb 2026 00:02:00 GMT')->retryDelay());

            $duplicate = HttpResponseException::fromResponse(new ClientResponse([
                'HTTP/1.1 429 Too Many Requests',
                'Retry-After: 120',
                'Retry-After: 120',
            ], ''));
            $this->assertNull($duplicate->retryDelay());
        } finally {
            DateTime::setTestNow();
        }
    }

    /**
     * The obsolete RFC 850 and asctime HTTP-date forms parse against
     * the frozen clock, like IMF-fixdate.
     *
     * @return void
     */
    public function testRfc850AndAsctimeHttpDatesUseFrozenClock(): void
    {
        DateTime::setTestNow(new DateTime('1994-11-06 08:49:00'));

        try {
            $this->assertSame(37, $this->exceptionWithRetryAfter('Sunday, 06-Nov-94 08:49:37 GMT')->retryDelay());
            $this->assertSame(37, $this->exceptionWithRetryAfter('Sun Nov  6 08:49:37 1994')->retryDelay());
            $this->assertSame(37, $this->exceptionWithRetryAfter('Sun Nov 6 08:49:37 1994')->retryDelay());
        } finally {
            DateTime::setTestNow();
        }
    }
}

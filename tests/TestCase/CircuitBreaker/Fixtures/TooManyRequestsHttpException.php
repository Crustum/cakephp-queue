<?php
declare(strict_types=1);

namespace Symfony\Component\HttpKernel\Exception;

use RuntimeException;

/**
 * Stand-in for the Symfony HttpKernel too-many-requests exception, which
 * is not a dependency of this plugin. Loaded explicitly by the classifier
 * tests so the class-name branch of the classifier can be exercised.
 */
class TooManyRequestsHttpException extends RuntimeException
{
}

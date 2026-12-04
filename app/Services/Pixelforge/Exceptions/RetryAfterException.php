<?php

namespace App\Services\Pixelforge\Exceptions;

use Throwable;

/**
 * Errors that arrive with a Retry-After header, in seconds.
 */
abstract class RetryAfterException extends PixelforgeException
{
    /**
     * @param  array<string, list<string>>  $errors
     */
    public function __construct(
        string $message,
        ?int $status = null,
        ?string $errorType = null,
        ?string $errorCode = null,
        ?string $param = null,
        array $errors = [],
        ?Throwable $previous = null,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message, $status, $errorType, $errorCode, $param, $errors, $previous);
    }
}

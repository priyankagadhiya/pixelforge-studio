<?php

namespace App\Services\Pixelforge\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Base for everything the Pixelforge client throws.
 */
abstract class PixelforgeException extends RuntimeException
{
    /**
     * @param  array<string, list<string>>  $errors
     */
    public function __construct(
        string $message,
        public readonly ?int $status = null,
        public readonly ?string $errorType = null,
        public readonly ?string $errorCode = null,
        public readonly ?string $param = null,
        public readonly array $errors = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $status ?? 0, $previous);
    }
}

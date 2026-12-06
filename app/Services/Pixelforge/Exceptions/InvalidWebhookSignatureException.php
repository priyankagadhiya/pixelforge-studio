<?php

namespace App\Services\Pixelforge\Exceptions;

use RuntimeException;

/**
 * A webhook whose Pixelforge-Signature header could not be trusted. The message
 * names the reason only; it never contains the secret, the signature or the body.
 */
final class InvalidWebhookSignatureException extends RuntimeException
{
    public static function missing(): self
    {
        return new self('Missing Pixelforge-Signature header.');
    }

    public static function malformed(): self
    {
        return new self('Malformed Pixelforge-Signature header.');
    }

    public static function mismatch(): self
    {
        return new self('Pixelforge signature does not match.');
    }

    public static function outsideTolerance(int $skew): self
    {
        return new self("Pixelforge signature timestamp is {$skew}s away from now.");
    }
}

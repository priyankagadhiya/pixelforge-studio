<?php

namespace App\Services\Pixelforge\Data;

use InvalidArgumentException;

final class DecimalMoney
{
    /**
     * Convert an exact decimal dollar string (e.g. "0.046125000") to integer
     * nanodollars without going through a float.
     */
    public static function toNanodollars(string $dollars): int
    {
        if (! preg_match('/^(\d+)(?:\.(\d{1,9}))?$/', $dollars, $matches)) {
            throw new InvalidArgumentException("Invalid dollar amount [{$dollars}].");
        }

        $fraction = str_pad($matches[2] ?? '', 9, '0');

        return (int) $matches[1] * 1_000_000_000 + (int) $fraction;
    }
}

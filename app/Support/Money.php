<?php

namespace App\Support;

use InvalidArgumentException;
use OverflowException;
use UnderflowException;

/**
 * A non-negative US dollar amount held as integer nanodollars (1 USD = 1,000,000,000).
 *
 * Decimal strings are parsed and formatted by string handling only; no value
 * ever passes through a float.
 */
final readonly class Money
{
    public const int NANODOLLARS_PER_DOLLAR = 1_000_000_000;

    private const int SCALE = 9;

    private function __construct(public int $nanodollars) {}

    public static function zero(): self
    {
        return new self(0);
    }

    public static function ofNanodollars(int $nanodollars): self
    {
        if ($nanodollars < 0) {
            throw new InvalidArgumentException("Money cannot be negative [{$nanodollars}].");
        }

        return new self($nanodollars);
    }

    /**
     * Parse an exact decimal dollar string such as "0.046125000" or "12.50".
     *
     * Accepts digits with an optional fraction of 1 to 9 digits. Rejects signs,
     * exponents, separators, whitespace, more than nine decimals and values
     * that do not fit in an integer number of nanodollars.
     */
    public static function fromDecimal(string $dollars): self
    {
        if (! preg_match('/^(\d+)(?:\.(\d{1,9}))?\z/', $dollars, $matches)) {
            throw new InvalidArgumentException("Invalid dollar amount [{$dollars}].");
        }

        $whole = ltrim($matches[1], '0');
        $fraction = (int) str_pad($matches[2] ?? '', self::SCALE, '0');

        if (strlen($whole) > 10) {
            throw new InvalidArgumentException("Dollar amount is too large [{$dollars}].");
        }

        if ((int) $whole > intdiv(PHP_INT_MAX - $fraction, self::NANODOLLARS_PER_DOLLAR)) {
            throw new InvalidArgumentException("Dollar amount is too large [{$dollars}].");
        }

        return new self((int) $whole * self::NANODOLLARS_PER_DOLLAR + $fraction);
    }

    /**
     * The amount as an exact nine-decimal string, the format the API uses ("0.169080000").
     */
    public function toDecimal(): string
    {
        $whole = intdiv($this->nanodollars, self::NANODOLLARS_PER_DOLLAR);
        $fraction = $this->nanodollars % self::NANODOLLARS_PER_DOLLAR;

        return $whole.'.'.str_pad((string) $fraction, self::SCALE, '0', STR_PAD_LEFT);
    }

    /**
     * The amount for display ("$1,234.50", "$0.373875"): thousands separators,
     * trailing zeros dropped but never fewer than two decimals, nothing rounded.
     */
    public function format(): string
    {
        return self::render((string) $this->nanodollars);
    }

    /**
     * A signed amount for display, such as a margin or a difference ("-$0.25", "$0.00").
     * Money itself is never negative, so this works on raw nanodollars. The digits are
     * handled as a string, so PHP_INT_MIN cannot overflow the way abs() would.
     * With $explicitPlus a positive amount is shown as "+$0.25".
     */
    public static function formatSigned(int $nanodollars, bool $explicitPlus = false): string
    {
        $formatted = self::render(ltrim((string) $nanodollars, '-'));

        return match (true) {
            $nanodollars < 0 => '-'.$formatted,
            $nanodollars > 0 && $explicitPlus => '+'.$formatted,
            default => $formatted,
        };
    }

    /**
     * @param  string  $digits  a non-negative integer number of nanodollars
     */
    private static function render(string $digits): string
    {
        $digits = str_pad($digits, self::SCALE + 1, '0', STR_PAD_LEFT);
        $whole = substr($digits, 0, -self::SCALE);
        $fraction = str_pad(rtrim(substr($digits, -self::SCALE), '0'), 2, '0');

        return '$'.number_format((int) $whole).'.'.$fraction;
    }

    public function plus(self $other): self
    {
        if ($other->nanodollars > PHP_INT_MAX - $this->nanodollars) {
            throw new OverflowException('Money addition overflowed.');
        }

        return new self($this->nanodollars + $other->nanodollars);
    }

    public function minus(self $other): self
    {
        if ($other->nanodollars > $this->nanodollars) {
            throw new UnderflowException('Money subtraction would go below zero.');
        }

        return new self($this->nanodollars - $other->nanodollars);
    }

    public function isZero(): bool
    {
        return $this->nanodollars === 0;
    }

    public function equals(self $other): bool
    {
        return $this->nanodollars === $other->nanodollars;
    }
}

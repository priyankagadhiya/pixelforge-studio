<?php

use App\Support\Money;

it('parses decimal dollar strings to nanodollars without floats', function (string $dollars, int $nano) {
    expect(Money::fromDecimal($dollars)->nanodollars)->toBe($nano);
})->with([
    'docs maximum cost' => ['0.373875000', 373_875_000],
    'docs usage total' => ['0.169080000', 169_080_000],
    'docs money example' => ['0.046125000', 46_125_000],
    'zero' => ['0.000000000', 0],
    'bare zero' => ['0', 0],
    'whole dollars' => ['1', 1_000_000_000],
    'short fraction' => ['2.5', 2_500_000_000],
    'rate' => ['12.50', 12_500_000_000],
    'one nanodollar' => ['0.000000001', 1],
    'one token at $1 per 1M' => ['0.000001', 1_000],
    'leading zeros' => ['007.10', 7_100_000_000],
    'large' => ['1000000.123456789', 1_000_000_123_456_789],
    'largest representable' => ['9223372036.854775807', PHP_INT_MAX],
]);

it('rejects invalid or over-precise dollar strings', function (string $dollars) {
    Money::fromDecimal($dollars);
})->throws(InvalidArgumentException::class)->with([
    'ten decimals' => ['1.0000000001'],
    'sub-nanodollar' => ['0.0000000001'],
    'empty' => [''],
    'negative' => ['-1.00'],
    'plus sign' => ['+1.00'],
    'no whole part' => ['.5'],
    'trailing dot' => ['5.'],
    'exponent' => ['1e3'],
    'thousands separator' => ['1,000.00'],
    'comma decimal' => ['1,50'],
    'leading space' => [' 1.00'],
    'trailing newline' => ["1.00\n"],
    'dollar sign' => ['$1.00'],
    'text' => ['abc'],
    'one past the largest' => ['9223372036.854775808'],
    'far too large' => ['99999999999999999999'],
]);

it('formats nanodollars as an exact nine-decimal string', function (int $nano, string $decimal) {
    expect(Money::ofNanodollars($nano)->toDecimal())->toBe($decimal);
})->with([
    [0, '0.000000000'],
    [1, '0.000000001'],
    [169_080_000, '0.169080000'],
    [373_875_000, '0.373875000'],
    [12_500_000_000, '12.500000000'],
    [PHP_INT_MAX, '9223372036.854775807'],
]);

it('round-trips decimal strings exactly', function (string $decimal) {
    expect(Money::fromDecimal($decimal)->toDecimal())->toBe($decimal);
})->with(['0.000000000', '0.000000001', '0.169080000', '0.373875000', '9223372036.854775807']);

it('formats nanodollars for display without rounding', function (int $nano, string $display) {
    expect(Money::ofNanodollars($nano)->format())->toBe($display);
})->with([
    [0, '$0.00'],
    [1, '$0.000000001'],
    [373_875_000, '$0.373875'],
    [169_080_000, '$0.16908'],
    [500_000_000, '$0.50'],
    [12_500_000_000, '$12.50'],
    [1_234_500_000_000, '$1,234.50'],
]);

it('adds and subtracts', function () {
    $a = Money::fromDecimal('0.373875');
    $b = Money::fromDecimal('0.169080000');

    expect($a->plus($b)->toDecimal())->toBe('0.542955000')
        ->and($a->minus($b)->toDecimal())->toBe('0.204795000')
        ->and($a->minus($a)->isZero())->toBeTrue()
        ->and($a->plus(Money::zero())->equals($a))->toBeTrue();
});

it('is immutable', function () {
    $a = Money::ofNanodollars(10);
    $a->plus(Money::ofNanodollars(5));

    expect($a->nanodollars)->toBe(10);
});

it('rejects negative nanodollars', function () {
    Money::ofNanodollars(-1);
})->throws(InvalidArgumentException::class);

it('refuses to subtract below zero', function () {
    Money::ofNanodollars(1)->minus(Money::ofNanodollars(2));
})->throws(UnderflowException::class);

it('refuses to overflow on addition', function () {
    Money::ofNanodollars(PHP_INT_MAX)->plus(Money::ofNanodollars(1));
})->throws(OverflowException::class);

describe('formatSigned', function () {
    it('shows a minus sign for a negative amount', function () {
        expect(Money::formatSigned(-250_000_000))->toBe('-$0.25')
            ->and(Money::formatSigned(-1))->toBe('-$0.000000001')
            ->and(Money::formatSigned(-1_234_500_000_000))->toBe('-$1,234.50');
    });

    it('shows zero without a sign', function () {
        expect(Money::formatSigned(0))->toBe('$0.00')
            ->and(Money::formatSigned(0, explicitPlus: true))->toBe('$0.00');
    });

    it('formats a positive amount like Money::format, with a plus on request', function () {
        expect(Money::formatSigned(373_875_000))->toBe(Money::ofNanodollars(373_875_000)->format())
            ->and(Money::formatSigned(373_875_000, explicitPlus: true))->toBe('+$0.373875');
    });

    it('does not overflow at the ends of the integer range', function () {
        expect(Money::formatSigned(PHP_INT_MIN))->toBe('-$9,223,372,036.854775808')
            ->and(Money::formatSigned(PHP_INT_MAX))->toBe('$9,223,372,036.854775807');
    });
});

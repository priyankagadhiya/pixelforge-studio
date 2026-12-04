<?php

use App\Billing\PriceCalculator;
use App\Services\Pixelforge\Data\TokenRates;
use App\Services\Pixelforge\Data\TokenUsage;
use App\Support\Money;

function priceUsage(int $text = 0, int $image = 0, int $output = 0, int $reasoning = 0): TokenUsage
{
    return new TokenUsage($text, $image, $output, $reasoning, $text + $image + $output + $reasoning);
}

function priceRates(string $text = '5.00', string $image = '10.00', string $output = '40.00', string $reasoning = '12.50'): TokenRates
{
    return new TokenRates($text, $image, $output, $reasoning);
}

it('reproduces the docs maximum generation cost', function () {
    // high, 1536x1024, 400-char prompt (+15%), 2 reference images, maximum reasoning.
    $cost = (new PriceCalculator)->providerCost(priceUsage(text: 115, image: 1_530, output: 6_450, reasoning: 8_000), priceRates());

    expect($cost->toDecimal())->toBe('0.373875000')
        ->and($cost->format())->toBe('$0.373875');
});

it('reproduces each line of the docs maximum generation cost', function (TokenUsage $usage, string $expected) {
    expect((new PriceCalculator)->providerCost($usage, priceRates())->toDecimal())->toBe($expected);
})->with([
    'input text' => [priceUsage(text: 115), '0.000575000'],
    'input image' => [priceUsage(image: 1_530), '0.015300000'],
    'output' => [priceUsage(output: 6_450), '0.258000000'],
    'reasoning' => [priceUsage(reasoning: 8_000), '0.100000000'],
]);

it('reproduces the docs usage report cost', function () {
    $cost = (new PriceCalculator)->providerCost(priceUsage(text: 41, output: 3_300, reasoning: 2_950), priceRates());

    expect($cost->toDecimal())->toBe('0.169080000')
        ->and($cost->equals(Money::fromDecimal('0.169080000')))->toBeTrue();
});

it('prices one token at $1 per 1M as $0.000001', function () {
    expect((new PriceCalculator)->providerCost(priceUsage(text: 1), priceRates(text: '1.00'))->nanodollars)->toBe(1_000);
});

it('prices zero usage at zero', function () {
    expect((new PriceCalculator)->providerCost(priceUsage(), priceRates())->isZero())->toBeTrue();
});

it('sums lines before dividing so no line is rounded', function () {
    // Each line alone is half a nanodollar; together they are exactly one.
    $rates = priceRates(text: '0.0005', image: '0.0005');

    expect((new PriceCalculator)->providerCost(priceUsage(text: 1, image: 1), $rates)->nanodollars)->toBe(1);
});

it('rejects a provider cost that is not a whole nanodollar', function () {
    (new PriceCalculator)->providerCost(priceUsage(text: 1), priceRates(text: '0.0005'));
})->throws(InvalidArgumentException::class);

it('rejects negative token counts', function () {
    (new PriceCalculator)->providerCost(priceUsage(text: -1), priceRates());
})->throws(InvalidArgumentException::class);

it('rejects malformed rates', function () {
    (new PriceCalculator)->providerCost(priceUsage(text: 1), priceRates(text: '5.0000000001'));
})->throws(InvalidArgumentException::class);

it('refuses to overflow when pricing usage', function () {
    (new PriceCalculator)->providerCost(priceUsage(output: PHP_INT_MAX), priceRates());
})->throws(OverflowException::class);

it('charges the docs examples plus exactly 25%', function (string $cost, string $markup, string $charge) {
    $calculator = new PriceCalculator;
    $cost = Money::fromDecimal($cost);

    expect($calculator->markup($cost)->toDecimal())->toBe($markup)
        ->and($calculator->charge($cost)->toDecimal())->toBe($charge);
})->with([
    'maximum generation' => ['0.373875000', '0.093468750', '0.467343750'],
    'usage report' => ['0.169080000', '0.042270000', '0.211350000'],
]);

it('charges nothing for a zero cost', function () {
    expect((new PriceCalculator)->charge(Money::zero())->isZero())->toBeTrue();
});

it('rounds a fractional markup up to the next nanodollar', function (int $cost, int $charge) {
    expect((new PriceCalculator)->charge(Money::ofNanodollars($cost))->nanodollars)->toBe($charge);
})->with([
    '1 → 1.25' => [1, 2],
    '2 → 2.5' => [2, 3],
    '3 → 3.75' => [3, 4],
    '4 → 5 exact' => [4, 5],
    '5 → 6.25' => [5, 7],
    '99 → 123.75' => [99, 124],
    '100 → 125 exact' => [100, 125],
    '101 → 126.25' => [101, 127],
    '103 → 128.75' => [103, 129],
    'one token at $1 per 1M' => [1_000, 1_250],
]);

it('never undercharges and never overcharges by a nanodollar or more', function () {
    $calculator = new PriceCalculator;

    foreach ([...range(0, 1_000), 999_999_999, 1_000_000_001, 123_456_789_012] as $cost) {
        $charge = $calculator->charge(Money::ofNanodollars($cost))->nanodollars;

        // charge >= cost × 1.25 and charge - cost × 1.25 < 1, in quarters of a nanodollar.
        expect($charge * 4 - $cost * 5)->toBeGreaterThanOrEqual(0)->toBeLessThan(4);
    }
});

it('charges large amounts exactly', function () {
    $calculator = new PriceCalculator;

    expect($calculator->charge(Money::fromDecimal('1000000.000000001'))->toDecimal())->toBe('1250000.000000002')
        ->and($calculator->charge(Money::fromDecimal('7378697629.483820644'))->nanodollars)->toBe(PHP_INT_MAX - 2);
});

it('refuses to overflow when charging', function () {
    (new PriceCalculator)->charge(Money::ofNanodollars(PHP_INT_MAX));
})->throws(OverflowException::class);

<?php

namespace App\Billing;

use App\Services\Pixelforge\Data\TokenRates;
use App\Services\Pixelforge\Data\TokenUsage;
use App\Support\Money;
use InvalidArgumentException;
use OverflowException;

/**
 * Prices generations in integer nanodollars.
 *
 * The Pixelforge cost is exact: tokens × rate (USD per 1M tokens), never rounded.
 * The customer charge is that cost plus a 25% markup. When the markup is not a
 * whole nanodollar (cost not a multiple of 4 nanodollars) it is rounded up to
 * the next nanodollar, so a customer is never charged less than cost + 25% and
 * never more than 1 nanodollar above it.
 */
final class PriceCalculator
{
    public const int MARKUP_PERCENT = 25;

    private const int TOKENS_PER_RATE_UNIT = 1_000_000;

    /**
     * What Pixelforge charges for the given token usage at the given rates.
     */
    public function providerCost(TokenUsage $usage, TokenRates $rates): Money
    {
        $lines = [
            [$usage->inputTextTokens, $rates->inputTextTokens],
            [$usage->inputImageTokens, $rates->inputImageTokens],
            [$usage->outputTokens, $rates->outputTokens],
            [$usage->reasoningTokens, $rates->reasoningTokens],
        ];

        // Sum tokens × nanodollars-per-1M first and divide once, so no line is rounded.
        $total = 0;

        foreach ($lines as [$tokens, $rate]) {
            if ($tokens < 0) {
                throw new InvalidArgumentException("Token count cannot be negative [{$tokens}].");
            }

            $ratePerMillion = Money::fromDecimal($rate)->nanodollars;

            if ($ratePerMillion !== 0 && $tokens > intdiv(PHP_INT_MAX - $total, $ratePerMillion)) {
                throw new OverflowException('Provider cost overflowed.');
            }

            $total += $tokens * $ratePerMillion;
        }

        if ($total % self::TOKENS_PER_RATE_UNIT !== 0) {
            throw new InvalidArgumentException('Provider cost is not a whole number of nanodollars.');
        }

        return Money::ofNanodollars(intdiv($total, self::TOKENS_PER_RATE_UNIT));
    }

    /**
     * The 25% markup on a provider cost, rounded up to a whole nanodollar.
     */
    public function markup(Money $cost): Money
    {
        // Split the cost so cost × 25 cannot overflow: (100q + r) × 25 / 100 = 25q + 25r / 100.
        $hundreds = intdiv($cost->nanodollars, 100);
        $remainder = $cost->nanodollars % 100;

        $markup = $hundreds * self::MARKUP_PERCENT
            + intdiv($remainder * self::MARKUP_PERCENT + 99, 100);

        return Money::ofNanodollars($markup);
    }

    /**
     * What the customer pays: provider cost plus the markup.
     */
    public function charge(Money $cost): Money
    {
        return $cost->plus($this->markup($cost));
    }
}

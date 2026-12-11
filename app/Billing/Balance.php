<?php

namespace App\Billing;

use App\Support\Money;

/**
 * A user's two stored figures, in signed nanodollars. The balance is negative only
 * when a charge came in above the estimate that was held for it.
 */
final readonly class Balance
{
    public function __construct(public int $balance, public int $held) {}

    /**
     * What a new generation may be held against: balance minus open holds.
     */
    public function available(): int
    {
        return $this->balance - $this->held;
    }

    public function isOwed(): bool
    {
        return $this->balance < 0;
    }

    /**
     * "$0.078321875", or "-$0.01" when negative. Money itself is never negative.
     */
    public static function format(int $nanodollars): string
    {
        $money = Money::ofNanodollars(abs($nanodollars))->format();

        return $nanodollars < 0 ? '-'.$money : $money;
    }
}

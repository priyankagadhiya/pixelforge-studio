<?php

namespace App\Billing;

use App\Support\Money;

/**
 * The amounts in config/billing.php as Money. The config holds exact decimal strings.
 */
final class BillingSettings
{
    public function startingBalance(): Money
    {
        return Money::fromDecimal((string) config('billing.starting_balance'));
    }

    /**
     * @return list<Money>
     */
    public function packs(): array
    {
        /** @var list<string> $packs */
        $packs = config('billing.purchase.packs');

        return array_map(Money::fromDecimal(...), $packs);
    }

    public function dailyPurchaseCap(): Money
    {
        return Money::fromDecimal((string) config('billing.purchase.daily_cap'));
    }

    public function purchaseWindowHours(): int
    {
        return (int) config('billing.purchase.window_hours');
    }
}

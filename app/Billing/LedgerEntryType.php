<?php

namespace App\Billing;

/**
 * What a ledger entry is. The sign of its stored amount follows from the type, so
 * a caller always passes a positive Money and never picks a sign.
 */
enum LedgerEntryType: string
{
    case Grant = 'grant';
    case Purchase = 'purchase';
    case Hold = 'hold';
    case HoldRelease = 'hold_release';
    case Charge = 'charge';

    /**
     * +1 for entries that add to the stored amount, -1 for those that subtract.
     */
    public function sign(): int
    {
        return match ($this) {
            self::Grant, self::Purchase, self::HoldRelease => 1,
            self::Hold, self::Charge => -1,
        };
    }

    /**
     * Whether the entry moves the balance. Holds and releases only move the held amount.
     */
    public function movesBalance(): bool
    {
        return match ($this) {
            self::Grant, self::Purchase, self::Charge => true,
            self::Hold, self::HoldRelease => false,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Grant => __('Starting credit'),
            self::Purchase => __('Demo credit'),
            self::Hold => __('Reserved for a generation'),
            self::HoldRelease => __('Reservation released'),
            self::Charge => __('Generation charge'),
        };
    }
}

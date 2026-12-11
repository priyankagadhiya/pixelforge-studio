<?php

namespace App\Billing;

use App\Http\Requests\StoreGenerationRequest;
use App\Models\User;
use App\Services\Pixelforge\Enums\GenerationQuality;
use App\Services\Pixelforge\Enums\GenerationSize;
use App\Support\Money;

/**
 * What the pages show about a user's credit. Every amount is a formatted string and
 * every comparison is done here, so the browser never handles money.
 */
final class CreditSummary
{
    public function __construct(
        private readonly Ledger $ledger,
        private readonly EstimateCharge $estimates,
        private readonly BillingSettings $settings,
    ) {}

    /**
     * @return array{balance: string, available: string, owed: bool}
     */
    public function figures(User $user): array
    {
        $balance = $this->ledger->balanceOf($user);

        return [
            'balance' => Balance::format($balance->balance),
            'available' => Balance::format($balance->available()),
            'owed' => $balance->isOwed(),
        ];
    }

    /**
     * The estimated charge and whether it fits, for every size, quality and number of
     * reference images: estimates[size][quality][references].
     *
     * @return array{balance: string, available: string, owed: bool, estimates: array<string, array<string, list<array{charge: string, affordable: bool}>>>}
     */
    public function forGeneratePage(User $user): array
    {
        $available = $this->ledger->balanceOf($user)->available();
        $estimates = [];

        foreach (GenerationSize::cases() as $size) {
            foreach (GenerationQuality::cases() as $quality) {
                for ($references = 0; $references <= StoreGenerationRequest::REFERENCE_IMAGES_MAX; $references++) {
                    $charge = $this->estimates->charge($size, $quality, $references);

                    $estimates[$size->value][$quality->value][] = [
                        'charge' => $charge->format(),
                        'affordable' => $charge->nanodollars <= $available,
                    ];
                }
            }
        }

        return [...$this->figures($user), 'estimates' => $estimates];
    }

    /**
     * @return list<array{amount: string, label: string, affordable: bool}>
     */
    public function packs(User $user, Money $purchasable): array
    {
        return array_map(fn (Money $pack): array => [
            'amount' => $pack->toDecimal(),
            'label' => $pack->format(),
            'affordable' => $pack->nanodollars <= $purchasable->nanodollars,
        ], $this->settings->packs());
    }
}

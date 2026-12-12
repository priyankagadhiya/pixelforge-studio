<?php

namespace App\Billing;

use App\Models\Generation;
use App\Services\Pixelforge\Enums\GenerationStatus;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use OverflowException;
use Throwable;

/**
 * Bills generations: provider cost + 25% markup, in integer nanodollars.
 *
 * Meant to run inside the webhook job's transaction with the generation row
 * locked. Every write is also a conditional update that only matches while the
 * row has the expected status and charged_at is null, so a stale copy of the
 * model or a caller without the lock still cannot charge a generation twice or
 * charge one that is not succeeded.
 *
 * The charge also lands in the user's ledger, and the hold made at submit (if there
 * is one) is released, in the same transaction as the amounts. A generation without a
 * hold is charged all the same.
 *
 * Pricing errors are caught here and never rethrown, so the status change they
 * follow still commits. Anything else (a database error) propagates and rolls
 * the caller's transaction back.
 */
final class ChargeGeneration
{
    public function __construct(private readonly PriceCalculator $calculator, private readonly Ledger $ledger) {}

    /**
     * Charge a generation that has just moved to succeeded.
     *
     * Returns whether it was charged now. When the cost cannot be worked out the
     * generation is not charged and not marked free: the amounts stay null and
     * the failure is logged and stored in pricing_failed_at / pricing_error.
     * A later successful charge clears those two columns in the same write.
     */
    public function handle(Generation $generation): bool
    {
        if ($generation->charged_at !== null || $generation->status !== GenerationStatus::Succeeded) {
            return false;
        }

        try {
            [$cost, $markup, $charge] = $this->price($generation);
        } catch (InvalidArgumentException|OverflowException $e) {
            $this->recordPricingFailure($generation, GenerationStatus::Succeeded, $e);

            return false;
        }

        // The amounts, the ledger charge and the release of the hold commit together or not at all.
        $charged = DB::transaction(function () use ($generation, $cost, $markup, $charge): bool {
            $written = $this->writeUncharged($generation, GenerationStatus::Succeeded, [
                'provider_cost_nanodollars' => $cost->nanodollars,
                'markup_nanodollars' => $markup->nanodollars,
                'charge_nanodollars' => $charge->nanodollars,
                'charged_at' => now(),
                'pricing_failed_at' => null,
                'pricing_error' => null,
            ]);

            if ($written) {
                $this->ledger->charge($generation, $charge);
            }

            return $written;
        });

        if (! $charged) {
            Log::warning('Generation was already charged; not charging it again.', ['generation_id' => $generation->id]);

            return false;
        }

        Log::info('Charged generation.', [
            'generation_id' => $generation->id,
            'provider_cost' => $cost->toDecimal(),
            'markup' => $markup->toDecimal(),
            'charge' => $charge->toDecimal(),
        ]);

        return true;
    }

    /**
     * What a generation would be charged, from its stored usage and rates. Writes nothing.
     *
     * @return array{Money, Money, Money} provider cost, markup, charge
     *
     * @throws InvalidArgumentException when usage or rates are missing or give a fractional nanodollar
     * @throws OverflowException when an amount does not fit in an integer
     */
    public function price(Generation $generation): array
    {
        $cost = $this->providerCost($generation);
        $markup = $this->calculator->markup($cost);

        return [$cost, $markup, $cost->plus($markup)];
    }

    /**
     * Store what Pixelforge billed us for a generation we had already failed.
     * The user is never charged for it, so only the provider cost is written,
     * and only once: a cost already stored is never replaced. A successful write
     * also clears an earlier pricing failure, like handle() does.
     */
    public function recordUnbilledLoss(Generation $generation): void
    {
        if ($generation->status !== GenerationStatus::Failed || $generation->provider_cost_nanodollars !== null) {
            return;
        }

        try {
            $cost = $this->providerCost($generation);
        } catch (InvalidArgumentException|OverflowException $e) {
            $this->recordPricingFailure($generation, GenerationStatus::Failed, $e);

            return;
        }

        $this->writeUncharged($generation, GenerationStatus::Failed, [
            'provider_cost_nanodollars' => $cost->nanodollars,
            'pricing_failed_at' => null,
            'pricing_error' => null,
        ], costless: true);
    }

    /**
     * @throws InvalidArgumentException when usage or rates are missing or give a fractional nanodollar
     * @throws OverflowException when the cost does not fit in an integer
     */
    private function providerCost(Generation $generation): Money
    {
        if ($generation->usage === null) {
            throw new InvalidArgumentException('Generation has no token usage.');
        }

        if ($generation->rates === null) {
            throw new InvalidArgumentException('Generation has no token rates.');
        }

        return $this->calculator->providerCost($generation->usage, $generation->rates);
    }

    private function recordPricingFailure(Generation $generation, GenerationStatus $status, Throwable $e): void
    {
        Log::error('Could not price generation; it was not charged.', [
            'generation_id' => $generation->id,
            'status' => $status->value,
            'exception' => $e::class,
            'error' => $e->getMessage(),
        ]);

        $this->writeUncharged($generation, $status, [
            'pricing_failed_at' => now(),
            'pricing_error' => Str::limit($e->getMessage(), 250),
        ]);
    }

    /**
     * Write the columns only if the row still has the given status and no charge
     * (and, when $costless, no provider cost), then mirror them onto the model.
     * Returns whether the row matched.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function writeUncharged(Generation $generation, GenerationStatus $status, array $attributes, bool $costless = false): bool
    {
        $attributes['updated_at'] = now();

        $matched = Generation::query()
            ->whereKey($generation->getKey())
            ->where('status', $status->value)
            ->whereNull('charged_at')
            ->when($costless, fn ($query) => $query->whereNull('provider_cost_nanodollars'))
            ->update($attributes) === 1;

        if ($matched) {
            $generation->forceFill($attributes)->syncOriginalAttributes(array_keys($attributes));
        }

        return $matched;
    }
}

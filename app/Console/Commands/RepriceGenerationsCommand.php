<?php

namespace App\Console\Commands;

use App\Billing\ChargeGeneration;
use App\Models\Generation;
use App\Services\Pixelforge\Enums\GenerationStatus;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use OverflowException;

#[Signature('generations:reprice {--force : Apply the prices; without it nothing is written} {--generation=* : Only these generation ids}')]
#[Description('Price generations whose cost could not be worked out (dry run unless --force)')]
class RepriceGenerationsCommand extends Command
{
    public function handle(ChargeGeneration $charges): int
    {
        $force = (bool) $this->option('force');
        $ids = array_map(intval(...), (array) $this->option('generation'));

        $candidates = Generation::query()
            ->awaitingPricing()
            ->when($ids !== [], fn ($query) => $query->whereKey($ids))
            ->orderBy('id')
            ->pluck('id');

        $this->line($force ? 'Applying prices.' : 'Dry run: nothing is written. Use --force to apply.');

        $counts = ['priced' => 0, 'still_failing' => 0, 'skipped' => 0];

        foreach ($candidates as $id) {
            $outcome = $force ? $this->apply($charges, $id) : $this->preview($charges, $id);
            $counts[$outcome]++;
        }

        $this->newLine();
        $this->line(($force ? 'priced' : 'would price').': '.$counts['priced']);
        $this->line('still failing: '.$counts['still_failing']);
        $this->line('skipped: '.$counts['skipped']);

        return self::SUCCESS;
    }

    /**
     * @return 'priced'|'still_failing'|'skipped'
     */
    private function preview(ChargeGeneration $charges, int $id): string
    {
        $generation = Generation::query()->awaitingPricing()->find($id);

        if ($generation === null) {
            return 'skipped';
        }

        try {
            [$cost, $markup, $charge] = $charges->price($generation);
        } catch (InvalidArgumentException|OverflowException $e) {
            $this->warn("#{$id} ({$generation->status->value}): still cannot be priced: {$e->getMessage()}");

            return 'still_failing';
        }

        $this->line($generation->status === GenerationStatus::Succeeded
            ? "#{$id} (succeeded): would charge {$charge->format()} (cost {$cost->format()} + markup {$markup->format()})"
            : "#{$id} (failed): would record an unbilled loss of {$cost->format()}, no charge");

        return 'priced';
    }

    /**
     * The generation row is locked first and re-checked, then ChargeGeneration takes the user
     * lock through the ledger: always generation, then user. ChargeGeneration writes only while
     * the row is still uncharged (or, for a loss, without a cost), so a second run changes nothing.
     *
     * @return 'priced'|'still_failing'|'skipped'
     */
    private function apply(ChargeGeneration $charges, int $id): string
    {
        return DB::transaction(function () use ($charges, $id): string {
            $generation = Generation::query()->awaitingPricing()->whereKey($id)->lockForUpdate()->first();

            if ($generation === null) {
                return 'skipped';
            }

            $status = $generation->status;

            if ($status === GenerationStatus::Succeeded) {
                $charges->handle($generation);
            } else {
                $charges->recordUnbilledLoss($generation);
            }

            if ($generation->pricing_failed_at !== null) {
                $this->warn("#{$id} ({$status->value}): still cannot be priced: {$generation->pricing_error}");

                return 'still_failing';
            }

            $this->line("#{$id} ({$status->value}): ".($status === GenerationStatus::Succeeded
                ? "charged {$generation->charge?->format()}"
                : "unbilled loss recorded {$generation->provider_cost?->format()}"));

            return 'priced';
        });
    }
}

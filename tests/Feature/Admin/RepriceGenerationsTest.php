<?php

use App\Billing\ChargeGeneration;
use App\Billing\Ledger;
use App\Models\Generation;
use App\Models\User;
use App\Services\Pixelforge\Data\TokenRates;
use App\Services\Pixelforge\Enums\GenerationStatus;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/AdminHelpers.php';

/**
 * Everything a re-price could touch, to compare before and after.
 *
 * @return array<string, mixed>
 */
function snapshot(): array
{
    return [
        'generations' => DB::table('generations')->orderBy('id')->get()->all(),
        'ledger' => DB::table('ledger_entries')->orderBy('id')->get()->all(),
        'users' => DB::table('users')->orderBy('id')->get(['id', 'balance_nanodollars', 'held_nanodollars'])->all(),
    ];
}

/**
 * An unpriceable succeeded generation that holds credit, like one submitted by a user.
 */
function heldUnpriceable(User $user): Generation
{
    $generation = app(Ledger::class)->withHold($user, Money::ofNanodollars(400_000_000), fn () => Generation::factory()->for($user)->uncharged()->create([
        'rates' => new TokenRates('5.0001', '10.00', '40.00', '12.50'),
    ]));
    app(ChargeGeneration::class)->handle($generation);

    return $generation->refresh();
}

describe('selection', function () {
    it('takes uncharged succeeded and cost-less failed generations that failed pricing, and nothing else', function () {
        $succeeded = unpriceable();
        $failed = unpriceableLoss();
        $charged = Generation::factory()->succeeded()->create();
        $loss = unbilledLoss();
        $queued = Generation::factory()->create();

        // A flag left on rows that are no longer waiting for a price.
        DB::table('generations')->whereIn('id', [$charged->id, $loss->id, $queued->id])->update(['pricing_failed_at' => now()]);
        // Waiting for a price, but never failed pricing.
        $neverFailed = Generation::factory()->uncharged()->create();

        expect(Generation::query()->awaitingPricing()->orderBy('id')->pluck('id')->all())->toBe([$succeeded->id, $failed->id])
            ->and($neverFailed->refresh()->pricing_failed_at)->toBeNull();
    });
});

describe('dry run', function () {
    it('changes nothing', function () {
        $user = User::factory()->withCredit('1.00')->create();
        $held = heldUnpriceable($user);
        $loss = unpriceableLoss();
        fixRates($held);
        fixRates($loss);

        $before = snapshot();

        $this->artisan('generations:reprice')
            ->expectsOutputToContain('Dry run')
            ->expectsOutputToContain("#{$held->id} (succeeded): would charge")
            ->expectsOutputToContain("#{$loss->id} (failed): would record an unbilled loss")
            ->expectsOutputToContain('would price: 2')
            ->assertSuccessful();

        expect(snapshot())->toEqual($before);
    });

    it('says why a generation still cannot be priced, and writes nothing', function () {
        unpriceable();
        $before = snapshot();

        $this->artisan('generations:reprice')
            ->expectsOutputToContain('still cannot be priced: Provider cost is not a whole number of nanodollars.')
            ->expectsOutputToContain('still failing: 1')
            ->assertSuccessful();

        expect(snapshot())->toEqual($before);
    });
});

describe('--force', function () {
    it('charges through the ledger, releases the hold and clears the failure', function () {
        $user = User::factory()->withCredit('1.00')->create();
        $generation = heldUnpriceable($user);
        fixRates($generation);

        $balanceBefore = $user->refresh()->balance_nanodollars;
        expect($user->held_nanodollars)->toBe(400_000_000);

        $this->artisan('generations:reprice', ['--force' => true])
            ->expectsOutputToContain("#{$generation->id} (succeeded): charged")
            ->expectsOutputToContain('priced: 1')
            ->assertSuccessful();

        $generation->refresh();
        $user->refresh();

        expect($generation->charge_nanodollars)->toBe(62_875_000)
            ->and($generation->provider_cost_nanodollars)->toBe(50_300_000)
            ->and($generation->charged_at)->not->toBeNull()
            ->and($generation->pricing_failed_at)->toBeNull()
            ->and($generation->pricing_error)->toBeNull()
            ->and($user->balance_nanodollars)->toBe($balanceBefore - 62_875_000)
            ->and($user->held_nanodollars)->toBe(0)
            ->and(DB::table('ledger_entries')->where('generation_id', $generation->id)->orderBy('id')->pluck('type')->all())
            ->toBe(['hold', 'charge', 'hold_release']);
    });

    it('never charges twice, however often it runs', function () {
        $user = User::factory()->withCredit('1.00')->create();
        $generation = heldUnpriceable($user);
        fixRates($generation);

        $this->artisan('generations:reprice', ['--force' => true])->assertSuccessful();
        $afterFirst = snapshot();

        $this->artisan('generations:reprice', ['--force' => true])->expectsOutputToContain('priced: 0')->assertSuccessful();
        $this->artisan('generations:reprice', ['--force' => true, '--generation' => [$generation->id]])->assertSuccessful();

        expect(snapshot())->toEqual($afterFirst)
            ->and(DB::table('ledger_entries')->where('generation_id', $generation->id)->where('type', 'charge')->count())->toBe(1);
    });

    it('leaves a generation alone that something else already charged', function () {
        $generation = unpriceable();
        fixRates($generation);

        // Charged by another path (a webhook retry, say) before the command runs.
        app(ChargeGeneration::class)->handle($generation->fresh());
        $afterOther = snapshot();

        $this->artisan('generations:reprice', ['--force' => true, '--generation' => [$generation->id]])
            ->expectsOutputToContain('skipped: 0')
            ->assertSuccessful();

        expect(snapshot())->toEqual($afterOther);
    });

    it('writes the cost of an unbilled loss once, with no charge and no ledger entry', function () {
        $loss = unpriceableLoss();
        fixRates($loss);
        $ledgerBefore = DB::table('ledger_entries')->count();

        $this->artisan('generations:reprice', ['--force' => true])
            ->expectsOutputToContain("#{$loss->id} (failed): unbilled loss recorded")
            ->assertSuccessful();

        $loss->refresh();
        $afterFirst = snapshot();

        expect($loss->status)->toBe(GenerationStatus::Failed)
            ->and($loss->provider_cost_nanodollars)->toBe(50_300_000)
            ->and($loss->charge_nanodollars)->toBeNull()
            ->and($loss->charged_at)->toBeNull()
            ->and($loss->pricing_failed_at)->toBeNull()
            ->and($loss->pricing_error)->toBeNull()
            ->and(DB::table('ledger_entries')->count())->toBe($ledgerBefore)
            ->and(DB::table('ledger_entries')->where('generation_id', $loss->id)->count())->toBe(0);

        $this->artisan('generations:reprice', ['--force' => true])->expectsOutputToContain('priced: 0')->assertSuccessful();

        expect(snapshot())->toEqual($afterFirst);
    });

    it('leaves a generation that still cannot be priced uncharged, with the failure kept', function () {
        $user = User::factory()->withCredit('1.00')->create();
        $generation = heldUnpriceable($user);

        $this->artisan('generations:reprice', ['--force' => true])
            ->expectsOutputToContain('still failing: 1')
            ->assertSuccessful();

        $generation->refresh();

        expect($generation->charged_at)->toBeNull()
            ->and($generation->pricing_failed_at)->not->toBeNull()
            ->and(DB::table('ledger_entries')->where('generation_id', $generation->id)->pluck('type')->all())->toBe(['hold'])
            ->and($user->refresh()->held_nanodollars)->toBe(400_000_000);
    });

    it('only touches the generations asked for with --generation', function () {
        $first = unpriceable();
        $second = unpriceable();
        fixRates($first);
        fixRates($second);

        $this->artisan('generations:reprice', ['--force' => true, '--generation' => [$second->id]])->assertSuccessful();

        expect($first->refresh()->charged_at)->toBeNull()
            ->and($second->refresh()->charged_at)->not->toBeNull();
    });
});

describe('ChargeGeneration::recordUnbilledLoss', function () {
    it('clears an earlier pricing failure in the same write as the cost', function () {
        $loss = unpriceableLoss();
        expect($loss->pricing_failed_at)->not->toBeNull();

        fixRates($loss);
        app(ChargeGeneration::class)->recordUnbilledLoss($loss);

        $loss->refresh();

        expect($loss->provider_cost_nanodollars)->toBe(50_300_000)
            ->and($loss->pricing_failed_at)->toBeNull()
            ->and($loss->pricing_error)->toBeNull();
    });

    it('keeps the failure when the loss still cannot be priced', function () {
        $loss = unpriceableLoss();

        app(ChargeGeneration::class)->recordUnbilledLoss($loss);

        expect($loss->refresh()->provider_cost_nanodollars)->toBeNull()
            ->and($loss->pricing_failed_at)->not->toBeNull();
    });
});

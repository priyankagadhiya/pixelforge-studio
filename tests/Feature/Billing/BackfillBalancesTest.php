<?php

use App\Billing\Ledger;
use App\Models\Generation;
use App\Models\LedgerEntry;
use App\Models\User;
use App\Services\Pixelforge\Enums\GenerationStatus;
use Illuminate\Support\Facades\DB;

function runBackfill(): void
{
    (require database_path('migrations/2026_12_12_000001_backfill_user_balances.php'))->up();
}

/**
 * Production as it was before balances: users and generations, no ledger, zero figures.
 */
function preDeployWorld(): array
{
    $owner = User::factory()->create();
    $other = User::factory()->create();

    $charged = Generation::factory()->for($owner)->succeeded()->create();
    $failed = Generation::factory()->for($owner)->failed()->create();
    $queued = Generation::factory()->for($other)->create();
    $processing = Generation::factory()->for($other)->processing()->create();

    DB::table('ledger_entries')->delete();
    DB::table('users')->update(['balance_nanodollars' => 0, 'held_nanodollars' => 0]);

    return compact('owner', 'other', 'charged', 'failed', 'queued', 'processing');
}

it('grants the starting balance and records the existing charges', function () {
    ['owner' => $owner, 'other' => $other, 'charged' => $charged] = preDeployWorld();

    runBackfill();

    $ledger = app(Ledger::class);

    // $0.10 less the $0.062875 charge for the owner, the full $0.10 for the other user.
    expect($ledger->balanceOf($owner)->balance)->toBe(100_000_000 - $charged->charge_nanodollars)
        ->and($ledger->balanceOf($owner)->held)->toBe(0)
        ->and($ledger->balanceOf($other)->balance)->toBe(100_000_000)
        ->and(LedgerEntry::query()->where('type', 'grant')->pluck('reference')->sort()->values()->all())
        ->toBe(["backfill-grant:{$owner->id}", "backfill-grant:{$other->id}"])
        ->and(LedgerEntry::query()->where('type', 'charge')->sole()->generation_id)->toBe($charged->id)
        ->and(LedgerEntry::query()->where('type', 'charge')->sole()->amount_nanodollars)->toBe(-$charged->charge_nanodollars);
});

it('leaves generations that are queued, processing or failed without a hold or a charge', function () {
    preDeployWorld();

    runBackfill();

    expect(LedgerEntry::query()->whereIn('type', ['hold', 'hold_release'])->count())->toBe(0)
        ->and(LedgerEntry::query()->where('type', 'charge')->count())->toBe(1);
});

it('is safe to run again: same entries, same balances', function () {
    ['owner' => $owner, 'other' => $other] = preDeployWorld();

    runBackfill();
    $entries = LedgerEntry::query()->orderBy('id')->get(['id', 'reference', 'amount_nanodollars'])->toArray();
    $figures = User::query()->orderBy('id')->get(['id', 'balance_nanodollars', 'held_nanodollars'])->toArray();

    runBackfill();
    runBackfill();

    expect(LedgerEntry::query()->orderBy('id')->get(['id', 'reference', 'amount_nanodollars'])->toArray())->toBe($entries)
        ->and(User::query()->orderBy('id')->get(['id', 'balance_nanodollars', 'held_nanodollars'])->toArray())->toBe($figures)
        ->and(LedgerEntry::count())->toBe(3);
});

it('does not grant twice to a user who already has a grant', function () {
    $user = User::factory()->create();
    $before = LedgerEntry::count();

    runBackfill();

    expect(LedgerEntry::count())->toBe($before)
        ->and(app(Ledger::class)->balanceOf($user)->balance)->toBe(100_000_000);
});

it('keeps a charge made by the live app between the two migrations', function () {
    ['owner' => $owner, 'charged' => $charged] = preDeployWorld();

    // The new code charged this generation already; the backfill must not charge it again.
    DB::table('ledger_entries')->insert([
        'user_id' => $owner->id, 'type' => 'charge', 'amount_nanodollars' => -$charged->charge_nanodollars,
        'generation_id' => $charged->id, 'created_at' => now(),
    ]);

    runBackfill();

    expect(LedgerEntry::query()->where('type', 'charge')->count())->toBe(1)
        ->and(app(Ledger::class)->balanceOf($owner)->balance)->toBe(100_000_000 - $charged->charge_nanodollars);
});

it('lets an old queued generation settle after the backfill', function () {
    ['queued' => $queued, 'other' => $other] = preDeployWorld();

    runBackfill();

    $queued->forceFill(['pixelforge_id' => 'gen_old'])->save();
    $queued->transitionTo(GenerationStatus::Failed);

    expect(app(Ledger::class)->balanceOf($other)->balance)->toBe(100_000_000)
        ->and(LedgerEntry::query()->where('type', 'hold_release')->count())->toBe(0);
});

it('counts every user, soft-deleted ones included', function () {
    $user = User::factory()->create();
    $user->delete();
    DB::table('ledger_entries')->delete();
    DB::table('users')->update(['balance_nanodollars' => 0]);

    runBackfill();

    expect(app(Ledger::class)->balanceOf($user->id)->balance)->toBe(100_000_000);
});

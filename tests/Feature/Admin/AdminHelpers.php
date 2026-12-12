<?php

use App\Billing\ChargeGeneration;
use App\Models\Generation;
use App\Models\User;
use App\Services\Pixelforge\Data\TokenRates;
use App\Services\Pixelforge\Data\TokenUsage;
use Illuminate\Support\Facades\DB;

function admin(): User
{
    $user = User::factory()->create();
    User::query()->whereKey($user->id)->update(['is_admin' => true]);

    return $user->refresh();
}

/**
 * A failed generation Pixelforge later succeeded: usage and provider cost stored, never charged.
 *
 * @param  array<string, mixed>  $attributes
 */
function unbilledLoss(array $attributes = []): Generation
{
    $generation = Generation::factory()->failed()->create($attributes);
    $generation->forceFill(['usage' => new TokenUsage(12, 0, 1056, 640, 1708)])->save();
    app(ChargeGeneration::class)->recordUnbilledLoss($generation);

    return $generation->refresh();
}

/**
 * A succeeded generation whose rates cannot be priced (five decimals): left uncharged with
 * pricing_failed_at set. fixRates() makes it priceable again.
 *
 * @param  array<string, mixed>  $attributes
 */
function unpriceable(array $attributes = []): Generation
{
    $generation = Generation::factory()->uncharged()->create([
        'rates' => new TokenRates('5.0001', '10.00', '40.00', '12.50'),
        ...$attributes,
    ]);
    app(ChargeGeneration::class)->handle($generation);

    return $generation->refresh();
}

function unpriceableLoss(): Generation
{
    $generation = Generation::factory()->failed()->create(['rates' => new TokenRates('5.0001', '10.00', '40.00', '12.50')]);
    $generation->forceFill(['usage' => new TokenUsage(12, 0, 1056, 640, 1708)])->save();
    app(ChargeGeneration::class)->recordUnbilledLoss($generation);

    return $generation->refresh();
}

function fixRates(Generation $generation): void
{
    $generation->forceFill(['rates' => new TokenRates('5.00', '10.00', '40.00', '12.50')])->save();
}

/**
 * Move a generation's dates without going through the model.
 *
 * @param  array<string, mixed>  $columns
 */
function setDates(Generation $generation, array $columns): void
{
    DB::table('generations')->where('id', $generation->id)->update($columns);
}

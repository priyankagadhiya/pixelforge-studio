<?php

use App\Billing\BillingSettings;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Gives every user that existed before credit balances a starting grant, and records the
 * charges already made, so each balance is what it would be had the ledger always existed.
 *
 * Safe to run again: the grant has the fixed reference "backfill-grant:{user_id}" under the
 * unique reference column (and is skipped for a user who already has a grant), a charge
 * is unique per generation and type, and balances are recomputed from the ledger rather
 * than incremented. Generations still queued or processing get no hold; releasing a
 * missing hold is a no-op and charging works without one.
 */
return new class extends Migration
{
    public function up(): void
    {
        $grant = app(BillingSettings::class)->startingBalance()->nanodollars;
        $now = now();

        DB::transaction(function () use ($grant, $now): void {
            $userIds = DB::table('users')->orderBy('id')->pluck('id');

            // Lock them all in id order so a live charge cannot interleave with the recompute.
            DB::table('users')->whereIn('id', $userIds)->orderBy('id')->lockForUpdate()->get(['id']);

            foreach ($userIds as $userId) {
                $hasGrant = DB::table('ledger_entries')->where('user_id', $userId)->where('type', 'grant')->exists();

                if (! $hasGrant) {
                    DB::table('ledger_entries')->insertOrIgnore([
                        'user_id' => $userId,
                        'type' => 'grant',
                        'amount_nanodollars' => $grant,
                        'generation_id' => null,
                        'reference' => "backfill-grant:{$userId}",
                        'created_at' => $now,
                    ]);
                }
            }

            DB::table('generations')
                ->whereNotNull('charged_at')
                ->whereNotNull('charge_nanodollars')
                ->orderBy('id')
                ->each(function (object $generation): void {
                    DB::table('ledger_entries')->insertOrIgnore([
                        'user_id' => $generation->user_id,
                        'type' => 'charge',
                        'amount_nanodollars' => -$generation->charge_nanodollars,
                        'generation_id' => $generation->id,
                        'reference' => "backfill-charge:{$generation->id}",
                        'created_at' => $generation->charged_at,
                    ]);
                });

            foreach ($userIds as $userId) {
                $entries = DB::table('ledger_entries')->where('user_id', $userId);

                DB::table('users')->where('id', $userId)->update([
                    'balance_nanodollars' => (int) (clone $entries)->whereIn('type', ['grant', 'purchase', 'charge'])->sum('amount_nanodollars'),
                    'held_nanodollars' => -(int) (clone $entries)->whereIn('type', ['hold', 'hold_release'])->sum('amount_nanodollars'),
                ]);
            }
        });
    }

    public function down(): void
    {
        DB::table('ledger_entries')->where('reference', 'like', 'backfill-%')->delete();
    }
};

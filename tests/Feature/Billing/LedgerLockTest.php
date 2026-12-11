<?php

use App\Billing\Ledger;
use App\Models\Generation;
use App\Models\User;
use App\Support\Money;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Real row locks need two database connections, and a second connection only sees
 * committed rows, so these tests commit the test transaction and clean up after themselves.
 */
function secondConnection(): Connection
{
    config(['database.connections.mysql_second' => config('database.connections.'.config('database.default'))]);
    DB::purge('mysql_second');

    return DB::connection('mysql_second');
}

function userRowIsLocked(Connection $other, int $userId): bool
{
    try {
        $other->select('select id from users where id = ? for update nowait', [$userId]);

        return false;
    } catch (QueryException) {
        return true;
    }
}

function cleanUpCommitted(int $userId): void
{
    DB::table('ledger_entries')->where('user_id', $userId)->delete();
    DB::table('generations')->where('user_id', $userId)->delete();
    DB::table('users')->where('id', $userId)->delete();
}

it('takes a row lock on the user that a second connection cannot get', function () {
    $user = User::factory()->create();
    DB::commit();

    $other = secondConnection();

    try {
        expect(userRowIsLocked($other, $user->id))->toBeFalse();

        $lockedInsideSubmit = null;

        app(Ledger::class)->withHold($user, Money::ofNanodollars(1_000_000), function () use ($other, $user, &$lockedInsideSubmit) {
            $lockedInsideSubmit = userRowIsLocked($other, $user->id);

            return Generation::factory()->for($user)->create();
        });

        expect($lockedInsideSubmit)->toBeTrue()
            ->and(userRowIsLocked($other, $user->id))->toBeFalse();
    } finally {
        DB::purge('mysql_second');
        cleanUpCommitted($user->id);
    }
});

it('blocks a plain lock attempt while another connection holds the user row inside a transaction', function () {
    $user = User::factory()->create();
    DB::commit();

    $other = secondConnection();

    try {
        DB::beginTransaction();
        DB::table('users')->where('id', $user->id)->lockForUpdate()->first();

        expect(userRowIsLocked($other, $user->id))->toBeTrue();

        DB::rollBack();

        expect(userRowIsLocked($other, $user->id))->toBeFalse();
    } finally {
        DB::purge('mysql_second');
        cleanUpCommitted($user->id);
    }
});

it('locks the generation row before the user row when charging', function () {
    $user = User::factory()->create();
    $generation = Generation::factory()->for($user)->create();
    DB::commit();

    $other = secondConnection();

    try {
        $generationLockedWhenUserLocked = null;

        // charge() runs with the generation already locked by its caller, then locks the user.
        DB::transaction(function () use ($generation, $user, $other, &$generationLockedWhenUserLocked) {
            Generation::query()->whereKey($generation->id)->lockForUpdate()->first();

            app(Ledger::class)->charge($generation, Money::ofNanodollars(1_000));

            $generationLockedWhenUserLocked = [
                'generation' => (function () use ($other, $generation) {
                    try {
                        $other->select('select id from generations where id = ? for update nowait', [$generation->id]);

                        return false;
                    } catch (QueryException) {
                        return true;
                    }
                })(),
                'user' => userRowIsLocked($other, $user->id),
            ];
        });

        // Both rows stay locked until the outer transaction commits, generation first.
        expect($generationLockedWhenUserLocked)->toBe(['generation' => true, 'user' => true]);
    } finally {
        DB::purge('mysql_second');
        cleanUpCommitted($user->id);
    }
});

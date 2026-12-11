<?php

namespace App\Billing;

use App\Billing\Exceptions\InsufficientCreditException;
use App\Billing\Exceptions\PurchaseCapExceededException;
use App\Models\Generation;
use App\Models\LedgerEntry;
use App\Models\User;
use App\Support\Money;
use Closure;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The only writer of ledger entries and of users.balance_nanodollars / held_nanodollars.
 *
 * Every write locks the user row (FOR UPDATE) and changes the entry and both figures in
 * one transaction, so concurrent writers for a user queue up and always see each other.
 *
 * LOCK ORDER, to stay deadlock free: when a generation is involved, its row is locked
 * first (charge, release and re-price run with it already locked), then the user row.
 * Submitting and buying credits lock the user row alone. Never lock a generation while
 * holding a user lock.
 */
final class Ledger
{
    public function __construct(private readonly BillingSettings $settings) {}

    /**
     * A plain read, no lock. Right for display, never for deciding a write.
     */
    public function balanceOf(User|int $user): Balance
    {
        $row = DB::table('users')->where('id', $user instanceof User ? $user->id : $user)->first(['balance_nanodollars', 'held_nanodollars']);

        if ($row === null) {
            throw new LogicException('Unknown user.');
        }

        return new Balance((int) $row->balance_nanodollars, (int) $row->held_nanodollars);
    }

    /**
     * Credit a user once per reference. Returns false when that reference was already used.
     */
    public function grant(User $user, Money $amount, string $reference): bool
    {
        return DB::transaction(function () use ($user, $amount, $reference): bool {
            $balance = $this->lock($user->id);

            if (LedgerEntry::query()->where('reference', $reference)->exists()) {
                return false;
            }

            $this->record($user->id, LedgerEntryType::Grant, $amount, $balance, reference: $reference);

            return true;
        });
    }

    /**
     * Fake purchase of demo credit. Capped per user over a rolling window, checked under the
     * user lock so parallel purchases cannot slip past it. Returns false when the reference
     * was already used (a repeated submit), in which case nothing is added.
     *
     * @throws PurchaseCapExceededException
     */
    public function purchase(User $user, Money $pack, string $reference): bool
    {
        return DB::transaction(function () use ($user, $pack, $reference): bool {
            $balance = $this->lock($user->id);

            if (LedgerEntry::query()->where('reference', $reference)->exists()) {
                return false;
            }

            $remaining = $this->purchasable($user->id);

            if ($pack->nanodollars > $remaining->nanodollars) {
                throw new PurchaseCapExceededException($remaining);
            }

            $this->record($user->id, LedgerEntryType::Purchase, $pack, $balance, reference: $reference);

            return true;
        });
    }

    /**
     * How much more demo credit the user may buy right now.
     */
    public function purchasable(User|int $user): Money
    {
        $bought = (int) LedgerEntry::query()
            ->where('user_id', $user instanceof User ? $user->id : $user)
            ->where('type', LedgerEntryType::Purchase)
            ->where('created_at', '>', now()->subHours($this->settings->purchaseWindowHours()))
            ->sum('amount_nanodollars');

        $cap = $this->settings->dailyPurchaseCap()->nanodollars;

        return Money::ofNanodollars(max(0, $cap - $bought));
    }

    /**
     * Submit: under the user lock, refuse when the estimate is above what is available,
     * otherwise create the generation and reserve the estimate for it, in one transaction.
     *
     * @param  Closure(): Generation  $create
     *
     * @throws InsufficientCreditException
     */
    public function withHold(User $user, Money $estimate, Closure $create): Generation
    {
        return DB::transaction(function () use ($user, $estimate, $create): Generation {
            $balance = $this->lock($user->id);

            if ($estimate->nanodollars > $balance->available()) {
                throw new InsufficientCreditException($estimate, $balance);
            }

            $generation = $create();

            $this->record($user->id, LedgerEntryType::Hold, $estimate, $balance, $generation->id);

            return $generation;
        });
    }

    /**
     * Give back the hold of a generation that will not be charged. A no-op, returning false,
     * when there is no hold (made before holds existed, or in flight at deploy) or it was
     * already released. Call with the generation row locked.
     */
    public function release(Generation $generation): bool
    {
        return DB::transaction(function () use ($generation): bool {
            $balance = $this->lock($generation->user_id);

            return $this->releaseHold($generation, $balance) !== null;
        });
    }

    /**
     * Charge a generation and release its hold, if it has one, in one transaction. Works
     * without a hold. The charge may take the balance below zero when it came in above the
     * estimate: the exact amount is always charged. Returns false when it was already charged.
     * Call with the generation row locked.
     */
    public function charge(Generation $generation, Money $charge): bool
    {
        return DB::transaction(function () use ($generation, $charge): bool {
            $balance = $this->lock($generation->user_id);

            $charged = LedgerEntry::query()
                ->where('generation_id', $generation->id)
                ->where('type', LedgerEntryType::Charge)
                ->exists();

            if ($charged) {
                return false;
            }

            $balance = $this->record($generation->user_id, LedgerEntryType::Charge, $charge, $balance, $generation->id);
            $this->releaseHold($generation, $balance);

            return true;
        });
    }

    private function releaseHold(Generation $generation, Balance $balance): ?Balance
    {
        $entries = LedgerEntry::query()
            ->where('generation_id', $generation->id)
            ->whereIn('type', [LedgerEntryType::Hold, LedgerEntryType::HoldRelease])
            ->get()
            ->keyBy(fn (LedgerEntry $entry): string => $entry->type->value);

        $hold = $entries->get(LedgerEntryType::Hold->value);

        if ($hold === null || $entries->has(LedgerEntryType::HoldRelease->value)) {
            return null;
        }

        return $this->record($generation->user_id, LedgerEntryType::HoldRelease, $hold->amount(), $balance, $generation->id);
    }

    /**
     * Lock the user row and read the figures. Soft-deleted users too: their generations
     * still settle.
     */
    private function lock(int $userId): Balance
    {
        $row = DB::table('users')->where('id', $userId)->lockForUpdate()->first(['balance_nanodollars', 'held_nanodollars']);

        if ($row === null) {
            throw new LogicException("User [{$userId}] does not exist.");
        }

        return new Balance((int) $row->balance_nanodollars, (int) $row->held_nanodollars);
    }

    /**
     * Insert the entry and write the new figures. The user row must be locked and $before
     * read under that lock.
     */
    private function record(int $userId, LedgerEntryType $type, Money $amount, Balance $before, ?int $generationId = null, ?string $reference = null): Balance
    {
        $entry = new LedgerEntry;
        $entry->forceFill([
            'user_id' => $userId,
            'type' => $type,
            'amount_nanodollars' => $type->sign() * $amount->nanodollars,
            'generation_id' => $generationId,
            'reference' => $reference,
        ])->save();

        $balance = $before->balance;
        $held = $before->held;

        match ($type) {
            LedgerEntryType::Grant, LedgerEntryType::Purchase => $balance += $amount->nanodollars,
            LedgerEntryType::Charge => $balance -= $amount->nanodollars,
            LedgerEntryType::Hold => $held += $amount->nanodollars,
            LedgerEntryType::HoldRelease => $held -= $amount->nanodollars,
        };

        if ($held < 0) {
            throw new LogicException("Held amount of user [{$userId}] would go negative.");
        }

        DB::table('users')->where('id', $userId)->update([
            'balance_nanodollars' => $balance,
            'held_nanodollars' => $held,
        ]);

        return new Balance($balance, $held);
    }
}

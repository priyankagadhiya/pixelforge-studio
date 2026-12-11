<?php

namespace App\Models;

use App\Billing\LedgerEntryType;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One line of a user's credit history. Written only by App\Billing\Ledger and never
 * changed afterwards.
 *
 * @property int $id
 * @property int $user_id
 * @property LedgerEntryType $type
 * @property int $amount_nanodollars Signed: the type decides the direction
 * @property int|null $generation_id
 * @property string|null $reference
 * @property CarbonImmutable|null $created_at
 */
class LedgerEntry extends Model
{
    public const UPDATED_AT = null;

    /**
     * @var array<string>
     */
    protected $guarded = ['*'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Ledger entries are never changed.'));
        static::deleting(fn () => throw new LogicException('Ledger entries are never deleted.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => LedgerEntryType::class,
            'amount_nanodollars' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    /**
     * The size of the entry as Money; the direction is in the type.
     */
    public function amount(): Money
    {
        return Money::ofNanodollars(abs($this->amount_nanodollars));
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Generation, $this>
     */
    public function generation(): BelongsTo
    {
        return $this->belongsTo(Generation::class);
    }
}

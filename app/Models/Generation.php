<?php

namespace App\Models;

use App\Billing\Ledger;
use App\Casts\TokenRatesCast;
use App\Casts\TokenUsageCast;
use App\Exceptions\InvalidStatusTransitionException;
use App\Services\Pixelforge\Data\TokenRates;
use App\Services\Pixelforge\Data\TokenUsage;
use App\Services\Pixelforge\Enums\GenerationQuality;
use App\Services\Pixelforge\Enums\GenerationSize;
use App\Services\Pixelforge\Enums\GenerationStatus;
use App\Support\ImageHosts;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Database\Factories\GenerationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * @property int $id
 * @property int $user_id
 * @property string $idempotency_key
 * @property string|null $pixelforge_id
 * @property GenerationStatus $status
 * @property string $prompt
 * @property GenerationSize $size
 * @property GenerationQuality $quality
 * @property list<string> $reference_images
 * @property array<string, string> $metadata
 * @property TokenUsage|null $usage
 * @property TokenRates|null $rates
 * @property int|null $provider_cost_nanodollars What Pixelforge bills us; also set for an unbilled loss
 * @property int|null $markup_nanodollars
 * @property int|null $charge_nanodollars What the user pays: provider cost + markup
 * @property CarbonImmutable|null $charged_at
 * @property CarbonImmutable|null $pricing_failed_at Set when the cost could not be worked out; left unbilled
 * @property string|null $pricing_error
 * @property-read Money|null $provider_cost
 * @property-read Money|null $markup
 * @property-read Money|null $charge
 * @property string|null $failure_code
 * @property string|null $failure_message
 * @property string|null $image_path Permanent copy of the result PNG in our storage
 * @property string|null $image_url Temporary signed Pixelforge link, used only to copy the PNG into our storage
 * @property CarbonImmutable|null $image_url_expires_at When image_url stops working
 * @property CarbonImmutable|null $submitted_at
 * @property CarbonImmutable|null $completed_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['user_id', 'idempotency_key', 'prompt', 'size', 'quality', 'reference_images', 'metadata'])]
class Generation extends Model
{
    /** @use HasFactory<GenerationFactory> */
    use HasFactory;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'queued',
        'size' => '1024x1024',
        'quality' => 'low',
        'reference_images' => '[]',
        'metadata' => '[]',
    ];

    /**
     * Set only while transitionTo() saves, so the updating guard can tell its writes apart.
     */
    private bool $transitioning = false;

    protected static function booted(): void
    {
        static::creating(function (Generation $generation): void {
            if ($generation->status !== GenerationStatus::Queued) {
                throw InvalidStatusTransitionException::mustStartQueued($generation->status);
            }
        });

        static::updating(function (Generation $generation): void {
            if ($generation->isDirty('status') && ! $generation->transitioning) {
                $original = $generation->getOriginal('status');

                throw InvalidStatusTransitionException::outsideTransition(
                    $original instanceof GenerationStatus ? $original : null,
                    $generation->status,
                );
            }
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => GenerationStatus::class,
            'size' => GenerationSize::class,
            'quality' => GenerationQuality::class,
            'reference_images' => 'array',
            'metadata' => 'array',
            'usage' => TokenUsageCast::class,
            'rates' => TokenRatesCast::class,
            'provider_cost_nanodollars' => 'integer',
            'markup_nanodollars' => 'integer',
            'charge_nanodollars' => 'integer',
            'charged_at' => 'datetime',
            'pricing_failed_at' => 'datetime',
            'submitted_at' => 'datetime',
            'completed_at' => 'datetime',
            'image_url_expires_at' => 'datetime',
        ];
    }

    /**
     * Amounts are written only by ChargeGeneration, so these are read-only.
     *
     * @return Attribute<Money|null, never>
     */
    protected function providerCost(): Attribute
    {
        return Attribute::get(fn (): ?Money => self::money($this->provider_cost_nanodollars));
    }

    /**
     * @return Attribute<Money|null, never>
     */
    protected function markup(): Attribute
    {
        return Attribute::get(fn (): ?Money => self::money($this->markup_nanodollars));
    }

    /**
     * @return Attribute<Money|null, never>
     */
    protected function charge(): Attribute
    {
        return Attribute::get(fn (): ?Money => self::money($this->charge_nanodollars));
    }

    /**
     * Generations whose cost could not be worked out and that are still waiting for it:
     * succeeded and not charged, or failed (an unbilled loss) with no provider cost stored.
     *
     * @param  Builder<Generation>  $query
     */
    #[Scope]
    protected function awaitingPricing(Builder $query): void
    {
        $query->whereNotNull('pricing_failed_at')
            ->where(fn (Builder $inner) => $inner
                ->where(fn (Builder $succeeded) => $succeeded
                    ->where('status', GenerationStatus::Succeeded)
                    ->whereNull('charged_at'))
                ->orWhere(fn (Builder $failed) => $failed
                    ->where('status', GenerationStatus::Failed)
                    ->whereNull('provider_cost_nanodollars')));
    }

    /**
     * What Pixelforge billed us for a generation we had already failed.
     *
     * @param  Builder<Generation>  $query
     */
    #[Scope]
    protected function unbilledLoss(Builder $query): void
    {
        $query->where('status', GenerationStatus::Failed)->whereNotNull('provider_cost_nanodollars');
    }

    /**
     * The temporary Pixelforge link, only while it has not expired and points at an allowed host.
     */
    public function usableImageUrl(): ?string
    {
        if ($this->image_url === null || $this->image_url_expires_at === null || ! $this->image_url_expires_at->isFuture()) {
            return null;
        }

        return ImageHosts::permits($this->image_url) ? $this->image_url : null;
    }

    private static function money(?int $nanodollars): ?Money
    {
        return $nanodollars === null ? null : Money::ofNanodollars($nanodollars);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<LedgerEntry, $this>
     */
    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class);
    }

    /**
     * @return HasMany<WebhookEvent, $this>
     */
    public function webhookEvents(): HasMany
    {
        return $this->hasMany(WebhookEvent::class);
    }

    /**
     * The only way to change a generation's status.
     *
     * The current status is re-read under a row lock inside a transaction, so a stale
     * in-memory copy or a concurrent webhook cannot slip past the rules. A move to the
     * status already stored is a no-op: nothing is written, the attributes are ignored
     * and false is returned. Otherwise any other attributes (usage, cost, failure...)
     * are saved in the same write and true is returned. Moving to a final status stamps
     * completed_at unless one is given. Moving to failed also releases the credit held for it.
     *
     * @param  array<string, mixed>  $attributes
     *
     * @throws InvalidStatusTransitionException when the rules refuse the move
     */
    public function transitionTo(GenerationStatus $to, array $attributes = []): bool
    {
        if (! $this->exists) {
            throw new LogicException('Only a saved generation can change status.');
        }

        if (array_key_exists('status', $attributes)) {
            throw new InvalidArgumentException('Pass the new status as the first argument, not as an attribute.');
        }

        return DB::transaction(function () use ($to, $attributes): bool {
            $current = static::query()
                ->whereKey($this->getKey())
                ->lockForUpdate()
                ->value('status');

            if (! $current instanceof GenerationStatus) {
                throw new LogicException("Generation [{$this->getKey()}] no longer exists.");
            }

            if ($current === $to) {
                // Bring a stale in-memory status in line with the row, without writing.
                $this->status = $current;
                $this->syncOriginalAttribute('status');

                return false;
            }

            if (! $current->canTransitionTo($to)) {
                throw InvalidStatusTransitionException::refused($current, $to);
            }

            $this->original['status'] = $current->value;

            $this->forceFill($attributes);
            $this->status = $to;

            if ($to->isFinal()) {
                $this->completed_at ??= now();
            }

            $this->transitioning = true;

            try {
                $this->save();
            } finally {
                $this->transitioning = false;
            }

            // A generation that failed is never charged, so what was held for it goes back,
            // in this transaction. The row is locked above, then the ledger locks the user.
            if ($to === GenerationStatus::Failed) {
                app(Ledger::class)->release($this);
            }

            return true;
        });
    }
}

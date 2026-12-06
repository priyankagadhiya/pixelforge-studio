<?php

namespace App\Models;

use App\Services\Pixelforge\Enums\WebhookEventOutcome;
use App\Services\Pixelforge\Enums\WebhookEventType;
use Carbon\CarbonImmutable;
use Database\Factories\WebhookEventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A Pixelforge webhook delivery, stored once per event id.
 *
 * @property int $id
 * @property string $event_id
 * @property string $type
 * @property int|null $generation_id
 * @property string|null $pixelforge_generation_id
 * @property string $payload
 * @property int|null $delivery_attempt
 * @property CarbonImmutable $received_at
 * @property CarbonImmutable|null $processed_at
 * @property WebhookEventOutcome|null $outcome
 * @property CarbonImmutable|null $reconciled_at Last time the poller looked at this unmatched event
 */
#[Fillable(['event_id', 'type', 'generation_id', 'pixelforge_generation_id', 'payload', 'delivery_attempt', 'received_at', 'processed_at', 'outcome', 'reconciled_at'])]
class WebhookEvent extends Model
{
    /** @use HasFactory<WebhookEventFactory> */
    use HasFactory;

    public $timestamps = false;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'received_at' => 'datetime',
            'processed_at' => 'datetime',
            'reconciled_at' => 'datetime',
            'outcome' => WebhookEventOutcome::class,
        ];
    }

    /**
     * @return BelongsTo<Generation, $this>
     */
    public function generation(): BelongsTo
    {
        return $this->belongsTo(Generation::class);
    }

    /**
     * The event type, or null for a type this app does not know. The raw type is kept
     * as a plain string so an event Pixelforge adds later still loads.
     */
    public function eventType(): ?WebhookEventType
    {
        return WebhookEventType::tryFrom($this->type);
    }

    /**
     * The raw payload decoded.
     *
     * @return array<string, mixed>
     */
    public function decodedPayload(): array
    {
        $decoded = json_decode($this->payload, true, flags: JSON_THROW_ON_ERROR);

        return is_array($decoded) ? $decoded : [];
    }
}

<?php

namespace Database\Factories;

use App\Models\Generation;
use App\Models\WebhookEvent;
use App\Services\Pixelforge\Enums\WebhookEventType;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<WebhookEvent>
 */
class WebhookEventFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $eventId = 'evt_'.Str::ulid();
        $generationId = 'gen_'.Str::ulid();
        $type = WebhookEventType::GenerationProcessing;

        return [
            'event_id' => $eventId,
            'type' => $type->value,
            'generation_id' => null,
            'pixelforge_generation_id' => $generationId,
            'payload' => self::payload($eventId, $type, $generationId),
            'received_at' => now(),
            'processed_at' => null,
        ];
    }

    /**
     * An event about the given local generation.
     */
    public function forGeneration(Generation $generation, WebhookEventType $type = WebhookEventType::GenerationProcessing): static
    {
        return $this->state(fn (array $attributes) => [
            'type' => $type->value,
            'generation_id' => $generation->id,
            'pixelforge_generation_id' => $generation->pixelforge_id,
            'payload' => self::payload($attributes['event_id'], $type, (string) $generation->pixelforge_id),
        ]);
    }

    public function processed(): static
    {
        return $this->state(fn (array $attributes) => [
            'processed_at' => now(),
        ]);
    }

    /**
     * A body in the documented envelope, trimmed to the fields that identify the event.
     */
    private static function payload(string $eventId, WebhookEventType $type, string $generationId): string
    {
        return json_encode([
            'id' => $eventId,
            'object' => 'event',
            'type' => $type->value,
            'created_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
            'data' => ['object' => ['id' => $generationId, 'object' => 'generation']],
        ], JSON_THROW_ON_ERROR);
    }
}

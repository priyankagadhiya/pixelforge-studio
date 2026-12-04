<?php

use App\Models\Generation;
use App\Models\WebhookEvent;
use App\Services\Pixelforge\Enums\WebhookEventType;
use Illuminate\Database\UniqueConstraintViolationException;

it('rejects a duplicate provider event id', function () {
    $event = WebhookEvent::factory()->create();

    expect(fn () => WebhookEvent::factory()->create(['event_id' => $event->event_id]))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('keeps the raw payload byte for byte', function () {
    $body = '{"id":"evt_1",  "object":"event","type":"ping","data":{"object":{}}}';

    $event = WebhookEvent::factory()->create([
        'event_id' => 'evt_1',
        'type' => 'ping',
        'pixelforge_generation_id' => null,
        'payload' => $body,
    ]);

    expect($event->fresh()?->payload)->toBe($body)
        ->and($event->fresh()?->decodedPayload()['type'])->toBe('ping');
});

it('links to a local generation and casts its fields', function () {
    $generation = Generation::factory()->submitted()->create();

    $event = WebhookEvent::factory()
        ->forGeneration($generation, WebhookEventType::GenerationSucceeded)
        ->create()
        ->fresh();

    expect($event?->type)->toBe('generation.succeeded')
        ->and($event?->eventType())->toBe(WebhookEventType::GenerationSucceeded)
        ->and($event?->generation?->is($generation))->toBeTrue()
        ->and($event?->pixelforge_generation_id)->toBe($generation->pixelforge_id)
        ->and($event?->decodedPayload()['data']['object']['id'])->toBe($generation->pixelforge_id)
        ->and($event?->received_at)->not->toBeNull()
        ->and($event?->processed_at)->toBeNull()
        ->and($generation->webhookEvents()->count())->toBe(1);
});

it('can be stored before the generation is known locally', function () {
    $event = WebhookEvent::factory()->create()->fresh();

    expect($event?->generation_id)->toBeNull()
        ->and($event?->pixelforge_generation_id)->toStartWith('gen_');
});

it('outlives a deleted generation', function () {
    $generation = Generation::factory()->submitted()->create();
    $event = WebhookEvent::factory()->forGeneration($generation)->processed()->create();

    $generation->delete();

    expect($event->fresh()?->generation_id)->toBeNull()
        ->and($event->fresh()?->processed_at)->not->toBeNull();
});

it('loads an event type this app does not know', function () {
    WebhookEvent::factory()->create(['event_id' => 'evt_new', 'type' => 'generation.archived']);

    $event = WebhookEvent::query()->where('event_id', 'evt_new')->firstOrFail();

    expect($event->type)->toBe('generation.archived')
        ->and($event->eventType())->toBeNull();
});

it('stores a ping with no generation reference at all', function () {
    $event = WebhookEvent::factory()->create([
        'type' => 'ping',
        'generation_id' => null,
        'pixelforge_generation_id' => null,
        'payload' => '{"id":"evt_ping","object":"event","type":"ping","data":{"object":{}}}',
    ])->fresh();

    expect($event?->eventType())->toBe(WebhookEventType::Ping)
        ->and($event?->generation_id)->toBeNull()
        ->and($event?->pixelforge_generation_id)->toBeNull();
});

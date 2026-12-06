<?php

use App\Jobs\ProcessWebhookEventJob;
use App\Jobs\SubmitGenerationJob;
use App\Models\Generation;
use App\Models\WebhookEvent;
use App\Services\Pixelforge\Enums\WebhookEventOutcome;
use App\Services\Pixelforge\WebhookSignature;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

const WEBHOOK_SECRET = 'whsec_test_signing_secret';

/**
 * A documented event envelope around a generation object.
 *
 * @param  array<string, mixed>  $object
 * @return array<string, mixed>
 */
function pixelforgeEvent(string $type, array $object = [], ?string $eventId = null): array
{
    return [
        'id' => $eventId ?? 'evt_'.Str::ulid(),
        'object' => 'event',
        'type' => $type,
        'created_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
        'data' => ['object' => $object],
    ];
}

/**
 * The generation object Pixelforge would send for one of our rows.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function pixelforgeObject(Generation $generation, string $status, array $overrides = []): array
{
    $succeeded = $status === 'succeeded';
    $failed = $status === 'failed';

    return array_merge([
        'id' => $generation->pixelforge_id ?? 'gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K',
        'object' => 'generation',
        'status' => $status,
        'prompt' => $generation->prompt,
        'size' => $generation->size->value,
        'quality' => $generation->quality->value,
        'reference_images' => $generation->reference_images,
        'metadata' => [SubmitGenerationJob::METADATA_KEY => (string) $generation->id],
        'image_url' => $succeeded ? 'https://pixelforge.promptedit.dev/files/gen.png?signature=abc' : null,
        'image_url_expires_at' => $succeeded ? '2037-11-05T14:03:29Z' : null,
        'usage' => $succeeded ? [
            'input_text_tokens' => 12,
            'input_image_tokens' => 765,
            'output_tokens' => 6450,
            'reasoning_tokens' => 3184,
            'total_tokens' => 10411,
        ] : null,
        'rates' => [
            'input_text_tokens' => '5.00',
            'input_image_tokens' => '10.00',
            'output_tokens' => '40.00',
            'reasoning_tokens' => '12.50',
        ],
        'error' => $failed ? ['code' => 'generation_failed', 'message' => 'The model could not produce an image for this prompt.'] : null,
        'created_at' => '2026-11-04T14:03:11Z',
        'started_at' => $status === 'queued' ? null : '2026-11-04T14:03:12Z',
        'completed_at' => $succeeded || $failed ? '2026-11-04T14:03:29Z' : null,
    ], $overrides);
}

function webhookSignature(string $body, ?int $timestamp = null, string $secret = WEBHOOK_SECRET): string
{
    $timestamp ??= now()->getTimestamp();

    return "t={$timestamp},v1=".(new WebhookSignature($secret))->sign($timestamp, $body);
}

/**
 * Posts a raw body to the webhook endpoint. Signed with a fresh timestamp
 * unless a header is given; null sends no signature header at all.
 *
 * @param  array<string, mixed>|string  $body
 */
function postWebhook(array|string $body, string|false|null $signature = false, int $attempt = 1): TestResponse
{
    $raw = is_string($body) ? $body : json_encode($body, JSON_THROW_ON_ERROR);

    $server = [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_PIXELFORGE_DELIVERY_ATTEMPT' => (string) $attempt,
    ];

    if ($signature !== null) {
        $server['HTTP_PIXELFORGE_SIGNATURE'] = $signature === false ? webhookSignature($raw) : $signature;
    }

    return test()->call('POST', '/webhooks/pixelforge', server: $server, content: $raw);
}

/**
 * Stores an event the way the endpoint does and runs its job.
 *
 * @param  array<string, mixed>  $body
 */
function processWebhook(array $body): WebhookEvent
{
    $event = WebhookEvent::factory()->create([
        'event_id' => $body['id'],
        'type' => $body['type'],
        'pixelforge_generation_id' => $body['data']['object']['id'] ?? null,
        'payload' => json_encode($body, JSON_THROW_ON_ERROR),
    ]);

    (new ProcessWebhookEventJob($event))->handle();

    return $event->refresh();
}

function expectProcessed(WebhookEvent $event, WebhookEventOutcome $outcome): void
{
    expect($event->processed_at)->not->toBeNull()
        ->and($event->outcome)->toBe($outcome);
}

/**
 * A succeeded generation queues the image copy; answer it from the host pixelforgeObject() uses.
 */
function fakeResultImages(): void
{
    Http::fake(['pixelforge.promptedit.dev/files/*' => Http::response("\x89PNG\r\n\x1a\nimage")]);
}

<?php

use App\Http\Middleware\VerifyPixelforgeSignature;
use App\Jobs\ProcessWebhookEventJob;
use App\Models\Generation;
use App\Models\WebhookEvent;
use App\Services\Pixelforge\Enums\GenerationStatus;
use App\Services\Pixelforge\Enums\WebhookEventOutcome;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;

require_once __DIR__.'/WebhookHelpers.php';

beforeEach(function () {
    fakeResultImages();
    config(['services.pixelforge.webhook_secret' => WEBHOOK_SECRET]);
    Queue::fake();
    Log::spy();
});

function expectRejectedWithoutSecret(): void
{
    Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context): bool {
        $logged = json_encode($context, JSON_THROW_ON_ERROR);

        return $message === 'Rejected Pixelforge webhook.'
            && ! str_contains($logged, WEBHOOK_SECRET)
            && ! str_contains($logged, '"data"');
    })->once();

    expect(WebhookEvent::count())->toBe(0);
    Queue::assertNothingPushed();
}

it('is registered outside the web middleware group', function () {
    $route = Route::getRoutes()->getByName('webhooks.pixelforge');

    expect($route?->gatherMiddleware())
        ->not->toContain('web')
        ->toContain('throttle:pixelforge-webhooks', VerifyPixelforgeSignature::class);
});

it('stores and queues an event with a valid signature', function () {
    $body = pixelforgeEvent('generation.processing', ['id' => 'gen_abc', 'status' => 'processing'], 'evt_valid');
    $raw = json_encode($body, JSON_THROW_ON_ERROR);

    postWebhook($raw, attempt: 2)->assertNoContent();

    $event = WebhookEvent::query()->sole();

    expect($event->event_id)->toBe('evt_valid')
        ->and($event->type)->toBe('generation.processing')
        ->and($event->pixelforge_generation_id)->toBe('gen_abc')
        ->and($event->payload)->toBe($raw)
        ->and($event->delivery_attempt)->toBe(2)
        ->and($event->processed_at)->toBeNull();

    Queue::assertPushed(ProcessWebhookEventJob::class, fn (ProcessWebhookEventJob $job) => $job->event->is($event));
});

it('accepts a signature next to one made with another secret', function () {
    $raw = json_encode(pixelforgeEvent('ping'), JSON_THROW_ON_ERROR);
    $t = now()->getTimestamp();
    $other = webhookSignature($raw, $t, 'whsec_old_secret');
    $ours = webhookSignature($raw, $t);

    postWebhook($raw, $other.','.substr($ours, strpos($ours, 'v1=')))->assertNoContent();
});

it('rejects a bad signature', function () {
    $raw = json_encode(pixelforgeEvent('ping'), JSON_THROW_ON_ERROR);

    postWebhook($raw, webhookSignature($raw, secret: 'whsec_wrong'))->assertBadRequest();

    expectRejectedWithoutSecret();
});

it('rejects a body changed after signing', function () {
    $raw = json_encode(pixelforgeEvent('ping'), JSON_THROW_ON_ERROR);

    postWebhook($raw.' ', webhookSignature($raw))->assertBadRequest();

    expectRejectedWithoutSecret();
});

it('rejects a missing signature header', function () {
    postWebhook(pixelforgeEvent('ping'), null)->assertBadRequest();

    expectRejectedWithoutSecret();
});

it('rejects a malformed signature header', function (string $header) {
    postWebhook(pixelforgeEvent('ping'), $header)->assertBadRequest();

    expectRejectedWithoutSecret();
})->with([
    'empty' => '',
    'no timestamp' => 'v1='.str_repeat('a', 64),
    'no signature' => 't=1762265009',
    'short signature' => 't=1762265009,v1=abc',
    'non-numeric timestamp' => 't=soon,v1='.str_repeat('a', 64),
    'two timestamps' => 't=1,t=2,v1='.str_repeat('a', 64),
    'garbage' => 'nonsense',
]);

it('rejects a timestamp older than five minutes', function () {
    $raw = json_encode(pixelforgeEvent('ping'), JSON_THROW_ON_ERROR);

    postWebhook($raw, webhookSignature($raw, now()->getTimestamp() - 301))->assertBadRequest();

    expectRejectedWithoutSecret();
});

it('rejects a timestamp more than five minutes in the future', function () {
    $raw = json_encode(pixelforgeEvent('ping'), JSON_THROW_ON_ERROR);

    postWebhook($raw, webhookSignature($raw, now()->getTimestamp() + 301))->assertBadRequest();

    expectRejectedWithoutSecret();
});

it('accepts a timestamp right at the five minute edge', function (int $offset) {
    $this->freezeTime();
    $raw = json_encode(pixelforgeEvent('ping'), JSON_THROW_ON_ERROR);

    postWebhook($raw, webhookSignature($raw, now()->getTimestamp() + $offset))->assertNoContent();
})->with([-300, 300]);

it('refuses every webhook with a 5xx while no secret is configured', function () {
    config(['services.pixelforge.webhook_secret' => '']);
    $raw = json_encode(pixelforgeEvent('ping'), JSON_THROW_ON_ERROR);

    postWebhook($raw, webhookSignature($raw, secret: 'x'))->assertServerError();

    Log::shouldHaveReceived('critical')->once();
    expect(WebhookEvent::count())->toBe(0);
});

it('rejects a signed body that is not valid JSON', function () {
    postWebhook('{"id": "evt_1", "type": ')->assertBadRequest();

    expectRejectedWithoutSecret();
});

it('rejects signed JSON without an event id or type', function (string $raw) {
    postWebhook($raw)->assertBadRequest();

    expectRejectedWithoutSecret();
})->with([
    'not an object' => '"ping"',
    'no id' => '{"type":"ping","data":{"object":{}}}',
    'no type' => '{"id":"evt_1","data":{"object":{}}}',
    'numeric id' => '{"id":42,"type":"ping"}',
]);

it('stores a duplicate event id once and processes it once', function () {
    $body = pixelforgeEvent('ping', [], 'evt_dup');

    postWebhook($body)->assertNoContent();
    Queue::assertPushed(ProcessWebhookEventJob::class, 1);

    (new ProcessWebhookEventJob(WebhookEvent::query()->sole()))->handle();

    postWebhook($body, attempt: 2)->assertNoContent();
    postWebhook($body, attempt: 3)->assertNoContent();

    $event = WebhookEvent::query()->sole();

    expect($event->outcome)->toBe(WebhookEventOutcome::Ignored)
        ->and($event->delivery_attempt)->toBe(3);

    Queue::assertPushed(ProcessWebhookEventJob::class, 1);
});

it('queues a stored but unprocessed event again on redelivery', function () {
    $body = pixelforgeEvent('ping', [], 'evt_retry');
    $stored = WebhookEvent::factory()->create([
        'event_id' => 'evt_retry',
        'type' => 'ping',
        'payload' => json_encode($body, JSON_THROW_ON_ERROR),
    ]);

    postWebhook($body, attempt: 2)->assertNoContent();

    expect(WebhookEvent::count())->toBe(1);
    Queue::assertPushed(ProcessWebhookEventJob::class, fn (ProcessWebhookEventJob $job) => $job->event->is($stored));
});

it('raises the stored delivery attempt on redelivery but never lowers it', function () {
    $body = pixelforgeEvent('ping', [], 'evt_attempts');

    postWebhook($body, attempt: 2)->assertNoContent();
    postWebhook($body, attempt: 4)->assertNoContent();
    expect(WebhookEvent::query()->sole()->delivery_attempt)->toBe(4);

    postWebhook($body, attempt: 3)->assertNoContent();
    expect(WebhookEvent::query()->sole()->delivery_attempt)->toBe(4);
});

it('fills in a missing delivery attempt on redelivery', function () {
    $body = pixelforgeEvent('ping', [], 'evt_no_attempt');
    WebhookEvent::factory()->create([
        'event_id' => 'evt_no_attempt',
        'type' => 'ping',
        'payload' => json_encode($body, JSON_THROW_ON_ERROR),
        'delivery_attempt' => null,
    ]);

    postWebhook($body, attempt: 2)->assertNoContent();

    expect(WebhookEvent::query()->sole()->delivery_attempt)->toBe(2);
});

it('does not process the event inside the request', function () {
    $generation = Generation::factory()->submitted()->create();

    postWebhook(pixelforgeEvent('generation.succeeded', pixelforgeObject($generation, 'succeeded')))->assertNoContent();

    expect($generation->refresh()->status)->toBe(GenerationStatus::Queued)
        ->and($generation->usage)->toBeNull()
        ->and(WebhookEvent::query()->sole()->processed_at)->toBeNull()
        ->and(WebhookEvent::query()->sole()->generation_id)->toBeNull();

    Queue::assertPushed(ProcessWebhookEventJob::class, 1);
});

it('processes the event end to end once the queue runs it', function () {
    // Undo Queue::fake() so the sync connection from phpunit.xml runs the job.
    app()->forgetInstance('queue');
    Queue::clearResolvedInstance('queue');

    $generation = Generation::factory()->processing()->create();

    postWebhook(pixelforgeEvent('generation.succeeded', pixelforgeObject($generation, 'succeeded')))->assertNoContent();

    expect($generation->refresh()->status)->toBe(GenerationStatus::Succeeded)
        ->and(WebhookEvent::query()->sole()->outcome)->toBe(WebhookEventOutcome::Applied);
});

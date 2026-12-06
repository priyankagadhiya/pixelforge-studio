<?php

use App\Jobs\ProcessWebhookEventJob;
use App\Jobs\SubmitGenerationJob;
use App\Models\Generation;
use App\Models\WebhookEvent;
use App\Services\Pixelforge\Enums\GenerationStatus;
use App\Services\Pixelforge\Enums\WebhookEventOutcome;
use App\Services\Pixelforge\PixelforgeClient;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

require_once __DIR__.'/WebhookHelpers.php';

beforeEach(function () {
    Log::spy();
});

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

it('moves a queued generation to processing', function () {
    $generation = Generation::factory()->submitted()->create();
    expect($generation->status)->toBe(GenerationStatus::Queued);

    $event = processWebhook(pixelforgeEvent('generation.processing', pixelforgeObject($generation, 'processing')));

    expectProcessed($event, WebhookEventOutcome::Applied);
    expect($event->generation_id)->toBe($generation->id)
        ->and($generation->refresh()->status)->toBe(GenerationStatus::Processing);
});

it('stores usage and the image link on success', function () {
    $generation = Generation::factory()->processing()->create();

    $event = processWebhook(pixelforgeEvent('generation.succeeded', pixelforgeObject($generation, 'succeeded')));

    expectProcessed($event, WebhookEventOutcome::Applied);

    $generation->refresh();

    expect($generation->status)->toBe(GenerationStatus::Succeeded)
        ->and($generation->usage?->totalTokens)->toBe(10411)
        ->and($generation->usage?->reasoningTokens)->toBe(3184)
        ->and($generation->image_url)->toBe('https://pixelforge.promptedit.dev/files/gen.png?signature=abc')
        ->and($generation->image_url_expires_at?->toIso8601ZuluString())->toBe('2026-11-05T14:03:29Z')
        ->and($generation->completed_at?->toIso8601ZuluString())->toBe('2026-11-04T14:03:29Z')
        ->and($generation->failure_code)->toBeNull();
});

it('goes by the object status, not the event type', function () {
    $generation = Generation::factory()->processing()->create();

    // A generation.processing delivery whose object is already succeeded.
    processWebhook(pixelforgeEvent('generation.processing', pixelforgeObject($generation, 'succeeded')));

    expect($generation->refresh()->status)->toBe(GenerationStatus::Succeeded);
});

it('stores the error and never bills a failed generation', function () {
    $generation = Generation::factory()->processing()->create();

    $event = processWebhook(pixelforgeEvent('generation.failed', pixelforgeObject($generation, 'failed', [
        'error' => ['code' => 'internal_error', 'message' => 'Something went wrong on our side.'],
    ])));

    expectProcessed($event, WebhookEventOutcome::Applied);

    $generation->refresh();

    expect($generation->status)->toBe(GenerationStatus::Failed)
        ->and($generation->failure_code)->toBe('internal_error')
        ->and($generation->failure_message)->toBe('Something went wrong on our side.')
        ->and($generation->usage)->toBeNull()
        ->and($generation->provider_cost)->toBeNull()
        ->and($generation->customer_charge)->toBeNull();
});

it('keeps a succeeded generation when a late processing event arrives', function () {
    $generation = Generation::factory()->processing()->create();
    processWebhook(pixelforgeEvent('generation.succeeded', pixelforgeObject($generation, 'succeeded')));

    $late = processWebhook(pixelforgeEvent('generation.processing', pixelforgeObject($generation, 'processing')));

    expectProcessed($late, WebhookEventOutcome::Stale);
    expect($generation->refresh()->status)->toBe(GenerationStatus::Succeeded)
        ->and($generation->usage?->totalTokens)->toBe(10411);

    Log::shouldHaveReceived('log')->withArgs(fn (string $level, string $message) => $level === 'info'
        && str_contains($message, 'behind the generation'))->once();
});

it('never moves a failed generation to succeeded or back to processing', function (string $status) {
    $generation = Generation::factory()->failed()->create();

    processWebhook(pixelforgeEvent("generation.{$status}", pixelforgeObject($generation, $status)));

    expect($generation->refresh()->status)->toBe(GenerationStatus::Failed);
})->with(['processing', 'succeeded']);

it('treats a second event for the status already reached as stale', function () {
    $generation = Generation::factory()->processing()->create();
    processWebhook(pixelforgeEvent('generation.succeeded', pixelforgeObject($generation, 'succeeded')));
    $completedAt = $generation->refresh()->completed_at;

    $again = processWebhook(pixelforgeEvent('generation.succeeded', pixelforgeObject($generation, 'succeeded', [
        'image_url' => 'https://pixelforge.promptedit.dev/files/other.png',
    ])));

    expectProcessed($again, WebhookEventOutcome::Stale);
    expect($generation->refresh()->image_url)->toBe('https://pixelforge.promptedit.dev/files/gen.png?signature=abc')
        ->and($generation->completed_at?->equalTo($completedAt))->toBeTrue();
});

it('matches by metadata when the webhook beats the create response, and the 202 keeps it', function () {
    $generation = Generation::factory()->create();
    $pixelforgeId = 'gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K';

    app()->instance(PixelforgeClient::class, new PixelforgeClient('https://pixelforge.test/v1', 'pf_test_key'));
    Http::preventStrayRequests();
    Http::fake(['https://pixelforge.test/v1/generations' => function () use ($generation, $pixelforgeId) {
        // The webhook lands while our create call is still waiting for its 202.
        $event = processWebhook(pixelforgeEvent('generation.processing', pixelforgeObject($generation, 'processing', ['id' => $pixelforgeId])));

        expectProcessed($event, WebhookEventOutcome::Applied);
        expect($event->generation_id)->toBe($generation->id)
            ->and(Generation::findOrFail($generation->id)->pixelforge_id)->toBe($pixelforgeId);

        return Http::response(pixelforgeObject($generation, 'queued', ['id' => $pixelforgeId]), 202);
    }]);

    $job = (new SubmitGenerationJob($generation))->withFakeQueueInteractions();
    $job->handle(app(PixelforgeClient::class));

    $generation->refresh();

    expect($generation->status)->toBe(GenerationStatus::Processing)
        ->and($generation->pixelforge_id)->toBe($pixelforgeId)
        ->and($generation->rates?->outputTokens)->toBe('40.000000000')
        ->and($generation->submitted_at)->not->toBeNull();
});

it('stores rates from the event when the webhook beats the 202', function () {
    $generation = Generation::factory()->create();

    $event = processWebhook(pixelforgeEvent('generation.processing', pixelforgeObject($generation, 'processing', [
        'rates' => ['input_text_tokens' => '5.00', 'input_image_tokens' => '10.00', 'output_tokens' => '40.00', 'reasoning_tokens' => '12.50'],
    ])));

    expectProcessed($event, WebhookEventOutcome::Applied);

    $rates = $generation->refresh()->rates;

    expect($rates?->inputTextTokens)->toBe('5.000000000')
        ->and($rates?->inputImageTokens)->toBe('10.000000000')
        ->and($rates?->outputTokens)->toBe('40.000000000')
        ->and($rates?->reasoningTokens)->toBe('12.500000000');
});

it('never overwrites rates already stored', function () {
    $generation = Generation::factory()->processing()->create();

    processWebhook(pixelforgeEvent('generation.succeeded', pixelforgeObject($generation, 'succeeded', [
        'rates' => ['input_text_tokens' => '9.00', 'input_image_tokens' => '9.00', 'output_tokens' => '99.00', 'reasoning_tokens' => '9.00'],
    ])));

    expect($generation->refresh()->status)->toBe(GenerationStatus::Succeeded)
        ->and($generation->rates?->outputTokens)->toBe('40.000000000')
        ->and($generation->rates?->inputTextTokens)->toBe('5.000000000');
});

it('applies one event once when two queued copies run', function () {
    $generation = Generation::factory()->processing()->create();
    $body = pixelforgeEvent('generation.succeeded', pixelforgeObject($generation, 'succeeded'));
    $event = WebhookEvent::factory()->create([
        'event_id' => $body['id'],
        'type' => $body['type'],
        'payload' => json_encode($body, JSON_THROW_ON_ERROR),
    ]);

    $countingJob = fn (WebhookEvent $event) => new class($event) extends ProcessWebhookEventJob
    {
        public static int $charges = 0;

        protected function charge(Generation $generation): void
        {
            self::$charges++;
        }
    };

    // Both copies hold the event as it was when queued: unprocessed.
    $first = $countingJob(WebhookEvent::findOrFail($event->id));
    $second = $countingJob(WebhookEvent::findOrFail($event->id));

    $first->handle();
    $processedAt = $event->refresh()->processed_at;

    $this->travel(5)->seconds();
    $second->handle();

    expect($first::$charges)->toBe(1)
        ->and($event->refresh()->processed_at?->equalTo($processedAt))->toBeTrue()
        ->and($event->outcome)->toBe(WebhookEventOutcome::Applied)
        ->and($generation->refresh()->status)->toBe(GenerationStatus::Succeeded);

    Log::shouldHaveReceived('log')->withArgs(fn (string $level, string $message) => $message === 'Applied Pixelforge webhook.')->once();
});

it('does not match by metadata when the row has another Pixelforge id', function () {
    $generation = Generation::factory()->submitted()->create();

    $event = processWebhook(pixelforgeEvent('generation.processing', pixelforgeObject($generation, 'processing', ['id' => 'gen_someone_else'])));

    expectProcessed($event, WebhookEventOutcome::Unmatched);
    expect($generation->refresh()->status)->toBe(GenerationStatus::Queued)
        ->and($generation->pixelforge_id)->not->toBe('gen_someone_else');
});

it('records an unbilled loss when a failed row succeeds at Pixelforge', function () {
    // We gave up after timeouts, but the create call had gone through.
    $generation = Generation::factory()->create();
    $generation->transitionTo(GenerationStatus::Failed, [
        'failure_code' => 'submission_failed',
        'failure_message' => 'The generation could not be submitted. Please try again.',
    ]);

    $event = processWebhook(pixelforgeEvent('generation.succeeded', pixelforgeObject($generation, 'succeeded', [
        'id' => 'gen_late_success',
    ])));

    expectProcessed($event, WebhookEventOutcome::UnbilledLoss);

    $generation->refresh();

    expect($event->generation_id)->toBe($generation->id)
        ->and($generation->status)->toBe(GenerationStatus::Failed)
        ->and($generation->failure_code)->toBe('submission_failed')
        ->and($generation->pixelforge_id)->toBe('gen_late_success')
        ->and($generation->usage?->totalTokens)->toBe(10411)
        ->and($generation->rates?->reasoningTokens)->toBe('12.500000000')
        ->and($generation->image_url)->toBeNull()
        ->and($generation->provider_cost)->toBeNull()
        ->and($generation->customer_charge)->toBeNull();

    Log::shouldHaveReceived('log')->withArgs(fn (string $level, string $message) => $level === 'warning'
        && str_contains($message, 'unbilled loss'))->once();
});

it('keeps stored rates on an unbilled loss', function () {
    $generation = Generation::factory()->failed()->create();

    $event = processWebhook(pixelforgeEvent('generation.succeeded', pixelforgeObject($generation, 'succeeded', [
        'rates' => ['input_text_tokens' => '9.00', 'input_image_tokens' => '9.00', 'output_tokens' => '99.00', 'reasoning_tokens' => '9.00'],
    ])));

    expectProcessed($event, WebhookEventOutcome::UnbilledLoss);
    expect($generation->refresh()->rates?->outputTokens)->toBe('40.000000000')
        ->and($generation->usage?->totalTokens)->toBe(10411);
});

it('marks a ping processed and does nothing else', function () {
    $generation = Generation::factory()->processing()->create();

    $event = processWebhook(pixelforgeEvent('ping'));

    expectProcessed($event, WebhookEventOutcome::Ignored);
    expect($event->generation_id)->toBeNull()
        ->and($generation->refresh()->status)->toBe(GenerationStatus::Processing);
});

it('marks an unknown event type processed and does nothing else', function () {
    $generation = Generation::factory()->processing()->create();

    $event = processWebhook(pixelforgeEvent('generation.archived', pixelforgeObject($generation, 'succeeded')));

    expectProcessed($event, WebhookEventOutcome::Ignored);
    expect($generation->refresh()->status)->toBe(GenerationStatus::Processing);
});

it('marks an event for an unknown generation unmatched without throwing', function () {
    $event = processWebhook(pixelforgeEvent('generation.succeeded', [
        'id' => 'gen_nobody',
        'object' => 'generation',
        'status' => 'succeeded',
        'metadata' => [],
    ]));

    expectProcessed($event, WebhookEventOutcome::Unmatched);
    expect($event->generation_id)->toBeNull();

    Log::shouldHaveReceived('log')->withArgs(fn (string $level, string $message, array $context) => $level === 'warning'
        && str_contains($message, 'No generation matches')
        && $context['pixelforge_id'] === 'gen_nobody')->once();
});

it('marks an event with a broken generation object as invalid', function () {
    $generation = Generation::factory()->processing()->create();

    $event = processWebhook(pixelforgeEvent('generation.succeeded', pixelforgeObject($generation, 'succeeded', [
        'usage' => null,
    ])));

    expectProcessed($event, WebhookEventOutcome::InvalidPayload);
    expect($generation->refresh()->status)->toBe(GenerationStatus::Processing);
});

it('skips an event that is already processed', function () {
    $generation = Generation::factory()->submitted()->create();
    $event = WebhookEvent::factory()->forGeneration($generation)->processed()->create();

    (new ProcessWebhookEventJob($event))->handle();

    expect($event->refresh()->outcome)->toBeNull()
        ->and($generation->refresh()->status)->toBe(GenerationStatus::Queued);
});

it('never logs the payload', function () {
    $generation = Generation::factory()->processing()->create();

    processWebhook(pixelforgeEvent('generation.succeeded', pixelforgeObject($generation, 'succeeded')));

    Log::shouldNotHaveReceived('log', fn (string $level, string $message, array $context) => str_contains(
        json_encode($context, JSON_THROW_ON_ERROR),
        'signature=abc',
    ));
});

it('fails the generation even when the failed event has missing or bad rates', function (mixed $rates) {
    // Webhook before our 202: no rates stored yet.
    $generation = Generation::factory()->create();

    $object = pixelforgeObject($generation, 'failed');

    if ($rates === 'absent') {
        unset($object['rates']);
    } else {
        $object['rates'] = $rates;
    }

    $event = processWebhook(pixelforgeEvent('generation.failed', $object));

    expectProcessed($event, WebhookEventOutcome::Applied);

    $generation->refresh();

    expect($generation->status)->toBe(GenerationStatus::Failed)
        ->and($generation->failure_code)->toBe('generation_failed')
        ->and($generation->rates)->toBeNull()
        ->and($generation->provider_cost)->toBeNull()
        ->and($generation->customer_charge)->toBeNull();

    Log::shouldHaveReceived('log')->withArgs(fn (string $level, string $message) => $level === 'warning'
        && str_contains($message, 'unusable rates'))->once();
})->with([
    'absent' => 'absent',
    'null' => [null],
    'not an object' => 'cheap',
    'missing a rate' => [['input_text_tokens' => '5.00', 'input_image_tokens' => '10.00', 'output_tokens' => '40.00']],
    'numeric rate' => [['input_text_tokens' => 5, 'input_image_tokens' => '10.00', 'output_tokens' => '40.00', 'reasoning_tokens' => '12.50']],
]);

it('still stores good rates from a failed event when none are stored', function () {
    $generation = Generation::factory()->create();

    processWebhook(pixelforgeEvent('generation.failed', pixelforgeObject($generation, 'failed')));

    expect($generation->refresh()->status)->toBe(GenerationStatus::Failed)
        ->and($generation->rates?->outputTokens)->toBe('40.000000000');
});

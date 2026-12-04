<?php

use App\Jobs\SubmitGenerationJob;
use App\Models\Generation;
use App\Services\Pixelforge\Data\TokenRates;
use App\Services\Pixelforge\Enums\GenerationQuality;
use App\Services\Pixelforge\Enums\GenerationSize;
use App\Services\Pixelforge\Enums\GenerationStatus;
use App\Services\Pixelforge\Exceptions\ConnectionFailedException;
use App\Services\Pixelforge\Exceptions\OverloadedException;
use App\Services\Pixelforge\PixelforgeClient;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

const SUBMIT_BASE = 'https://pixelforge.test/v1';
const SUBMIT_KEY = 'pf_test_secret_key';

beforeEach(function () {
    app()->instance(PixelforgeClient::class, new PixelforgeClient(SUBMIT_BASE, SUBMIT_KEY));
    Http::preventStrayRequests();
    Log::spy();

    $this->generation = Generation::factory()->create([
        'prompt' => 'A lighthouse on a cliff at dawn',
        'size' => GenerationSize::Landscape,
        'quality' => GenerationQuality::High,
        'reference_images' => ['https://example.com/style.png'],
    ]);
});

function acceptedBody(Generation $generation, array $overrides = []): array
{
    return array_merge([
        'id' => 'gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K',
        'object' => 'generation',
        'status' => 'queued',
        'prompt' => $generation->prompt,
        'size' => $generation->size->value,
        'quality' => $generation->quality->value,
        'reference_images' => $generation->reference_images,
        'metadata' => [SubmitGenerationJob::METADATA_KEY => (string) $generation->id],
        'image_url' => null,
        'image_url_expires_at' => null,
        'usage' => null,
        'rates' => [
            'input_text_tokens' => '5.00',
            'input_image_tokens' => '10.00',
            'output_tokens' => '40.00',
            'reasoning_tokens' => '12.50',
        ],
        'error' => null,
        'created_at' => '2026-11-04T14:03:11Z',
        'started_at' => null,
        'completed_at' => null,
    ], $overrides);
}

function errorBody(string $type, string $code, string $message = 'Nope.'): array
{
    return ['error' => ['type' => $type, 'code' => $code, 'message' => $message]];
}

function runSubmit(Generation $generation, int $attempt = 1, ?SubmitGenerationJob $job = null): SubmitGenerationJob
{
    $job = ($job ?? new SubmitGenerationJob($generation))->withFakeQueueInteractions();
    $job->job->attempts = $attempt;
    $job->handle(app(PixelforgeClient::class));

    return $job;
}

/**
 * What the webhook task will do when generation.processing arrives early.
 */
function webhookMarksProcessing(Generation $generation, ?string $pixelforgeId): void
{
    $generation = Generation::findOrFail($generation->id);
    $generation->transitionTo(GenerationStatus::Processing, ['pixelforge_id' => $pixelforgeId]);
}

/**
 * Asserts the release delay is Retry-After plus the backoff for this attempt,
 * with jitter on top.
 */
function expectReleasedAfter(SubmitGenerationJob $job, int $retryAfter, int $attempt = 1): void
{
    $job->assertReleased();

    $minimum = $retryAfter + min(SubmitGenerationJob::BACKOFF_CAP, SubmitGenerationJob::BACKOFF_BASE * 2 ** ($attempt - 1));

    expect($job->job->releaseDelay)->toBeGreaterThanOrEqual($minimum)
        ->toBeLessThanOrEqual($minimum + SubmitGenerationJob::JITTER_MAX);
}

function expectRejected(Generation $generation, string $code): void
{
    $generation->refresh();

    expect($generation->status)->toBe(GenerationStatus::Failed)
        ->and($generation->failure_code)->toBe($code)
        ->and($generation->failure_message)->not->toBeEmpty()
        ->and($generation->pixelforge_id)->toBeNull()
        ->and($generation->provider_cost)->toBeNull()
        ->and($generation->customer_charge)->toBeNull();
}

it('submits the generation with its idempotency key and our id in metadata', function () {
    Http::fake([SUBMIT_BASE.'/generations' => Http::response(acceptedBody($this->generation), 202)]);

    runSubmit($this->generation)->assertNotReleased()->assertNotFailed();

    Http::assertSent(fn (Request $request) => $request->hasHeader('Idempotency-Key', $this->generation->idempotency_key)
        && $request->data() === [
            'prompt' => 'A lighthouse on a cliff at dawn',
            'size' => '1536x1024',
            'quality' => 'high',
            'reference_images' => ['https://example.com/style.png'],
            'metadata' => ['generation_id' => (string) $this->generation->id],
        ]);

    $generation = $this->generation->refresh();

    expect($generation->pixelforge_id)->toBe('gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K')
        ->and($generation->status)->toBe(GenerationStatus::Queued)
        ->and($generation->rates?->outputTokens)->toBe('40.000000000')
        ->and($generation->rates?->inputImageTokens)->toBe('10.000000000')
        ->and($generation->submitted_at)->not->toBeNull()
        ->and($generation->failure_code)->toBeNull();

    Log::shouldHaveReceived('log')->with('info', 'Generation accepted by Pixelforge.', Mockery::on(
        fn (array $context) => $context['generation_id'] === $generation->id,
    ));
});

it('treats an idempotent replay as success', function () {
    Http::fake([SUBMIT_BASE.'/generations' => Http::response(
        acceptedBody($this->generation, ['status' => 'processing', 'started_at' => '2026-11-04T14:03:15Z']),
        202,
        ['Idempotent-Replayed' => 'true'],
    )]);

    runSubmit($this->generation, attempt: 3)->assertNotReleased()->assertNotFailed();

    $generation = $this->generation->refresh();

    expect($generation->pixelforge_id)->toBe('gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K')
        ->and($generation->submitted_at)->not->toBeNull()
        ->and($generation->status)->toBe(GenerationStatus::Queued);
});

it('does not send a generation that already has a Pixelforge id', function () {
    Http::fake();
    $generation = Generation::factory()->submitted()->create();

    runSubmit($generation)->assertNotReleased()->assertNotFailed();

    Http::assertNothingSent();
});

it('does not send a generation that is no longer queued', function () {
    Http::fake();
    $this->generation->transitionTo(GenerationStatus::Failed, ['failure_code' => 'x', 'failure_message' => 'x']);

    runSubmit($this->generation)->assertNotReleased()->assertNotFailed();

    Http::assertNothingSent();
});

it('releases after Retry-After plus backoff on a rate limit', function () {
    Http::fake([SUBMIT_BASE.'/generations' => Http::response(
        errorBody('rate_limit_error', 'rate_limit_exceeded'), 429, ['Retry-After' => '17'],
    )]);

    $job = runSubmit($this->generation);

    expectReleasedAfter($job, 17);
    $job->assertNotFailed();
    expect($this->generation->refresh()->status)->toBe(GenerationStatus::Queued);
});

it('grows the backoff with each attempt', function () {
    Http::fake([SUBMIT_BASE.'/generations' => Http::response(
        errorBody('rate_limit_error', 'rate_limit_exceeded'), 429, ['Retry-After' => '3'],
    )]);

    expectReleasedAfter(runSubmit($this->generation, attempt: 3), 3, attempt: 3);
});

it('caps the backoff', function () {
    $job = new SubmitGenerationJob($this->generation);

    expect($job->delayFor(20))->toBeLessThanOrEqual(SubmitGenerationJob::BACKOFF_CAP + SubmitGenerationJob::JITTER_MAX)
        ->and($job->delayFor(20))->toBeGreaterThanOrEqual(SubmitGenerationJob::BACKOFF_CAP);
});

it('releases after Retry-After on a concurrency limit', function () {
    Http::fake([SUBMIT_BASE.'/generations' => Http::response(
        errorBody('rate_limit_error', 'concurrency_limit_exceeded'), 429, ['Retry-After' => '5'],
    )]);

    $job = runSubmit($this->generation);

    expectReleasedAfter($job, 5);
    expect($this->generation->refresh()->status)->toBe(GenerationStatus::Queued);
});

it('releases after Retry-After when Pixelforge is overloaded', function () {
    Http::fake([SUBMIT_BASE.'/generations' => Http::response(
        errorBody('api_error', 'overloaded'), 503, ['Retry-After' => '2'],
    )]);

    $job = runSubmit($this->generation);

    expectReleasedAfter($job, 2);
    expect($this->generation->refresh()->status)->toBe(GenerationStatus::Queued);
});

it('fails without retrying when the daily limit is reached', function () {
    Http::fake([SUBMIT_BASE.'/generations' => Http::response(
        errorBody('rate_limit_error', 'daily_limit_exceeded'), 429,
    )]);

    runSubmit($this->generation)->assertNotReleased();

    expectRejected($this->generation, 'daily_limit_exceeded');
});

it('fails without retrying on a content policy violation', function () {
    Http::fake([SUBMIT_BASE.'/generations' => Http::response(
        errorBody('invalid_request_error', 'content_policy_violation'), 400,
    )]);

    runSubmit($this->generation)->assertNotReleased()->assertNotFailed();

    expectRejected($this->generation, 'content_policy_violation');
});

it('fails without retrying on an invalid API key, logs it as critical and never logs the key', function () {
    Http::fake([SUBMIT_BASE.'/generations' => Http::response(
        errorBody('authentication_error', 'invalid_api_key', 'Invalid key Bearer '.SUBMIT_KEY), 401,
    )]);

    runSubmit($this->generation)->assertNotReleased()->assertNotFailed();

    expectRejected($this->generation, 'invalid_api_key');

    Log::shouldHaveReceived('log')->with('critical', 'Submission rejected by Pixelforge.', Mockery::on(
        fn (array $context) => $context['generation_id'] === $this->generation->id
            && ! str_contains(json_encode($context), SUBMIT_KEY),
    ));
    expect($this->generation->failure_message)->not->toContain(SUBMIT_KEY);
});

it('fails without retrying when the idempotency key was reused', function () {
    Http::fake([SUBMIT_BASE.'/generations' => Http::response(
        errorBody('idempotency_error', 'idempotency_key_reused'), 409,
    )]);

    runSubmit($this->generation)->assertNotReleased()->assertNotFailed();

    expectRejected($this->generation, 'idempotency_key_reused');
});

it('fails without retrying on a validation error', function () {
    Http::fake([SUBMIT_BASE.'/generations' => Http::response(
        ['error' => [
            'type' => 'invalid_request_error',
            'code' => 'validation_failed',
            'message' => 'The prompt field is required.',
            'param' => 'prompt',
            'errors' => ['prompt' => ['The prompt field is required.']],
        ]], 422,
    )]);

    runSubmit($this->generation)->assertNotReleased()->assertNotFailed();

    expectRejected($this->generation, 'validation_failed');
    expect($this->generation->failure_message)->toContain('The prompt field is required.');
});

it('retries a connection timeout with the same key and succeeds', function () {
    Http::fake([SUBMIT_BASE.'/generations' => Http::sequence()
        ->pushFailedConnection('cURL error 28: Operation timed out')
        ->push(acceptedBody($this->generation), 202, ['Idempotent-Replayed' => 'true']),
    ]);

    $first = runSubmit($this->generation);

    $first->assertReleased();
    expect($this->generation->refresh()->pixelforge_id)->toBeNull();

    runSubmit($this->generation, attempt: 2)->assertNotReleased()->assertNotFailed();

    $keys = Http::recorded()->map(fn (array $pair) => $pair[0]->header('Idempotency-Key')[0]);

    expect($keys)->toHaveCount(2)
        ->and($keys->unique()->all())->toBe([$this->generation->idempotency_key])
        ->and(Generation::count())->toBe(1)
        ->and($this->generation->refresh()->pixelforge_id)->toBe('gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K');
});

it('retries a server error it does not recognise', function () {
    Http::fake([SUBMIT_BASE.'/generations' => Http::response('<html>Bad gateway</html>', 502)]);

    runSubmit($this->generation)->assertReleased()->assertNotFailed();

    expect($this->generation->refresh()->status)->toBe(GenerationStatus::Queued);
});

it('keeps retrying for 15 minutes after dispatch instead of a fixed number of tries', function () {
    $job = new SubmitGenerationJob($this->generation);

    expect($job->retryUntil()->getTimestamp())->toBe(now()->addMinutes(15)->getTimestamp())
        ->and(property_exists($job, 'tries'))->toBeFalse();

    Http::fake([SUBMIT_BASE.'/generations' => Http::response(
        errorBody('api_error', 'overloaded'), 503, ['Retry-After' => '2'],
    )]);

    $this->travel(10)->minutes();

    runSubmit($this->generation, attempt: 30, job: $job)->assertReleased()->assertNotFailed();
});

it('fails the job instead of releasing it past the retry window', function () {
    Http::fake([SUBMIT_BASE.'/generations' => Http::response(
        errorBody('api_error', 'overloaded'), 503, ['Retry-After' => '2'],
    )]);

    $job = new SubmitGenerationJob($this->generation);

    // Any delay (at least 2s Retry-After + 5s backoff) now lands after the deadline.
    $this->travel(15 * 60 - 5)->seconds();

    runSubmit($this->generation, job: $job)->assertNotReleased()->assertFailedWith(OverloadedException::class);
});

it('marks the generation failed when it gives up', function () {
    Http::fake([SUBMIT_BASE.'/generations' => Http::failedConnection()]);

    $job = new SubmitGenerationJob($this->generation);
    $this->travel(16)->minutes();

    runSubmit($this->generation, job: $job)->assertFailedWith(ConnectionFailedException::class);

    // The worker calls failed() after the job is marked failed.
    $job->failed($job->job->failedWith);

    expectRejected($this->generation, 'submission_failed');

    Log::shouldHaveReceived('log')->with('error', 'Gave up submitting generation.', Mockery::on(
        fn (array $context) => $context['generation_id'] === $this->generation->id,
    ));
});

it('leaves a generation alone when failed() runs after an early webhook', function () {
    webhookMarksProcessing($this->generation, 'gen_from_webhook');

    (new SubmitGenerationJob($this->generation))->failed(new ConnectionFailedException('Timed out.'));

    $generation = $this->generation->refresh();

    expect($generation->status)->toBe(GenerationStatus::Processing)
        ->and($generation->pixelforge_id)->toBe('gen_from_webhook')
        ->and($generation->failure_code)->toBeNull();
});

it('leaves a generation alone when a rejection arrives after an early webhook', function () {
    Http::fake([SUBMIT_BASE.'/generations' => function () {
        webhookMarksProcessing($this->generation, 'gen_from_webhook');

        return Http::response(errorBody('idempotency_error', 'idempotency_key_reused'), 409);
    }]);

    runSubmit($this->generation)->assertNotReleased()->assertNotFailed();

    $generation = $this->generation->refresh();

    expect($generation->status)->toBe(GenerationStatus::Processing)
        ->and($generation->failure_code)->toBeNull();
});

it('does not fail a queued generation that already has a Pixelforge id', function () {
    Http::fake([SUBMIT_BASE.'/generations' => function () {
        Generation::whereKey($this->generation->id)->update(['pixelforge_id' => 'gen_from_webhook']);

        return Http::response(errorBody('invalid_request_error', 'content_policy_violation'), 400);
    }]);

    runSubmit($this->generation);

    expect($this->generation->refresh()->status)->toBe(GenerationStatus::Queued)
        ->and($this->generation->failure_code)->toBeNull();
});

it('keeps the status a webhook set while the create call was in flight', function () {
    Http::fake([SUBMIT_BASE.'/generations' => function () {
        webhookMarksProcessing($this->generation, null);

        return Http::response(acceptedBody($this->generation), 202);
    }]);

    runSubmit($this->generation)->assertNotReleased()->assertNotFailed();

    $generation = $this->generation->refresh();

    expect($generation->status)->toBe(GenerationStatus::Processing)
        ->and($generation->pixelforge_id)->toBe('gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K')
        ->and($generation->rates?->outputTokens)->toBe('40.000000000')
        ->and($generation->submitted_at)->not->toBeNull();
});

it('keeps a Pixelforge id and rates already stored and warns when the id differs', function () {
    $submittedAt = now()->subMinute();

    Http::fake([SUBMIT_BASE.'/generations' => function () use ($submittedAt) {
        $generation = Generation::findOrFail($this->generation->id);
        $generation->forceFill([
            'rates' => new TokenRates('1.00', '2.00', '3.00', '4.00'),
            'submitted_at' => $submittedAt,
        ])->save();
        $generation->transitionTo(GenerationStatus::Processing, ['pixelforge_id' => 'gen_other']);

        return Http::response(acceptedBody($this->generation), 202);
    }]);

    runSubmit($this->generation);

    $generation = $this->generation->refresh();

    expect($generation->status)->toBe(GenerationStatus::Processing)
        ->and($generation->pixelforge_id)->toBe('gen_other')
        ->and($generation->rates?->outputTokens)->toBe('3.000000000')
        ->and($generation->submitted_at?->getTimestamp())->toBe($submittedAt->getTimestamp());

    Log::shouldHaveReceived('log')->with('warning', Mockery::pattern('/different id/'), Mockery::on(
        fn (array $context) => $context['stored_pixelforge_id'] === 'gen_other'
            && $context['returned_pixelforge_id'] === 'gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K',
    ));
});

it('never runs two attempts for the same generation at once', function () {
    $middleware = (new SubmitGenerationJob($this->generation))->middleware();

    expect($middleware)->toHaveCount(1)
        ->and($middleware[0])->toBeInstanceOf(WithoutOverlapping::class)
        ->and($middleware[0]->key)->toBe((string) $this->generation->id)
        ->and($middleware[0]->releaseAfter)->toBeGreaterThan(0)
        ->and($middleware[0]->expiresAfter)->toBeGreaterThan(15);
});

it('releases instead of running while another attempt holds the lock', function () {
    Http::fake();
    $job = (new SubmitGenerationJob($this->generation))->withFakeQueueInteractions();
    $overlap = $job->middleware()[0];

    $lock = Cache::lock($overlap->getLockKey($job), 120);
    $lock->get();

    $ran = false;
    $overlap->handle($job, function () use (&$ran) {
        $ran = true;
    });

    expect($ran)->toBeFalse();
    $job->assertReleased(10);
    Http::assertNothingSent();

    $lock->release();
});

it('leaves an accepted generation alone when failed() runs late', function () {
    $generation = Generation::factory()->submitted()->create();

    (new SubmitGenerationJob($generation))->failed(new RuntimeException('Worker died.'));

    expect($generation->refresh()->status)->toBe(GenerationStatus::Queued)
        ->and($generation->failure_code)->toBeNull();
});

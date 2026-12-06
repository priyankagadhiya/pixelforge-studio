<?php

use App\Jobs\CopyGenerationImageJob;
use App\Models\Generation;
use App\Services\Pixelforge\Enums\GenerationStatus;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/../Webhooks/WebhookHelpers.php';

beforeEach(function () {
    Queue::fake();
});

it('queues the image copy when a webhook moves a generation to succeeded with an image link', function () {
    $generation = Generation::factory()->processing()->create();

    processWebhook(pixelforgeEvent('generation.succeeded', pixelforgeObject($generation, 'succeeded')));

    Queue::assertPushed(CopyGenerationImageJob::class, 1);
    Queue::assertPushed(CopyGenerationImageJob::class, fn (CopyGenerationImageJob $job) => $job->generation->is($generation));
});

it('does not queue a copy without an image link or without a transition to succeeded', function () {
    $noImage = Generation::factory()->processing()->create();
    processWebhook(pixelforgeEvent('generation.succeeded', pixelforgeObject($noImage, 'succeeded', ['image_url' => null, 'image_url_expires_at' => null])));

    $failed = Generation::factory()->processing()->create();
    processWebhook(pixelforgeEvent('generation.failed', pixelforgeObject($failed, 'failed')));

    $done = Generation::factory()->succeeded()->create();
    processWebhook(pixelforgeEvent('generation.succeeded', pixelforgeObject($done, 'succeeded')));

    expect($noImage->refresh()->status)->toBe(GenerationStatus::Succeeded);
    Queue::assertNothingPushed();
});

it('dispatches the copy after commit', function () {
    $generation = Generation::factory()->processing()->create();

    processWebhook(pixelforgeEvent('generation.succeeded', pixelforgeObject($generation, 'succeeded')));

    Queue::assertPushed(CopyGenerationImageJob::class, fn (CopyGenerationImageJob $job) => $job->afterCommit === true);
});

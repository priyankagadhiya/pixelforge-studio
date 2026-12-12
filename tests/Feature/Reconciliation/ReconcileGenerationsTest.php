<?php

use App\Generations\ReconcileGenerations;
use App\Jobs\CopyGenerationImageJob;
use App\Models\Generation;
use App\Models\WebhookEvent;
use App\Services\Pixelforge\Data\TokenRates;
use App\Services\Pixelforge\Enums\GenerationStatus;
use App\Services\Pixelforge\Enums\WebhookEventOutcome;
use App\Services\Pixelforge\PixelforgeClient;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/../Webhooks/WebhookHelpers.php';

const RECONCILE_BASE = 'https://pixelforge.test/v1';

beforeEach(function () {
    config(['services.pixelforge.base_url' => RECONCILE_BASE]);
    app()->instance(PixelforgeClient::class, new PixelforgeClient(RECONCILE_BASE, 'pf_test_secret_key'));

    Http::preventStrayRequests();
    Log::spy();
    Queue::fake();
    Cache::flush();
});

function reconcile(): array
{
    return app(ReconcileGenerations::class)->run();
}

/**
 * Answer GET /generations/{id} from a map of Pixelforge id => body (or a ready response).
 *
 * @param  array<string, mixed>  $bodies
 */
function fakePixelforge(array $bodies): void
{
    Http::fake(function (Request $request) use ($bodies) {
        $id = basename(parse_url($request->url(), PHP_URL_PATH));
        $answer = $bodies[$id] ?? null;

        return match (true) {
            $answer === null => Http::response(['error' => ['code' => 'not_found', 'message' => 'No such generation.']], 404),
            is_callable($answer) => $answer(),
            default => Http::response($answer),
        };
    });
}

function chargeLogs(): void
{
    Log::shouldHaveReceived('info')->withArgs(fn (string $message) => $message === 'Charged generation.')->once();
}

/**
 * A processing generation nobody has touched for ten minutes.
 */
function stuckGeneration(string $status = 'processing'): Generation
{
    $generation = Generation::factory()->{$status}()->create();

    test()->travelTo(now()->addMinutes(10));

    return $generation;
}

it('applies a succeeded generation the webhook missed and charges it once', function () {
    $generation = stuckGeneration();
    fakePixelforge([$generation->pixelforge_id => pixelforgeObject($generation, 'succeeded')]);

    $report = reconcile();
    $generation->refresh();

    expect($report['generations_applied'])->toBe(1)
        ->and($generation->status)->toBe(GenerationStatus::Succeeded)
        ->and($generation->usage?->totalTokens)->toBe(10411)
        ->and($generation->charge_nanodollars)->toBe(381_887_500)
        ->and($generation->charged_at)->not->toBeNull();

    $chargedAt = $generation->charged_at;

    // Later runs have nothing to do for it.
    $this->travel(10)->minutes();
    reconcile();

    expect($generation->refresh()->charged_at?->equalTo($chargedAt))->toBeTrue();
    chargeLogs();
});

it('fails a generation Pixelforge reports failed, without charge', function () {
    $generation = stuckGeneration();
    fakePixelforge([$generation->pixelforge_id => pixelforgeObject($generation, 'failed')]);

    reconcile();
    $generation->refresh();

    expect($generation->status)->toBe(GenerationStatus::Failed)
        ->and($generation->failure_code)->toBe('generation_failed')
        ->and($generation->charged_at)->toBeNull()
        ->and($generation->charge_nanodollars)->toBeNull()
        ->and($generation->provider_cost_nanodollars)->toBeNull();
});

it('charges once when the webhook lands while the poller is fetching', function () {
    $generation = stuckGeneration();
    $object = pixelforgeObject($generation, 'succeeded');

    fakePixelforge([$generation->pixelforge_id => function () use ($object) {
        processWebhook(pixelforgeEvent('generation.succeeded', $object));

        return Http::response($object);
    }]);

    $report = reconcile();

    expect($report['generations_applied'])->toBe(0)
        ->and($generation->refresh()->status)->toBe(GenerationStatus::Succeeded)
        ->and($generation->charge_nanodollars)->toBe(381_887_500);
    chargeLogs();
});

it('charges once when the poller lands first and the webhook arrives after', function () {
    $generation = stuckGeneration();
    $object = pixelforgeObject($generation, 'succeeded');
    fakePixelforge([$generation->pixelforge_id => $object]);

    reconcile();
    $chargedAt = $generation->refresh()->charged_at;

    $event = processWebhook(pixelforgeEvent('generation.succeeded', $object));

    expectProcessed($event, WebhookEventOutcome::Stale);
    expect($generation->refresh()->charged_at?->equalTo($chargedAt))->toBeTrue();
    chargeLogs();
});

it('resolves an unmatched webhook event once the generation has its Pixelforge id', function () {
    $generation = Generation::factory()->create();

    // The event beat the 202 and carried no metadata, so nothing matched.
    $object = pixelforgeObject($generation, 'succeeded', ['id' => 'gen_late', 'metadata' => []]);
    $event = processWebhook(pixelforgeEvent('generation.succeeded', $object));
    expectProcessed($event, WebhookEventOutcome::Unmatched);

    $generation->forceFill(['pixelforge_id' => 'gen_late', 'rates' => new TokenRates('5.00', '10.00', '40.00', '12.50')])->save();
    fakePixelforge(['gen_late' => $object]);

    $report = reconcile();

    expect($report['events_resolved'])->toBe(1)
        ->and($event->refresh()->outcome)->toBe(WebhookEventOutcome::Applied)
        ->and($event->generation_id)->toBe($generation->id)
        ->and($generation->refresh()->status)->toBe(GenerationStatus::Succeeded)
        ->and($generation->charge_nanodollars)->toBe(381_887_500);
    chargeLogs();
});

it('matches an unmatched event by the metadata the poll returns', function () {
    $generation = Generation::factory()->create();

    $event = processWebhook(pixelforgeEvent('generation.processing', pixelforgeObject($generation, 'processing', ['id' => 'gen_meta', 'metadata' => []])));
    expectProcessed($event, WebhookEventOutcome::Unmatched);

    fakePixelforge(['gen_meta' => pixelforgeObject($generation, 'processing', ['id' => 'gen_meta'])]);

    reconcile();

    expect($event->refresh()->outcome)->toBe(WebhookEventOutcome::Applied)
        ->and($generation->refresh()->pixelforge_id)->toBe('gen_meta')
        ->and($generation->status)->toBe(GenerationStatus::Processing);
});

it('leaves an event unmatched when nothing matches and does not refetch it every minute', function () {
    $stranger = Generation::factory()->make(['id' => 999_999]);
    $object = pixelforgeObject($stranger, 'succeeded', ['id' => 'gen_stranger', 'metadata' => []]);
    $event = processWebhook(pixelforgeEvent('generation.succeeded', $object));

    fakePixelforge(['gen_stranger' => $object]);

    reconcile();
    expect($event->refresh()->outcome)->toBe(WebhookEventOutcome::Unmatched)
        ->and($event->reconciled_at)->not->toBeNull();

    $this->travel(1)->minutes();
    reconcile();

    Http::assertSentCount(1);
});

it('does not touch an unmatched event for a missing generation and never charges', function () {
    $event = WebhookEvent::factory()->create(['outcome' => WebhookEventOutcome::Unmatched, 'processed_at' => now()]);
    fakePixelforge([]);

    reconcile();

    expect($event->refresh()->outcome)->toBe(WebhookEventOutcome::Unmatched)
        ->and($event->reconciled_at)->not->toBeNull()
        ->and(Generation::query()->whereNotNull('charged_at')->count())->toBe(0);
});

it('fails a generation still queued without a Pixelforge id after the submit window', function () {
    $old = Generation::factory()->create();
    $this->travel(21)->minutes();
    $young = Generation::factory()->create();

    $report = reconcile();
    $old->refresh();

    expect($report['unsubmitted_failed'])->toBe(1)
        ->and($old->status)->toBe(GenerationStatus::Failed)
        ->and($old->failure_code)->toBe('submission_timeout')
        ->and($old->charged_at)->toBeNull()
        ->and($old->provider_cost_nanodollars)->toBeNull()
        ->and($young->refresh()->status)->toBe(GenerationStatus::Queued);

    Http::assertNothingSent();
});

it('does not fail a queued generation that got its Pixelforge id meanwhile', function () {
    $generation = Generation::factory()->create();
    $this->travel(21)->minutes();
    Generation::query()->whereKey($generation->id)->update(['pixelforge_id' => 'gen_just_in_time']);
    fakePixelforge(['gen_just_in_time' => pixelforgeObject($generation, 'queued', ['id' => 'gen_just_in_time'])]);

    reconcile();

    expect($generation->refresh()->status)->toBe(GenerationStatus::Queued)
        ->and($generation->failure_code)->toBeNull();
});

it('waits out the grace period before failing a generation Pixelforge cannot find', function () {
    $generation = Generation::factory()->processing()->create();
    $this->travel(6)->minutes();
    fakePixelforge([]);

    reconcile();

    expect($generation->refresh()->status)->toBe(GenerationStatus::Processing)
        ->and($generation->failure_code)->toBeNull();

    $this->travel(30)->minutes();
    $report = reconcile();
    $generation->refresh();

    expect($report['generations_failed_not_found'])->toBe(1)
        ->and($generation->status)->toBe(GenerationStatus::Failed)
        ->and($generation->failure_code)->toBe('generation_not_found')
        ->and($generation->charged_at)->toBeNull()
        ->and($generation->provider_cost_nanodollars)->toBeNull();
});

it('measures the not-found grace from submitted_at, however recently updated_at was touched', function () {
    $generation = Generation::factory()->processing()->create();

    // Polled and touched a few minutes ago, but submitted far longer ago than the grace period.
    Generation::query()->whereKey($generation->id)->update([
        'submitted_at' => now()->subMinutes(45),
        'updated_at' => now()->subMinutes(6),
    ]);
    fakePixelforge([]);

    reconcile();
    $generation->refresh();

    expect($generation->status)->toBe(GenerationStatus::Failed)
        ->and($generation->failure_code)->toBe('generation_not_found')
        ->and($generation->charged_at)->toBeNull();
});

it('keeps waiting while submitted_at is within the grace, even if updated_at is old', function () {
    $generation = Generation::factory()->processing()->create();

    Generation::query()->whereKey($generation->id)->update([
        'submitted_at' => now()->subMinutes(10),
        'updated_at' => now()->subHours(3),
    ]);
    fakePixelforge([]);

    reconcile();

    expect($generation->refresh()->status)->toBe(GenerationStatus::Processing);
});

it('fails a generation older than the max age without charge and without asking Pixelforge', function () {
    $old = Generation::factory()->processing()->create();
    $young = Generation::factory()->processing()->create();

    Generation::query()->whereKey($old->id)->update(['submitted_at' => now()->subHours(25)]);
    Generation::query()->whereKey($young->id)->update(['submitted_at' => now()->subHours(23), 'updated_at' => now()->subMinutes(10)]);
    fakePixelforge([$young->pixelforge_id => pixelforgeObject($young, 'processing')]);

    $report = reconcile();
    $old->refresh();

    expect($report['timed_out'])->toBe(1)
        ->and($old->status)->toBe(GenerationStatus::Failed)
        ->and($old->failure_code)->toBe('reconcile_timeout')
        ->and($old->charged_at)->toBeNull()
        ->and($old->provider_cost_nanodollars)->toBeNull()
        ->and($young->refresh()->status)->toBe(GenerationStatus::Processing);

    Http::assertSent(fn (Request $request) => str_contains($request->url(), $young->pixelforge_id));
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), $old->pixelforge_id));
});

it('honours a configured max age, and counts from created_at when there is no submitted_at', function () {
    config(['services.pixelforge.reconcile.max_age_hours' => 1]);
    $generation = Generation::factory()->processing()->create();
    Generation::query()->whereKey($generation->id)->update(['submitted_at' => null, 'created_at' => now()->subHours(2)]);
    fakePixelforge([]);

    reconcile();

    expect($generation->refresh()->failure_code)->toBe('reconcile_timeout');
});

it('treats a late succeeded webhook for a timed out generation as an unbilled loss', function () {
    $generation = Generation::factory()->processing()->create();
    Generation::query()->whereKey($generation->id)->update(['submitted_at' => now()->subHours(25)]);
    fakePixelforge([]);

    reconcile();
    expect($generation->refresh()->status)->toBe(GenerationStatus::Failed);

    $event = processWebhook(pixelforgeEvent('generation.succeeded', pixelforgeObject($generation, 'succeeded')));
    $generation->refresh();

    expectProcessed($event, WebhookEventOutcome::UnbilledLoss);
    expect($generation->status)->toBe(GenerationStatus::Failed)
        ->and($generation->failure_code)->toBe('reconcile_timeout')
        ->and($generation->provider_cost_nanodollars)->toBe(305_510_000)
        ->and($generation->charged_at)->toBeNull()
        ->and($generation->charge_nanodollars)->toBeNull();
});

it('stops the run on a rate limit, honours Retry-After and resumes after it', function () {
    $generations = collect([1, 2, 3])->map(fn () => Generation::factory()->processing()->create());
    $this->travel(10)->minutes();

    $limited = true;

    Http::fake(function (Request $request) use (&$limited) {
        if ($limited) {
            return Http::response(['error' => ['code' => 'rate_limit_exceeded', 'message' => 'Slow down.']], 429, ['Retry-After' => '120']);
        }

        $generation = Generation::query()->where('pixelforge_id', basename($request->url()))->firstOrFail();

        return Http::response(pixelforgeObject($generation, 'succeeded'));
    });

    $report = reconcile();

    expect($report['generations_polled'])->toBe(0);
    Http::assertSentCount(1);
    $generations->each(fn (Generation $g) => expect($g->refresh()->status)->toBe(GenerationStatus::Processing));

    // Inside the Retry-After window nothing is sent.
    $this->travel(60)->seconds();
    expect(reconcile()['paused'])->toBe(1);
    Http::assertSentCount(1);

    // After it, the poller carries on.
    $this->travel(61)->seconds();
    $limited = false;
    reconcile();

    $generations->each(fn (Generation $g) => expect($g->refresh()->status)->toBe(GenerationStatus::Succeeded));
});

it('makes at most batch_size API calls per run', function () {
    config(['services.pixelforge.reconcile.batch_size' => 2]);
    $generations = collect([1, 2, 3])->map(fn () => Generation::factory()->processing()->create());
    $this->travel(10)->minutes();
    fakePixelforge($generations->mapWithKeys(fn (Generation $g) => [$g->pixelforge_id => pixelforgeObject($g, 'processing')])->all());

    reconcile();

    Http::assertSentCount(2);
});

it('does not poll a generation again until the threshold has passed', function () {
    $generation = stuckGeneration();
    fakePixelforge([$generation->pixelforge_id => pixelforgeObject($generation, 'processing')]);

    reconcile();
    $this->travel(1)->minutes();
    reconcile();

    Http::assertSentCount(1);
    expect($generation->refresh()->status)->toBe(GenerationStatus::Processing);
});

it('skips generations that are not stale yet', function () {
    Generation::factory()->processing()->create();
    fakePixelforge([]);

    reconcile();

    Http::assertNothingSent();
});

it('never polls a generation that is already failed', function () {
    $generation = Generation::factory()->failed()->create();
    $this->travel(10)->minutes();
    fakePixelforge([]);

    reconcile();

    Http::assertNothingSent();
    expect($generation->refresh()->status)->toBe(GenerationStatus::Failed);
});

it('queues an image copy for a succeeded generation without a stored image', function () {
    $generation = Generation::factory()->succeeded()->create();
    $generation->forceFill(['image_path' => null])->save();
    Generation::factory()->succeeded()->create(); // already copied

    $report = reconcile();

    expect($report['images_queued'])->toBe(1);
    Queue::assertPushed(CopyGenerationImageJob::class, 1);
    Queue::assertPushed(CopyGenerationImageJob::class, fn (CopyGenerationImageJob $job) => $job->generation->is($generation));
});

/**
 * A succeeded generation whose image link points at a host that is not allowed, so copying it is refused.
 */
function refusedImageGeneration(): Generation
{
    $generation = Generation::factory()->succeeded()->create();
    $generation->forceFill(['image_path' => null, 'image_url' => 'https://evil.example/x.png', 'image_url_expires_at' => now()->addHour()])->save();

    return $generation;
}

function runQueuedImageCopies(): void
{
    foreach (Queue::pushed(CopyGenerationImageJob::class) as $job) {
        $job->handle(new PixelforgeClient(RECONCILE_BASE, 'pf_test_secret_key'));
    }

    Queue::fake();
}

it('does not queue a refused image again on the next run', function () {
    $generation = refusedImageGeneration();

    expect(reconcile()['images_queued'])->toBe(1);

    runQueuedImageCopies();

    expect($generation->refresh()->image_url)->toBeNull()
        ->and(reconcile()['images_queued'])->toBe(0);

    Queue::assertNothingPushed();
});

it('does not let refused images starve the copies behind them', function () {
    config(['services.pixelforge.reconcile.image_batch_size' => 2]);

    $refused = [refusedImageGeneration(), refusedImageGeneration()];
    $good = Generation::factory()->succeeded()->create();
    $good->forceFill(['image_path' => null])->save();

    // The first run fills the batch with the two refused rows, which are then dropped.
    expect(reconcile()['images_queued'])->toBe(2);
    runQueuedImageCopies();

    // The next run reaches the good row instead of the refused ones again.
    expect(reconcile()['images_queued'])->toBe(1);
    Queue::assertPushed(CopyGenerationImageJob::class, 1);
    Queue::assertPushed(CopyGenerationImageJob::class, fn (CopyGenerationImageJob $job) => $job->generation->is($good));

    foreach ($refused as $generation) {
        expect($generation->refresh()->image_url)->toBeNull();
    }
});

it('queues the image copy in the same run that applied the success', function () {
    $generation = stuckGeneration();
    fakePixelforge([$generation->pixelforge_id => pixelforgeObject($generation, 'succeeded', [
        'image_url' => 'https://pixelforge.test/files/a.png?signature=abc',
    ])]);

    reconcile();

    Queue::assertPushed(CopyGenerationImageJob::class, fn (CopyGenerationImageJob $job) => $job->generation->is($generation));
});

it('is scheduled every minute without overlapping, on one server', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event) => str_contains((string) $event->command, 'pixelforge:reconcile'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('* * * * *')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->onOneServer)->toBeTrue();
});

it('runs from the command', function () {
    $this->artisan('pixelforge:reconcile')->assertSuccessful();
});

<?php

use App\Billing\ChargeGeneration;
use App\Jobs\ProcessWebhookEventJob;
use App\Models\Generation;
use App\Models\WebhookEvent;
use App\Services\Pixelforge\Data\TokenRates;
use App\Services\Pixelforge\Data\TokenUsage;
use App\Services\Pixelforge\Enums\GenerationStatus;
use App\Services\Pixelforge\Enums\WebhookEventOutcome;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

require_once __DIR__.'/../Webhooks/WebhookHelpers.php';

beforeEach(function () {
    fakeResultImages();
    Log::spy();
});

/**
 * Stores an event the way the endpoint does, without running its job.
 *
 * @param  array<string, mixed>  $body
 */
function storeWebhook(array $body): WebhookEvent
{
    return WebhookEvent::factory()->create([
        'event_id' => $body['id'],
        'type' => $body['type'],
        'pixelforge_generation_id' => $body['data']['object']['id'] ?? null,
        'payload' => json_encode($body, JSON_THROW_ON_ERROR),
    ]);
}

function expectUncharged(Generation $generation): void
{
    expect($generation->provider_cost)->toBeNull()
        ->and($generation->markup)->toBeNull()
        ->and($generation->charge)->toBeNull()
        ->and($generation->charged_at)->toBeNull();
}

describe('charging a succeeded generation', function () {
    it('charges provider cost plus 25% exactly', function () {
        $generation = Generation::factory()->processing()->create();

        $event = processWebhook(pixelforgeEvent('generation.succeeded', pixelforgeObject($generation, 'succeeded')));

        expectProcessed($event, WebhookEventOutcome::Applied);
        $generation->refresh();

        // 12 × $5 + 765 × $10 + 6450 × $40 + 3184 × $12.50 per 1M tokens.
        expect($generation->status)->toBe(GenerationStatus::Succeeded)
            ->and($generation->provider_cost_nanodollars)->toBe(305_510_000)
            ->and($generation->provider_cost?->toDecimal())->toBe('0.305510000')
            ->and($generation->markup?->toDecimal())->toBe('0.076377500')
            ->and($generation->charge?->toDecimal())->toBe('0.381887500')
            ->and($generation->charge?->format())->toBe('$0.3818875')
            ->and($generation->charged_at)->not->toBeNull()
            ->and($generation->pricing_failed_at)->toBeNull();
    });

    it('rounds a markup that is not a whole nanodollar up', function () {
        $generation = Generation::factory()->processing()->create([
            'rates' => new TokenRates('0.001', '10.00', '40.00', '12.50'),
        ]);

        processWebhook(pixelforgeEvent('generation.succeeded', pixelforgeObject($generation, 'succeeded', [
            'usage' => [
                'input_text_tokens' => 3,
                'input_image_tokens' => 0,
                'output_tokens' => 1,
                'reasoning_tokens' => 0,
                'total_tokens' => 4,
            ],
        ])));

        $generation->refresh();

        // 3 × 1 + 1 × 40,000 = 40,003 nanodollars; 25% is 10,000.75, charged as 10,001.
        expect($generation->provider_cost_nanodollars)->toBe(40_003)
            ->and($generation->markup_nanodollars)->toBe(10_001)
            ->and($generation->charge_nanodollars)->toBe(50_004);
    });

    it('logs the charge', function () {
        $generation = Generation::factory()->uncharged()->create();

        expect(app(ChargeGeneration::class)->handle($generation))->toBeTrue();

        Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context) => $message === 'Charged generation.'
            && $context['generation_id'] === $generation->id
            && $context['charge'] === '0.062875000')->once();
    });
});

describe('charging only once', function () {
    it('never charges twice for a duplicate succeeded event', function () {
        $generation = Generation::factory()->processing()->create();

        processWebhook(pixelforgeEvent('generation.succeeded', pixelforgeObject($generation, 'succeeded')));
        $chargedAt = $generation->refresh()->charged_at;

        $this->travel(5)->seconds();
        $event = processWebhook(pixelforgeEvent('generation.succeeded', pixelforgeObject($generation, 'succeeded')));

        expectProcessed($event, WebhookEventOutcome::Stale);
        $generation->refresh();

        expect($generation->charge_nanodollars)->toBe(381_887_500)
            ->and($generation->charged_at?->equalTo($chargedAt))->toBeTrue();
    });

    it('charges once when two copies of the job run', function () {
        $generation = Generation::factory()->processing()->create();
        $event = storeWebhook(pixelforgeEvent('generation.succeeded', pixelforgeObject($generation, 'succeeded')));

        // Both copies hold the event as it was when queued: unprocessed.
        $first = new ProcessWebhookEventJob(WebhookEvent::findOrFail($event->id));
        $second = new ProcessWebhookEventJob(WebhookEvent::findOrFail($event->id));

        $first->handle();
        $chargedAt = $generation->refresh()->charged_at;

        $this->travel(5)->seconds();
        $second->handle();

        $generation->refresh();

        expect($generation->charge_nanodollars)->toBe(381_887_500)
            ->and($generation->charged_at?->equalTo($chargedAt))->toBeTrue();

        Log::shouldHaveReceived('info')->withArgs(fn (string $message) => $message === 'Charged generation.')->once();
    });

    it('does not charge again after a late processing event', function () {
        $generation = Generation::factory()->processing()->create();

        processWebhook(pixelforgeEvent('generation.succeeded', pixelforgeObject($generation, 'succeeded')));
        $chargedAt = $generation->refresh()->charged_at;

        $this->travel(5)->seconds();
        $event = processWebhook(pixelforgeEvent('generation.processing', pixelforgeObject($generation, 'processing')));

        expectProcessed($event, WebhookEventOutcome::Stale);
        $generation->refresh();

        expect($generation->status)->toBe(GenerationStatus::Succeeded)
            ->and($generation->charge_nanodollars)->toBe(381_887_500)
            ->and($generation->charged_at?->equalTo($chargedAt))->toBeTrue();
    });

    it('does nothing when the generation is already charged', function () {
        $generation = Generation::factory()->uncharged()->create();
        $charges = app(ChargeGeneration::class);

        expect($charges->handle($generation))->toBeTrue()
            ->and($charges->handle($generation))->toBeFalse()
            ->and($generation->refresh()->charge_nanodollars)->toBe(62_875_000);
    });

    it('does not charge from a stale copy that missed the first charge', function () {
        $generation = Generation::factory()->uncharged()->create();
        $staleCopy = Generation::findOrFail($generation->id);

        app(ChargeGeneration::class)->handle($generation);
        $chargedAt = $generation->refresh()->charged_at;

        $this->travel(5)->seconds();

        expect($staleCopy->charged_at)->toBeNull()
            ->and(app(ChargeGeneration::class)->handle($staleCopy))->toBeFalse()
            ->and($generation->refresh()->charged_at?->equalTo($chargedAt))->toBeTrue();

        Log::shouldHaveReceived('warning')->withArgs(fn (string $message) => str_contains($message, 'already charged'))->once();
    });

    it('never calls the charge hook on a transition that does not happen', function (GenerationStatus $from, string $eventStatus) {
        $generation = Generation::factory()->inStatus($from)->create();
        $event = storeWebhook(pixelforgeEvent("generation.{$eventStatus}", pixelforgeObject($generation, $eventStatus)));

        $job = new class($event) extends ProcessWebhookEventJob
        {
            public int $charges = 0;

            protected function charge(Generation $generation): void
            {
                $this->charges++;
            }
        };

        $job->handle();

        expect($job->charges)->toBe(0)
            ->and($event->refresh()->outcome)->toBe(WebhookEventOutcome::Stale);
    })->with([
        'succeeded, again succeeded' => [GenerationStatus::Succeeded, 'succeeded'],
        'succeeded, then processing' => [GenerationStatus::Succeeded, 'processing'],
        'failed, then processing' => [GenerationStatus::Failed, 'processing'],
        'failed, again failed' => [GenerationStatus::Failed, 'failed'],
    ]);
});

describe('the job transaction', function () {
    it('commits the succeeded status and the processed event when pricing fails', function () {
        $generation = Generation::factory()->processing()->create([
            'rates' => new TokenRates('5.0001', '10.00', '40.00', '12.50'),
        ]);
        $event = storeWebhook(pixelforgeEvent('generation.succeeded', pixelforgeObject($generation, 'succeeded')));

        ProcessWebhookEventJob::dispatchSync($event);

        $generation = Generation::findOrFail($generation->id);
        $event = WebhookEvent::findOrFail($event->id);

        expect($generation->status)->toBe(GenerationStatus::Succeeded)
            ->and($event->processed_at)->not->toBeNull()
            ->and($event->outcome)->toBe(WebhookEventOutcome::Applied)
            ->and($generation->pricing_failed_at)->not->toBeNull();
        expectUncharged($generation);
    });

    it('rolls everything back when the charge write fails for another reason', function () {
        $generation = Generation::factory()->processing()->create();
        $event = storeWebhook(pixelforgeEvent('generation.succeeded', pixelforgeObject($generation, 'succeeded')));

        DB::connection()->beforeExecuting(function (string $query, array $bindings) {
            if (str_starts_with($query, 'update `generations`') && str_contains($query, '`charged_at`')) {
                throw new QueryException('mysql', $query, $bindings, new PDOException('SQLSTATE[22003]: Numeric value out of range'));
            }
        });

        expect(fn () => (new ProcessWebhookEventJob($event))->handle())
            ->toThrow(QueryException::class, 'Numeric value out of range');

        $generation = Generation::findOrFail($generation->id);
        $event = WebhookEvent::findOrFail($event->id);

        // Nothing committed, so a retry or redelivery processes the event from scratch.
        expect($generation->status)->toBe(GenerationStatus::Processing)
            ->and($generation->usage)->toBeNull()
            ->and($generation->pricing_failed_at)->toBeNull()
            ->and($event->processed_at)->toBeNull()
            ->and($event->outcome)->toBeNull()
            ->and($event->generation_id)->toBeNull();
        expectUncharged($generation);
    });
});

describe('failed generations', function () {
    it('never charges a failed generation', function () {
        $generation = Generation::factory()->processing()->create();

        $event = processWebhook(pixelforgeEvent('generation.failed', pixelforgeObject($generation, 'failed')));

        expectProcessed($event, WebhookEventOutcome::Applied);
        $generation->refresh();

        expect($generation->status)->toBe(GenerationStatus::Failed);
        expectUncharged($generation);
    });

    it('refuses to charge anything but a succeeded generation', function (GenerationStatus $status) {
        $generation = Generation::factory()->inStatus($status)->create();
        $generation->forceFill(['usage' => new TokenUsage(12, 765, 6450, 3184, 10411)])->save();

        expect(app(ChargeGeneration::class)->handle($generation))->toBeFalse();
        expectUncharged($generation->refresh());
    })->with([GenerationStatus::Queued, GenerationStatus::Processing, GenerationStatus::Failed]);

    it('records the provider cost of an unbilled loss but never a charge', function () {
        $generation = Generation::factory()->processing()->create();
        processWebhook(pixelforgeEvent('generation.failed', pixelforgeObject($generation, 'failed')));

        $event = processWebhook(pixelforgeEvent('generation.succeeded', pixelforgeObject($generation, 'succeeded')));

        expectProcessed($event, WebhookEventOutcome::UnbilledLoss);
        $generation->refresh();

        expect($generation->status)->toBe(GenerationStatus::Failed)
            ->and($generation->provider_cost?->toDecimal())->toBe('0.305510000')
            ->and($generation->markup)->toBeNull()
            ->and($generation->charge)->toBeNull()
            ->and($generation->charged_at)->toBeNull();

        Log::shouldHaveReceived('log')->withArgs(fn (string $level, string $message, array $context) => $level === 'warning'
            && str_contains($message, 'unbilled loss')
            && $context['provider_cost'] === '0.305510000')->once();
    });
});

describe('unbilled loss is written once', function () {
    it('changes nothing on a second succeeded event for the same failed generation', function () {
        $generation = Generation::factory()->processing()->create();
        processWebhook(pixelforgeEvent('generation.failed', pixelforgeObject($generation, 'failed')));
        processWebhook(pixelforgeEvent('generation.succeeded', pixelforgeObject($generation, 'succeeded')));
        $before = $generation->fresh()?->getAttributes();

        $this->travel(5)->seconds();
        $event = processWebhook(pixelforgeEvent('generation.succeeded', pixelforgeObject($generation, 'succeeded', [
            'usage' => [
                'input_text_tokens' => 50,
                'input_image_tokens' => 0,
                'output_tokens' => 9000,
                'reasoning_tokens' => 0,
                'total_tokens' => 9050,
            ],
        ])));

        expectProcessed($event, WebhookEventOutcome::UnbilledLoss);
        $generation->refresh();

        expect($generation->getAttributes())->toBe($before)
            ->and($generation->provider_cost_nanodollars)->toBe(305_510_000)
            ->and($generation->usage?->totalTokens)->toBe(10411);
        expect($generation->markup)->toBeNull()
            ->and($generation->charge)->toBeNull()
            ->and($generation->charged_at)->toBeNull();
    });

    it('never replaces a provider cost already stored, even from a stale copy', function () {
        $generation = Generation::factory()->failed()->create();
        $generation->forceFill(['usage' => new TokenUsage(12, 765, 6450, 3184, 10411)])->save();
        $staleCopy = Generation::findOrFail($generation->id);

        Generation::query()->whereKey($generation->id)->update(['provider_cost_nanodollars' => 1]);
        app(ChargeGeneration::class)->recordUnbilledLoss($staleCopy);

        expect($generation->refresh()->provider_cost_nanodollars)->toBe(1)
            ->and($generation->charged_at)->toBeNull()
            ->and($generation->markup_nanodollars)->toBeNull()
            ->and($generation->charge_nanodollars)->toBeNull();
    });
});

describe('pricing errors', function () {
    it('leaves a generation unbilled, not free, when it cannot be priced', function () {
        // Four decimals per 1M tokens: 12 text tokens cost 60,001.2 nanodollars.
        $generation = Generation::factory()->processing()->create([
            'rates' => new TokenRates('5.0001', '10.00', '40.00', '12.50'),
        ]);

        $event = processWebhook(pixelforgeEvent('generation.succeeded', pixelforgeObject($generation, 'succeeded')));

        expectProcessed($event, WebhookEventOutcome::Applied);
        $generation->refresh();

        expect($generation->status)->toBe(GenerationStatus::Succeeded)
            ->and($generation->pricing_failed_at)->not->toBeNull()
            ->and($generation->pricing_error)->toBe('Provider cost is not a whole number of nanodollars.');
        expectUncharged($generation);

        expect(Generation::query()->whereNotNull('pricing_failed_at')->pluck('id')->all())->toBe([$generation->id]);

        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context) => str_contains($message, 'Could not price generation')
            && $context['generation_id'] === $generation->id)->once();
    });

    it('clears the pricing error when the generation is charged later', function () {
        $generation = Generation::factory()->processing()->create([
            'rates' => new TokenRates('5.0001', '10.00', '40.00', '12.50'),
        ]);
        processWebhook(pixelforgeEvent('generation.succeeded', pixelforgeObject($generation, 'succeeded')));
        expect($generation->refresh()->pricing_failed_at)->not->toBeNull();

        // The manual fix: correct the rates, then charge again.
        $generation->forceFill(['rates' => new TokenRates('5.00', '10.00', '40.00', '12.50')])->save();

        expect(app(ChargeGeneration::class)->handle($generation))->toBeTrue()
            ->and($generation->pricing_failed_at)->toBeNull()
            ->and($generation->pricing_error)->toBeNull();

        $generation->refresh();

        expect($generation->charge_nanodollars)->toBe(381_887_500)
            ->and($generation->charged_at)->not->toBeNull()
            ->and($generation->pricing_failed_at)->toBeNull()
            ->and($generation->pricing_error)->toBeNull();
    });

    it('treats missing usage as a pricing error', function () {
        $generation = Generation::factory()->processing()->create();
        $generation->transitionTo(GenerationStatus::Succeeded);

        expect(app(ChargeGeneration::class)->handle($generation))->toBeFalse()
            ->and($generation->refresh()->pricing_error)->toBe('Generation has no token usage.');
        expectUncharged($generation);
    });

    it('treats an overflowing cost as a pricing error', function () {
        $generation = Generation::factory()->uncharged()->create();
        $generation->forceFill([
            'usage' => new TokenUsage(0, 0, 4_000_000_000, 0, 4_000_000_000),
            'rates' => new TokenRates('5.00', '10.00', '9999999.00', '12.50'),
        ])->save();

        expect(app(ChargeGeneration::class)->handle($generation))->toBeFalse()
            ->and($generation->refresh()->pricing_error)->toBe('Provider cost overflowed.');
        expectUncharged($generation);
    });

    it('records a pricing error on an unbilled loss without a cost', function () {
        $generation = Generation::factory()->processing()->create([
            'rates' => new TokenRates('5.0001', '10.00', '40.00', '12.50'),
        ]);
        processWebhook(pixelforgeEvent('generation.failed', pixelforgeObject($generation, 'failed')));

        $event = processWebhook(pixelforgeEvent('generation.succeeded', pixelforgeObject($generation, 'succeeded')));

        expectProcessed($event, WebhookEventOutcome::UnbilledLoss);
        $generation->refresh();

        expect($generation->pricing_failed_at)->not->toBeNull();
        expectUncharged($generation);
    });
});

describe('factory', function () {
    it('leaves an uncharged generation succeeded with usage and no charge', function () {
        $generation = Generation::factory()->uncharged()->create()->fresh();

        expect($generation?->status)->toBe(GenerationStatus::Succeeded)
            ->and($generation?->usage)->not->toBeNull()
            ->and($generation?->pricing_failed_at)->toBeNull();
        expectUncharged($generation);
    });

    it('charges a succeeded generation through the service', function () {
        $generation = Generation::factory()->succeeded()->create()->fresh();

        expect($generation?->charge?->toDecimal())->toBe('0.062875000')
            ->and($generation?->charged_at)->not->toBeNull();

        Log::shouldHaveReceived('info')->withArgs(fn (string $message) => $message === 'Charged generation.')->once();
    });

    it('throws instead of leaving a succeeded generation unbilled', function () {
        expect(fn () => Generation::factory()->succeeded()->create([
            'rates' => new TokenRates('5.0001', '10.00', '40.00', '12.50'),
        ]))->toThrow(LogicException::class, 'Provider cost is not a whole number of nanodollars.');
    });
});

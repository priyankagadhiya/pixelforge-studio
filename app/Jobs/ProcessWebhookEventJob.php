<?php

namespace App\Jobs;

use App\Billing\ChargeGeneration;
use App\Exceptions\InvalidStatusTransitionException;
use App\Models\Generation;
use App\Models\WebhookEvent;
use App\Services\Pixelforge\Data\Payload;
use App\Services\Pixelforge\Data\TokenRates;
use App\Services\Pixelforge\Data\TokenUsage;
use App\Services\Pixelforge\Enums\GenerationStatus;
use App\Services\Pixelforge\Enums\WebhookEventOutcome;
use App\Services\Pixelforge\Enums\WebhookEventType;
use App\Services\Pixelforge\Exceptions\UnexpectedResponseException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use JsonException;
use Throwable;

/**
 * Applies a stored Pixelforge webhook to its generation.
 *
 * Runs in one transaction with the event row and then the generation row locked,
 * so a redelivered event, a second job for the same event and the submit job's
 * 202 handler cannot interleave. It goes by data.object.status, not by event
 * type or arrival order, and never moves a generation back.
 *
 * If the job fails for good the event stays unprocessed, and the next delivery
 * of the same event queues it again.
 */
class ProcessWebhookEventJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /**
     * @var list<int>
     */
    public array $backoff = [5, 30, 120, 600];

    public bool $deleteWhenMissingModels = true;

    public function __construct(public WebhookEvent $event) {}

    public function handle(): void
    {
        DB::transaction(function (): void {
            $event = WebhookEvent::query()->whereKey($this->event->getKey())->lockForUpdate()->first();

            if ($event === null || $event->processed_at !== null) {
                return;
            }

            $event->outcome = $this->process($event);
            $event->processed_at = now();
            $event->save();
        });
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('Gave up processing Pixelforge webhook; it will be queued again on redelivery.', [
            'event_id' => $this->event->event_id,
            'type' => $this->event->type,
            'exception' => $exception === null ? null : $exception::class,
            'error' => $exception?->getMessage(),
        ]);
    }

    private function process(WebhookEvent $event): WebhookEventOutcome
    {
        $type = $event->eventType();

        if ($type === null || $type === WebhookEventType::Ping) {
            $this->log($event, 'info', 'Ignored Pixelforge webhook.');

            return WebhookEventOutcome::Ignored;
        }

        try {
            $object = Payload::from($event->decodedPayload()['data'] ?? null, 'data')->child('object');
            $pixelforgeId = $object->string('id');
            $status = $object->enum('status', GenerationStatus::class);
        } catch (UnexpectedResponseException|JsonException $e) {
            $this->log($event, 'error', 'Pixelforge webhook has no usable generation object.', ['error' => $e->getMessage()]);

            return WebhookEventOutcome::InvalidPayload;
        }

        $generation = $this->match($event, $object, $pixelforgeId);

        if ($generation === null) {
            $this->log($event, 'warning', 'No generation matches the Pixelforge webhook.', ['pixelforge_id' => $pixelforgeId]);

            return WebhookEventOutcome::Unmatched;
        }

        $event->generation_id = $generation->id;

        try {
            return $this->apply($event, $generation, $object, $status);
        } catch (UnexpectedResponseException $e) {
            $this->log($event, 'error', 'Pixelforge webhook has an invalid generation object.', [
                'generation_id' => $generation->id,
                'error' => $e->getMessage(),
            ]);

            return WebhookEventOutcome::InvalidPayload;
        }
    }

    /**
     * By Pixelforge id first. A webhook can arrive before the create call has
     * returned that id, so fall back to the generation id we put in metadata,
     * and store the Pixelforge id on the row. The submit job's 202 handler only
     * fills pixelforge_id when it is null, so it keeps this one.
     */
    private function match(WebhookEvent $event, Payload $object, string $pixelforgeId): ?Generation
    {
        $generation = Generation::query()->where('pixelforge_id', $pixelforgeId)->lockForUpdate()->first();

        if ($generation !== null) {
            return $generation;
        }

        try {
            $localId = $object->stringMap('metadata')[SubmitGenerationJob::METADATA_KEY] ?? null;
        } catch (UnexpectedResponseException) {
            $localId = null;
        }

        if ($localId === null || preg_match('/^[1-9]\d{0,18}$/', $localId) !== 1) {
            return null;
        }

        $generation = Generation::query()->whereKey((int) $localId)->lockForUpdate()->first();

        if ($generation === null) {
            return null;
        }

        if ($generation->pixelforge_id !== null) {
            // Our row belongs to a different Pixelforge generation. Do not guess.
            $this->log($event, 'warning', 'Pixelforge webhook metadata points at a generation with another Pixelforge id.', [
                'generation_id' => $generation->id,
                'stored_pixelforge_id' => $generation->pixelforge_id,
                'pixelforge_id' => $pixelforgeId,
            ]);

            return null;
        }

        $generation->pixelforge_id = $pixelforgeId;
        $generation->save();

        return $generation;
    }

    private function apply(WebhookEvent $event, Generation $generation, Payload $object, GenerationStatus $status): WebhookEventOutcome
    {
        $current = $generation->status;

        if ($status === GenerationStatus::Succeeded && $current === GenerationStatus::Failed) {
            return $this->recordUnbilledLoss($event, $generation, $object);
        }

        if ($current !== $status && ! $current->canTransitionTo($status)) {
            return $this->stale($event, $generation, $status);
        }

        try {
            $moved = $generation->transitionTo($status, [
                ...$this->attributesFor($status, $object),
                ...$status === GenerationStatus::Failed
                    ? $this->optionalRates($event, $generation, $object)
                    : $this->missingRates($generation, $object),
            ]);
        } catch (InvalidStatusTransitionException) {
            return $this->stale($event, $generation, $status);
        }

        if (! $moved) {
            return $this->stale($event, $generation, $status);
        }

        if ($status === GenerationStatus::Succeeded) {
            $this->charge($generation);
        }

        $this->log($event, 'info', 'Applied Pixelforge webhook.', [
            'generation_id' => $generation->id,
            'from' => $current->value,
            'to' => $status->value,
        ]);

        return WebhookEventOutcome::Applied;
    }

    /**
     * Billing hook. Called inside the transaction, and only when transitionTo()
     * actually moved the generation to succeeded, so at most once per generation.
     * ChargeGeneration guards against a second charge on its own as well.
     */
    protected function charge(Generation $generation): void
    {
        app(ChargeGeneration::class)->handle($generation);
    }

    /**
     * Rates from the event when the row has none yet: the webhook beat our 202, or
     * we failed the row before the create call returned. Parsed exactly like the
     * 202 handler does. Rates already stored are never overwritten.
     *
     * @return array{rates?: TokenRates}
     */
    private function missingRates(Generation $generation, Payload $object): array
    {
        return $generation->rates === null
            ? ['rates' => TokenRates::fromPayload($object->child('rates'))]
            : [];
    }

    /**
     * Like missingRates(), but a failed generation is never billed, so missing or
     * unparseable rates are skipped instead of blocking the move to failed.
     *
     * @return array{rates?: TokenRates}
     */
    private function optionalRates(WebhookEvent $event, Generation $generation, Payload $object): array
    {
        try {
            return $this->missingRates($generation, $object);
        } catch (UnexpectedResponseException $e) {
            $this->log($event, 'warning', 'Pixelforge failed event has unusable rates; failing the generation without them.', [
                'generation_id' => $generation->id,
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * Columns written together with the status change.
     *
     * @return array<string, mixed>
     */
    private function attributesFor(GenerationStatus $status, Payload $object): array
    {
        return match ($status) {
            GenerationStatus::Succeeded => array_filter([
                'usage' => TokenUsage::fromPayload($object->child('usage')),
                'image_url' => $object->nullableString('image_url'),
                'image_url_expires_at' => $object->nullableDate('image_url_expires_at'),
                'completed_at' => $object->nullableDate('completed_at'),
            ], fn (mixed $value): bool => $value !== null),
            GenerationStatus::Failed => [
                'failure_code' => $object->nullableChild('error')?->string('code') ?? 'generation_failed',
                'failure_message' => $object->nullableChild('error')?->string('message') ?? __('The generation failed.'),
                ...array_filter(['completed_at' => $object->nullableDate('completed_at')]),
            ],
            default => [],
        };
    }

    /**
     * Pixelforge finished a generation we had already given up on (for example
     * submission_failed after timeouts, when the create call had in fact gone
     * through). Pixelforge bills us for it; we never bill the user for a failed
     * generation. Keep the usage, record the provider cost (never a charge),
     * and leave the status alone. Usage and cost are written once: a repeat
     * event keeps the first ones, so the cost always matches the stored usage.
     */
    private function recordUnbilledLoss(WebhookEvent $event, Generation $generation, Payload $object): WebhookEventOutcome
    {
        $usage = TokenUsage::fromPayload($object->child('usage'));

        if ($generation->usage === null) {
            $generation->usage = $usage;
        } else {
            $usage = $generation->usage;
        }

        $generation->forceFill($this->missingRates($generation, $object));
        $generation->save();

        app(ChargeGeneration::class)->recordUnbilledLoss($generation);

        $this->log($event, 'warning', 'Pixelforge succeeded a generation we had already failed; unbilled loss.', [
            'generation_id' => $generation->id,
            'pixelforge_id' => $generation->pixelforge_id,
            'failure_code' => $generation->failure_code,
            'total_tokens' => $usage->totalTokens,
            'provider_cost' => $generation->provider_cost?->toDecimal(),
        ]);

        return WebhookEventOutcome::UnbilledLoss;
    }

    private function stale(WebhookEvent $event, Generation $generation, GenerationStatus $status): WebhookEventOutcome
    {
        $this->log($event, 'info', 'Pixelforge webhook is behind the generation; nothing changed.', [
            'generation_id' => $generation->id,
            'status' => $generation->status->value,
            'event_status' => $status->value,
        ]);

        return WebhookEventOutcome::Stale;
    }

    /**
     * Never the payload: it carries prompts and signed image URLs.
     *
     * @param  array<string, mixed>  $context
     */
    private function log(WebhookEvent $event, string $level, string $message, array $context = []): void
    {
        Log::log($level, $message, [
            'event_id' => $event->event_id,
            'type' => $event->type,
            'attempt' => $this->attempts(),
            ...$context,
        ]);
    }
}

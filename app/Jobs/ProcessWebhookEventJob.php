<?php

namespace App\Jobs;

use App\Billing\ChargeGeneration;
use App\Generations\GenerationApplier;
use App\Models\Generation;
use App\Models\WebhookEvent;
use App\Services\Pixelforge\Data\Payload;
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

        $applier = app(GenerationApplier::class);
        $context = $this->context($event);

        $generation = $applier->resolve($object, $pixelforgeId, 'webhook', $context);

        if ($generation === null) {
            $this->log($event, 'warning', 'No generation matches the Pixelforge webhook.', ['pixelforge_id' => $pixelforgeId]);

            return WebhookEventOutcome::Unmatched;
        }

        $event->generation_id = $generation->id;

        return $applier->apply($generation, $object, $status, 'webhook', $context, $this->charge(...));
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
     * @return array<string, mixed>
     */
    private function context(WebhookEvent $event): array
    {
        return [
            'event_id' => $event->event_id,
            'type' => $event->type,
            'attempt' => $this->attempts(),
        ];
    }

    /**
     * Never the payload: it carries prompts and signed image URLs.
     *
     * @param  array<string, mixed>  $context
     */
    private function log(WebhookEvent $event, string $level, string $message, array $context = []): void
    {
        Log::log($level, $message, [...$this->context($event), ...$context]);
    }
}

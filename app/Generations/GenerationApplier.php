<?php

namespace App\Generations;

use App\Billing\ChargeGeneration;
use App\Exceptions\InvalidStatusTransitionException;
use App\Jobs\CopyGenerationImageJob;
use App\Jobs\SubmitGenerationJob;
use App\Models\Generation;
use App\Services\Pixelforge\Data\Payload;
use App\Services\Pixelforge\Data\TokenRates;
use App\Services\Pixelforge\Data\TokenUsage;
use App\Services\Pixelforge\Enums\GenerationStatus;
use App\Services\Pixelforge\Enums\WebhookEventOutcome;
use App\Services\Pixelforge\Exceptions\UnexpectedResponseException;
use Closure;
use Illuminate\Support\Facades\Log;

/**
 * Applies a Pixelforge generation object to our row. The webhook job and the
 * reconciliation poller both go through here, so status changes, charging and
 * the unbilled-loss rule exist exactly once.
 *
 * Callers run it inside a transaction with the generation row locked. It goes
 * by the object's status, never moves a generation back, and charges only when
 * transitionTo() reports that this call really moved the row to succeeded.
 */
class GenerationApplier
{
    public function __construct(private readonly ChargeGeneration $charges) {}

    /**
     * By Pixelforge id first. A webhook can arrive before the create call has
     * returned that id, so fall back to the generation id we put in metadata,
     * and store the Pixelforge id on the row. The submit job's 202 handler only
     * fills pixelforge_id when it is null, so it keeps this one.
     *
     * Locks the row it returns.
     *
     * @param  array<string, mixed>  $context  added to every log line
     */
    public function resolve(Payload $object, string $pixelforgeId, string $source, array $context = []): ?Generation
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
            $this->log('warning', "Pixelforge {$source} metadata points at a generation with another Pixelforge id.", [
                ...$context,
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

    /**
     * @param  string  $source  'webhook' or 'poll', worded into the log lines
     * @param  array<string, mixed>  $context  added to every log line
     * @param  (Closure(Generation): void)|null  $charge  the billing step; ChargeGeneration by default
     */
    public function apply(
        Generation $generation,
        Payload $object,
        GenerationStatus $status,
        string $source,
        array $context = [],
        ?Closure $charge = null,
    ): WebhookEventOutcome {
        try {
            return $this->move($generation, $object, $status, $source, $context, $charge ?? $this->charge(...));
        } catch (UnexpectedResponseException $e) {
            $this->log('error', "Pixelforge {$source} has an invalid generation object.", [
                ...$context,
                'generation_id' => $generation->id,
                'error' => $e->getMessage(),
            ]);

            return WebhookEventOutcome::InvalidPayload;
        }
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  Closure(Generation): void  $charge
     */
    private function move(Generation $generation, Payload $object, GenerationStatus $status, string $source, array $context, Closure $charge): WebhookEventOutcome
    {
        $current = $generation->status;

        if ($status === GenerationStatus::Succeeded && $current === GenerationStatus::Failed) {
            return $this->recordUnbilledLoss($generation, $object, $source, $context);
        }

        if ($current !== $status && ! $current->canTransitionTo($status)) {
            return $this->stale($generation, $status, $source, $context);
        }

        try {
            $moved = $generation->transitionTo($status, [
                ...$this->attributesFor($status, $object),
                ...$status === GenerationStatus::Failed
                    ? $this->optionalRates($generation, $object, $source, $context)
                    : $this->missingRates($generation, $object),
            ]);
        } catch (InvalidStatusTransitionException) {
            return $this->stale($generation, $status, $source, $context);
        }

        if (! $moved) {
            return $this->stale($generation, $status, $source, $context);
        }

        if ($status === GenerationStatus::Succeeded) {
            $charge($generation);

            // The signed link is short-lived, so copy the PNG as soon as this commits.
            if ($generation->image_url !== null) {
                CopyGenerationImageJob::dispatch($generation)->afterCommit();
            }
        }

        $this->log('info', "Applied Pixelforge {$source}.", [
            ...$context,
            'generation_id' => $generation->id,
            'from' => $current->value,
            'to' => $status->value,
        ]);

        return WebhookEventOutcome::Applied;
    }

    /**
     * Billing step. Only called when transitionTo() actually moved the
     * generation to succeeded, so at most once per generation. ChargeGeneration
     * guards against a second charge on its own as well.
     */
    private function charge(Generation $generation): void
    {
        $this->charges->handle($generation);
    }

    /**
     * Rates from Pixelforge when the row has none yet: the webhook beat our 202, or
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
     * @param  array<string, mixed>  $context
     * @return array{rates?: TokenRates}
     */
    private function optionalRates(Generation $generation, Payload $object, string $source, array $context): array
    {
        try {
            return $this->missingRates($generation, $object);
        } catch (UnexpectedResponseException $e) {
            $this->log('warning', "Pixelforge failed {$source} has unusable rates; failing the generation without them.", [
                ...$context,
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
     * keeps the first ones, so the cost always matches the stored usage.
     *
     * @param  array<string, mixed>  $context
     */
    private function recordUnbilledLoss(Generation $generation, Payload $object, string $source, array $context): WebhookEventOutcome
    {
        $usage = TokenUsage::fromPayload($object->child('usage'));

        if ($generation->usage === null) {
            $generation->usage = $usage;
        } else {
            $usage = $generation->usage;
        }

        $generation->forceFill($this->missingRates($generation, $object));
        $generation->save();

        $this->charges->recordUnbilledLoss($generation);

        $this->log('warning', 'Pixelforge succeeded a generation we had already failed; unbilled loss.', [
            ...$context,
            'source' => $source,
            'generation_id' => $generation->id,
            'pixelforge_id' => $generation->pixelforge_id,
            'failure_code' => $generation->failure_code,
            'total_tokens' => $usage->totalTokens,
            'provider_cost' => $generation->provider_cost?->toDecimal(),
        ]);

        return WebhookEventOutcome::UnbilledLoss;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function stale(Generation $generation, GenerationStatus $status, string $source, array $context): WebhookEventOutcome
    {
        $this->log('info', "Pixelforge {$source} is behind the generation; nothing changed.", [
            ...$context,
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
    private function log(string $level, string $message, array $context): void
    {
        Log::log($level, $message, $context);
    }
}

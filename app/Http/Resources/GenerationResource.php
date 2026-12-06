<?php

namespace App\Http\Resources;

use App\Models\Generation;
use App\Services\Pixelforge\Enums\GenerationStatus;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What the browser may know about a generation: an explicit whitelist.
 *
 * Provider cost, markup, usage, rates, idempotency key, Pixelforge ids and the
 * signed image link never appear here. The customer charge is formatted to a
 * string by Money; the browser never sees nanodollars.
 *
 * @mixin Generation
 */
class GenerationResource extends JsonResource
{
    /**
     * Failure codes that have their own wording; anything else gets the generic one.
     */
    private const array FAILURE_CODES = [
        'daily_limit_exceeded',
        'content_policy_violation',
        'submission_timeout',
        'submission_failed',
        'reconcile_timeout',
        'generation_not_found',
        'generation_failed',
    ];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $succeeded = $this->status === GenerationStatus::Succeeded;
        $failed = $this->status === GenerationStatus::Failed;

        return [
            'id' => $this->id,
            'status' => $this->status->value,
            'prompt' => $this->prompt,
            'size' => $this->size->value,
            'quality' => $this->quality->value,
            'image_url' => $succeeded && $this->hasViewableImage() ? route('generations.image', $this->resource) : null,
            'charge' => $succeeded ? $this->charge?->format() : null,
            'failure_code' => $failed ? $this->failureCode() : null,
            'failure_message' => $failed ? $this->failureMessage() : null,
        ];
    }

    private function hasViewableImage(): bool
    {
        return $this->image_path !== null || $this->resource->usableImageUrl() !== null;
    }

    private function failureCode(): string
    {
        return in_array($this->failure_code, self::FAILURE_CODES, true) ? $this->failure_code : 'generation_failed';
    }

    /**
     * Friendly wording chosen from the failure code. The stored failure_message
     * can quote the provider, so it is not sent.
     */
    private function failureMessage(): string
    {
        return match ($this->failureCode()) {
            'daily_limit_exceeded' => __('The daily generation limit has been reached. Please try again tomorrow.'),
            'content_policy_violation' => __('Your prompt was blocked by the content policy. Try describing something different.'),
            'submission_timeout', 'submission_failed' => __('We could not send your request. Please try again.'),
            'reconcile_timeout', 'generation_not_found' => __('The generation did not finish in time. Please try again.'),
            default => __('We could not create an image for this prompt. Please try again.'),
        };
    }
}

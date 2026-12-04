<?php

namespace App\Services\Pixelforge\Data;

use App\Services\Pixelforge\Enums\GenerationQuality;
use App\Services\Pixelforge\Enums\GenerationSize;

final readonly class CreateGenerationRequest
{
    /**
     * @param  list<string>  $referenceImages
     * @param  array<string, string>  $metadata
     */
    public function __construct(
        public string $prompt,
        public ?GenerationSize $size = null,
        public ?GenerationQuality $quality = null,
        public array $referenceImages = [],
        public array $metadata = [],
    ) {}

    /**
     * Only fields that were set are sent; the API rejects unknown parameters
     * and fills in its own defaults for the rest.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            'prompt' => $this->prompt,
            'size' => $this->size?->value,
            'quality' => $this->quality?->value,
            'reference_images' => $this->referenceImages ?: null,
            'metadata' => $this->metadata ?: null,
        ], fn (mixed $value): bool => $value !== null);
    }
}

<?php

namespace App\Services\Pixelforge\Data;

use App\Services\Pixelforge\Enums\GenerationQuality;
use App\Services\Pixelforge\Enums\GenerationSize;
use App\Services\Pixelforge\Enums\GenerationStatus;
use Carbon\CarbonImmutable;

final readonly class Generation
{
    /**
     * @param  list<string>  $referenceImages
     * @param  array<string, string>  $metadata
     */
    public function __construct(
        public string $id,
        public GenerationStatus $status,
        public string $prompt,
        public GenerationSize $size,
        public GenerationQuality $quality,
        public array $referenceImages,
        public array $metadata,
        public ?string $imageUrl,
        public ?CarbonImmutable $imageUrlExpiresAt,
        public ?TokenUsage $usage,
        public TokenRates $rates,
        public ?GenerationError $error,
        public CarbonImmutable $createdAt,
        public ?CarbonImmutable $startedAt,
        public ?CarbonImmutable $completedAt,
    ) {}

    public static function fromPayload(Payload $payload): self
    {
        return new self(
            id: $payload->string('id'),
            status: $payload->enum('status', GenerationStatus::class),
            prompt: $payload->string('prompt'),
            size: $payload->enum('size', GenerationSize::class),
            quality: $payload->enum('quality', GenerationQuality::class),
            referenceImages: $payload->stringList('reference_images'),
            metadata: $payload->stringMap('metadata'),
            imageUrl: $payload->nullableString('image_url'),
            imageUrlExpiresAt: $payload->nullableDate('image_url_expires_at'),
            usage: ($usage = $payload->nullableChild('usage')) ? TokenUsage::fromPayload($usage) : null,
            rates: TokenRates::fromPayload($payload->child('rates')),
            error: ($error = $payload->nullableChild('error')) ? GenerationError::fromPayload($error) : null,
            createdAt: $payload->date('created_at'),
            startedAt: $payload->nullableDate('started_at'),
            completedAt: $payload->nullableDate('completed_at'),
        );
    }
}

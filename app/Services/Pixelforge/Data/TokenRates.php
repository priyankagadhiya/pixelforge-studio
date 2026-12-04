<?php

namespace App\Services\Pixelforge\Data;

/**
 * US dollars per 1M tokens, kept as the exact decimal strings the API returns.
 */
final readonly class TokenRates
{
    public function __construct(
        public string $inputTextTokens,
        public string $inputImageTokens,
        public string $outputTokens,
        public string $reasoningTokens,
    ) {}

    public static function fromPayload(Payload $payload): self
    {
        return new self(
            inputTextTokens: $payload->string('input_text_tokens'),
            inputImageTokens: $payload->string('input_image_tokens'),
            outputTokens: $payload->string('output_tokens'),
            reasoningTokens: $payload->string('reasoning_tokens'),
        );
    }
}

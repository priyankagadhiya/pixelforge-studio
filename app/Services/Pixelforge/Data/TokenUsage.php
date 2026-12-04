<?php

namespace App\Services\Pixelforge\Data;

final readonly class TokenUsage
{
    public function __construct(
        public int $inputTextTokens,
        public int $inputImageTokens,
        public int $outputTokens,
        public int $reasoningTokens,
        public int $totalTokens,
    ) {}

    public static function fromPayload(Payload $payload): self
    {
        return new self(
            inputTextTokens: $payload->int('input_text_tokens'),
            inputImageTokens: $payload->int('input_image_tokens'),
            outputTokens: $payload->int('output_tokens'),
            reasoningTokens: $payload->int('reasoning_tokens'),
            totalTokens: $payload->int('total_tokens'),
        );
    }
}

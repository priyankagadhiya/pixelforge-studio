<?php

namespace App\Services\Pixelforge\Data;

use App\Support\Money;

/**
 * A day row or the grand total of a usage report. Neither carries total_tokens.
 */
final readonly class UsageTotals
{
    public function __construct(
        public ?string $date,
        public int $generations,
        public int $inputTextTokens,
        public int $inputImageTokens,
        public int $outputTokens,
        public int $reasoningTokens,
        public string $costUsd,
    ) {}

    public static function fromPayload(Payload $payload): self
    {
        return new self(
            date: $payload->nullableString('date'),
            generations: $payload->int('generations'),
            inputTextTokens: $payload->int('input_text_tokens'),
            inputImageTokens: $payload->int('input_image_tokens'),
            outputTokens: $payload->int('output_tokens'),
            reasoningTokens: $payload->int('reasoning_tokens'),
            costUsd: $payload->string('cost_usd'),
        );
    }

    public function costNanodollars(): int
    {
        return Money::fromDecimal($this->costUsd)->nanodollars;
    }
}

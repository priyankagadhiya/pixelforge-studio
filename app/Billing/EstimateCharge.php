<?php

namespace App\Billing;

use App\Services\Pixelforge\Data\TokenRates;
use App\Services\Pixelforge\Data\TokenUsage;
use App\Services\Pixelforge\Enums\GenerationQuality;
use App\Services\Pixelforge\Enums\GenerationSize;
use App\Support\Money;

/**
 * The most a generation is expected to charge, for holding credit at submit and for
 * showing before submitting. See config/billing.php for where the numbers come from.
 *
 * Output tokens are exact for a size and quality; reasoning, prompt and reference
 * image tokens are priced at their ceiling. The tokens go through PriceCalculator like a
 * real usage, so the markup and its rounding are the real ones.
 */
final class EstimateCharge
{
    public function __construct(private readonly PriceCalculator $calculator) {}

    public function charge(GenerationSize $size, GenerationQuality $quality, int $referenceImages): Money
    {
        /** @var array<string, string> $rates */
        $rates = config('billing.estimate.rates');

        $text = (int) config('billing.estimate.prompt_tokens');
        $image = (int) config('billing.estimate.tokens_per_reference_image') * max(0, $referenceImages);
        $output = (int) config("billing.estimate.output_tokens.{$size->value}.{$quality->value}");
        $reasoning = (int) config("billing.estimate.max_reasoning_tokens.{$quality->value}");

        $cost = $this->calculator->providerCost(
            new TokenUsage($text, $image, $output, $reasoning, $text + $image + $output + $reasoning),
            new TokenRates($rates['input_text_tokens'], $rates['input_image_tokens'], $rates['output_tokens'], $rates['reasoning_tokens']),
        );

        return $this->calculator->charge($cost);
    }
}

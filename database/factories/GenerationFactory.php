<?php

namespace Database\Factories;

use App\Billing\PriceCalculator;
use App\Models\Generation;
use App\Models\User;
use App\Services\Pixelforge\Data\TokenRates;
use App\Services\Pixelforge\Data\TokenUsage;
use App\Services\Pixelforge\Enums\GenerationQuality;
use App\Services\Pixelforge\Enums\GenerationSize;
use App\Services\Pixelforge\Enums\GenerationStatus;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Every generation is inserted as queued; the status states walk it forward
 * through transitionTo() after creating, so factories obey the same rules as the app.
 *
 * @extends Factory<Generation>
 */
class GenerationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'idempotency_key' => (string) Str::uuid(),
            'prompt' => fake()->sentence(),
            'size' => GenerationSize::Square,
            'quality' => GenerationQuality::Medium,
            'reference_images' => [],
            'metadata' => [],
        ];
    }

    /**
     * Accepted by Pixelforge: it has an id and its billing rates, and is still queued.
     */
    public function submitted(): static
    {
        return $this->state(fn (array $attributes) => [
            'pixelforge_id' => 'gen_'.Str::ulid(),
            'rates' => new TokenRates('5.00', '10.00', '40.00', '12.50'),
            'submitted_at' => now(),
        ]);
    }

    public function processing(): static
    {
        return $this->submitted()->afterCreating(function (Generation $generation): void {
            $this->advance($generation, GenerationStatus::Processing);
        });
    }

    public function succeeded(): static
    {
        return $this->submitted()->afterCreating(function (Generation $generation): void {
            $usage = new TokenUsage(
                inputTextTokens: 12,
                inputImageTokens: 0,
                outputTokens: 1056,
                reasoningTokens: 640,
                totalTokens: 1708,
            );

            $calculator = new PriceCalculator;
            $cost = $calculator->providerCost($usage, $generation->rates ?? new TokenRates('5.00', '10.00', '40.00', '12.50'));

            $this->advance($generation, GenerationStatus::Succeeded, [
                'usage' => $usage,
                'provider_cost' => $cost,
                'customer_charge' => $calculator->charge($cost),
                'image_path' => "generations/{$generation->idempotency_key}.png",
                'image_url' => "https://pixelforge.promptedit.dev/files/{$generation->pixelforge_id}.png?expires=86400&signature=".Str::random(64),
                'image_url_expires_at' => now()->addDay(),
            ]);
        });
    }

    public function failed(): static
    {
        return $this->submitted()->afterCreating(function (Generation $generation): void {
            $this->advance($generation, GenerationStatus::Failed, [
                'failure_code' => 'generation_failed',
                'failure_message' => 'The model could not produce an image for the prompt.',
            ]);
        });
    }

    /**
     * The state that leaves a created generation in the given status.
     */
    public function inStatus(GenerationStatus $status): static
    {
        return match ($status) {
            GenerationStatus::Queued => $this,
            GenerationStatus::Processing => $this->processing(),
            GenerationStatus::Succeeded => $this->succeeded(),
            GenerationStatus::Failed => $this->failed(),
        };
    }

    /**
     * Move to the given status, passing through processing on the way to a final one
     * the way a real generation does.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function advance(Generation $generation, GenerationStatus $to, array $attributes = []): void
    {
        if ($to->isFinal() && $generation->status === GenerationStatus::Queued) {
            $generation->transitionTo(GenerationStatus::Processing);
        }

        $generation->transitionTo($to, $attributes);
    }
}

<?php

use App\Billing\EstimateCharge;
use App\Billing\PriceCalculator;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use App\Services\Pixelforge\Data\TokenRates;
use App\Services\Pixelforge\Data\TokenUsage;
use App\Services\Pixelforge\Enums\GenerationQuality;
use App\Services\Pixelforge\Enums\GenerationSize;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

function estimateFor(GenerationSize $size, GenerationQuality $quality, int $references = 0): int
{
    return app(EstimateCharge::class)->charge($size, $quality, $references)->nanodollars;
}

it('prices the worst case of the documented tokens, plus 25%', function (GenerationSize $size, GenerationQuality $quality, int $references, int $expected) {
    expect(estimateFor($size, $quality, $references))->toBe($expected);
})->with([
    // 1,150 prompt + 280 output + 500 reasoning tokens: 23,200,000 cost, 29,000,000 charged.
    'low square' => [GenerationSize::Square, GenerationQuality::Low, 0, 29_000_000],
    // 1,150 prompt + 1,100 output + 2,000 reasoning: 74,750,000 cost.
    'medium square' => [GenerationSize::Square, GenerationQuality::Medium, 0, 93_437_500],
    // 1,150 + 4,300 + 8,000: 277,750,000 cost.
    'high square' => [GenerationSize::Square, GenerationQuality::High, 0, 347_187_500],
    // 1,150 + 6,450 + 8,000 + 2 images of 765: the docs' "most a generation can cost" with a longer prompt.
    'high landscape, 2 references' => [GenerationSize::Landscape, GenerationQuality::High, 2, 473_812_500],
]);

it('is the same for portrait and landscape, which have the same output tokens', function (GenerationQuality $quality) {
    expect(estimateFor(GenerationSize::Portrait, $quality))->toBe(estimateFor(GenerationSize::Landscape, $quality));
})->with(GenerationQuality::cases());

it('grows with every reference image by 765 tokens at the image rate plus 25%', function () {
    $none = estimateFor(GenerationSize::Square, GenerationQuality::Low, 0);

    // 765 × 10,000 = 7,650,000 cost, 9,562,500 charged.
    expect(estimateFor(GenerationSize::Square, GenerationQuality::Low, 1))->toBe($none + 9_562_500)
        ->and(estimateFor(GenerationSize::Square, GenerationQuality::Low, 4))->toBe($none + 4 * 9_562_500);
});

it('is never below the docs\' own maximum for a generation', function () {
    // The docs' worked example: high 1536x1024, 400 characters, 2 images, maximum reasoning.
    $calculator = app(PriceCalculator::class);
    $docsMaximum = $calculator->charge($calculator->providerCost(
        new TokenUsage(115, 1530, 6450, 8000, 16095),
        new TokenRates('5.00', '10.00', '40.00', '12.50'),
    ));

    expect($docsMaximum->nanodollars)->toBe(467_343_750)
        ->and(estimateFor(GenerationSize::Landscape, GenerationQuality::High, 2))->toBeGreaterThanOrEqual($docsMaximum->nanodollars);
});

it('covers the generation charged on production', function () {
    // 1024x1024 low: 11 text, 0 image, 280 output, 487 reasoning tokens charged 21,678,125.
    expect(estimateFor(GenerationSize::Square, GenerationQuality::Low))->toBeGreaterThanOrEqual(21_678_125);
});

it('covers the worst case of every size and quality', function () {
    foreach (GenerationSize::cases() as $size) {
        foreach (GenerationQuality::cases() as $quality) {
            $max = [
                'low' => 500, 'medium' => 2000, 'high' => 8000,
            ][$quality->value];
            $output = config("billing.estimate.output_tokens.{$size->value}.{$quality->value}");

            $calculator = app(PriceCalculator::class);
            $worst = $calculator->charge($calculator->providerCost(
                new TokenUsage(1150, 4 * 765, $output, $max, 0),
                new TokenRates('5.00', '10.00', '40.00', '12.50'),
            ));

            expect(estimateFor($size, $quality, 4))->toBe($worst->nanodollars);
        }
    }
});

describe('the generate page', function () {
    it('sends formatted estimates and an affordable flag for every option, never raw amounts', function () {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('generations.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('credit.balance', '$0.10')
                ->where('credit.available', '$0.10')
                ->where('credit.owed', false)
                ->where('credit.estimates.1024x1024.low.0', ['charge' => '$0.029', 'affordable' => true])
                ->where('credit.estimates.1024x1024.medium.0', ['charge' => '$0.0934375', 'affordable' => true])
                ->where('credit.estimates.1024x1024.medium.1.affordable', false)
                ->where('credit.estimates.1024x1024.high.0.affordable', false)
                ->where('credit.estimates.1536x1024.medium.0.affordable', false)
                ->has('credit.estimates.1024x1536.high', 5));
    });

    it('counts credit held for running generations as unavailable', function () {
        Queue::fake();
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('generations.store'), ['prompt' => 'x', 'size' => '1024x1024', 'quality' => 'low']);

        $this->actingAs($user)->get(route('generations.create'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('credit.balance', '$0.10')
                ->where('credit.available', '$0.071')
                ->where('credit.estimates.1024x1024.low.0.affordable', true)
                ->where('credit.estimates.1024x1024.medium.0.affordable', false));
    });

    it('marks everything unaffordable for a user with no credit', function () {
        $user = User::factory()->withoutCredit()->create();

        $this->actingAs($user)->get(route('generations.create'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('credit.available', '$0.00')
                ->where('credit.estimates.1024x1024.low.0.affordable', false));
    });

    it('does not rebuild the credit prop while polling a generation', function () {
        $user = User::factory()->create();

        $version = app(HandleInertiaRequests::class)->version(request());

        $response = $this->actingAs($user)->get(route('generations.create'), [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => (string) $version,
            'X-Inertia-Partial-Component' => 'Generate',
            'X-Inertia-Partial-Data' => 'generation',
        ]);

        $response->assertOk();
        expect($response->json('props'))->not->toHaveKey('credit');
    });
});

it('pins the full estimate table', function (string $size, string $quality, int $references, int $nanodollars, string $display) {
    $money = app(EstimateCharge::class)->charge(GenerationSize::from($size), GenerationQuality::from($quality), $references);

    expect($money->nanodollars)->toBe($nanodollars)
        ->and($money->format())->toBe($display);
})->with([
    '1024x1024 low' => ['1024x1024', 'low', 0, 29_000_000, '$0.029'],
    '1024x1024 medium' => ['1024x1024', 'medium', 0, 93_437_500, '$0.0934375'],
    '1024x1024 high' => ['1024x1024', 'high', 0, 347_187_500, '$0.3471875'],
    '1536x1024 low' => ['1536x1024', 'low', 0, 36_000_000, '$0.036'],
    '1536x1024 medium' => ['1536x1024', 'medium', 0, 120_937_500, '$0.1209375'],
    '1536x1024 high' => ['1536x1024', 'high', 0, 454_687_500, '$0.4546875'],
    '1024x1536 low' => ['1024x1536', 'low', 0, 36_000_000, '$0.036'],
    '1024x1536 medium' => ['1024x1536', 'medium', 0, 120_937_500, '$0.1209375'],
    '1024x1536 high' => ['1024x1536', 'high', 0, 454_687_500, '$0.4546875'],
    '1536x1024 high with 2 references' => ['1536x1024', 'high', 2, 473_812_500, '$0.4738125'],
]);

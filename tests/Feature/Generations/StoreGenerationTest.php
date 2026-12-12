<?php

use App\Jobs\SubmitGenerationJob;
use App\Models\Generation;
use App\Models\User;
use App\Services\Pixelforge\Enums\GenerationQuality;
use App\Services\Pixelforge\Enums\GenerationSize;
use App\Services\Pixelforge\Enums\GenerationStatus;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Support\SessionKey;

beforeEach(function () {
    Queue::fake();
    $this->user = User::factory()->withCredit('50')->create();
});

function validSubmission(array $overrides = []): array
{
    return array_merge([
        'prompt' => 'A lighthouse on a cliff at dawn',
        'size' => '1536x1024',
        'quality' => 'high',
        'reference_images' => ['https://example.com/style.png', 'http://example.com/b.jpg'],
    ], $overrides);
}

it('queues a generation and dispatches the submit job', function () {
    $response = $this->actingAs($this->user)
        ->from(route('generations.create'))
        ->post(route('generations.store'), validSubmission());

    $response->assertRedirect(route('generations.create'))->assertSessionHasNoErrors();

    $generation = Generation::sole();

    expect($generation->user_id)->toBe($this->user->id)
        ->and($generation->status)->toBe(GenerationStatus::Queued)
        ->and($generation->prompt)->toBe('A lighthouse on a cliff at dawn')
        ->and($generation->size)->toBe(GenerationSize::Landscape)
        ->and($generation->quality)->toBe(GenerationQuality::High)
        ->and($generation->reference_images)->toBe(['https://example.com/style.png', 'http://example.com/b.jpg'])
        ->and(Str::isUuid($generation->idempotency_key))->toBeTrue()
        ->and($generation->pixelforge_id)->toBeNull();

    Queue::assertPushed(SubmitGenerationJob::class, fn (SubmitGenerationJob $job) => $job->generation->is($generation));

    expect(session(SessionKey::FLASH_DATA)['generation'] ?? null)
        ->toMatchArray(['id' => $generation->id, 'status' => 'queued']);
});

it('applies the documented defaults when size and quality are left out', function () {
    $this->actingAs($this->user)->post(route('generations.store'), ['prompt' => 'A cat']);

    $generation = Generation::sole();

    expect($generation->size)->toBe(GenerationSize::Square)
        ->and($generation->quality)->toBe(GenerationQuality::Medium)
        ->and($generation->reference_images)->toBe([]);
});

it('gives every generation its own idempotency key', function () {
    $this->actingAs($this->user)->post(route('generations.store'), validSubmission());
    $this->actingAs($this->user)->post(route('generations.store'), validSubmission());

    expect(Generation::pluck('idempotency_key')->unique())->toHaveCount(2);
});

it('requires a logged-in user, not a verified one', function () {
    $this->post(route('generations.store'), validSubmission())->assertRedirect(route('login'));

    expect(Generation::count())->toBe(0);

    $this->actingAs(User::factory()->withCredit('50')->unverified()->create())
        ->post(route('generations.store'), validSubmission())
        ->assertRedirect();

    expect(Generation::count())->toBe(1);
});

it('rejects invalid submissions', function (array $data, string $field) {
    $this->actingAs($this->user)
        ->post(route('generations.store'), $data)
        ->assertSessionHasErrors($field);

    expect(Generation::count())->toBe(0);
    Queue::assertNothingPushed();
})->with([
    'missing prompt' => [validSubmission(['prompt' => '']), 'prompt'],
    'prompt too long' => [validSubmission(['prompt' => str_repeat('a', 4001)]), 'prompt'],
    'prompt not a string' => [validSubmission(['prompt' => ['a']]), 'prompt'],
    'unknown size' => [validSubmission(['size' => '512x512']), 'size'],
    'unknown quality' => [validSubmission(['quality' => 'ultra']), 'quality'],
    'too many reference images' => [validSubmission(['reference_images' => array_fill(0, 5, 'https://example.com/a.png')]), 'reference_images'],
    'reference images not a list' => [validSubmission(['reference_images' => 'https://example.com/a.png']), 'reference_images'],
    'reference image not a URL' => [validSubmission(['reference_images' => ['not a url']]), 'reference_images.0'],
    'reference image with another scheme' => [validSubmission(['reference_images' => ['ftp://example.com/a.png']]), 'reference_images.0'],
    'unknown field' => [validSubmission(['metadata' => ['a' => 'b']]), 'metadata'],
    'billing field' => [validSubmission(['charge_nanodollars' => 0]), 'charge_nanodollars'],
]);

it('accepts a prompt of exactly 4000 characters', function () {
    $this->actingAs($this->user)
        ->post(route('generations.store'), validSubmission(['prompt' => str_repeat('é', 4000)]))
        ->assertSessionHasNoErrors();

    expect(Generation::count())->toBe(1);
});

it('rate-limits submissions per user', function () {
    for ($i = 0; $i < 10; $i++) {
        $this->actingAs($this->user)->post(route('generations.store'), validSubmission())->assertRedirect();
    }

    $this->actingAs($this->user)->post(route('generations.store'), validSubmission())->assertTooManyRequests();

    $this->actingAs(User::factory()->withCredit('50')->create())
        ->post(route('generations.store'), validSubmission())
        ->assertRedirect();

    expect(Generation::count())->toBe(11);
});

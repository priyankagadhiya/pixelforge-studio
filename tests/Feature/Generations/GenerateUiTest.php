<?php

use App\Http\Resources\GenerationResource;
use App\Jobs\SubmitGenerationJob;
use App\Models\Generation;
use App\Models\User;
use App\Services\Pixelforge\Enums\GenerationStatus;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

const RESOURCE_FIELDS = [
    'id', 'status', 'prompt', 'size', 'quality', 'image_url', 'charge', 'failure_code', 'failure_message',
];

beforeEach(function () {
    $this->user = User::factory()->withCredit('50')->create();
});

function imagePath(Generation $generation): string
{
    return (string) $generation->image_path;
}

function putImage(Generation $generation): void
{
    Storage::disk((string) config('filesystems.generation_image_disk'))
        ->put(imagePath($generation), "\x89PNG\r\n\x1a\nbytes");
}

it('renders the generate page with the form options', function () {
    $this->actingAs($this->user)
        ->get(route('generations.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Generate')
            ->where('options.sizes', ['1024x1024', '1536x1024', '1024x1536'])
            ->where('options.qualities', ['low', 'medium', 'high'])
            ->where('options.default_size', '1024x1024')
            ->where('options.default_quality', 'medium')
            ->where('options.prompt_max_length', 4000)
            ->where('options.reference_images_max', 4)
            ->where('options.reference_image_max_length', 2048)
            ->where('generation', null));
});

it('requires a signed-in user for the generate page', function () {
    $this->get(route('generations.create'))->assertRedirect(route('login'));
});

it('sends only whitelisted fields and no provider cost or markup', function () {
    $generation = Generation::factory()->for($this->user)->succeeded()->create();

    $this->actingAs($this->user)
        ->get(route('generations.create', ['generation' => $generation->id]))
        ->assertInertia(fn (Assert $page) => $page
            ->has('generation', fn (Assert $g) => $g->hasAll(RESOURCE_FIELDS)->etc()));

    $resolved = GenerationResource::make($generation)->resolve();

    expect(array_keys($resolved))->toBe(RESOURCE_FIELDS);

    $json = json_encode($resolved, JSON_THROW_ON_ERROR);

    expect($json)->not->toContain('provider_cost')
        ->and($json)->not->toContain('markup')
        ->and($json)->not->toContain((string) $generation->provider_cost_nanodollars)
        ->and($json)->not->toContain((string) $generation->markup_nanodollars)
        ->and($json)->not->toContain('pixelforge.promptedit.dev')
        ->and($json)->not->toContain($generation->idempotency_key);
});

it('shows the customer charge as a dollar string formatted by Money', function () {
    $generation = Generation::factory()->for($this->user)->succeeded()->create();

    $resolved = GenerationResource::make($generation)->resolve();

    expect($resolved['charge'])->toBeString()
        ->and($resolved['charge'])->toBe($generation->charge->format())
        ->and($resolved['charge'])->toStartWith('$')
        ->and($resolved['status'])->toBe('succeeded');
});

it('has no charge for a generation that is not succeeded', function (GenerationStatus $status) {
    $generation = Generation::factory()->for($this->user)->inStatus($status)->create();

    expect(GenerationResource::make($generation)->resolve()['charge'])->toBeNull();
})->with([GenerationStatus::Queued, GenerationStatus::Processing, GenerationStatus::Failed]);

it('gives a friendly message for a failure code and never the stored provider text', function () {
    $generation = Generation::factory()->for($this->user)->failed()->create();
    $generation->forceFill([
        'failure_code' => 'content_policy_violation',
        'failure_message' => 'RAW provider text with internals',
    ])->save();

    $resolved = GenerationResource::make($generation->refresh())->resolve();

    expect($resolved['failure_code'])->toBe('content_policy_violation')
        ->and($resolved['failure_message'])->toContain('content policy')
        ->and(json_encode($resolved))->not->toContain('RAW provider text');
});

it('never sends the raw provider failure text to the browser', function () {
    $generation = Generation::factory()->for($this->user)->failed()->create();
    $generation->forceFill([
        'failure_code' => 'validation_failed',
        'failure_message' => 'PROVIDER-SECRET-7731 internal trace',
    ])->save();

    $response = $this->actingAs($this->user)->get(route('generations.create', ['generation' => $generation->id]));

    expect($response->getContent())->not->toContain('PROVIDER-SECRET-7731');

    $response->assertInertia(fn (Assert $page) => $page
        ->where('generation.failure_code', 'generation_failed')
        ->where('generation.failure_message', fn ($message) => ! str_contains((string) $message, 'PROVIDER-SECRET')
            && $message === __('We could not create an image for this prompt. Please try again.')));
});

it('has no charge for a succeeded generation whose pricing failed, so the page shows it as pending', function () {
    $generation = Generation::factory()->for($this->user)->succeeded()->create();
    $generation->forceFill([
        'charge_nanodollars' => null,
        'markup_nanodollars' => null,
        'charged_at' => null,
        'pricing_failed_at' => now(),
        'pricing_error' => 'missing rates',
    ])->save();

    $resolved = GenerationResource::make($generation->refresh())->resolve();

    expect($resolved['status'])->toBe('succeeded')
        ->and($resolved['charge'])->toBeNull()
        ->and(json_encode($resolved))->not->toContain('0.00')->not->toContain('pricing');

    $this->actingAs($this->user)
        ->get(route('generations.create', ['generation' => $generation->id]))
        ->assertInertia(fn (Assert $page) => $page->where('generation.charge', null));
});

it('falls back to a generic message for an unknown failure code', function () {
    $generation = Generation::factory()->for($this->user)->failed()->create();
    $generation->forceFill(['failure_code' => 'something_new'])->save();

    $resolved = GenerationResource::make($generation->refresh())->resolve();

    expect($resolved['failure_code'])->toBe('generation_failed')
        ->and($resolved['failure_message'])->not->toBeEmpty();
});

it('refreshes only the generation prop on a polling partial reload', function () {
    $generation = Generation::factory()->for($this->user)->processing()->create();

    $this->actingAs($this->user)
        ->get(route('generations.create', ['generation' => $generation->id]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('generation.status', 'processing')
            ->reloadOnly('generation', fn (Assert $reload) => $reload
                ->where('generation.id', $generation->id)
                ->where('generation.status', 'processing')
                ->missing('options')));
});

it('reflects a terminal status on the next poll', function () {
    $generation = Generation::factory()->for($this->user)->processing()->create();

    $url = route('generations.create', ['generation' => $generation->id]);

    $this->actingAs($this->user)->get($url)
        ->assertInertia(fn (Assert $page) => $page->where('generation.status', 'processing'));

    $generation->transitionTo(GenerationStatus::Failed, ['failure_code' => 'generation_failed']);

    $this->actingAs($this->user)->get($url)
        ->assertInertia(fn (Assert $page) => $page
            ->where('generation.status', 'failed')
            ->where('generation.failure_code', 'generation_failed'));
});

it('returns no generation for someone else or an unknown id', function () {
    $others = Generation::factory()->create();

    $this->actingAs($this->user)
        ->get(route('generations.create', ['generation' => $others->id]))
        ->assertInertia(fn (Assert $page) => $page->where('generation', null));

    $this->actingAs($this->user)
        ->get(route('generations.create', ['generation' => 999999]))
        ->assertInertia(fn (Assert $page) => $page->where('generation', null));
});

it('answers 429 with Retry-After once the generation throttle is hit', function () {
    Queue::fake();

    foreach (range(1, 10) as $i) {
        $this->actingAs($this->user)
            ->post(route('generations.store'), ['prompt' => "Prompt {$i}"])
            ->assertRedirect();
    }

    $response = $this->actingAs($this->user)
        ->post(route('generations.store'), ['prompt' => 'One too many']);

    $response->assertStatus(429);

    expect((int) $response->headers->get('Retry-After'))->toBeBetween(1, 60);

    Queue::assertPushed(SubmitGenerationJob::class, 10);
    expect(Generation::count())->toBe(10);
});

it('returns validation errors for the form fields', function () {
    $this->actingAs($this->user)
        ->from(route('generations.create'))
        ->post(route('generations.store'), [
            'prompt' => '',
            'size' => '1x1',
            'reference_images' => ['not a url'],
        ])
        ->assertRedirect(route('generations.create'))
        ->assertSessionHasErrors(['prompt', 'size', 'reference_images.0']);
});

describe('image route', function () {
    it('streams the stored image to its owner', function () {
        $generation = Generation::factory()->for($this->user)->succeeded()->create();
        putImage($generation);

        $response = $this->actingAs($this->user)->get(route('generations.image', $generation));

        $response->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        expect($response->headers->get('Cache-Control'))->toContain('private')->toContain('max-age=3600')->not->toContain('public')
            ->and($response->streamedContent())->toStartWith("\x89PNG");
    });

    it('is forbidden for another user', function () {
        $generation = Generation::factory()->for($this->user)->succeeded()->create();
        putImage($generation);

        $this->actingAs(User::factory()->create())
            ->get(route('generations.image', $generation))
            ->assertForbidden();
    });

    it('needs a signed-in user', function () {
        $generation = Generation::factory()->for($this->user)->succeeded()->create();
        putImage($generation);

        $this->get(route('generations.image', $generation))->assertRedirect(route('login'));
    });

    it('is 404 for an unknown generation', function () {
        $this->actingAs($this->user)->get('/generations/999999/image')->assertNotFound();
    });

    it('is 404 with neither a stored image nor a usable link', function () {
        $generation = Generation::factory()->for($this->user)->succeeded()->create();
        $generation->forceFill(['image_path' => null, 'image_url' => null, 'image_url_expires_at' => null])->save();

        $this->actingAs($this->user)->get(route('generations.image', $generation))->assertNotFound();
    });

    it('is 404, not 500, when image_path is set but the file is missing from the disk and no link is usable', function () {
        $generation = Generation::factory()->for($this->user)->succeeded()->create();
        $generation->forceFill(['image_url' => null, 'image_url_expires_at' => null])->save();

        Storage::disk((string) config('filesystems.generation_image_disk'))->delete(imagePath($generation));

        $this->actingAs($this->user)->get(route('generations.image', $generation))->assertNotFound();
    });

    it('falls back to the unexpired image_url when the stored file is missing', function () {
        $generation = Generation::factory()->for($this->user)->succeeded()->create();

        $this->actingAs($this->user)
            ->get(route('generations.image', $generation))
            ->assertRedirect($generation->image_url);
    });

    it('falls back to the unexpired image_url while image_path is null', function () {
        $generation = Generation::factory()->for($this->user)->succeeded()->create();
        $generation->forceFill(['image_path' => null, 'image_url_expires_at' => now()->addHour()])->save();

        $this->actingAs($this->user)
            ->get(route('generations.image', $generation))
            ->assertRedirect($generation->image_url)
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $cache = $this->actingAs($this->user)->get(route('generations.image', $generation))->headers->get('Cache-Control');

        expect($cache)->toContain('private')->toContain('no-store');

        expect(GenerationResource::make($generation->refresh())->resolve()['image_url'])
            ->toBe(route('generations.image', $generation));
    });

    it('does not fall back to an expired image_url, and shows a placeholder', function () {
        $generation = Generation::factory()->for($this->user)->succeeded()->create();
        $generation->forceFill(['image_path' => null, 'image_url_expires_at' => now()->subMinute()])->save();

        $this->actingAs($this->user)->get(route('generations.image', $generation))->assertNotFound();

        expect(GenerationResource::make($generation->refresh())->resolve()['image_url'])->toBeNull();
    });

    it('does not redirect to an image_url on a host outside the allowed list', function (string $url) {
        $generation = Generation::factory()->for($this->user)->succeeded()->create();
        $generation->forceFill(['image_path' => null, 'image_url' => $url, 'image_url_expires_at' => now()->addHour()])->save();

        $this->actingAs($this->user)->get(route('generations.image', $generation))->assertNotFound();

        expect(GenerationResource::make($generation->refresh())->resolve()['image_url'])->toBeNull();
    })->with([
        'other host' => 'https://evil.example.com/files/a.png?signature=x',
        'plain http' => 'http://pixelforge.promptedit.dev/files/a.png',
        'credentials' => 'https://user:pass@pixelforge.promptedit.dev/files/a.png',
        'lookalike' => 'https://pixelforge.promptedit.dev.evil.example.com/a.png',
    ]);

    it('does not let another user reach the image_url fallback', function () {
        $generation = Generation::factory()->for($this->user)->succeeded()->create();
        $generation->forceFill(['image_path' => null, 'image_url_expires_at' => now()->addHour()])->save();

        $this->actingAs(User::factory()->create())
            ->get(route('generations.image', $generation))
            ->assertForbidden();
    });
});

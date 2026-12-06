<?php

use App\Models\Generation;
use App\Models\User;
use App\Services\Pixelforge\Enums\GenerationStatus;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->user = User::factory()->create();
});

function historyIds(Assert $page): array
{
    return array_column($page->toArray()['props']['generations']['data'], 'id');
}

it('requires a signed-in user', function () {
    $this->get(route('generations.index'))->assertRedirect(route('login'));
});

it('lists only the signed-in user\'s generations, newest first', function () {
    $old = Generation::factory()->for($this->user)->create(['created_at' => now()->subDay()]);
    $new = Generation::factory()->for($this->user)->create(['created_at' => now()]);
    $theirs = Generation::factory()->succeeded()->create();

    $this->actingAs($this->user)
        ->get(route('generations.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('History')
            ->where('generations.data.0.id', $new->id)
            ->where('generations.data.1.id', $old->id)
            ->has('generations.data', 2))
        ->assertDontSee($theirs->prompt);
});

it('paginates 20 per page and keeps the filter in the links', function () {
    Generation::factory()->count(25)->for($this->user)->failed()->create();
    Generation::factory()->count(3)->for($this->user)->create();

    $this->actingAs($this->user)
        ->get(route('generations.index', ['status' => 'failed']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('generations.data', 20)
            ->where('generations.meta.total', 25)
            ->where('generations.meta.last_page', 2)
            ->where('generations.links.next', fn (string $url) => str_contains($url, 'status=failed') && str_contains($url, 'page=2')));

    $this->actingAs($this->user)
        ->get(route('generations.index', ['status' => 'failed', 'page' => 2]))
        ->assertInertia(fn (Assert $page) => $page->has('generations.data', 5));
});

it('filters by status', function () {
    $succeeded = Generation::factory()->for($this->user)->succeeded()->create();
    $failed = Generation::factory()->for($this->user)->failed()->create();
    $queued = Generation::factory()->for($this->user)->create();
    $processing = Generation::factory()->for($this->user)->processing()->create();

    $ids = fn (string $status) => collect($this->actingAs($this->user)
        ->get(route('generations.index', ['status' => $status]))
        ->assertOk()
        ->viewData('page')['props']['generations']['data'])->pluck('id')->sort()->values()->all();

    expect($ids('all'))->toBe(collect([$succeeded, $failed, $queued, $processing])->pluck('id')->sort()->values()->all())
        ->and($ids('succeeded'))->toBe([$succeeded->id])
        ->and($ids('failed'))->toBe([$failed->id])
        ->and($ids('in_progress'))->toBe(collect([$queued, $processing])->pluck('id')->sort()->values()->all());
});

it('falls back to all for an unknown status and does not carry it into the links', function () {
    Generation::factory()->count(21)->for($this->user)->create();
    Generation::factory()->for($this->user)->failed()->create();

    $this->actingAs($this->user)
        ->get(route('generations.index', ['status' => 'bogus']))
        ->assertOk()
        ->assertSessionHasNoErrors()
        ->assertInertia(fn (Assert $page) => $page
            ->where('filter', 'all')
            ->has('generations.data', 20)
            ->where('generations.meta.total', 22)
            ->where('generations.links.next', fn (string $url) => ! str_contains($url, 'bogus') && str_contains($url, 'page=2')));
});

it('sends only whitelisted fields and never provider cost, markup or usage', function () {
    Generation::factory()->for($this->user)->succeeded()->create();

    $response = $this->actingAs($this->user)->get(route('generations.index'))->assertOk();
    $row = $response->viewData('page')['props']['generations']['data'][0];

    expect(array_keys($row))->toBe([
        'id', 'status', 'prompt', 'size', 'quality', 'image_url', 'charge', 'failure_code', 'failure_message',
        'created_at', 'charge_label',
    ]);

    $json = json_encode($response->viewData('page')['props'], JSON_THROW_ON_ERROR);

    expect($json)->not->toContain('provider_cost')
        ->and($json)->not->toContain('markup')
        ->and($json)->not->toContain('usage')
        ->and($json)->not->toContain('nanodollars')
        ->and($json)->not->toContain('pixelforge.promptedit.dev');
});

it('words the charge for each state', function () {
    $succeeded = Generation::factory()->for($this->user)->succeeded()->create();
    $pending = Generation::factory()->for($this->user)->uncharged()->create();
    $failed = Generation::factory()->for($this->user)->failed()->create();
    $queued = Generation::factory()->for($this->user)->create();
    $processing = Generation::factory()->for($this->user)->processing()->create();

    $rows = collect($this->actingAs($this->user)->get(route('generations.index'))
        ->viewData('page')['props']['generations']['data'])->keyBy('id');

    expect($rows[$succeeded->id]['charge_label'])->toBe($succeeded->charge->format())
        ->and($rows[$succeeded->id]['charge_label'])->toStartWith('$')
        ->and($rows[$pending->id]['charge_label'])->toBe('Charge pending')
        ->and($rows[$failed->id]['charge_label'])->toBe('No charge')
        ->and($rows[$queued->id]['charge_label'])->toBe('-')
        ->and($rows[$processing->id]['charge_label'])->toBe('-');
});

it('shows the total spent, summed in SQL and formatted by Money', function () {
    $a = Generation::factory()->for($this->user)->succeeded()->create();
    $b = Generation::factory()->for($this->user)->succeeded()->create();
    Generation::factory()->for($this->user)->failed()->create();
    Generation::factory()->succeeded()->create();

    $total = Money::ofNanodollars($a->charge_nanodollars + $b->charge_nanodollars)->format();

    $this->actingAs($this->user)
        ->get(route('generations.index'))
        ->assertInertia(fn (Assert $page) => $page->where('total_spent', $total));
});

it('shows $0.00 when nothing was spent', function () {
    $this->actingAs($this->user)
        ->get(route('generations.index'))
        ->assertInertia(fn (Assert $page) => $page->where('total_spent', '$0.00')->has('generations.data', 0));
});

it('keeps the total across filters and pages', function () {
    Generation::factory()->for($this->user)->succeeded()->create();

    $this->actingAs($this->user)
        ->get(route('generations.index', ['status' => 'failed']))
        ->assertInertia(fn (Assert $page) => $page->where('total_spent', fn (string $total) => $total !== '$0.00'));
});

it('reloads only the list while polling', function () {
    Generation::factory()->for($this->user)->create();

    $this->actingAs($this->user)
        ->get(route('generations.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('total_spent')
            ->reloadOnly(['generations', 'total_spent'], fn (Assert $reload) => $reload
                ->has('generations.data', 1)
                ->has('total_spent')
                ->missing('filter')));
});

it('lets the owner open a generation on the generate page', function () {
    $generation = Generation::factory()->for($this->user)->create();

    $this->actingAs($this->user)
        ->get(route('generations.show', $generation))
        ->assertRedirect(route('generations.create', ['generation' => $generation->id]));
});

it('forbids opening another user\'s generation', function () {
    $generation = Generation::factory()->succeeded()->create();

    $this->actingAs($this->user)->get(route('generations.show', $generation))->assertForbidden();
});

it('has an index for the user and creation time', function () {
    expect(Schema::hasIndex('generations', ['user_id', 'created_at']))->toBeTrue();
});

it('runs the same number of queries however many rows there are', function () {
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->user)->get(route('generations.index'))->assertOk();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    Generation::factory()->for($this->user)->succeeded()->create();
    $this->actingAs($this->user)->get(route('generations.index'));
    $few = $count();

    foreach (GenerationStatus::cases() as $status) {
        Generation::factory()->count(4)->for($this->user)->inStatus($status)->create();
    }
    $many = $count();

    expect($many)->toBe($few)->and($many)->toBeLessThanOrEqual(5);
});

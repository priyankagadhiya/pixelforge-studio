<?php

use App\Billing\Ledger;
use App\Models\LedgerEntry;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

const PACK_5 = '0.050000000';
const PACK_25 = '0.250000000';

function buy(User $user, string $pack = PACK_5, ?string $reference = null)
{
    return test()->actingAs($user)->post(route('credits.store'), [
        'pack' => $pack,
        'reference' => $reference ?? (string) Str::uuid(),
    ]);
}

function balanceOf(User $user): int
{
    return app(Ledger::class)->balanceOf($user)->balance;
}

beforeEach(function () {
    $this->user = User::factory()->create();
});

it('adds the pack to the balance and records a purchase', function () {
    buy($this->user, PACK_25)->assertSessionHasNoErrors();

    $entry = LedgerEntry::query()->where('type', 'purchase')->sole();

    expect($entry->amount_nanodollars)->toBe(250_000_000)
        ->and(balanceOf($this->user))->toBe(350_000_000);
});

it('only sells the fixed packs', function (string $pack) {
    buy($this->user, $pack)->assertSessionHasErrors('pack');

    expect(LedgerEntry::query()->where('type', 'purchase')->count())->toBe(0);
})->with(['not a pack' => '0.500000000', 'free' => '0.000000000', 'negative' => '-0.050000000', 'junk' => 'abc']);

it('requires a reference', function () {
    $this->actingAs($this->user)->post(route('credits.store'), ['pack' => PACK_5])->assertSessionHasErrors('reference');
});

it('requires a signed-in user', function () {
    $this->post(route('credits.store'), ['pack' => PACK_5, 'reference' => (string) Str::uuid()])->assertRedirect(route('login'));
    $this->get(route('credits.index'))->assertRedirect(route('login'));
});

describe('the daily cap', function () {
    it('allows purchases up to $0.50 and refuses the one past it', function () {
        buy($this->user, PACK_25)->assertSessionHasNoErrors();
        buy($this->user, PACK_25)->assertSessionHasNoErrors();
        buy($this->user, PACK_5)->assertSessionHasErrors(['pack' => 'Demo credit is limited to $0.50 per 24 hours. You can add $0.00 more right now.']);

        expect(balanceOf($this->user))->toBe(600_000_000)
            ->and(LedgerEntry::query()->where('type', 'purchase')->count())->toBe(2);
    });

    it('refuses a pack that does not fit what is left, without partly adding it', function () {
        buy($this->user, PACK_25);
        buy($this->user, PACK_25);
        $this->travel(23)->hours();

        buy($this->user, PACK_25)->assertSessionHasErrors('pack');

        expect(balanceOf($this->user))->toBe(600_000_000);
    });

    it('counts a rolling 24 hours, so waiting a day frees it', function () {
        buy($this->user, PACK_25);
        buy($this->user, PACK_25);

        $this->travelTo(now()->addHours(24)->addMinute());

        buy($this->user, PACK_25)->assertSessionHasNoErrors();

        expect(balanceOf($this->user))->toBe(850_000_000);
    });

    it('is per user', function () {
        buy($this->user, PACK_25);
        buy($this->user, PACK_25);

        buy(User::factory()->create(), PACK_25)->assertSessionHasNoErrors();
    });

    it('reads the cap from config', function () {
        config(['billing.purchase.daily_cap' => '0.05']);

        buy($this->user, PACK_5)->assertSessionHasNoErrors();
        buy($this->user, PACK_5)->assertSessionHasErrors('pack');
    });

    it('is not beaten by repeating purchases inside the cap check', function () {
        config(['billing.purchase.per_minute' => 100]);

        // Every purchase takes the user lock and sums what is already bought before adding.
        foreach (range(1, 10) as $_) {
            buy($this->user, PACK_5);
        }

        expect((int) LedgerEntry::query()->where('type', 'purchase')->sum('amount_nanodollars'))->toBe(500_000_000);
    });
});

it('adds a double-submitted purchase once', function () {
    $reference = (string) Str::uuid();

    buy($this->user, PACK_25, $reference)->assertSessionHasNoErrors();
    buy($this->user, PACK_25, $reference)->assertSessionHasNoErrors();

    expect(LedgerEntry::query()->where('type', 'purchase')->count())->toBe(1)
        ->and(balanceOf($this->user))->toBe(350_000_000);
});

it('keeps one user\'s reference from blocking another\'s', function () {
    $reference = (string) Str::uuid();
    $other = User::factory()->create();

    buy($this->user, PACK_5, $reference);
    buy($other, PACK_5, $reference);

    expect(balanceOf($this->user))->toBe(150_000_000)
        ->and(balanceOf($other))->toBe(150_000_000);
});

it('rate limits purchases per user', function () {
    config(['billing.purchase.per_minute' => 3]);

    foreach (range(1, 3) as $_) {
        buy($this->user, PACK_5)->assertRedirect();
    }

    buy($this->user, PACK_5)->assertTooManyRequests();

    // Another user has their own allowance.
    buy(User::factory()->create(), PACK_5)->assertRedirect();
});

describe('the credits page', function () {
    it('shows the balance, the packs, the cap and only this user\'s ledger', function () {
        buy($this->user, PACK_5);
        buy(User::factory()->create(), PACK_25);

        $this->actingAs($this->user)->get(route('credits.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Credits')
                ->where('balance', '$0.15')
                ->where('available', '$0.15')
                ->where('owed', false)
                ->where('daily_cap', '$0.50')
                ->where('purchasable', '$0.45')
                ->where('window_hours', 24)
                ->has('reference')
                ->has('packs', 3)
                ->where('packs.0', ['amount' => PACK_5, 'label' => '$0.05', 'affordable' => true])
                ->has('entries.data', 2)
                ->where('entries.data.0.label', 'Demo credit')
                ->where('entries.data.0.amount', '+$0.05')
                ->where('entries.data.1.amount', '+$0.10'));
    });

    it('marks packs that no longer fit the cap', function () {
        buy($this->user, PACK_25);
        buy($this->user, PACK_25);

        $this->actingAs($this->user)->get(route('credits.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('packs.0.affordable', false)
                ->where('packs.2.affordable', false));
    });

    it('paginates a long ledger', function () {
        foreach (range(1, 25) as $i) {
            app(Ledger::class)->grant($this->user, Money::ofNanodollars(1_000_000), "test:{$i}");
        }

        $this->actingAs($this->user)->get(route('credits.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('entries.data', 20)
                ->where('entries.meta.total', 26));
    });
});

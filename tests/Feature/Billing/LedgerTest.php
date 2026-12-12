<?php

use App\Actions\Fortify\CreateNewUser;
use App\Billing\Balance;
use App\Billing\ChargeGeneration;
use App\Billing\Ledger;
use App\Jobs\SubmitGenerationJob;
use App\Models\Generation;
use App\Models\LedgerEntry;
use App\Models\User;
use App\Services\Pixelforge\Data\TokenRates;
use App\Services\Pixelforge\Data\TokenUsage;
use App\Services\Pixelforge\Enums\GenerationStatus;
use App\Support\Money;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/../Webhooks/WebhookHelpers.php';

// Medium 1024x1024 with no reference images: the estimate is 93,437,500 nanodollars ($0.0934375).
const MEDIUM_ESTIMATE = 93_437_500;

// The usage below charges 62,887,500: 12 text, 1,100 output, 500 reasoning tokens at the standard rates, plus 25%.
const MEDIUM_CHARGE = 62_887_500;

beforeEach(function () {
    Queue::fake();
    fakeResultImages();
});

function submitMedium(User $user): void
{
    test()->actingAs($user)->post(route('generations.store'), [
        'prompt' => 'A lighthouse at dawn',
        'size' => '1024x1024',
        'quality' => 'medium',
    ]);
}

function figures(User $user): array
{
    $balance = app(Ledger::class)->balanceOf($user);

    return [$balance->balance, $balance->held, $balance->available()];
}

/**
 * Pixelforge accepted the generation: it has an id and its rates.
 */
function accept(Generation $generation): Generation
{
    $generation->forceFill([
        'pixelforge_id' => 'gen_'.$generation->id,
        'rates' => new TokenRates('5.00', '10.00', '40.00', '12.50'),
    ])->save();

    return $generation;
}

/**
 * @return array<string, mixed>
 */
function mediumUsage(): array
{
    return [
        'input_text_tokens' => 12,
        'input_image_tokens' => 0,
        'output_tokens' => 1100,
        'reasoning_tokens' => 500,
        'total_tokens' => 1612,
    ];
}

function succeedWithWebhook(Generation $generation, ?string $eventId = null): void
{
    processWebhook(pixelforgeEvent('generation.succeeded', pixelforgeObject($generation, 'succeeded', ['usage' => mediumUsage()]), $eventId));
}

describe('ledger and balance', function () {
    it('gives a registered user the starting balance', function () {
        $user = app(CreateNewUser::class)->create([
            'name' => 'New Person',
            'email' => 'new@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $entry = LedgerEntry::sole();

        expect($entry->type->value)->toBe('grant')
            ->and($entry->amount_nanodollars)->toBe(100_000_000)
            ->and($entry->user_id)->toBe($user->id)
            ->and(figures($user))->toBe([100_000_000, 0, 100_000_000]);
    });

    it('reads the starting balance from config', function () {
        config(['billing.starting_balance' => '0.25']);

        $user = User::factory()->create();

        expect(figures($user)[0])->toBe(250_000_000);
    });

    it('stores a hold and a charge as negative, a release as positive', function () {
        $user = User::factory()->create();
        $ledger = app(Ledger::class);

        $generation = $ledger->withHold($user, Money::ofNanodollars(MEDIUM_ESTIMATE), fn () => Generation::factory()->for($user)->create());
        accept($generation);
        $generation->transitionTo(GenerationStatus::Processing);
        $generation->transitionTo(GenerationStatus::Succeeded, ['usage' => new TokenUsage(12, 0, 1100, 500, 1612)]);
        app(ChargeGeneration::class)->handle($generation);

        $amounts = LedgerEntry::query()->orderBy('id')->pluck('amount_nanodollars', 'type')->all();

        expect($amounts)->toBe([
            'grant' => 100_000_000,
            'hold' => -MEDIUM_ESTIMATE,
            'charge' => -MEDIUM_CHARGE,
            'hold_release' => MEDIUM_ESTIMATE,
        ]);
    });

    it('keeps one hold, one release and one charge per generation in the database', function () {
        $generation = Generation::factory()->create();

        $row = fn (string $type) => ['user_id' => $generation->user_id, 'type' => $type, 'amount_nanodollars' => -1, 'generation_id' => $generation->id, 'created_at' => now()];

        DB::table('ledger_entries')->insert($row('charge'));

        expect(fn () => DB::table('ledger_entries')->insert($row('charge')))->toThrow(QueryException::class);

        // A different type for the same generation, and grants without a generation, are fine.
        DB::table('ledger_entries')->insert($row('hold'));
        DB::table('ledger_entries')->insert(['user_id' => $generation->user_id, 'type' => 'grant', 'amount_nanodollars' => 1, 'created_at' => now()]);
        DB::table('ledger_entries')->insert(['user_id' => $generation->user_id, 'type' => 'grant', 'amount_nanodollars' => 1, 'created_at' => now()]);

        expect(true)->toBeTrue();
    });

    it('does not let the credit figures be mass assigned or saved from a model', function () {
        $user = User::create([
            'name' => 'A',
            'email' => 'a@example.com',
            'password' => 'password',
            'balance_nanodollars' => 5_000_000_000,
            'held_nanodollars' => 1,
        ]);

        expect(figures($user->refresh()))->toBe([0, 0, 0]);

        $user->balance_nanodollars = 5_000_000_000;

        expect(fn () => $user->save())->toThrow(LogicException::class)
            ->and(figures($user)[0])->toBe(0);

        $user->refresh()->held_nanodollars = 7;

        expect(fn () => $user->save())->toThrow(LogicException::class);

        $user->refresh();
        $user->name = 'Renamed';
        $user->save();

        expect($user->fresh()->name)->toBe('Renamed');
    });

    it('never lets a ledger entry be mass assigned, changed or deleted', function () {
        $user = User::factory()->create();
        $entry = LedgerEntry::sole();

        expect(fn () => LedgerEntry::create(['user_id' => $user->id, 'type' => 'grant', 'amount_nanodollars' => 1]))->toThrow(Exception::class)
            ->and(fn () => $entry->forceFill(['amount_nanodollars' => 1])->save())->toThrow(LogicException::class)
            ->and(fn () => $entry->delete())->toThrow(LogicException::class);
    });

    it('rolls the hold back with the generation when creating it fails', function () {
        $user = User::factory()->create();

        expect(fn () => app(Ledger::class)->withHold($user, Money::ofNanodollars(MEDIUM_ESTIMATE), fn () => throw new RuntimeException('boom')))
            ->toThrow(RuntimeException::class);

        expect(figures($user))->toBe([100_000_000, 0, 100_000_000])
            ->and(LedgerEntry::count())->toBe(1);
    });
});

describe('blocking at submit', function () {
    it('holds the estimate when a generation is submitted', function () {
        $user = User::factory()->create();

        submitMedium($user);

        $generation = Generation::sole();
        $hold = LedgerEntry::query()->where('type', 'hold')->sole();

        expect($hold->amount_nanodollars)->toBe(-MEDIUM_ESTIMATE)
            ->and($hold->generation_id)->toBe($generation->id)
            ->and(figures($user))->toBe([100_000_000, MEDIUM_ESTIMATE, 100_000_000 - MEDIUM_ESTIMATE]);
    });

    it('refuses a second submit that would overdraw, and creates nothing for it', function () {
        $user = User::factory()->create();

        submitMedium($user);
        test()->actingAs($user)->post(route('generations.store'), [
            'prompt' => 'Another', 'size' => '1024x1024', 'quality' => 'medium',
        ])->assertSessionHasErrors('credit');

        expect(Generation::count())->toBe(1)
            ->and(LedgerEntry::query()->where('type', 'hold')->count())->toBe(1)
            ->and(figures($user)[1])->toBe(MEDIUM_ESTIMATE);

        Queue::assertPushed(SubmitGenerationJob::class, 1);
    });

    it('accepts an estimate that is exactly the available credit', function () {
        $user = User::factory()->withoutCredit()->withCredit('0.0934375')->create();

        submitMedium($user);

        expect(Generation::count())->toBe(1)
            ->and(figures($user)[2])->toBe(0);
    });

    it('refuses one nanodollar short', function () {
        $user = User::factory()->withoutCredit()->create();
        app(Ledger::class)->grant($user, Money::ofNanodollars(MEDIUM_ESTIMATE - 1), 'test');

        submitMedium($user);

        expect(Generation::count())->toBe(0);
    });

    it('refuses a submit from someone with no credit and says why', function () {
        $user = User::factory()->withoutCredit()->create();
        // No quality given, so the default (low) is what is priced: $0.029.

        test()->actingAs($user)->post(route('generations.store'), ['prompt' => 'x'])
            ->assertSessionHasErrors(['credit' => 'Not enough credit: this generation can cost up to $0.029 and you have $0.00 available.']);
    });
});

describe('settling', function () {
    it('charges the actual amount and releases the hold together', function () {
        $user = User::factory()->create();
        submitMedium($user);
        $generation = accept(Generation::sole());

        processWebhook(pixelforgeEvent('generation.processing', pixelforgeObject($generation, 'processing')));
        succeedWithWebhook($generation);

        expect($generation->refresh()->charge_nanodollars)->toBe(MEDIUM_CHARGE)
            ->and(figures($user))->toBe([100_000_000 - MEDIUM_CHARGE, 0, 100_000_000 - MEDIUM_CHARGE])
            ->and(LedgerEntry::query()->where('generation_id', $generation->id)->orderBy('id')->pluck('type')->map->value->all())
            ->toBe(['hold', 'charge', 'hold_release']);
    });

    it('never charges twice when the webhook is replayed', function () {
        $user = User::factory()->create();
        submitMedium($user);
        $generation = accept(Generation::sole());

        succeedWithWebhook($generation, 'evt_first');
        succeedWithWebhook($generation, 'evt_replay');
        succeedWithWebhook($generation, 'evt_replay_again');

        $stale = Generation::find($generation->id);
        $stale->forceFill(['charged_at' => null]);

        expect(app(ChargeGeneration::class)->handle($generation->refresh()))->toBeFalse()
            ->and(app(Ledger::class)->charge($generation, Money::ofNanodollars(MEDIUM_CHARGE)))->toBeFalse()
            ->and(LedgerEntry::query()->where('type', 'charge')->count())->toBe(1)
            ->and(LedgerEntry::query()->where('type', 'hold_release')->count())->toBe(1)
            ->and(figures($user))->toBe([100_000_000 - MEDIUM_CHARGE, 0, 100_000_000 - MEDIUM_CHARGE]);
    });

    it('releases the hold and charges nothing when the generation fails', function () {
        $user = User::factory()->create();
        submitMedium($user);
        $generation = accept(Generation::sole());

        processWebhook(pixelforgeEvent('generation.failed', pixelforgeObject($generation, 'failed')));

        expect($generation->refresh()->status)->toBe(GenerationStatus::Failed)
            ->and(figures($user))->toBe([100_000_000, 0, 100_000_000])
            ->and(LedgerEntry::query()->where('type', 'charge')->count())->toBe(0)
            ->and(LedgerEntry::query()->where('type', 'hold_release')->sole()->amount_nanodollars)->toBe(MEDIUM_ESTIMATE);
    });

    it('releases the hold when a generation times out', function () {
        $user = User::factory()->create();
        submitMedium($user);
        $generation = accept(Generation::sole());

        $generation->transitionTo(GenerationStatus::Failed, ['failure_code' => 'reconcile_timeout', 'failure_message' => 'Timed out.']);

        expect(figures($user))->toBe([100_000_000, 0, 100_000_000]);
    });

    it('releases the hold when submitting gives up', function () {
        $user = User::factory()->create();
        submitMedium($user);
        $generation = Generation::sole();

        (new SubmitGenerationJob($generation))->failed(new RuntimeException('gave up'));

        expect($generation->refresh()->status)->toBe(GenerationStatus::Failed)
            ->and(figures($user))->toBe([100_000_000, 0, 100_000_000]);
    });

    it('releases a hold once, however often it is released', function () {
        $user = User::factory()->create();
        submitMedium($user);
        $generation = Generation::sole();

        $generation->transitionTo(GenerationStatus::Failed);

        expect(app(Ledger::class)->release($generation))->toBeFalse()
            ->and(LedgerEntry::query()->where('type', 'hold_release')->count())->toBe(1)
            ->and(figures($user)[1])->toBe(0);
    });

    it('keeps the hold open when a succeeded generation cannot be priced, and settles it once fixed', function () {
        $user = User::factory()->create();
        submitMedium($user);
        $generation = accept(Generation::sole());

        $generation->transitionTo(GenerationStatus::Processing);
        $generation->transitionTo(GenerationStatus::Succeeded);

        expect(app(ChargeGeneration::class)->handle($generation))->toBeFalse()
            ->and($generation->refresh()->pricing_failed_at)->not->toBeNull()
            ->and(figures($user))->toBe([100_000_000, MEDIUM_ESTIMATE, 100_000_000 - MEDIUM_ESTIMATE]);

        $generation->forceFill(['usage' => new TokenUsage(12, 0, 1100, 500, 1612)])->save();

        expect(app(ChargeGeneration::class)->handle($generation))->toBeTrue()
            ->and(figures($user))->toBe([100_000_000 - MEDIUM_CHARGE, 0, 100_000_000 - MEDIUM_CHARGE]);
    });
});

describe('overage', function () {
    it('charges the exact actual amount, lets the balance go negative and blocks new submits', function () {
        $user = User::factory()->withoutCredit()->withCredit('0.01')->create();

        $generation = app(Ledger::class)->withHold($user, Money::ofNanodollars(10_000_000), fn () => Generation::factory()->submitted()->for($user)->create());
        $generation->transitionTo(GenerationStatus::Processing);
        $generation->transitionTo(GenerationStatus::Succeeded, ['usage' => new TokenUsage(12, 0, 1056, 640, 1708)]);

        app(ChargeGeneration::class)->handle($generation);

        // 62,875,000 charged against 10,000,000 of credit.
        expect($generation->refresh()->charge_nanodollars)->toBe(62_875_000)
            ->and(figures($user))->toBe([-52_875_000, 0, -52_875_000])
            ->and(Balance::format(-52_875_000))->toBe('-$0.052875');

        submitMedium($user);

        expect(Generation::count())->toBe(1);

        test()->actingAs($user)->get(route('generations.create'))
            ->assertInertia(fn ($page) => $page
                ->where('credit.owed', true)
                ->where('credit.balance', '-$0.052875')
                ->where('credit.estimates.1024x1024.low.0.affordable', false));
    });
});

describe('generations without a hold', function () {
    it('releases nothing for a generation made before holds existed', function () {
        $user = User::factory()->create();
        $generation = Generation::factory()->for($user)->create();

        expect(app(Ledger::class)->release($generation))->toBeFalse();

        $generation->transitionTo(GenerationStatus::Failed);

        expect(figures($user))->toBe([100_000_000, 0, 100_000_000])
            ->and(LedgerEntry::query()->where('type', 'hold_release')->count())->toBe(0);
    });

    it('still charges one that has no hold, from a webhook', function () {
        $user = User::factory()->create();
        $generation = accept(Generation::factory()->for($user)->create());

        succeedWithWebhook($generation);

        expect($generation->refresh()->charge_nanodollars)->toBe(MEDIUM_CHARGE)
            ->and(figures($user))->toBe([100_000_000 - MEDIUM_CHARGE, 0, 100_000_000 - MEDIUM_CHARGE])
            ->and(LedgerEntry::query()->where('type', 'charge')->count())->toBe(1)
            ->and(LedgerEntry::query()->whereIn('type', ['hold', 'hold_release'])->count())->toBe(0);
    });

    it('charges a generation of a deleted user', function () {
        $user = User::factory()->create();
        $generation = accept(Generation::factory()->for($user)->create());
        $user->delete();

        succeedWithWebhook($generation);

        expect(app(Ledger::class)->balanceOf($user->id)->balance)->toBe(100_000_000 - MEDIUM_CHARGE);
    });
});

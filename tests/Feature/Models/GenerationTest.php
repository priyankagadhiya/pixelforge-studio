<?php

use App\Exceptions\InvalidStatusTransitionException;
use App\Models\Generation;
use App\Models\User;
use App\Services\Pixelforge\Data\TokenRates;
use App\Services\Pixelforge\Data\TokenUsage;
use App\Services\Pixelforge\Enums\GenerationQuality;
use App\Services\Pixelforge\Enums\GenerationSize;
use App\Services\Pixelforge\Enums\GenerationStatus;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

describe('status transitions', function () {
    it('applies every allowed transition and persists it', function (GenerationStatus $from, GenerationStatus $to) {
        $generation = Generation::factory()->inStatus($from)->create();

        expect($generation->transitionTo($to))->toBeTrue()
            ->and($generation->status)->toBe($to)
            ->and($generation->fresh()?->status)->toBe($to);
    })->with('allowed transitions');

    it('treats a move to the current status as a no-op that writes nothing', function (GenerationStatus $from, GenerationStatus $to) {
        $generation = Generation::factory()->inStatus($from)->create();
        $before = DB::table('generations')->where('id', $generation->id)->first();
        $writes = 0;

        DB::listen(function ($query) use (&$writes) {
            if (preg_match('/^\s*(update|insert|delete)\b/i', $query->sql)) {
                $writes++;
            }
        });

        $result = $generation->transitionTo($to, [
            'failure_code' => 'internal_error',
            'failure_message' => 'Should be ignored.',
            'completed_at' => now()->addYear(),
        ]);

        expect($result)->toBeFalse()
            ->and($writes)->toBe(0)
            ->and(DB::table('generations')->where('id', $generation->id)->first())->toEqual($before)
            ->and($generation->isDirty())->toBeFalse()
            ->and($generation->status)->toBe($from);
    })->with('no-op transitions');

    it('treats a stale copy asking for the stored status as a no-op', function () {
        $generation = Generation::factory()->processing()->create();
        $stale = Generation::query()->findOrFail($generation->id);

        $generation->transitionTo(GenerationStatus::Succeeded);

        expect($stale->transitionTo(GenerationStatus::Succeeded))->toBeFalse()
            ->and($stale->status)->toBe(GenerationStatus::Succeeded)
            ->and($stale->isDirty())->toBeFalse();
    });

    it('re-reads the status under a row lock inside a transaction', function () {
        $generation = Generation::factory()->create();
        $baseline = DB::transactionLevel();
        $levels = [];

        DB::listen(function ($query) use (&$levels) {
            if (str_contains(strtolower($query->sql), 'for update')) {
                $levels[] = DB::transactionLevel();
            }
        });

        $generation->transitionTo(GenerationStatus::Processing);
        $generation->transitionTo(GenerationStatus::Processing);

        expect($levels)->toHaveCount(2)
            ->and(min($levels))->toBeGreaterThan($baseline);
    });

    it('throws on every refused transition and leaves the row unchanged', function (GenerationStatus $from, GenerationStatus $to) {
        $generation = Generation::factory()->inStatus($from)->create();
        $updatedAt = $generation->fresh()?->updated_at;

        expect(fn () => $generation->transitionTo($to))
            ->toThrow(InvalidStatusTransitionException::class, "from [{$from->value}] to [{$to->value}]");

        $fresh = $generation->fresh();

        expect($fresh?->status)->toBe($from)
            ->and($fresh?->updated_at?->equalTo($updatedAt))->toBeTrue();
    })->with('refused transitions');

    it('reports both statuses on a refused transition', function () {
        $generation = Generation::factory()->succeeded()->create();

        try {
            $generation->transitionTo(GenerationStatus::Processing);
            $this->fail('Expected the transition to be refused.');
        } catch (InvalidStatusTransitionException $e) {
            expect($e->from)->toBe(GenerationStatus::Succeeded)
                ->and($e->to)->toBe(GenerationStatus::Processing);
        }
    });

    it('checks the stored status, not a stale in-memory copy', function () {
        $generation = Generation::factory()->processing()->create();
        $stale = Generation::query()->findOrFail($generation->id);

        $generation->transitionTo(GenerationStatus::Failed);

        expect($stale->status)->toBe(GenerationStatus::Processing)
            ->and(fn () => $stale->transitionTo(GenerationStatus::Succeeded))
            ->toThrow(InvalidStatusTransitionException::class, 'from [failed] to [succeeded]');

        expect($generation->fresh()?->status)->toBe(GenerationStatus::Failed);
    });

    it('saves accompanying attributes in the same write', function () {
        $generation = Generation::factory()->processing()->create();

        $generation->transitionTo(GenerationStatus::Failed, [
            'failure_code' => 'internal_error',
            'failure_message' => 'Something went wrong.',
        ]);

        $fresh = $generation->fresh();

        expect($fresh?->status)->toBe(GenerationStatus::Failed)
            ->and($fresh?->failure_code)->toBe('internal_error')
            ->and($fresh?->failure_message)->toBe('Something went wrong.');
    });

    it('stamps completed_at on a final status unless one is given', function () {
        $this->freezeSecond();

        $stamped = Generation::factory()->processing()->create();
        $stamped->transitionTo(GenerationStatus::Succeeded);

        $given = Generation::factory()->processing()->create();
        $given->transitionTo(GenerationStatus::Failed, ['completed_at' => now()->subMinute()]);

        $processing = Generation::factory()->create();
        $processing->transitionTo(GenerationStatus::Processing);

        expect($stamped->fresh()?->completed_at?->equalTo(now()))->toBeTrue()
            ->and($given->fresh()?->completed_at?->equalTo(now()->subMinute()))->toBeTrue()
            ->and($processing->fresh()?->completed_at)->toBeNull();
    });

    it('refuses a status change saved without transitionTo', function () {
        $generation = Generation::factory()->processing()->create();

        $generation->status = GenerationStatus::Succeeded;

        expect(fn () => $generation->save())
            ->toThrow(InvalidStatusTransitionException::class, 'outside transitionTo()');

        expect($generation->fresh()?->status)->toBe(GenerationStatus::Processing);
    });

    it('refuses a status change through forceFill()', function () {
        $generation = Generation::factory()->create();

        expect(fn () => $generation->forceFill(['status' => GenerationStatus::Failed])->save())
            ->toThrow(InvalidStatusTransitionException::class);

        expect($generation->fresh()?->status)->toBe(GenerationStatus::Queued);
    });

    it('still allows saving other attributes', function () {
        $generation = Generation::factory()->create();

        $generation->forceFill(['pixelforge_id' => 'gen_abc', 'submitted_at' => now()])->save();

        expect($generation->fresh()?->pixelforge_id)->toBe('gen_abc');
    });

    it('requires new generations to start queued', function () {
        $generation = Generation::factory()->make();
        $generation->status = GenerationStatus::Succeeded;

        expect(fn () => $generation->save())
            ->toThrow(InvalidStatusTransitionException::class, 'must start as [queued]');

        expect(Generation::query()->count())->toBe(0);
    });

    it('refuses to transition an unsaved generation', function () {
        expect(fn () => Generation::factory()->make()->transitionTo(GenerationStatus::Processing))
            ->toThrow(LogicException::class, 'Only a saved generation');
    });

    it('refuses a status smuggled in through the attributes', function () {
        $generation = Generation::factory()->create();

        expect(fn () => $generation->transitionTo(GenerationStatus::Processing, ['status' => GenerationStatus::Failed]))
            ->toThrow(InvalidArgumentException::class);

        expect($generation->fresh()?->status)->toBe(GenerationStatus::Queued);
    });
});

describe('unique constraints', function () {
    it('rejects a duplicate idempotency key', function () {
        $generation = Generation::factory()->create();

        expect(fn () => Generation::factory()->create(['idempotency_key' => $generation->idempotency_key]))
            ->toThrow(UniqueConstraintViolationException::class);
    });

    it('rejects a duplicate Pixelforge id', function () {
        $generation = Generation::factory()->submitted()->create();

        expect(fn () => Generation::factory()->create()->forceFill(['pixelforge_id' => $generation->pixelforge_id])->save())
            ->toThrow(UniqueConstraintViolationException::class);
    });

    it('allows many generations without a Pixelforge id yet', function () {
        Generation::factory()->count(3)->create();

        expect(Generation::query()->whereNull('pixelforge_id')->count())->toBe(3);
    });
});

describe('casts', function () {
    it('reads nanodollar amounts back exactly as Money', function (int $nanodollars) {
        $generation = Generation::factory()->create();
        $generation->forceFill([
            'provider_cost_nanodollars' => $nanodollars,
            'markup_nanodollars' => $nanodollars,
            'charge_nanodollars' => $nanodollars,
        ])->save();

        $fresh = $generation->fresh();
        $raw = DB::table('generations')->where('id', $generation->id)->first(['provider_cost_nanodollars', 'charge_nanodollars']);

        expect($fresh?->provider_cost?->nanodollars)->toBe($nanodollars)
            ->and($fresh?->markup?->nanodollars)->toBe($nanodollars)
            ->and($fresh?->charge?->nanodollars)->toBe($nanodollars)
            ->and((string) $raw?->provider_cost_nanodollars)->toBe((string) $nanodollars)
            ->and((string) $raw?->charge_nanodollars)->toBe((string) $nanodollars);
    })->with([
        'zero' => 0,
        'one nanodollar' => 1,
        'cost from the docs' => 373_875_000,
        'not a multiple of 4' => 1_000_000_003,
        'largest Money' => PHP_INT_MAX,
    ]);

    it('keeps money null until charged', function () {
        $generation = Generation::factory()->create()->fresh();

        expect($generation?->provider_cost)->toBeNull()
            ->and($generation?->markup)->toBeNull()
            ->and($generation?->charge)->toBeNull()
            ->and($generation?->charged_at)->toBeNull();
    });

    it('stores the costs a succeeded generation was charged', function () {
        $generation = Generation::factory()->succeeded()->create()->fresh();

        // 12 × $5 + 1056 × $40 + 640 × $12.50 per 1M tokens.
        expect($generation?->provider_cost?->toDecimal())->toBe('0.050300000')
            ->and($generation?->markup?->toDecimal())->toBe('0.012575000')
            ->and($generation?->charge?->toDecimal())->toBe('0.062875000')
            ->and($generation?->charged_at)->not->toBeNull();
    });

    it('round-trips token usage', function () {
        $usage = new TokenUsage(4, 765, 6450, 8000, 15219);
        $generation = Generation::factory()->create();
        $generation->forceFill(['usage' => $usage])->save();

        expect($generation->fresh()?->usage)->toEqual($usage);
    });

    it('round-trips token rates as exact decimals', function () {
        $generation = Generation::factory()->create();
        $generation->forceFill(['rates' => new TokenRates('5.00', '10.00', '40.00', '0.000000001')])->save();

        $rates = $generation->fresh()?->rates;
        $raw = DB::table('generations')->where('id', $generation->id)->first(['input_text_rate', 'reasoning_rate']);

        expect($rates)->toEqual(new TokenRates('5.000000000', '10.000000000', '40.000000000', '0.000000001'))
            ->and((string) $raw?->input_text_rate)->toBe('5000000000')
            ->and((string) $raw?->reasoning_rate)->toBe('1');
    });

    it('keeps usage and rates null until reported', function () {
        $generation = Generation::factory()->create()->fresh();

        expect($generation?->usage)->toBeNull()
            ->and($generation?->rates)->toBeNull();
    });

    it('casts options and defaults', function () {
        $generation = Generation::query()->create([
            'user_id' => User::factory()->create()->id,
            'idempotency_key' => '0b6c1a52-9a1f-4a4e-8f73-3a2d0b5f1e11',
            'prompt' => 'A lighthouse at dusk',
        ])->fresh();

        expect($generation?->status)->toBe(GenerationStatus::Queued)
            ->and($generation?->size)->toBe(GenerationSize::Square)
            ->and($generation?->quality)->toBe(GenerationQuality::Low)
            ->and($generation?->reference_images)->toBe([])
            ->and($generation?->metadata)->toBe([]);
    });
});

it('defaults quality to low in the database as well as in the model', function () {
    $column = collect(Schema::getColumns('generations'))->firstWhere('name', 'quality');

    expect(trim((string) $column['default'], "'"))->toBe('low')
        ->and((new Generation)->quality)->toBe(GenerationQuality::Low);
});

it('stores the provider image URL, its expiry and the permanent copy', function () {
    $this->freezeSecond();

    $generation = Generation::factory()->succeeded()->create()->fresh();

    expect($generation?->image_url)->toStartWith("https://pixelforge.promptedit.dev/files/{$generation?->pixelforge_id}.png?")
        ->and($generation?->image_path)->toBe("generations/{$generation?->idempotency_key}.png")
        ->and($generation?->image_url_expires_at?->equalTo(now()->addDay()))->toBeTrue()
        ->and($generation?->failure_code)->toBeNull()
        ->and($generation?->failure_message)->toBeNull();
});

it('stores the failure code and message separately', function () {
    $generation = Generation::factory()->failed()->create()->fresh();

    expect($generation?->failure_code)->toBe('generation_failed')
        ->and($generation?->failure_message)->toBe('The model could not produce an image for the prompt.')
        ->and($generation?->image_url)->toBeNull()
        ->and($generation?->image_url_expires_at)->toBeNull();
});

it('stores a long signed image URL in full', function () {
    $url = 'https://pixelforge.promptedit.dev/files/gen_x.png?signature='.str_repeat('a', 2000);
    $generation = Generation::factory()->create();
    $generation->forceFill(['image_url' => $url])->save();

    expect($generation->fresh()?->image_url)->toBe($url);
});

it('refuses to hard-delete a user who has generations', function () {
    $generation = Generation::factory()->create();

    expect(fn () => $generation->user->forceDelete())->toThrow(QueryException::class);

    expect(User::query()->whereKey($generation->user_id)->exists())->toBeTrue()
        ->and($generation->fresh())->not->toBeNull();
});

it('belongs to a user', function () {
    $user = User::factory()->create();
    $generation = Generation::factory()->for($user)->create();

    expect($generation->user->is($user))->toBeTrue()
        ->and($user->generations()->count())->toBe(1);
});

<?php

use App\Admin\UsageReconciliation;
use App\Generations\ReconcileGenerations;
use App\Models\Generation;
use App\Support\Money;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/AdminHelpers.php';

beforeEach(function () {
    $this->travelTo(now()->setTime(12, 0));
    $this->admin = admin();
    Cache::flush();
});

/**
 * A GET /usage answer for the report's default range: one row per date in $rows
 * (generations, input text, input image, output, reasoning tokens, cost in nanodollars),
 * zeros for the other days, and the total.
 *
 * @param  array<string, array{int, int, int, int, int, int}>  $rows
 * @return array<string, mixed>
 */
function usageBody(array $rows): array
{
    $zero = [0, 0, 0, 0, 0, 0];
    $days = [];
    $total = $zero;

    for ($day = now()->subDays(29); $day <= now(); $day = $day->addDay()) {
        $date = $day->format('Y-m-d');
        $values = $rows[$date] ?? $zero;
        $total = array_map(fn (int $a, int $b): int => $a + $b, $total, $values);
        $days[] = ['date' => $date, ...usageFigures($values)];
    }

    return [
        'object' => 'usage',
        'start_date' => now()->subDays(29)->format('Y-m-d'),
        'end_date' => now()->format('Y-m-d'),
        'data' => $days,
        'total' => usageFigures($total),
    ];
}

/**
 * @param  array{int, int, int, int, int, int}  $values
 * @return array<string, int|string>
 */
function usageFigures(array $values): array
{
    return [
        'generations' => $values[0],
        'input_text_tokens' => $values[1],
        'input_image_tokens' => $values[2],
        'output_tokens' => $values[3],
        'reasoning_tokens' => $values[4],
        'cost_usd' => Money::ofNanodollars($values[5])->toDecimal(),
    ];
}

/**
 * What a charged generation looks like in Pixelforge's usage.
 *
 * @return array{int, int, int, int, int, int}
 */
function usageOf(Generation ...$generations): array
{
    return array_reduce($generations, fn (array $sum, Generation $g): array => [
        $sum[0] + 1,
        $sum[1] + $g->usage->inputTextTokens,
        $sum[2] + $g->usage->inputImageTokens,
        $sum[3] + $g->usage->outputTokens,
        $sum[4] + $g->usage->reasoningTokens,
        $sum[5] + $g->provider_cost_nanodollars,
    ], [0, 0, 0, 0, 0, 0]);
}

function reconciliation(): array
{
    $page = null;

    test()->actingAs(test()->admin)->get(route('admin.report'))->assertInertia(function (Assert $assert) use (&$page) {
        $assert->loadDeferredProps(function (Assert $reloaded) use (&$page) {
            $page = $reloaded->toArray()['props']['reconciliation'];
        });
    });

    return $page;
}

describe('loading', function () {
    it('leaves the Pixelforge call out of the first load and fills it in on a reload', function () {
        $generation = Generation::factory()->succeeded()->create();
        Http::fake(['*/usage*' => Http::response(usageBody([now()->format('Y-m-d') => usageOf($generation)]))]);

        $this->actingAs($this->admin)->get(route('admin.report'))->assertInertia(fn (Assert $page) => $page
            ->missing('reconciliation')
            ->loadDeferredProps(fn (Assert $reloaded) => $reloaded
                ->where('reconciliation.status', 'ok')
                ->where('reconciliation.matches', true)));

        Http::assertSentCount(1);
    });

    it('answers a partial reload of only the reconciliation', function () {
        Http::fake(['*/usage*' => Http::response(usageBody([]))]);

        $this->actingAs($this->admin)->get(route('admin.report'))->assertInertia(fn (Assert $page) => $page
            ->reloadOnly('reconciliation', fn (Assert $reloaded) => $reloaded
                ->where('reconciliation.status', 'ok')
                ->missing('days')));
    });
});

describe('comparing', function () {
    it('matches when Pixelforge and we agree on cost, generations and every token count', function () {
        $generation = Generation::factory()->succeeded()->create();
        Http::fake(['*/usage*' => Http::response(usageBody([now()->format('Y-m-d') => usageOf($generation)]))]);

        $result = reconciliation();

        expect($result['matches'])->toBeTrue()
            ->and($result['mismatched_days'])->toBe(0)
            ->and($result['days'][0]['cost']['pixelforge'])->toBe($generation->provider_cost?->format())
            ->and($result['days'][0]['cost']['difference'])->toBe('$0.00');
    });

    it('marks only the days with nothing on either side as empty', function () {
        $generation = Generation::factory()->succeeded()->create();
        $elsewhere = now()->subDays(2)->format('Y-m-d');
        Http::fake(['*/usage*' => Http::response(usageBody([
            now()->format('Y-m-d') => usageOf($generation),
            $elsewhere => [1, 10, 0, 100, 0, 4_000_000],
        ]))]);

        $result = reconciliation();
        $days = collect($result['days'])->keyBy('date');

        expect($days[now()->format('Y-m-d')]['empty'])->toBeFalse()
            ->and($days[$elsewhere]['empty'])->toBeFalse()
            ->and($days[$elsewhere]['matches'])->toBeFalse()
            ->and($days[now()->subDay()->format('Y-m-d')]['empty'])->toBeTrue()
            ->and($result['total']['empty'])->toBeFalse();
    });

    it('flags a difference as Pixelforge minus ours, with the amounts', function () {
        $generation = Generation::factory()->succeeded()->create();
        $theirs = usageOf($generation);
        $theirs[5] += 40_000_000;

        Http::fake(['*/usage*' => Http::response(usageBody([now()->format('Y-m-d') => $theirs]))]);

        $result = reconciliation();

        expect($result['matches'])->toBeFalse()
            ->and($result['mismatched_days'])->toBe(1)
            ->and($result['days'][0]['matches'])->toBeFalse()
            ->and($result['days'][0]['differs'])->toBe(['cost'])
            ->and($result['days'][0]['cost']['difference'])->toBe('+$0.04')
            ->and($result['total']['cost']['difference'])->toBe('+$0.04');
    });

    it('shows generations made elsewhere on a shared key as a positive difference, not hidden', function () {
        $generation = Generation::factory()->succeeded()->create();
        $other = usageOf($generation);
        $other[0] += 2;
        $other[1] += 10;
        $other[5] += 100_000_000;

        Http::fake(['*/usage*' => Http::response(usageBody([now()->format('Y-m-d') => $other]))]);

        $day = reconciliation()['days'][0];

        expect($day['generations']['difference'])->toBe('+2')
            ->and($day['tokens']['difference'])->toBe('+10')
            ->and($day['cost']['difference'])->toBe('+$0.10')
            ->and($day['differs'])->toBe(['generations', 'input_text_tokens', 'cost']);
    });

    it('shows a negative difference when we hold more than Pixelforge', function () {
        Generation::factory()->succeeded()->create();
        Http::fake(['*/usage*' => Http::response(usageBody([]))]);

        $day = reconciliation()['days'][0];

        expect($day['matches'])->toBeFalse()
            ->and($day['generations']['difference'])->toBe('-1')
            ->and($day['cost']['difference'])->toStartWith('-$');
    });

    it('flags a day that exists on one side only', function () {
        $generation = Generation::factory()->succeeded()->create();
        $stamp = now()->subDays(3);
        setDates($generation, ['completed_at' => $stamp, 'charged_at' => $stamp, 'created_at' => $stamp]);

        // Pixelforge has the generation on another day.
        Http::fake(['*/usage*' => Http::response(usageBody([now()->format('Y-m-d') => usageOf($generation)]))]);

        expect(reconciliation()['mismatched_days'])->toBe(2);
    });

    it('buckets our side by the day the generation completed', function () {
        $generation = Generation::factory()->succeeded()->create();
        $yesterday = now()->subDay();
        // Created and submitted yesterday, completed today.
        setDates($generation, ['created_at' => $yesterday, 'submitted_at' => $yesterday]);

        Http::fake(['*/usage*' => Http::response(usageBody([now()->format('Y-m-d') => usageOf($generation)]))]);

        expect(reconciliation()['matches'])->toBeTrue();
    });

    it('counts an unbilled loss, which Pixelforge billed, and not a generation Pixelforge failed', function () {
        $loss = unbilledLoss();
        Generation::factory()->failed()->create();

        Http::fake(['*/usage*' => Http::response(usageBody([now()->format('Y-m-d') => usageOf($loss)]))]);

        expect(reconciliation()['matches'])->toBeTrue();
    });

    it('shows a succeeded generation that could not be priced as a cost difference', function () {
        $generation = unpriceable();
        $theirs = usageOf($generation);
        $theirs[5] = 305_510_000;

        Http::fake(['*/usage*' => Http::response(usageBody([now()->format('Y-m-d') => $theirs]))]);

        expect(reconciliation()['days'][0]['differs'])->toBe(['cost']);
    });
});

describe('calling Pixelforge', function () {
    it('asks once per range and serves the next load from the cache', function () {
        Http::fake(['*/usage*' => Http::response(usageBody([]))]);

        reconciliation();
        reconciliation();

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'start_date='.now()->subDays(29)->format('Y-m-d'))
            && str_contains($request->url(), 'end_date='.now()->format('Y-m-d')));
    });

    it('still renders the page when Pixelforge is down, and does not ask again for a while', function () {
        $calls = 0;
        Http::fake(['*/usage*' => function () use (&$calls) {
            $calls++;

            throw new ConnectionException('down');
        }]);

        $this->actingAs($this->admin)->get(route('admin.report'))->assertOk();
        $first = reconciliation();
        $second = reconciliation();

        expect($first['status'])->toBe('unavailable')
            ->and($first['reason'])->toContain('could not be reached')
            ->and($second['status'])->toBe('unavailable')
            ->and($calls)->toBe(1);

        // The page itself is unaffected.
        $this->actingAs($this->admin)->get(route('admin.report'))->assertOk()->assertInertia(fn (Assert $page) => $page->has('days', 30));
    });

    it('asks again after the backoff has passed', function () {
        $calls = 0;
        Http::fake(['*/usage*' => function () use (&$calls) {
            $calls++;

            throw new ConnectionException('down');
        }]);

        reconciliation();
        $this->travelTo(now()->addSeconds(61));
        reconciliation();

        expect($calls)->toBe(2);
    });

    it('backs off for the Retry-After on a 429, on its own key and not the poller\'s', function () {
        Http::fake(['*/usage*' => Http::response(['error' => ['code' => 'rate_limit_exceeded', 'message' => 'Slow down.']], 429, ['Retry-After' => '120'])]);

        $result = reconciliation();

        expect($result['status'])->toBe('unavailable')
            ->and($result['reason'])->toContain('rate limiting')
            ->and(Cache::get(UsageReconciliation::BACKOFF_CACHE_KEY)['until'])->toBe(now()->addSeconds(120)->getTimestamp())
            ->and(Cache::has(ReconcileGenerations::PAUSE_CACHE_KEY))->toBeFalse();

        $this->travelTo(now()->addSeconds(90));
        reconciliation();
        Http::assertSentCount(1);

        $this->travelTo(now()->addSeconds(31));
        reconciliation();
        Http::assertSentCount(2);
    });

    it('waits at least 60 seconds even when Retry-After is shorter', function () {
        Http::fake(['*/usage*' => Http::response(['error' => ['code' => 'rate_limit_exceeded', 'message' => 'Slow down.']], 429, ['Retry-After' => '5'])]);

        reconciliation();

        expect(Cache::get(UsageReconciliation::BACKOFF_CACHE_KEY)['until'])->toBe(now()->addSeconds(60)->getTimestamp());
    });

    it('makes no call while the poller is paused, and leaves its pause alone', function () {
        $until = now()->addSeconds(45)->getTimestamp();
        Cache::put(ReconcileGenerations::PAUSE_CACHE_KEY, $until, 45);
        Http::fake();

        $result = reconciliation();

        expect($result['status'])->toBe('unavailable')
            ->and(Cache::get(ReconcileGenerations::PAUSE_CACHE_KEY))->toBe($until);

        Http::assertNothingSent();
    });

    it('treats an unusable answer as unavailable', function () {
        Http::fake(['*/usage*' => Http::response(['data' => 'nope'])]);

        expect(reconciliation()['status'])->toBe('unavailable');
    });
});

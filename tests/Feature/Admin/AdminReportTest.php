<?php

use App\Billing\Ledger;
use App\Models\Generation;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Services\Pixelforge\Enums\WebhookEventOutcome;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/AdminHelpers.php';

beforeEach(function () {
    $this->travelTo(now()->setTime(12, 0));
    $this->admin = admin();
});

function ledgerSum(string ...$types): int
{
    return (int) DB::table('ledger_entries')->whereIn('type', $types)->sum('amount_nanodollars');
}

/**
 * A displayed amount ("$1,234.50", "-$0.25") back to integer nanodollars, without floats.
 */
function nano(string $formatted): int
{
    $negative = str_starts_with($formatted, '-');
    $nanodollars = Money::fromDecimal(str_replace(['-', '$', ','], '', $formatted))->nanodollars;

    return $negative ? -$nanodollars : $nanodollars;
}

/**
 * @param  array<int, array<string, mixed>>  $rows
 */
function sumColumn(array $rows, string $key): int
{
    return array_sum(array_map(fn (array $row): int => nano($row[$key]), $rows));
}

function moveCredit(User $user, string $type, mixed $at): void
{
    DB::table('ledger_entries')->where('user_id', $user->id)->where('type', $type)->update(['created_at' => $at]);
}

describe('totals', function () {
    it('matches the ledger for revenue, credit and holds', function () {
        $user = User::factory()->create();
        Generation::factory()->for($user)->succeeded()->count(2)->create();
        Generation::factory()->for($user)->failed()->create();
        Generation::factory()->for($user)->processing()->create();
        app(Ledger::class)->purchase($user, Money::fromDecimal('0.25'), 'pack-1');

        $revenue = -ledgerSum('charge');
        $cost = (int) Generation::query()->sum('provider_cost_nanodollars');
        $granted = ledgerSum('grant');

        expect($revenue)->toBeGreaterThan(0);

        test()->actingAs($this->admin)->get(route('admin.report'))->assertInertia(fn (Assert $page) => $page
            ->where('total.revenue', Money::ofNanodollars($revenue)->format())
            ->where('total.provider_cost', Money::ofNanodollars($cost)->format())
            ->where('total.markup', Money::ofNanodollars($revenue - $cost)->format())
            ->where('total.margin', Money::ofNanodollars($revenue - $cost)->format())
            ->where('total.credit_granted', Money::ofNanodollars($granted)->format())
            ->where('total.credit_purchased', '$0.25')
            ->where('total.generations', ['queued' => 0, 'processing' => 1, 'succeeded' => 2, 'failed' => 1]));
    });

    it('puts each figure on its own day, and the days add up to the total', function () {
        $today = Generation::factory()->succeeded()->create();
        $yesterday = Generation::factory()->succeeded()->create();
        $stamp = now()->subDay();
        setDates($yesterday, ['created_at' => $stamp, 'charged_at' => $stamp, 'completed_at' => $stamp]);

        $todayCharge = Money::ofNanodollars((int) $today->charge_nanodollars)->format();
        $yesterdayCharge = Money::ofNanodollars((int) $yesterday->charge_nanodollars)->format();

        test()->actingAs($this->admin)->get(route('admin.report'))->assertInertia(fn (Assert $page) => $page
            ->where('days.0.date', now()->format('Y-m-d'))
            ->where('days.0.revenue', $todayCharge)
            ->where('days.0.generations.succeeded', 1)
            ->where('days.1.revenue', $yesterdayCharge)
            ->where('days.1.generations.succeeded', 1)
            ->where('total.generations.succeeded', 2));
    });

    it('marks the days with nothing in them as empty, and no other', function () {
        Generation::factory()->succeeded()->create();

        test()->actingAs($this->admin)->get(route('admin.report'))->assertInertia(fn (Assert $page) => $page
            ->where('days.0.empty', false)
            ->where('days.1.empty', true)
            ->where('days.29.empty', true)
            ->where('total.empty', false));
    });

    it('does not call a day empty that only has credit', function () {
        $user = User::factory()->create();
        moveCredit($user, 'grant', now()->subDays(3));

        test()->actingAs($this->admin)->get(route('admin.report'))->assertInertia(fn (Assert $page) => $page
            ->where('days.3.empty', false)
            ->where('days.2.empty', true));
    });

    it('keeps the totals the same whichever days are empty', function () {
        $generation = Generation::factory()->succeeded()->create();
        $stamp = now()->subDays(10);
        setDates($generation, ['created_at' => $stamp, 'charged_at' => $stamp, 'completed_at' => $stamp]);

        test()->actingAs($this->admin)->get(route('admin.report'))->assertInertia(function (Assert $page) use ($generation) {
            $rows = $page->toArray()['props']['days'];
            $page->where('total.revenue', Money::ofNanodollars((int) $generation->charge_nanodollars)->format());

            expect(sumColumn(array_filter($rows, fn (array $row): bool => ! $row['empty']), 'revenue'))
                ->toBe(sumColumn($rows, 'revenue'));
        });
    });

    it('leaves out what is outside the range', function () {
        $old = Generation::factory()->succeeded()->create();
        $stamp = now()->subDays(40);
        setDates($old, ['created_at' => $stamp, 'charged_at' => $stamp, 'completed_at' => $stamp]);

        test()->actingAs($this->admin)->get(route('admin.report'))->assertInertia(fn (Assert $page) => $page
            ->where('total.revenue', '$0.00')
            ->where('total.generations.succeeded', 0));
    });

    it('shows a negative margin when unbilled losses outweigh the markup', function () {
        $loss = unbilledLoss();

        test()->actingAs($this->admin)->get(route('admin.report'))->assertInertia(fn (Assert $page) => $page
            ->where('total.provider_cost', Money::ofNanodollars((int) $loss->provider_cost_nanodollars)->format())
            ->where('total.revenue', '$0.00')
            ->where('total.margin', '-'.Money::ofNanodollars((int) $loss->provider_cost_nanodollars)->format())
            ->where('total.margin_negative', true));
    });
});

describe('open holds', function () {
    it('are the ledger holds net of releases and agree with the user figures', function () {
        $user = User::factory()->create();
        app(Ledger::class)->withHold($user, Money::ofNanodollars(10_000_000), fn () => Generation::factory()->submitted()->for($user)->create());

        test()->actingAs($this->admin)->get(route('admin.report'))->assertInertia(fn (Assert $page) => $page
            ->where('open_holds.open', '$0.01')
            ->where('open_holds.matches', true));
    });

    it('flags a user figure that no longer matches the ledger', function () {
        $user = User::factory()->create();
        app(Ledger::class)->withHold($user, Money::ofNanodollars(10_000_000), fn () => Generation::factory()->submitted()->for($user)->create());
        DB::table('users')->where('id', $user->id)->update(['held_nanodollars' => 20_000_000]);

        test()->actingAs($this->admin)->get(route('admin.report'))->assertInertia(fn (Assert $page) => $page
            ->where('open_holds.open', '$0.01')
            ->where('open_holds.users', '$0.02')
            ->where('open_holds.matches', false));
    });
});

describe('problems', function () {
    it('counts an unbilled loss once however many events point at it', function () {
        $loss = unbilledLoss();
        WebhookEvent::factory()->count(2)->forGeneration($loss)->state(['outcome' => WebhookEventOutcome::UnbilledLoss])->create();

        test()->actingAs($this->admin)->get(route('admin.report'))->assertInertia(fn (Assert $page) => $page
            ->where('problems.unbilled_losses.count', 1)
            ->where('problems.unbilled_losses.total_cost', Money::ofNanodollars((int) $loss->provider_cost_nanodollars)->format())
            ->has('problems.unbilled_losses.rows', 1)
            ->has('problems.unbilled_losses.rows.0.events', 2));
    });

    it('counts a loss the poller recorded, which has no event', function () {
        $loss = unbilledLoss();

        expect(WebhookEvent::query()->count())->toBe(0);

        test()->actingAs($this->admin)->get(route('admin.report'))->assertInertia(fn (Assert $page) => $page
            ->where('problems.unbilled_losses.count', 1)
            ->where('problems.unbilled_losses.rows.0.id', $loss->id)
            ->has('problems.unbilled_losses.rows.0.events', 0));
    });

    it('ignores an unbilled_loss event whose generation has no stored cost', function () {
        $failed = Generation::factory()->failed()->create();
        WebhookEvent::factory()->forGeneration($failed)->state(['outcome' => WebhookEventOutcome::UnbilledLoss])->create();

        test()->actingAs($this->admin)->get(route('admin.report'))->assertInertia(fn (Assert $page) => $page
            ->where('problems.unbilled_losses.count', 0));
    });

    it('lists generations that could not be priced, until they are', function () {
        $succeeded = unpriceable();
        $failed = unpriceableLoss();
        Generation::factory()->succeeded()->create();

        test()->actingAs($this->admin)->get(route('admin.report'))->assertInertia(fn (Assert $page) => $page
            ->where('problems.pricing_failures.count', 2)
            ->where('problems.pricing_failures.rows.0.id', $succeeded->id)
            ->where('problems.pricing_failures.rows.1.id', $failed->id));
    });

    it('lists generations stuck in queued or processing, counted from submitted_at', function () {
        $stuck = Generation::factory()->submitted()->create();
        setDates($stuck, ['created_at' => now()->subHours(2), 'submitted_at' => now()->subHour()]);
        $neverSubmitted = Generation::factory()->create();
        setDates($neverSubmitted, ['created_at' => now()->subHours(3)]);
        // Created long ago but only submitted a minute ago: not stuck.
        $recent = Generation::factory()->submitted()->create();
        setDates($recent, ['created_at' => now()->subHours(5), 'submitted_at' => now()->subMinute()]);
        $fresh = Generation::factory()->processing()->create();
        $finished = Generation::factory()->succeeded()->create();
        setDates($finished, ['created_at' => now()->subHours(5), 'submitted_at' => now()->subHours(5)]);

        test()->actingAs($this->admin)->get(route('admin.report'))->assertInertia(fn (Assert $page) => $page
            ->where('problems.stuck.count', 2)
            ->where('problems.stuck.rows.0.id', $neverSubmitted->id)
            ->where('problems.stuck.rows.1.id', $stuck->id));
    });

    it('still lists a stuck generation after the poller touched it', function () {
        $stuck = Generation::factory()->processing()->create();
        setDates($stuck, ['created_at' => now()->subHours(2), 'submitted_at' => now()->subHours(2)]);

        // What ReconcileGenerations::touchIfActive() does on every run.
        $this->travelTo(now()->addMinutes(31));
        Generation::query()->whereKey($stuck->id)->update(['updated_at' => now()]);

        test()->actingAs($this->admin)->get(route('admin.report'))->assertInertia(fn (Assert $page) => $page
            ->where('problems.stuck.count', 1)
            ->where('problems.stuck.rows.0.id', $stuck->id));
    });

    it('lists unmatched webhook events', function () {
        $event = WebhookEvent::factory()->state(['outcome' => WebhookEventOutcome::Unmatched])->create();
        WebhookEvent::factory()->state(['outcome' => WebhookEventOutcome::Applied])->create();

        test()->actingAs($this->admin)->get(route('admin.report'))->assertInertia(fn (Assert $page) => $page
            ->where('problems.unmatched_events.count', 1)
            ->where('problems.unmatched_events.rows.0.event_id', $event->event_id));
    });
});

describe('per user', function () {
    function usersProp(array $query = []): array
    {
        $page = null;

        test()->actingAs(test()->admin)->get(route('admin.report', $query))->assertOk()
            ->assertInertia(function (Assert $assert) use (&$page) {
                $page = $assert->toArray()['props'];
            });

        return $page;
    }

    it('has one row per user with the figures of the daily rules', function () {
        $ann = User::factory()->create(['email' => 'ann@example.test']);
        $bob = User::factory()->create(['email' => 'bob@example.test']);
        $charged = Generation::factory()->for($ann)->succeeded()->create();
        Generation::factory()->for($ann)->failed()->create();
        Generation::factory()->for($bob)->processing()->create();
        app(Ledger::class)->purchase($ann, Money::fromDecimal('0.25'), 'pack-ann');

        $props = usersProp();
        $rows = collect($props['users']['rows'])->keyBy('email');

        expect($props['users']['count'])->toBe(3)
            ->and($rows['ann@example.test']['generations'])->toBe(['queued' => 0, 'processing' => 0, 'succeeded' => 1, 'failed' => 1])
            ->and($rows['ann@example.test']['provider_cost'])->toBe(Money::ofNanodollars((int) $charged->provider_cost_nanodollars)->format())
            ->and($rows['ann@example.test']['revenue'])->toBe(Money::ofNanodollars((int) $charged->charge_nanodollars)->format())
            ->and($rows['ann@example.test']['margin'])->toBe(Money::ofNanodollars((int) $charged->markup_nanodollars)->format())
            ->and($rows['ann@example.test']['credit_granted'])->toBe('$0.10')
            ->and($rows['ann@example.test']['credit_purchased'])->toBe('$0.25')
            ->and($rows['ann@example.test']['balance'])->toBe(Money::formatSigned((int) $ann->refresh()->balance_nanodollars))
            ->and($rows['ann@example.test']['held'])->toBe('$0.00')
            ->and($rows['bob@example.test']['generations']['processing'])->toBe(1)
            ->and($rows['bob@example.test']['revenue'])->toBe('$0.00');
    });

    it('shows the held credit and a negative balance', function () {
        $user = User::factory()->create(['email' => 'held@example.test']);
        app(Ledger::class)->withHold($user, Money::ofNanodollars(10_000_000), fn () => Generation::factory()->submitted()->for($user)->create());
        DB::table('users')->where('id', $user->id)->update(['balance_nanodollars' => -250_000_000]);

        $row = collect(usersProp()['users']['rows'])->firstWhere('email', 'held@example.test');

        expect($row['held'])->toBe('$0.01')
            ->and($row['balance'])->toBe('-$0.25')
            ->and($row['balance_negative'])->toBeTrue();
    });

    it('orders by revenue, highest first', function () {
        $low = User::factory()->create(['email' => 'low@example.test']);
        $high = User::factory()->create(['email' => 'high@example.test']);
        $none = User::factory()->create(['email' => 'none@example.test']);
        Generation::factory()->for($low)->succeeded()->create();
        Generation::factory()->for($high)->succeeded()->count(3)->create();

        // No revenue ties are broken by user id: the admin of this test was created first.
        expect(array_column(usersProp()['users']['rows'], 'email'))->toBe(['high@example.test', 'low@example.test', $this->admin->email, 'none@example.test']);
    });

    it('includes a soft-deleted user and marks it', function () {
        $gone = User::factory()->create(['email' => 'gone@example.test']);
        Generation::factory()->for($gone)->succeeded()->create();
        $gone->delete();

        $row = collect(usersProp()['users']['rows'])->firstWhere('email', 'gone@example.test');

        expect($row)->not->toBeNull()
            ->and($row['deleted'])->toBeTrue()
            ->and($row['generations']['succeeded'])->toBe(1);
    });

    it('leaves out users with nothing in the range, and what falls outside it', function () {
        $quiet = User::factory()->create(['email' => 'quiet@example.test']);
        moveCredit($quiet, 'grant', now()->subDays(40));

        $active = User::factory()->create(['email' => 'active@example.test']);
        $old = Generation::factory()->for($active)->succeeded()->create();
        $stamp = now()->subDays(40);
        setDates($old, ['created_at' => $stamp, 'charged_at' => $stamp, 'completed_at' => $stamp]);
        moveCredit($active, 'grant', now()->subDays(40));

        $props = usersProp();

        expect(array_column($props['users']['rows'], 'email'))->not->toContain('quiet@example.test', 'active@example.test');

        // The same user is there once the range reaches back.
        $wide = usersProp(['from' => now()->subDays(60)->format('Y-m-d'), 'to' => now()->format('Y-m-d')]);

        expect(array_column($wide['users']['rows'], 'email'))->toContain('quiet@example.test', 'active@example.test');
    });

    it('uses the charge day for money and the ledger day for credit', function () {
        $user = User::factory()->create(['email' => 'days@example.test']);
        $generation = Generation::factory()->for($user)->succeeded()->create();
        // Created long ago, charged inside the range.
        setDates($generation, ['created_at' => now()->subDays(50)]);
        // Granted inside the range, from the factory; a purchase long ago.
        app(Ledger::class)->purchase($user, Money::fromDecimal('0.25'), 'old-pack');
        moveCredit($user, 'purchase', now()->subDays(50));

        $row = collect(usersProp()['users']['rows'])->firstWhere('email', 'days@example.test');

        expect($row['revenue'])->toBe(Money::ofNanodollars((int) $generation->charge_nanodollars)->format())
            ->and($row['generations']['succeeded'])->toBe(0)
            ->and($row['credit_granted'])->toBe('$0.10')
            ->and($row['credit_purchased'])->toBe('$0.00');
    });

    it('adds up to the daily Total row', function () {
        foreach (range(1, 4) as $i) {
            $user = User::factory()->create();
            Generation::factory()->for($user)->succeeded()->count($i)->create();
            Generation::factory()->for($user)->failed()->create();
            app(Ledger::class)->purchase($user, Money::fromDecimal('0.05'), "pack-{$i}");
        }

        $loss = unbilledLoss();
        $unfinished = Generation::factory()->processing()->create();

        $props = usersProp();
        $rows = $props['users']['rows'];
        $total = $props['total'];

        expect($props['users']['count'])->toBe(count($rows))
            ->and(sumColumn($rows, 'provider_cost'))->toBe(nano($total['provider_cost']))
            ->and(sumColumn($rows, 'revenue'))->toBe(nano($total['revenue']))
            ->and(sumColumn($rows, 'margin'))->toBe(nano($total['margin']))
            ->and(sumColumn($rows, 'credit_granted'))->toBe(nano($total['credit_granted']))
            ->and(sumColumn($rows, 'credit_purchased'))->toBe(nano($total['credit_purchased']));

        foreach (['queued', 'processing', 'succeeded', 'failed'] as $status) {
            expect(array_sum(array_map(fn (array $row): int => $row['generations'][$status], $rows)))->toBe($total['generations'][$status]);
        }

        expect(sumColumn($rows, 'provider_cost'))->toBeGreaterThan(0)
            ->and($loss->provider_cost_nanodollars)->toBeGreaterThan(0)
            ->and($unfinished->status->value)->toBe('processing');
    });

    it('caps the rows at the limit but counts every user', function () {
        config(['admin.user_list_limit' => 2]);

        foreach (range(1, 3) as $i) {
            Generation::factory()->for(User::factory()->create(['email' => "user{$i}@example.test"]))->succeeded()->count($i)->create();
        }

        $users = usersProp()['users'];

        expect($users['count'])->toBe(4)
            ->and($users['limit'])->toBe(2)
            ->and(array_column($users['rows'], 'email'))->toBe(['user3@example.test', 'user2@example.test']);
    });

    it('does not run more queries with more users', function () {
        $queries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            test()->actingAs($this->admin)->get(route('admin.report'))->assertOk();
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $count;
        };

        Generation::factory()->for(User::factory()->create())->succeeded()->create();
        $few = $queries();

        foreach (range(1, 5) as $ignored) {
            $user = User::factory()->create();
            Generation::factory()->for($user)->succeeded()->create();
            Generation::factory()->for($user)->failed()->create();
            app(Ledger::class)->purchase($user, Money::fromDecimal('0.05'), 'pack-'.$user->id);
        }

        expect($queries())->toBe($few);
    });

    it('stays behind the admin check', function () {
        $this->actingAs(User::factory()->create())->get(route('admin.report'))->assertNotFound();
    });
});

describe('queries', function () {
    it('does not grow with the amount of data', function () {
        $queries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            test()->actingAs($this->admin)->get(route('admin.report'))->assertOk();
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $count;
        };

        $seed = function (): void {
            unbilledLoss(['user_id' => User::factory()->create()->id]);
            unpriceable(['user_id' => User::factory()->create()->id]);
            $stuck = Generation::factory()->processing()->create();
            setDates($stuck, ['submitted_at' => now()->subHours(2)]);
            WebhookEvent::factory()->state(['outcome' => WebhookEventOutcome::Unmatched])->create();
            Generation::factory()->succeeded()->create();
        };

        // One of each, so every list already runs its (eager loading) queries.
        $seed();
        $few = $queries();

        foreach (range(1, 3) as $ignored) {
            $seed();
        }

        // The auth and session queries are the same on both sides; only the report's own could grow.
        expect($queries())->toBe($few);
    });
});

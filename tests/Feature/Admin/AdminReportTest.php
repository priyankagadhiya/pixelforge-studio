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

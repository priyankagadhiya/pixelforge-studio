<?php

namespace App\Admin;

use App\Billing\LedgerEntryType;
use App\Models\Generation;
use App\Models\WebhookEvent;
use App\Services\Pixelforge\Enums\GenerationStatus;
use App\Services\Pixelforge\Enums\WebhookEventOutcome;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * The numbers behind /admin/report. Every sum is a SUM() or COUNT() in SQL, one grouped
 * query per measure for the days and one more for the total row, so the number of queries
 * does not grow with the range or with the data. Amounts are integer nanodollars until
 * they are formatted, and only through Money.
 *
 * Which day a figure lands on:
 * - status counts: the day the generation was created;
 * - provider cost, markup, revenue and margin: the day it was charged, or for an unbilled
 *   loss (never charged) the day it completed. Revenue is the charge of the generation,
 *   which is the ledger's charge entry written in the same transaction;
 * - demo credit: the day of the ledger entry.
 * Reconciliation with Pixelforge buckets differently, see UsageReconciliation.
 */
class AdminReport
{
    /** The day a generation's money belongs to. */
    private const string MONEY_DAY = 'COALESCE(charged_at, completed_at)';

    /**
     * @return array{days: list<array<string, mixed>>, total: array<string, mixed>}
     */
    public function figures(ReportRange $range): array
    {
        $statuses = $this->statusCounts($range);
        $money = $this->money($range);
        $credit = $this->credit($range);

        $days = [];

        foreach (array_reverse($range->days()) as $date) {
            $days[] = $this->row($date, $statuses['days'][$date] ?? [], $money['days'][$date] ?? null, $credit['days'][$date] ?? []);
        }

        return [
            'days' => $days,
            'total' => $this->row(null, $statuses['total'], $money['total'], $credit['total']),
        ];
    }

    /**
     * Credit reserved for running generations, now. From the ledger (hold and release
     * entries net out to the open holds), and from the cached figure on the users.
     *
     * @return array{open: string, users: string, matches: bool}
     */
    public function openHolds(): array
    {
        $open = -(int) DB::table('ledger_entries')
            ->whereIn('type', [LedgerEntryType::Hold->value, LedgerEntryType::HoldRelease->value])
            ->sum('amount_nanodollars');
        $users = (int) DB::table('users')->sum('held_nanodollars');

        return [
            'open' => Money::formatSigned($open),
            'users' => Money::formatSigned($users),
            'matches' => $open === $users,
        ];
    }

    /**
     * What currently needs a look. Not limited to the date range.
     *
     * @return array<string, array{count: int, rows: array<int, array<string, mixed>>}>
     */
    public function problems(): array
    {
        $limit = (int) config('admin.problem_list_limit');

        return [
            'unbilled_losses' => $this->unbilledLosses($limit),
            'pricing_failures' => $this->pricingFailures($limit),
            'stuck' => $this->stuck($limit),
            'unmatched_events' => $this->unmatchedEvents($limit),
        ];
    }

    /**
     * @return array{days: array<string, array<string, int>>, total: array<string, int>}
     */
    private function statusCounts(ReportRange $range): array
    {
        $base = fn () => DB::table('generations')
            ->where('created_at', '>=', $range->start())
            ->where('created_at', '<', $range->end());

        $days = [];

        foreach ($base()->selectRaw('DATE(created_at) as day, status, COUNT(*) as total')->groupBy('day', 'status')->get() as $row) {
            $days[(string) $row->day][(string) $row->status] = (int) $row->total;
        }

        $total = [];

        foreach ($base()->selectRaw('status, COUNT(*) as total')->groupBy('status')->get() as $row) {
            $total[(string) $row->status] = (int) $row->total;
        }

        return ['days' => $days, 'total' => $total];
    }

    /**
     * @return array{days: array<string, stdClass>, total: stdClass|null}
     */
    private function money(ReportRange $range): array
    {
        $aggregates = 'SUM(provider_cost_nanodollars) as cost, SUM(COALESCE(markup_nanodollars, 0)) as markup, '
            .'SUM(COALESCE(charge_nanodollars, 0)) as revenue, '
            .'CAST(SUM(COALESCE(charge_nanodollars, 0)) AS SIGNED) - CAST(SUM(provider_cost_nanodollars) AS SIGNED) as margin';

        $base = fn () => DB::table('generations')
            ->whereNotNull('provider_cost_nanodollars')
            ->whereRaw(self::MONEY_DAY.' >= ?', [$range->start()])
            ->whereRaw(self::MONEY_DAY.' < ?', [$range->end()]);

        $days = [];

        foreach ($base()->selectRaw('DATE('.self::MONEY_DAY.') as day, '.$aggregates)->groupByRaw('DATE('.self::MONEY_DAY.')')->get() as $row) {
            $days[(string) $row->day] = $row;
        }

        return ['days' => $days, 'total' => $base()->selectRaw($aggregates)->first()];
    }

    /**
     * @return array{days: array<string, array<string, int>>, total: array<string, int>}
     */
    private function credit(ReportRange $range): array
    {
        $base = fn () => DB::table('ledger_entries')
            ->whereIn('type', [LedgerEntryType::Grant->value, LedgerEntryType::Purchase->value])
            ->where('created_at', '>=', $range->start())
            ->where('created_at', '<', $range->end());

        $days = [];

        foreach ($base()->selectRaw('DATE(created_at) as day, type, SUM(amount_nanodollars) as amount')->groupBy('day', 'type')->get() as $row) {
            $days[(string) $row->day][(string) $row->type] = (int) $row->amount;
        }

        $total = [];

        foreach ($base()->selectRaw('type, SUM(amount_nanodollars) as amount')->groupBy('type')->get() as $row) {
            $total[(string) $row->type] = (int) $row->amount;
        }

        return ['days' => $days, 'total' => $total];
    }

    /**
     * @param  array<string, int>  $statuses
     * @param  array<string, int>  $credit
     * @return array<string, mixed>
     */
    private function row(?string $date, array $statuses, ?stdClass $money, array $credit): array
    {
        $margin = (int) ($money->margin ?? 0);

        return [
            'date' => $date,
            'generations' => [
                'queued' => $statuses[GenerationStatus::Queued->value] ?? 0,
                'processing' => $statuses[GenerationStatus::Processing->value] ?? 0,
                'succeeded' => $statuses[GenerationStatus::Succeeded->value] ?? 0,
                'failed' => $statuses[GenerationStatus::Failed->value] ?? 0,
            ],
            'provider_cost' => Money::formatSigned((int) ($money->cost ?? 0)),
            'markup' => Money::formatSigned((int) ($money->markup ?? 0)),
            'revenue' => Money::formatSigned((int) ($money->revenue ?? 0)),
            'margin' => Money::formatSigned($margin),
            'margin_negative' => $margin < 0,
            'credit_granted' => Money::formatSigned($credit[LedgerEntryType::Grant->value] ?? 0),
            'credit_purchased' => Money::formatSigned($credit[LedgerEntryType::Purchase->value] ?? 0),
        ];
    }

    /**
     * Taken from the generations, not from the webhook events: the poller records losses
     * too, and several events can point at one generation. The events are only detail.
     *
     * @return array{count: int, total_cost: string, rows: array<int, array<string, mixed>>}
     */
    private function unbilledLosses(int $limit): array
    {
        $totals = Generation::query()->unbilledLoss()
            ->selectRaw('COUNT(*) as total, COALESCE(SUM(provider_cost_nanodollars), 0) as cost')
            ->toBase()->first();

        $rows = Generation::query()->unbilledLoss()
            ->with([
                'user' => fn ($query) => $query->withTrashed()->select('id', 'email'),
                'webhookEvents' => fn ($query) => $query->where('outcome', WebhookEventOutcome::UnbilledLoss)->select('id', 'generation_id', 'event_id', 'received_at'),
            ])
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (Generation $generation): array => [
                'id' => $generation->id,
                'user' => $generation->user->email,
                'provider_cost' => $generation->provider_cost?->format(),
                'failure_code' => $generation->failure_code,
                'completed_at' => $generation->completed_at?->toIso8601String(),
                'events' => $generation->webhookEvents->pluck('event_id')->all(),
            ])
            ->values()
            ->all();

        return [
            'count' => (int) ($totals->total ?? 0),
            'total_cost' => Money::formatSigned((int) ($totals->cost ?? 0)),
            'rows' => $rows,
        ];
    }

    /**
     * @return array{count: int, rows: array<int, array<string, mixed>>}
     */
    private function pricingFailures(int $limit): array
    {
        $query = fn (): Builder => Generation::query()->awaitingPricing();

        return [
            'count' => $query()->count(),
            'rows' => $query()
                ->with(['user' => fn ($query) => $query->withTrashed()->select('id', 'email')])
                ->orderBy('pricing_failed_at')
                ->limit($limit)
                ->get()
                ->map(fn (Generation $generation): array => [
                    'id' => $generation->id,
                    'user' => $generation->user->email,
                    'status' => $generation->status->value,
                    'error' => $generation->pricing_error,
                    'failed_at' => $generation->pricing_failed_at?->toIso8601String(),
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * Queued or processing for too long, counted from submitted_at (created_at when never
     * submitted). Not from updated_at: the poller touches that on every run.
     *
     * @return array{count: int, rows: array<int, array<string, mixed>>}
     */
    private function stuck(int $limit): array
    {
        $query = fn (): Builder => Generation::query()
            ->whereIn('status', [GenerationStatus::Queued, GenerationStatus::Processing])
            ->whereRaw('COALESCE(submitted_at, created_at) < ?', [now()->subMinutes((int) config('admin.stuck_after_minutes'))]);

        return [
            'count' => $query()->count(),
            'rows' => $query()
                ->with(['user' => fn ($query) => $query->withTrashed()->select('id', 'email')])
                ->orderByRaw('COALESCE(submitted_at, created_at)')
                ->limit($limit)
                ->get()
                ->map(fn (Generation $generation): array => [
                    'id' => $generation->id,
                    'user' => $generation->user->email,
                    'status' => $generation->status->value,
                    'waiting_since' => ($generation->submitted_at ?? $generation->created_at)?->toIso8601String(),
                    'pixelforge_id' => $generation->pixelforge_id,
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * @return array{count: int, rows: array<int, array<string, mixed>>}
     */
    private function unmatchedEvents(int $limit): array
    {
        $query = fn (): Builder => WebhookEvent::query()->where('outcome', WebhookEventOutcome::Unmatched);

        return [
            'count' => $query()->count(),
            'rows' => $query()
                ->select('id', 'event_id', 'type', 'pixelforge_generation_id', 'received_at')
                ->orderByDesc('id')
                ->limit($limit)
                ->get()
                ->map(fn (WebhookEvent $event): array => [
                    'id' => $event->id,
                    'event_id' => $event->event_id,
                    'type' => $event->type,
                    'pixelforge_id' => $event->pixelforge_generation_id,
                    'received_at' => $event->received_at->toIso8601String(),
                ])
                ->values()
                ->all(),
        ];
    }
}

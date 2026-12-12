<?php

namespace App\Admin;

use App\Generations\ReconcileGenerations;
use App\Services\Pixelforge\Data\UsageReport;
use App\Services\Pixelforge\Data\UsageTotals;
use App\Services\Pixelforge\Exceptions\PixelforgeException;
use App\Services\Pixelforge\Exceptions\RetryAfterException;
use App\Services\Pixelforge\PixelforgeClient;
use App\Support\Money;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Compares what we stored with what Pixelforge says it billed (GET /usage), per UTC day.
 *
 * Pixelforge bills a generation on the UTC day it completed, so our side is bucketed by
 * completed_at, and counts what Pixelforge counts: generations with token usage, which
 * is every succeeded one plus the unbilled losses (failed here, succeeded there). A
 * generation Pixelforge failed is not billed and has no usage.
 *
 * The difference is "Pixelforge minus ours". It is shown, never hidden: usage is per API
 * key, so if production and a development machine share a key, the generations made from
 * the other side show up as a positive difference here.
 *
 * Calls are cheap to repeat and safe to fail:
 * - a good answer is cached per range;
 * - a failed call is not an answer, so a separate short-lived key makes the page back off
 *   (for 60 seconds, or the Retry-After if that is longer) instead of calling again;
 * - a rate limit is not written to the poller's pause key, which belongs to the poller,
 *   but an active poller pause is respected: no call is made while it lasts.
 */
class UsageReconciliation
{
    public const string BACKOFF_CACHE_KEY = 'admin:usage:backoff';

    private const array TOKEN_FIELDS = ['input_text_tokens', 'input_image_tokens', 'output_tokens', 'reasoning_tokens'];

    /**
     * @return array<string, mixed>
     */
    public function compare(ReportRange $range): array
    {
        $key = 'admin:usage:'.$range->from->format('Y-m-d').':'.$range->to->format('Y-m-d');

        /** @var array{days: array<string, array<string, int>>, total: array<string, int>}|null $theirs */
        $theirs = Cache::get($key);

        if ($theirs === null) {
            $unavailable = $this->unavailable();

            if ($unavailable !== null) {
                return $unavailable;
            }

            try {
                // Resolved here: a missing API key must show as "unavailable", not break the page.
                $theirs = $this->normalize(app(PixelforgeClient::class)->getUsage($range->from->format('Y-m-d'), $range->to->format('Y-m-d')));
            } catch (PixelforgeException|InvalidArgumentException $e) {
                return $this->backOff($e);
            }

            Cache::put($key, $theirs, (int) config('admin.usage_cache_seconds'));
        }

        $ours = $this->ours($range);

        $days = [];
        $mismatched = 0;

        foreach (array_reverse($range->days()) as $date) {
            $row = $this->row($date, $theirs['days'][$date] ?? self::empty(), $ours['days'][$date] ?? self::empty());
            $mismatched += $row['matches'] ? 0 : 1;
            $days[] = $row;
        }

        $total = $this->row(null, $theirs['total'], $ours['total']);

        return [
            'status' => 'ok',
            'days' => $days,
            'total' => $total,
            'mismatched_days' => $mismatched,
            'matches' => $mismatched === 0 && $total['matches'],
        ];
    }

    /**
     * @return array<string, mixed>|null why no call is made now, or null when one may be
     */
    private function unavailable(): ?array
    {
        $pausedUntil = Cache::get(ReconcileGenerations::PAUSE_CACHE_KEY);

        if (is_int($pausedUntil) && $pausedUntil > now()->getTimestamp()) {
            return ['status' => 'unavailable', 'reason' => 'Pixelforge asked the poller to slow down.', 'retry_at' => now()->setTimestamp($pausedUntil)->toIso8601String()];
        }

        /** @var array{until: int, reason: string}|null $backoff */
        $backoff = Cache::get(self::BACKOFF_CACHE_KEY);

        if ($backoff !== null) {
            return ['status' => 'unavailable', 'reason' => $backoff['reason'], 'retry_at' => now()->setTimestamp($backoff['until'])->toIso8601String()];
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function backOff(PixelforgeException|InvalidArgumentException $e): array
    {
        $seconds = max((int) config('admin.usage_backoff_seconds'), $e instanceof RetryAfterException ? (int) $e->retryAfter : 0);
        $reason = $e instanceof RetryAfterException ? 'Pixelforge is rate limiting or overloaded.' : 'Pixelforge could not be reached or gave an unusable answer.';
        $until = now()->addSeconds($seconds);

        Cache::put(self::BACKOFF_CACHE_KEY, ['until' => $until->getTimestamp(), 'reason' => $reason], $seconds);

        return ['status' => 'unavailable', 'reason' => $reason, 'retry_at' => $until->toIso8601String()];
    }

    /**
     * Plain integers, so the cached value does not depend on the DTO classes.
     *
     * @return array{days: array<string, array<string, int>>, total: array<string, int>}
     */
    private function normalize(UsageReport $report): array
    {
        $days = [];

        foreach ($report->days as $day) {
            if ($day->date !== null) {
                $days[$day->date] = $this->figures($day);
            }
        }

        return ['days' => $days, 'total' => $this->figures($report->total)];
    }

    /**
     * @return array<string, int>
     */
    private function figures(UsageTotals $totals): array
    {
        return [
            'generations' => $totals->generations,
            'input_text_tokens' => $totals->inputTextTokens,
            'input_image_tokens' => $totals->inputImageTokens,
            'output_tokens' => $totals->outputTokens,
            'reasoning_tokens' => $totals->reasoningTokens,
            'cost' => $totals->costNanodollars(),
        ];
    }

    /**
     * @return array{days: array<string, array<string, int>>, total: array<string, int>}
     */
    private function ours(ReportRange $range): array
    {
        $aggregates = 'COUNT(*) as generations, SUM(input_text_tokens) as input_text_tokens, SUM(input_image_tokens) as input_image_tokens, '
            .'SUM(output_tokens) as output_tokens, SUM(reasoning_tokens) as reasoning_tokens, SUM(COALESCE(provider_cost_nanodollars, 0)) as cost';

        $base = fn () => DB::table('generations')
            ->whereNotNull('input_text_tokens')
            ->where('completed_at', '>=', $range->start())
            ->where('completed_at', '<', $range->end());

        $days = [];

        foreach ($base()->selectRaw('DATE(completed_at) as day, '.$aggregates)->groupBy('day')->get() as $row) {
            $days[(string) $row->day] = $this->cast($row);
        }

        return ['days' => $days, 'total' => $this->cast($base()->selectRaw($aggregates)->first())];
    }

    /**
     * @return array<string, int>
     */
    private function cast(?object $row): array
    {
        $figures = self::empty();

        foreach (array_keys($figures) as $field) {
            $figures[$field] = (int) ($row->{$field} ?? 0);
        }

        return $figures;
    }

    /**
     * @return array<string, int>
     */
    private static function empty(): array
    {
        return ['generations' => 0, 'input_text_tokens' => 0, 'input_image_tokens' => 0, 'output_tokens' => 0, 'reasoning_tokens' => 0, 'cost' => 0];
    }

    /**
     * @param  array<string, int>  $theirs
     * @param  array<string, int>  $ours
     * @return array<string, mixed>
     */
    private function row(?string $date, array $theirs, array $ours): array
    {
        $differs = array_keys(array_filter(
            $theirs,
            fn (int $value, string $field): bool => $value !== $ours[$field],
            ARRAY_FILTER_USE_BOTH,
        ));

        return [
            'date' => $date,
            // Neither side has anything on this day, so the page can fold it away.
            'empty' => array_sum($theirs) === 0 && array_sum($ours) === 0,
            'matches' => $differs === [],
            'differs' => $differs,
            'cost' => $this->pair($theirs['cost'], $ours['cost'], true),
            'generations' => $this->pair($theirs['generations'], $ours['generations'], false),
            'tokens' => $this->pair($this->tokens($theirs), $this->tokens($ours), false),
        ];
    }

    /**
     * @param  array<string, int>  $figures
     */
    private function tokens(array $figures): int
    {
        return array_sum(array_intersect_key($figures, array_flip(self::TOKEN_FIELDS)));
    }

    /**
     * @return array{pixelforge: string, ours: string, difference: string}
     */
    private function pair(int $theirs, int $ours, bool $money): array
    {
        $format = fn (int $value): string => $money ? Money::formatSigned($value) : number_format($value);

        return [
            'pixelforge' => $format($theirs),
            'ours' => $format($ours),
            'difference' => $money
                ? Money::formatSigned($theirs - $ours, explicitPlus: true)
                : ($theirs - $ours > 0 ? '+' : '').number_format($theirs - $ours),
        ];
    }
}

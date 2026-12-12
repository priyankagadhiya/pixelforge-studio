<?php

namespace App\Admin;

use Carbon\CarbonImmutable;

/**
 * A run of whole UTC days, both ends inclusive.
 */
final readonly class ReportRange
{
    public CarbonImmutable $from;

    public CarbonImmutable $to;

    public function __construct(CarbonImmutable $from, CarbonImmutable $to)
    {
        $this->from = $from->utc()->startOfDay();
        $this->to = $to->utc()->startOfDay();
    }

    /**
     * The last 30 days, ending today.
     */
    public static function lastThirtyDays(): self
    {
        $today = CarbonImmutable::now('UTC')->startOfDay();

        return new self($today->subDays(29), $today);
    }

    /**
     * First instant of the first day.
     */
    public function start(): CarbonImmutable
    {
        return $this->from;
    }

    /**
     * First instant after the last day, for a half-open comparison.
     */
    public function end(): CarbonImmutable
    {
        return $this->to->addDay();
    }

    /**
     * Every day in the range as YYYY-MM-DD, oldest first.
     *
     * @return list<string>
     */
    public function days(): array
    {
        $days = [];

        for ($day = $this->from; $day <= $this->to; $day = $day->addDay()) {
            $days[] = $day->format('Y-m-d');
        }

        return $days;
    }
}

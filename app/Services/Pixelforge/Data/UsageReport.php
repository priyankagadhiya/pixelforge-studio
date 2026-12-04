<?php

namespace App\Services\Pixelforge\Data;

final readonly class UsageReport
{
    /**
     * @param  list<UsageTotals>  $days
     */
    public function __construct(
        public string $startDate,
        public string $endDate,
        public array $days,
        public UsageTotals $total,
    ) {}

    public static function fromPayload(Payload $payload): self
    {
        return new self(
            startDate: $payload->string('start_date'),
            endDate: $payload->string('end_date'),
            days: array_map(UsageTotals::fromPayload(...), $payload->children('data')),
            total: UsageTotals::fromPayload($payload->child('total')),
        );
    }
}

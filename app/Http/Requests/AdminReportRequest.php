<?php

namespace App\Http\Requests;

use App\Admin\ReportRange;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class AdminReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $range = $this->range();
            $today = CarbonImmutable::now('UTC')->startOfDay();

            if ($range->from > $range->to) {
                $validator->errors()->add('from', 'The start date must not be after the end date.');
            } elseif ($range->to > $today) {
                $validator->errors()->add('to', 'The end date cannot be in the future.');
            } elseif (count($range->days()) > (int) config('admin.max_range_days')) {
                $validator->errors()->add('from', 'The range can cover at most '.config('admin.max_range_days').' days.');
            }
        }];
    }

    public function range(): ReportRange
    {
        $default = ReportRange::lastThirtyDays();

        $to = $this->day('to') ?? $default->to;

        return new ReportRange($this->day('from') ?? $to->subDays(29), $to);
    }

    private function day(string $key): ?CarbonImmutable
    {
        $value = $this->query($key);

        return is_string($value) && $value !== ''
            ? CarbonImmutable::createFromFormat('!Y-m-d', $value, 'UTC') ?: null
            : null;
    }
}

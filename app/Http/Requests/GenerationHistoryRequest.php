<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class GenerationHistoryRequest extends FormRequest
{
    public const array FILTERS = ['all', 'succeeded', 'failed', 'in_progress'];

    /**
     * The status filter, or "all" for a missing or unknown value. Pagination links are
     * built from the page's own query, so an invalid value never reaches them.
     */
    public function filter(): string
    {
        $status = $this->query('status');

        return is_string($status) && in_array($status, self::FILTERS, true) ? $status : 'all';
    }
}

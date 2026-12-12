<?php

namespace App\Http\Controllers\Admin;

use App\Admin\AdminReport;
use App\Admin\UsageReconciliation;
use App\Http\Controllers\Controller;
use App\Http\Requests\AdminReportRequest;
use Inertia\Inertia;
use Inertia\Response;

class ReportController extends Controller
{
    public function __invoke(AdminReportRequest $request, AdminReport $report, UsageReconciliation $reconciliation): Response
    {
        $range = $request->range();

        return Inertia::render('admin/Report', [
            'range' => [
                'from' => $range->from->format('Y-m-d'),
                'to' => $range->to->format('Y-m-d'),
            ],
            ...$report->figures($range),
            'users' => $report->users($range),
            'open_holds' => $report->openHolds(),
            'problems' => $report->problems(),
            // Calls Pixelforge, so it loads after the page is shown and may fail without breaking it.
            'reconciliation' => Inertia::defer(fn (): array => $reconciliation->compare($range)),
        ]);
    }
}

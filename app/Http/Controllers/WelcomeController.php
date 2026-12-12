<?php

namespace App\Http\Controllers;

use App\Billing\BillingSettings;
use Inertia\Inertia;
use Inertia\Response;

class WelcomeController extends Controller
{
    public function __invoke(BillingSettings $settings): Response
    {
        return Inertia::render('Welcome', [
            'startingCredit' => $settings->startingBalance()->format(),
        ]);
    }
}

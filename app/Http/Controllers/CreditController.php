<?php

namespace App\Http\Controllers;

use App\Billing\BillingSettings;
use App\Billing\CreditSummary;
use App\Billing\Exceptions\PurchaseCapExceededException;
use App\Billing\Ledger;
use App\Http\Requests\PurchaseCreditRequest;
use App\Http\Resources\LedgerEntryResource;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class CreditController extends Controller
{
    private const int PER_PAGE = 20;

    public function index(Request $request, Ledger $ledger, CreditSummary $credit, BillingSettings $settings): Response
    {
        $user = $request->user();
        $purchasable = $ledger->purchasable($user);

        return Inertia::render('Credits', [
            ...$credit->figures($user),
            'packs' => $credit->packs($user, $purchasable),
            'purchasable' => $purchasable->format(),
            'daily_cap' => $settings->dailyPurchaseCap()->format(),
            'window_hours' => $settings->purchaseWindowHours(),
            // One per page view: sending the same form twice cannot buy twice.
            'reference' => (string) Str::uuid(),
            'entries' => LedgerEntryResource::collection(
                $user->ledgerEntries()->orderByDesc('id')->paginate(self::PER_PAGE)->withQueryString(),
            ),
        ]);
    }

    /**
     * Fake purchase: no payment is taken, a ledger entry is written, up to the daily cap.
     */
    public function store(PurchaseCreditRequest $request, Ledger $ledger): RedirectResponse
    {
        $user = $request->user();
        $pack = Money::fromDecimal($request->validated('pack'));

        try {
            $added = $ledger->purchase($user, $pack, "purchase:{$user->id}:{$request->validated('reference')}");
        } catch (PurchaseCapExceededException $e) {
            throw ValidationException::withMessages([
                'pack' => __('Demo credit is limited to :cap per :hours hours. You can add :remaining more right now.', [
                    'cap' => app(BillingSettings::class)->dailyPurchaseCap()->format(),
                    'hours' => app(BillingSettings::class)->purchaseWindowHours(),
                    'remaining' => $e->remaining->format(),
                ]),
            ]);
        }

        return back()->with('status', $added ? 'credits-added' : 'credits-already-added');
    }
}

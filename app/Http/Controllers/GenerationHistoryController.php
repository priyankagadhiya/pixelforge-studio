<?php

namespace App\Http\Controllers;

use App\Http\Requests\GenerationHistoryRequest;
use App\Http\Resources\GenerationHistoryResource;
use App\Models\Generation;
use App\Services\Pixelforge\Enums\GenerationStatus;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Inertia\Inertia;
use Inertia\Response;

class GenerationHistoryController extends Controller
{
    private const int PER_PAGE = 20;

    /**
     * Columns the history row needs; the heavy ones (references, usage, rates) stay in the database.
     */
    private const array COLUMNS = [
        'id', 'user_id', 'status', 'prompt', 'size', 'quality', 'image_path', 'image_url',
        'image_url_expires_at', 'charge_nanodollars', 'failure_code', 'created_at',
    ];

    /**
     * The signed-in user's generations, newest first. Polling reloads only the
     * `generations` closure, so the total is not recomputed every few seconds.
     */
    public function index(GenerationHistoryRequest $request): Response
    {
        $user = $request->user();
        $filter = $request->filter();

        return Inertia::render('History', [
            'filter' => $filter,
            'generations' => fn () => GenerationHistoryResource::collection(
                $user->generations()
                    ->select(self::COLUMNS)
                    ->tap(fn (Builder $query) => $this->applyFilter($query, $filter))
                    ->latest()
                    ->latest('id')
                    ->paginate(self::PER_PAGE)
                    ->appends($filter === 'all' ? [] : ['status' => $filter]),
            ),
            'total_spent' => fn (): string => Money::ofNanodollars(
                (int) $user->generations()->sum('charge_nanodollars'),
            )->format(),
        ]);
    }

    /**
     * @param  Builder<Generation>  $query
     */
    private function applyFilter(Builder $query, string $filter): void
    {
        match ($filter) {
            'succeeded' => $query->where('status', GenerationStatus::Succeeded),
            'failed' => $query->where('status', GenerationStatus::Failed),
            'in_progress' => $query->whereIn('status', [GenerationStatus::Queued, GenerationStatus::Processing]),
            default => null,
        };
    }
}

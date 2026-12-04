<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreGenerationRequest;
use App\Jobs\SubmitGenerationJob;
use App\Models\Generation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Str;
use Inertia\Inertia;

class GenerationController extends Controller
{
    /**
     * Queue a new generation and hand it to Pixelforge in the background.
     *
     * The idempotency key is minted here, once, and stored on the row, so every
     * retry of the job sends the same key and can never create or bill a duplicate.
     */
    public function store(StoreGenerationRequest $request): RedirectResponse
    {
        $generation = $request->user()->generations()->create([
            ...$request->safe()->only(StoreGenerationRequest::FIELDS),
            'idempotency_key' => (string) Str::uuid(),
        ]);

        SubmitGenerationJob::dispatch($generation)->afterCommit();

        Inertia::flash('generation', [
            'id' => $generation->id,
            'status' => $generation->status->value,
        ]);

        return back();
    }
}

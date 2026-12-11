<?php

namespace App\Http\Controllers;

use App\Billing\Balance;
use App\Billing\CreditSummary;
use App\Billing\EstimateCharge;
use App\Billing\Exceptions\InsufficientCreditException;
use App\Billing\Ledger;
use App\Http\Requests\StoreGenerationRequest;
use App\Http\Resources\GenerationResource;
use App\Jobs\SubmitGenerationJob;
use App\Models\Generation;
use App\Services\Pixelforge\Enums\GenerationQuality;
use App\Services\Pixelforge\Enums\GenerationSize;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class GenerationController extends Controller
{
    /**
     * The generate page. ?generation=<id> picks the generation to follow; the prop
     * is null for an unknown id or one that belongs to someone else. Polling
     * reloads only that prop, so nothing else is rebuilt every few seconds.
     */
    public function create(Request $request, CreditSummary $credit): Response
    {
        return Inertia::render('Generate', [
            'options' => [
                'sizes' => array_column(GenerationSize::cases(), 'value'),
                'qualities' => array_column(GenerationQuality::cases(), 'value'),
                'default_size' => GenerationSize::Square->value,
                'default_quality' => GenerationQuality::Medium->value,
                'prompt_max_length' => StoreGenerationRequest::PROMPT_MAX_LENGTH,
                'reference_images_max' => StoreGenerationRequest::REFERENCE_IMAGES_MAX,
                'reference_image_max_length' => StoreGenerationRequest::REFERENCE_IMAGE_MAX_LENGTH,
            ],
            'credit' => fn (): array => $credit->forGeneratePage($request->user()),
            'generation' => fn (): ?array => $this->followed($request),
        ]);
    }

    /**
     * Opening a generation from the history: owner only, then on to the generate page that follows it.
     */
    public function show(Generation $generation): RedirectResponse
    {
        Gate::authorize('view', $generation);

        return redirect()->route('generations.create', ['generation' => $generation->id]);
    }

    /**
     * Stream the result image to its owner: our stored copy, or, when there is none (not copied yet,
     * or the file is missing), the unexpired Pixelforge link. Neither: 404.
     */
    public function image(Generation $generation): StreamedResponse|RedirectResponse
    {
        Gate::authorize('view', $generation);

        if ($generation->image_path !== null) {
            $disk = Storage::disk((string) config('filesystems.generation_image_disk'));

            if ($disk->exists($generation->image_path)) {
                return $disk->response($generation->image_path, null, [
                    'Content-Type' => 'image/png',
                    'Cache-Control' => 'private, max-age=3600',
                    'X-Content-Type-Options' => 'nosniff',
                ]);
            }

            // The stored copy is gone: fall through to the temporary link, else 404.
        }

        $url = $generation->usableImageUrl();

        abort_if($url === null, 404);

        // The signed link is short-lived and personal, so nothing may cache this redirect.
        return redirect()->away($url)->withHeaders([
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function followed(Request $request): ?array
    {
        $id = $request->integer('generation');

        if ($id < 1) {
            return null;
        }

        $generation = $request->user()->generations()->find($id);

        return $generation === null ? null : GenerationResource::make($generation)->resolve($request);
    }

    /**
     * Queue a new generation and hand it to Pixelforge in the background.
     *
     * The idempotency key is minted here, once, and stored on the row, so every
     * retry of the job sends the same key and can never create or bill a duplicate.
     * The estimated charge is held against the user's credit first; without enough
     * available credit nothing is created.
     */
    public function store(StoreGenerationRequest $request, Ledger $ledger, EstimateCharge $estimates): RedirectResponse
    {
        $user = $request->user();
        $fields = $request->safe()->only(StoreGenerationRequest::FIELDS);

        // Same defaults as the model, so the estimate is for what will really be sent.
        $estimate = $estimates->charge(
            GenerationSize::tryFrom((string) ($fields['size'] ?? '')) ?? GenerationSize::Square,
            GenerationQuality::tryFrom((string) ($fields['quality'] ?? '')) ?? GenerationQuality::Medium,
            count($fields['reference_images'] ?? []),
        );

        try {
            // The check against the available credit, the generation and its hold are one
            // transaction under the user's row lock, so two quick submits cannot overdraw.
            $generation = $ledger->withHold($user, $estimate, fn (): Generation => $user->generations()->create([
                ...$fields,
                'idempotency_key' => (string) Str::uuid(),
            ]));
        } catch (InsufficientCreditException $e) {
            throw ValidationException::withMessages([
                'credit' => __('Not enough credit: this generation can cost up to :needed and you have :available available.', [
                    'needed' => $e->needed->format(),
                    'available' => Balance::format($e->balance->available()),
                ]),
            ]);
        }

        SubmitGenerationJob::dispatch($generation)->afterCommit();

        Inertia::flash('generation', [
            'id' => $generation->id,
            'status' => $generation->status->value,
        ]);

        return back();
    }
}

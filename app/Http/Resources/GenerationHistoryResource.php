<?php

namespace App\Http\Resources;

use App\Models\Generation;
use App\Services\Pixelforge\Enums\GenerationStatus;
use Illuminate\Http\Request;

/**
 * A history row: the generation whitelist plus the creation time and a charge
 * label worded on the server, so the browser never builds a money string.
 *
 * @mixin Generation
 */
class GenerationHistoryResource extends GenerationResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'created_at' => $this->created_at?->toIso8601String(),
            'charge_label' => $this->chargeLabel(),
        ];
    }

    private function chargeLabel(): string
    {
        return match ($this->status) {
            GenerationStatus::Succeeded => $this->charge?->format() ?? __('Charge pending'),
            GenerationStatus::Failed => __('No charge'),
            default => '-',
        };
    }
}

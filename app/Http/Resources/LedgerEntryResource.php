<?php

namespace App\Http\Resources;

use App\Billing\Balance;
use App\Models\LedgerEntry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A ledger line for the Credits page: the amount is already a signed, formatted string.
 *
 * @mixin LedgerEntry
 */
class LedgerEntryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type->value,
            'label' => $this->type->label(),
            'amount' => ($this->amount_nanodollars > 0 ? '+' : '').Balance::format($this->amount_nanodollars),
            'generation_id' => $this->generation_id,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}

<?php

namespace App\Http\Requests;

use App\Billing\BillingSettings;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PurchaseCreditRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $packs = array_map(fn ($pack): string => $pack->toDecimal(), app(BillingSettings::class)->packs());

        return [
            'pack' => ['required', 'string', Rule::in($packs)],
            'reference' => ['required', 'uuid'],
        ];
    }
}

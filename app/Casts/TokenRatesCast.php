<?php

namespace App\Casts;

use App\Services\Pixelforge\Data\TokenRates;
use App\Support\Money;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Maps nullable TokenRates (USD per 1M tokens) onto four columns of integer
 * nanodollars per 1M tokens. Rates read back as nine-decimal strings
 * ("5.00" returns as "5.000000000"), equal in value to what the API sent.
 *
 * @implements CastsAttributes<TokenRates|null, mixed>
 */
final class TokenRatesCast implements CastsAttributes
{
    private const array COLUMNS = [
        'inputTextTokens' => 'input_text_rate',
        'inputImageTokens' => 'input_image_rate',
        'outputTokens' => 'output_rate',
        'reasoningTokens' => 'reasoning_rate',
    ];

    public function get(Model $model, string $key, mixed $value, array $attributes): ?TokenRates
    {
        if (($attributes['input_text_rate'] ?? null) === null) {
            return null;
        }

        $money = new MoneyCast;
        $decimal = fn (string $column): string => $money->get($model, $column, $attributes[$column], $attributes)?->toDecimal()
            ?? throw new InvalidArgumentException("Column [{$column}] is missing a rate.");

        return new TokenRates(
            inputTextTokens: $decimal('input_text_rate'),
            inputImageTokens: $decimal('input_image_rate'),
            outputTokens: $decimal('output_rate'),
            reasoningTokens: $decimal('reasoning_rate'),
        );
    }

    /**
     * @return array<string, int|null>
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): array
    {
        if ($value !== null && ! $value instanceof TokenRates) {
            throw new InvalidArgumentException("Attribute [{$key}] must be a TokenRates instance or null.");
        }

        $columns = [];

        foreach (self::COLUMNS as $property => $column) {
            $columns[$column] = $value === null ? null : Money::fromDecimal($value->{$property})->nanodollars;
        }

        return $columns;
    }
}

<?php

namespace App\Casts;

use App\Services\Pixelforge\Data\TokenUsage;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Maps a nullable TokenUsage onto its five token count columns.
 *
 * @implements CastsAttributes<TokenUsage|null, mixed>
 */
final class TokenUsageCast implements CastsAttributes
{
    private const array COLUMNS = [
        'inputTextTokens' => 'input_text_tokens',
        'inputImageTokens' => 'input_image_tokens',
        'outputTokens' => 'output_tokens',
        'reasoningTokens' => 'reasoning_tokens',
        'totalTokens' => 'total_tokens',
    ];

    public function get(Model $model, string $key, mixed $value, array $attributes): ?TokenUsage
    {
        if (($attributes['total_tokens'] ?? null) === null) {
            return null;
        }

        return new TokenUsage(
            inputTextTokens: (int) $attributes['input_text_tokens'],
            inputImageTokens: (int) $attributes['input_image_tokens'],
            outputTokens: (int) $attributes['output_tokens'],
            reasoningTokens: (int) $attributes['reasoning_tokens'],
            totalTokens: (int) $attributes['total_tokens'],
        );
    }

    /**
     * @return array<string, int|null>
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): array
    {
        if ($value !== null && ! $value instanceof TokenUsage) {
            throw new InvalidArgumentException("Attribute [{$key}] must be a TokenUsage instance or null.");
        }

        $columns = [];

        foreach (self::COLUMNS as $property => $column) {
            $columns[$column] = $value?->{$property};
        }

        return $columns;
    }
}

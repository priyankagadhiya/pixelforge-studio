<?php

namespace App\Casts;

use App\Support\Money;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use UnexpectedValueException;

/**
 * Stores a nullable Money as an unsigned integer column of nanodollars.
 *
 * @implements CastsAttributes<Money|null, mixed>
 */
final class MoneyCast implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?Money
    {
        if ($value === null) {
            return null;
        }

        // Drivers may hand big integers back as strings; never let one pass through a float.
        $nanodollars = is_int($value) ? $value : filter_var($value, FILTER_VALIDATE_INT);

        if ($nanodollars === false) {
            throw new UnexpectedValueException("Column [{$key}] does not hold a whole number of nanodollars.");
        }

        return Money::ofNanodollars($nanodollars);
    }

    /**
     * @return int|null
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        if ($value === null) {
            return null;
        }

        if (! $value instanceof Money) {
            throw new InvalidArgumentException("Attribute [{$key}] must be a Money instance or null.");
        }

        return $value->nanodollars;
    }
}

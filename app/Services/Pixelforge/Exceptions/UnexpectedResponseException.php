<?php

namespace App\Services\Pixelforge\Exceptions;

/**
 * A 2xx response whose body is not what the docs promise (non-JSON, missing
 * field, unknown enum value, wrong type).
 */
final class UnexpectedResponseException extends PixelforgeException
{
    public function __construct(
        public readonly string $field,
        public readonly string $valueDescription,
        ?int $status = null,
    ) {
        parent::__construct(
            "Unexpected Pixelforge response: field [{$field}] has unexpected value ({$valueDescription}).",
            $status,
        );
    }

    public static function forValue(string $field, mixed $value, ?int $status = null): self
    {
        return new self($field, self::describe($value), $status);
    }

    private static function describe(mixed $value): string
    {
        if ($value === null) {
            return 'missing or null';
        }

        if (is_string($value)) {
            return '"'.mb_strimwidth($value, 0, 100, '...').'"';
        }

        return get_debug_type($value);
    }
}

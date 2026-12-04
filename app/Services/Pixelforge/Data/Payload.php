<?php

namespace App\Services\Pixelforge\Data;

use App\Services\Pixelforge\Exceptions\UnexpectedResponseException;
use BackedEnum;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Typed, strict access to a decoded JSON object. Anything that does not match
 * the documented shape throws UnexpectedResponseException naming the field.
 */
final readonly class Payload
{
    /**
     * @param  array<array-key, mixed>  $data
     */
    public function __construct(private array $data, private string $path = '') {}

    public static function from(mixed $data, string $path = 'response'): self
    {
        if (! is_array($data)) {
            throw UnexpectedResponseException::forValue($path, $data);
        }

        return new self($data, $path === 'response' ? '' : $path);
    }

    public function string(string $key): string
    {
        $value = $this->data[$key] ?? null;

        return is_string($value) ? $value : throw $this->bad($key, $value);
    }

    public function nullableString(string $key): ?string
    {
        $value = $this->data[$key] ?? null;

        return $value === null ? null : $this->string($key);
    }

    public function int(string $key): int
    {
        $value = $this->data[$key] ?? null;

        return is_int($value) ? $value : throw $this->bad($key, $value);
    }

    /**
     * @template T of BackedEnum
     *
     * @param  class-string<T>  $enum
     * @return T
     */
    public function enum(string $key, string $enum): BackedEnum
    {
        $value = $this->data[$key] ?? null;

        return (is_string($value) ? $enum::tryFrom($value) : null) ?? throw $this->bad($key, $value);
    }

    public function date(string $key): CarbonImmutable
    {
        $value = $this->string($key);

        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            throw $this->bad($key, $value);
        }
    }

    public function nullableDate(string $key): ?CarbonImmutable
    {
        return ($this->data[$key] ?? null) === null ? null : $this->date($key);
    }

    public function child(string $key): self
    {
        $value = $this->data[$key] ?? null;

        return is_array($value) ? new self($value, $this->qualify($key)) : throw $this->bad($key, $value);
    }

    public function nullableChild(string $key): ?self
    {
        return ($this->data[$key] ?? null) === null ? null : $this->child($key);
    }

    /**
     * @return list<self>
     */
    public function children(string $key): array
    {
        $value = $this->data[$key] ?? null;

        if (! is_array($value)) {
            throw $this->bad($key, $value);
        }

        $items = [];

        foreach (array_values($value) as $i => $item) {
            $items[] = is_array($item) ? new self($item, $this->qualify("{$key}[{$i}]")) : throw $this->bad("{$key}[{$i}]", $item);
        }

        return $items;
    }

    /**
     * @return list<string>
     */
    public function stringList(string $key): array
    {
        $value = $this->data[$key] ?? null;

        if (! is_array($value)) {
            throw $this->bad($key, $value);
        }

        $items = [];

        foreach (array_values($value) as $i => $item) {
            $items[] = is_string($item) ? $item : throw $this->bad("{$key}[{$i}]", $item);
        }

        return $items;
    }

    /**
     * @return array<string, string>
     */
    public function stringMap(string $key): array
    {
        $value = $this->data[$key] ?? null;

        if (! is_array($value)) {
            throw $this->bad($key, $value);
        }

        foreach ($value as $k => $item) {
            if (! is_string($item)) {
                throw $this->bad("{$key}.{$k}", $item);
            }
        }

        /** @var array<string, string> $value */
        return $value;
    }

    private function qualify(string $key): string
    {
        return $this->path === '' ? $key : "{$this->path}.{$key}";
    }

    private function bad(string $key, mixed $value): UnexpectedResponseException
    {
        return UnexpectedResponseException::forValue($this->qualify($key), $value);
    }
}

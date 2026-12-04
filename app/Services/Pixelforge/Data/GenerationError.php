<?php

namespace App\Services\Pixelforge\Data;

final readonly class GenerationError
{
    public function __construct(
        public string $code,
        public string $message,
    ) {}

    public static function fromPayload(Payload $payload): self
    {
        return new self($payload->string('code'), $payload->string('message'));
    }
}

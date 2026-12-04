<?php

namespace App\Exceptions;

use App\Services\Pixelforge\Enums\GenerationStatus;
use DomainException;

final class InvalidStatusTransitionException extends DomainException
{
    private function __construct(
        string $message,
        public readonly ?GenerationStatus $from,
        public readonly GenerationStatus $to,
    ) {
        parent::__construct($message);
    }

    public static function refused(GenerationStatus $from, GenerationStatus $to): self
    {
        return new self("A generation cannot move from [{$from->value}] to [{$to->value}].", $from, $to);
    }

    public static function outsideTransition(?GenerationStatus $from, GenerationStatus $to): self
    {
        $label = $from === null ? 'none' : $from->value;

        return new self(
            "Generation status changed from [{$label}] to [{$to->value}] outside transitionTo().",
            $from,
            $to,
        );
    }

    public static function mustStartQueued(GenerationStatus $status): self
    {
        return new self("A new generation must start as [queued], not [{$status->value}].", null, $status);
    }
}

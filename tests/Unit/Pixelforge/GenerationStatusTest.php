<?php

use App\Services\Pixelforge\Enums\GenerationStatus;

it('allows forward transitions', function (GenerationStatus $from, GenerationStatus $to) {
    expect($from->canTransitionTo($to))->toBeTrue();
})->with('allowed transitions');

it('refuses backward and post-final transitions', function (GenerationStatus $from, GenerationStatus $to) {
    expect($from->canTransitionTo($to))->toBeFalse();
})->with('refused transitions');

it('does not count staying put as a transition', function (GenerationStatus $from, GenerationStatus $to) {
    expect($from->canTransitionTo($to))->toBeFalse();
})->with('no-op transitions');

it('covers every pair of statuses exactly once between the two datasets', function () {
    $pairs = [];

    foreach (GenerationStatus::cases() as $from) {
        foreach (GenerationStatus::cases() as $to) {
            $pairs[] = $from->value.'>'.$to->value;
        }
    }

    $allowed = array_map(fn (array $pair) => $pair[0]->value.'>'.$pair[1]->value, [
        [GenerationStatus::Queued, GenerationStatus::Processing],
        [GenerationStatus::Queued, GenerationStatus::Succeeded],
        [GenerationStatus::Queued, GenerationStatus::Failed],
        [GenerationStatus::Processing, GenerationStatus::Succeeded],
        [GenerationStatus::Processing, GenerationStatus::Failed],
    ]);

    $actuallyAllowed = array_values(array_filter($pairs, function (string $pair) {
        [$from, $to] = explode('>', $pair);

        return GenerationStatus::from($from)->canTransitionTo(GenerationStatus::from($to));
    }));

    expect($pairs)->toHaveCount(16)
        ->and($actuallyAllowed)->toBe($allowed);
});

it('has no way out of a final status', function (GenerationStatus $status) {
    expect($status->isFinal())->toBeTrue()
        ->and($status->allowedTransitions())->toBe([]);
})->with([GenerationStatus::Succeeded, GenerationStatus::Failed]);

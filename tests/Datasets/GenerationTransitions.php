<?php

use App\Services\Pixelforge\Enums\GenerationStatus;

dataset('allowed transitions', [
    'queued to processing' => [GenerationStatus::Queued, GenerationStatus::Processing],
    'queued to succeeded' => [GenerationStatus::Queued, GenerationStatus::Succeeded],
    'queued to failed' => [GenerationStatus::Queued, GenerationStatus::Failed],
    'processing to succeeded' => [GenerationStatus::Processing, GenerationStatus::Succeeded],
    'processing to failed' => [GenerationStatus::Processing, GenerationStatus::Failed],
]);

dataset('refused transitions', [
    'processing to queued' => [GenerationStatus::Processing, GenerationStatus::Queued],
    'succeeded to queued' => [GenerationStatus::Succeeded, GenerationStatus::Queued],
    'succeeded to processing' => [GenerationStatus::Succeeded, GenerationStatus::Processing],
    'succeeded to failed' => [GenerationStatus::Succeeded, GenerationStatus::Failed],
    'failed to queued' => [GenerationStatus::Failed, GenerationStatus::Queued],
    'failed to processing' => [GenerationStatus::Failed, GenerationStatus::Processing],
    'failed to succeeded' => [GenerationStatus::Failed, GenerationStatus::Succeeded],
]);

dataset('no-op transitions', [
    'queued to queued' => [GenerationStatus::Queued, GenerationStatus::Queued],
    'processing to processing' => [GenerationStatus::Processing, GenerationStatus::Processing],
    'succeeded to succeeded' => [GenerationStatus::Succeeded, GenerationStatus::Succeeded],
    'failed to failed' => [GenerationStatus::Failed, GenerationStatus::Failed],
]);

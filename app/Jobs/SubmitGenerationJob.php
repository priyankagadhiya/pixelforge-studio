<?php

namespace App\Jobs;

use App\Models\Generation;
use App\Services\Pixelforge\Data\CreateGenerationRequest;
use App\Services\Pixelforge\Data\Generation as PixelforgeGeneration;
use App\Services\Pixelforge\Enums\GenerationStatus;
use App\Services\Pixelforge\Exceptions\ApiException;
use App\Services\Pixelforge\Exceptions\AuthenticationException;
use App\Services\Pixelforge\Exceptions\ConnectionFailedException;
use App\Services\Pixelforge\Exceptions\ContentPolicyException;
use App\Services\Pixelforge\Exceptions\DailyLimitException;
use App\Services\Pixelforge\Exceptions\IdempotencyKeyReusedException;
use App\Services\Pixelforge\Exceptions\PixelforgeException;
use App\Services\Pixelforge\Exceptions\RetryAfterException;
use App\Services\Pixelforge\Exceptions\UnexpectedResponseException;
use App\Services\Pixelforge\Exceptions\ValidationFailedException;
use App\Services\Pixelforge\PixelforgeClient;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends a queued generation to Pixelforge.
 *
 * Every attempt sends the idempotency key stored on the row, so a retry after a
 * timeout, a worker crash or a replayed job gets the original generation back
 * (202 with Idempotent-Replayed) instead of creating and billing a second one.
 *
 * A webhook can arrive before the create call returns, so every write here
 * re-reads the row under a lock and never undoes what a webhook already did.
 */
class SubmitGenerationJob implements ShouldQueue
{
    use Queueable;

    /**
     * Metadata key that carries our generation id. Pixelforge echoes metadata on
     * the generation and in every webhook, so a webhook that arrives before the
     * create call returns can still be matched to its row.
     */
    public const string METADATA_KEY = 'generation_id';

    /**
     * How long to keep trying after dispatch before giving up.
     */
    public const int RETRY_FOR_MINUTES = 15;

    /**
     * Backoff added on top of Retry-After: 5s, 10s, 20s, 40s... capped, plus jitter.
     */
    public const int BACKOFF_BASE = 5;

    public const int BACKOFF_CAP = 120;

    public const int JITTER_MAX = 5;

    public bool $deleteWhenMissingModels = true;

    public CarbonImmutable $retryDeadline;

    public function __construct(public Generation $generation)
    {
        $this->retryDeadline = CarbonImmutable::now()->addMinutes(self::RETRY_FOR_MINUTES);
    }

    /**
     * Fixed at dispatch, so releases and worker restarts do not push it back.
     */
    public function retryUntil(): DateTimeInterface
    {
        return $this->retryDeadline;
    }

    /**
     * One attempt per generation at a time, so the same idempotency key is never
     * in flight twice from our side. The lock outlives the HTTP timeout (15s) so
     * it cannot expire under a slow request.
     *
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping((string) $this->generation->id))
                ->releaseAfter(10)
                ->expireAfter(120),
        ];
    }

    public function handle(PixelforgeClient $client): void
    {
        $generation = $this->generation->refresh();

        if ($generation->pixelforge_id !== null || $generation->status !== GenerationStatus::Queued) {
            $this->log('info', 'Generation already submitted or no longer queued, skipping.');

            return;
        }

        try {
            $created = $client->createGeneration($this->requestFor($generation), $generation->idempotency_key);
        } catch (RetryAfterException|ConnectionFailedException|UnexpectedResponseException $e) {
            $this->retry($e, $e instanceof RetryAfterException ? $e->retryAfter : null);

            return;
        } catch (ApiException $e) {
            if ($e->status !== null && $e->status >= 500) {
                $this->retry($e);
            } else {
                $this->reject($e, $e->errorCode ?? 'submission_failed', __('Pixelforge rejected the generation.'));
            }

            return;
        } catch (DailyLimitException $e) {
            $this->reject($e, 'daily_limit_exceeded', __('The daily generation limit has been reached. Please try again tomorrow.'));

            return;
        } catch (ContentPolicyException $e) {
            $this->reject($e, 'content_policy_violation', __('The prompt was blocked by the content policy.'));

            return;
        } catch (ValidationFailedException $e) {
            $this->reject($e, 'validation_failed', __('Pixelforge rejected the request: :message', ['message' => $e->getMessage()]));

            return;
        } catch (IdempotencyKeyReusedException $e) {
            $this->reject($e, 'idempotency_key_reused', __('This submission conflicts with an earlier one and was not sent.'));

            return;
        } catch (AuthenticationException $e) {
            $this->reject($e, 'invalid_api_key', __('The generation service is misconfigured. Please try again later.'));

            return;
        } catch (PixelforgeException $e) {
            $this->reject($e, $e->errorCode ?? 'submission_failed', __('Pixelforge rejected the generation.'));

            return;
        }

        $this->accept($generation, $created);
    }

    /**
     * Attempts ran out, or the job crashed on its last try: the generation was
     * never accepted, so it fails without being billed.
     */
    public function failed(?Throwable $exception): void
    {
        $context = [
            'exception' => $exception === null ? null : $exception::class,
            'error' => $exception?->getMessage(),
        ];

        $failed = $this->failIfUnsubmitted('submission_failed', __('The generation could not be submitted. Please try again.'));

        $failed
            ? $this->log('error', 'Gave up submitting generation.', $context)
            : $this->log('warning', 'Gave up submitting, but the generation already exists at Pixelforge; left as is.', $context);
    }

    /**
     * Seconds to wait before the next attempt: Retry-After, plus exponential
     * backoff, plus jitter so queued jobs do not all retry in the same second.
     */
    public function delayFor(int $attempt, ?int $retryAfter = null): int
    {
        $backoff = min(self::BACKOFF_CAP, self::BACKOFF_BASE * 2 ** max(0, $attempt - 1));

        return max(0, $retryAfter ?? 0) + $backoff + random_int(0, self::JITTER_MAX);
    }

    /**
     * Used by the worker when handle() throws something unexpected.
     */
    public function backoff(): int
    {
        return $this->delayFor($this->attempts());
    }

    /**
     * The same body on every attempt: a replay with different parameters would
     * be refused with 409 idempotency_key_reused.
     */
    private function requestFor(Generation $generation): CreateGenerationRequest
    {
        return new CreateGenerationRequest(
            prompt: $generation->prompt,
            size: $generation->size,
            quality: $generation->quality,
            referenceImages: $generation->reference_images,
            metadata: [...$generation->metadata, self::METADATA_KEY => (string) $generation->id],
        );
    }

    /**
     * A 202, first time or replayed. Status is not touched here: it stays queued
     * until a webhook or poll moves it through transitionTo().
     */
    private function accept(Generation $generation, PixelforgeGeneration $created): void
    {
        DB::transaction(function () use ($generation, $created): void {
            $locked = Generation::query()->whereKey($generation->getKey())->lockForUpdate()->first();

            if ($locked === null) {
                return;
            }

            if ($locked->pixelforge_id === null) {
                $locked->pixelforge_id = $created->id;
            } elseif ($locked->pixelforge_id !== $created->id) {
                $this->log('warning', 'Pixelforge returned a different id than the one already stored; keeping the stored one.', [
                    'stored_pixelforge_id' => $locked->pixelforge_id,
                    'returned_pixelforge_id' => $created->id,
                ]);
            }

            $locked->rates ??= $created->rates;
            $locked->submitted_at ??= now();
            $locked->save();
        });

        $this->log('info', 'Generation accepted by Pixelforge.', [
            'pixelforge_id' => $created->id,
            'pixelforge_status' => $created->status->value,
        ]);
    }

    /**
     * Fail the generation only if Pixelforge never accepted it: still queued and
     * without a Pixelforge id, checked under the row lock. If a webhook got there
     * first the generation exists at Pixelforge, so it is left alone.
     */
    private function failIfUnsubmitted(string $code, string $message): bool
    {
        return DB::transaction(function () use ($code, $message): bool {
            $locked = Generation::query()->whereKey($this->generation->getKey())->lockForUpdate()->first();

            if ($locked === null || $locked->status !== GenerationStatus::Queued || $locked->pixelforge_id !== null) {
                return false;
            }

            return $locked->transitionTo(GenerationStatus::Failed, [
                'failure_code' => $code,
                'failure_message' => $message,
            ]);
        });
    }

    private function retry(PixelforgeException $e, ?int $retryAfter = null): void
    {
        $context = [
            'status' => $e->status,
            'code' => $e->errorCode,
            'exception' => $e::class,
            'retry_after' => $retryAfter,
        ];

        $delay = $this->delayFor($this->attempts(), $retryAfter);

        if (CarbonImmutable::now()->addSeconds($delay)->greaterThan($this->retryDeadline)) {
            $this->log('warning', 'Submission failed and the retry window has run out.', $context);
            $this->fail($e);

            return;
        }

        $this->log('warning', 'Submission failed, retrying.', [...$context, 'delay' => $delay]);
        $this->release($delay);
    }

    /**
     * Pixelforge refused the request outright. Nothing was created or billed,
     * and sending it again would get the same answer.
     */
    private function reject(PixelforgeException $e, string $code, string $message): void
    {
        $failed = $this->failIfUnsubmitted($code, $message);

        $level = match (true) {
            // A bad key is our configuration problem, not the user's.
            $e instanceof AuthenticationException => 'critical',
            $e instanceof IdempotencyKeyReusedException => 'error',
            default => 'warning',
        };

        $this->log($level, $failed
            ? 'Submission rejected by Pixelforge.'
            : 'Submission rejected by Pixelforge, but the generation already exists there; left as is.', [
                'status' => $e->status,
                'code' => $e->errorCode,
                'failure_code' => $code,
                'error' => $e->getMessage(),
            ]);
    }

    /**
     * Messages from the client are already scrubbed of the API key.
     *
     * @param  array<string, mixed>  $context
     */
    private function log(string $level, string $message, array $context = []): void
    {
        Log::log($level, $message, [
            'generation_id' => $this->generation->id,
            'attempt' => $this->attempts(),
            ...$context,
        ]);
    }
}

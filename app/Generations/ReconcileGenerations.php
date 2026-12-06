<?php

namespace App\Generations;

use App\Jobs\CopyGenerationImageJob;
use App\Models\Generation;
use App\Models\WebhookEvent;
use App\Services\Pixelforge\Data\Payload;
use App\Services\Pixelforge\Enums\GenerationStatus;
use App\Services\Pixelforge\Enums\WebhookEventOutcome;
use App\Services\Pixelforge\Exceptions\AuthenticationException;
use App\Services\Pixelforge\Exceptions\ConnectionFailedException;
use App\Services\Pixelforge\Exceptions\GenerationNotFoundException;
use App\Services\Pixelforge\Exceptions\PixelforgeException;
use App\Services\Pixelforge\Exceptions\RetryAfterException;
use App\Services\Pixelforge\Exceptions\UnexpectedResponseException;
use App\Services\Pixelforge\PixelforgeClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Catches up with Pixelforge for what webhooks missed.
 *
 * - queued/processing generations with an id and no update for a while are fetched;
 * - webhook events that found no generation are fetched and matched again;
 * - generations still queued without an id after the submit retry window fail (free);
 * - succeeded generations without a stored image get a copy job.
 *
 * Fetched objects go through GenerationApplier, the same code path as the webhook
 * job, so the transition, the charge-once rule and the unbilled-loss rule are not
 * repeated here. The API is never called inside a transaction.
 *
 * Calls per run are capped. A rate limit (or any Retry-After answer) ends the run
 * and pauses the poller until Retry-After has passed.
 */
class ReconcileGenerations
{
    public const string PAUSE_CACHE_KEY = 'pixelforge:reconcile:paused_until';

    private const int DEFAULT_PAUSE_SECONDS = 60;

    private int $budget = 0;

    /**
     * @var array<string, int>
     */
    private array $report = [];

    public function __construct(
        private readonly PixelforgeClient $client,
        private readonly GenerationApplier $applier,
    ) {}

    /**
     * @return array<string, int> what the run did, by counter name
     */
    public function run(): array
    {
        $this->report = [
            'unsubmitted_failed' => 0,
            'timed_out' => 0,
            'events_resolved' => 0,
            'events_unresolved' => 0,
            'generations_polled' => 0,
            'generations_applied' => 0,
            'generations_failed_not_found' => 0,
            'images_queued' => 0,
            'paused' => 0,
        ];

        $this->budget = max(0, (int) config('services.pixelforge.reconcile.batch_size'));

        // Does not need the API.
        $this->failUnsubmitted();
        $this->failTimedOut();

        $this->pollPixelforge();

        // After the polling, so a generation that just succeeded is queued in this run.
        $this->queueImageCopies();

        return $this->report;
    }

    private function pollPixelforge(): void
    {
        $pausedUntil = Cache::get(self::PAUSE_CACHE_KEY);

        if (is_int($pausedUntil) && $pausedUntil > now()->getTimestamp()) {
            Log::info('Pixelforge reconciliation is paused for a rate limit.', ['seconds_left' => $pausedUntil - now()->getTimestamp()]);
            $this->report['paused'] = 1;

            return;
        }

        try {
            $this->reconcileEvents();
            $this->reconcileGenerations();
        } catch (RunStopped) {
            // Already logged and paused where it was thrown.
        }
    }

    /**
     * Still queued without a Pixelforge id after the submit job's retry window:
     * the generation was never accepted, so it fails and is never billed.
     */
    private function failUnsubmitted(): void
    {
        $cutoff = now()->subMinutes((int) config('services.pixelforge.reconcile.unsubmitted_after_minutes'));

        $ids = Generation::query()
            ->where('status', GenerationStatus::Queued)
            ->whereNull('pixelforge_id')
            ->where('created_at', '<=', $cutoff)
            ->orderBy('id')
            ->limit(100)
            ->pluck('id');

        foreach ($ids as $id) {
            $failed = DB::transaction(function () use ($id): bool {
                $locked = Generation::query()->whereKey($id)->lockForUpdate()->first();

                if ($locked === null || $locked->status !== GenerationStatus::Queued || $locked->pixelforge_id !== null) {
                    return false;
                }

                return $locked->transitionTo(GenerationStatus::Failed, [
                    'failure_code' => 'submission_timeout',
                    'failure_message' => __('The generation could not be submitted. Please try again.'),
                ]);
            });

            if ($failed) {
                $this->report['unsubmitted_failed']++;
                Log::warning('Generation was never accepted by Pixelforge; failed without charge.', ['generation_id' => $id]);
            }
        }
    }

    /**
     * Queued or processing for longer than the max age (counted from submitted_at,
     * created_at when the row never got one): nothing will finish it any more, so it
     * fails and is never billed. A succeeded webhook arriving later follows the
     * unbilled-loss rule.
     */
    private function failTimedOut(): void
    {
        $cutoff = now()->subHours((int) config('services.pixelforge.reconcile.max_age_hours'));

        $ids = Generation::query()
            ->whereIn('status', [GenerationStatus::Queued, GenerationStatus::Processing])
            ->whereNotNull('pixelforge_id')
            ->where(fn ($query) => $query
                ->where(fn ($query) => $query->whereNotNull('submitted_at')->where('submitted_at', '<=', $cutoff))
                ->orWhere(fn ($query) => $query->whereNull('submitted_at')->where('created_at', '<=', $cutoff)))
            ->orderBy('id')
            ->limit(100)
            ->pluck('id');

        foreach ($ids as $id) {
            $failed = DB::transaction(function () use ($id): bool {
                $locked = Generation::query()->whereKey($id)->lockForUpdate()->first();

                if ($locked === null || $locked->status->isFinal()) {
                    return false;
                }

                return $locked->transitionTo(GenerationStatus::Failed, [
                    'failure_code' => 'reconcile_timeout',
                    'failure_message' => __('The generation did not finish in time. Please try again.'),
                ]);
            });

            if ($failed) {
                $this->report['timed_out']++;
                Log::error('Generation never finished at Pixelforge within the max age; failed without charge.', ['generation_id' => $id]);
            }
        }
    }

    /**
     * @throws RunStopped
     */
    private function reconcileEvents(): void
    {
        if ($this->budget <= 0) {
            return;
        }

        $events = WebhookEvent::query()
            ->where('outcome', WebhookEventOutcome::Unmatched)
            ->whereNotNull('pixelforge_generation_id')
            ->where('received_at', '>=', now()->subHours((int) config('services.pixelforge.reconcile.unmatched_window_hours')))
            ->where(fn ($query) => $query
                ->whereNull('reconciled_at')
                ->orWhere('reconciled_at', '<=', now()->subMinutes((int) config('services.pixelforge.reconcile.stale_after_minutes'))))
            ->orderBy('id')
            ->limit($this->budget)
            ->get();

        foreach ($events as $event) {
            $pixelforgeId = (string) $event->pixelforge_generation_id;

            try {
                $object = $this->fetch($pixelforgeId);
                $status = $object->enum('status', GenerationStatus::class);
            } catch (GenerationNotFoundException) {
                Log::warning('Pixelforge has no generation for an unmatched webhook event.', ['event_id' => $event->event_id, 'pixelforge_id' => $pixelforgeId]);
                $this->markEventTried($event);

                continue;
            } catch (UnexpectedResponseException $e) {
                Log::error('Pixelforge returned an unusable generation for an unmatched webhook event.', ['event_id' => $event->event_id, 'error' => $e->getMessage()]);
                $this->markEventTried($event);

                continue;
            }

            $outcome = DB::transaction(function () use ($event, $object, $status, $pixelforgeId): ?WebhookEventOutcome {
                $locked = WebhookEvent::query()->whereKey($event->id)->lockForUpdate()->first();

                // A webhook redelivery may have resolved it meanwhile.
                if ($locked === null || $locked->outcome !== WebhookEventOutcome::Unmatched) {
                    return null;
                }

                $context = ['event_id' => $locked->event_id, 'type' => $locked->type];
                $generation = $this->applier->resolve($object, $pixelforgeId, 'poll', $context);

                if ($generation === null) {
                    $locked->reconciled_at = now();
                    $locked->save();

                    return WebhookEventOutcome::Unmatched;
                }

                $locked->generation_id = $generation->id;
                $locked->outcome = $this->applier->apply($generation, $object, $status, 'poll', $context);
                $locked->reconciled_at = now();
                $locked->save();

                return $locked->outcome;
            });

            match ($outcome) {
                null => null,
                WebhookEventOutcome::Unmatched => $this->report['events_unresolved']++,
                default => $this->report['events_resolved']++,
            };
        }
    }

    /**
     * @throws RunStopped
     */
    private function reconcileGenerations(): void
    {
        if ($this->budget <= 0) {
            return;
        }

        $generations = Generation::query()
            ->whereIn('status', [GenerationStatus::Queued, GenerationStatus::Processing])
            ->whereNotNull('pixelforge_id')
            ->where('updated_at', '<=', now()->subMinutes((int) config('services.pixelforge.reconcile.stale_after_minutes')))
            ->orderBy('updated_at')
            ->limit($this->budget)
            ->get();

        foreach ($generations as $generation) {
            $pixelforgeId = (string) $generation->pixelforge_id;

            try {
                $object = $this->fetch($pixelforgeId);
                $status = $object->enum('status', GenerationStatus::class);

                if ($object->string('id') !== $pixelforgeId) {
                    throw UnexpectedResponseException::forValue('id', 'a different generation id');
                }
            } catch (GenerationNotFoundException) {
                $this->notFound($generation);

                continue;
            } catch (UnexpectedResponseException $e) {
                Log::error('Pixelforge returned an unusable generation; will look again later.', ['generation_id' => $generation->id, 'error' => $e->getMessage()]);
                $this->touchIfActive($generation);

                continue;
            }

            $this->report['generations_polled']++;

            $outcome = DB::transaction(function () use ($generation, $object, $status): ?WebhookEventOutcome {
                $locked = Generation::query()->whereKey($generation->id)->lockForUpdate()->first();

                // A webhook got there first.
                if ($locked === null || $locked->status->isFinal()) {
                    return null;
                }

                $outcome = $this->applier->apply($locked, $object, $status, 'poll', ['generation_id' => $locked->id]);

                if ($outcome !== WebhookEventOutcome::Applied) {
                    // Nothing changed: move updated_at on so it is not polled again every minute.
                    $locked->touch();
                }

                return $outcome;
            });

            if ($outcome === WebhookEventOutcome::Applied) {
                $this->report['generations_applied']++;
            }
        }
    }

    /**
     * Pixelforge says it has never heard of an id we stored. That can be a lag on
     * their side, so only fail the generation once the grace period is over. Never
     * charged: no usage ever arrived.
     */
    private function notFound(Generation $generation): void
    {
        $grace = (int) config('services.pixelforge.reconcile.not_found_grace_minutes');

        $failed = DB::transaction(function () use ($generation, $grace): bool {
            $locked = Generation::query()->whereKey($generation->id)->lockForUpdate()->first();

            if ($locked === null || $locked->status->isFinal()) {
                return false;
            }

            $since = $locked->submitted_at ?? $locked->created_at;

            if ($since !== null && $since->greaterThan(now()->subMinutes($grace))) {
                $locked->touch();
                Log::warning('Pixelforge does not know this generation yet; waiting out the grace period.', [
                    'generation_id' => $locked->id,
                    'pixelforge_id' => $locked->pixelforge_id,
                    'grace_minutes' => $grace,
                ]);

                return false;
            }

            return $locked->transitionTo(GenerationStatus::Failed, [
                'failure_code' => 'generation_not_found',
                'failure_message' => __('The generation could not be found at Pixelforge. Please try again.'),
            ]);
        });

        if ($failed) {
            $this->report['generations_failed_not_found']++;
            Log::error('Pixelforge does not know this generation after the grace period; failed without charge.', [
                'generation_id' => $generation->id,
                'pixelforge_id' => $generation->pixelforge_id,
            ]);
        }
    }

    private function queueImageCopies(): void
    {
        $generations = Generation::query()
            ->where('status', GenerationStatus::Succeeded)
            ->whereNotNull('image_url')
            ->whereNull('image_path')
            ->orderBy('id')
            ->limit((int) config('services.pixelforge.reconcile.image_batch_size'))
            ->get();

        foreach ($generations as $generation) {
            CopyGenerationImageJob::dispatch($generation);
            $this->report['images_queued']++;
        }
    }

    /**
     * One API call from the budget. Rate limits, an unreachable API and a bad key
     * end the run; any other API error is the caller's to skip.
     *
     * @throws RunStopped
     * @throws GenerationNotFoundException
     * @throws UnexpectedResponseException
     */
    private function fetch(string $pixelforgeId): Payload
    {
        if ($this->budget <= 0) {
            throw new RunStopped;
        }

        $this->budget--;

        try {
            return $this->client->getGenerationObject($pixelforgeId);
        } catch (GenerationNotFoundException|UnexpectedResponseException $e) {
            throw $e;
        } catch (RetryAfterException $e) {
            $seconds = max(1, $e->retryAfter ?? self::DEFAULT_PAUSE_SECONDS);

            Cache::put(self::PAUSE_CACHE_KEY, now()->addSeconds($seconds)->getTimestamp(), $seconds);
            Log::warning('Pixelforge asked us to slow down; ending the reconciliation run.', [
                'code' => $e->errorCode,
                'retry_after' => $seconds,
            ]);

            throw new RunStopped;
        } catch (ConnectionFailedException|AuthenticationException $e) {
            Log::log($e instanceof AuthenticationException ? 'critical' : 'warning', 'Pixelforge is not usable; ending the reconciliation run.', [
                'exception' => $e::class,
                'error' => $e->getMessage(),
            ]);

            throw new RunStopped;
        } catch (PixelforgeException $e) {
            Log::error('Pixelforge refused a reconciliation fetch; ending the run.', ['exception' => $e::class, 'status' => $e->status, 'code' => $e->errorCode]);

            throw new RunStopped;
        }
    }

    private function markEventTried(WebhookEvent $event): void
    {
        WebhookEvent::query()->whereKey($event->id)->update(['reconciled_at' => now()]);
        $this->report['events_unresolved']++;
    }

    private function touchIfActive(Generation $generation): void
    {
        Generation::query()
            ->whereKey($generation->id)
            ->whereIn('status', [GenerationStatus::Queued, GenerationStatus::Processing])
            ->update(['updated_at' => now()]);
    }
}

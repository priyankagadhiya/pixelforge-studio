<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessWebhookEventJob;
use App\Models\WebhookEvent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use JsonException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Stores a verified Pixelforge webhook once per event id and queues it.
 *
 * The signature is already checked by VerifyPixelforgeSignature. Nothing here
 * touches a generation: Pixelforge only waits 10 seconds for a 2xx, so all the
 * real work happens in ProcessWebhookEventJob.
 */
class PixelforgeWebhookController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $raw = $request->getContent();

        try {
            $body = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->reject($request, 'Body is not valid JSON.');
        }

        $eventId = is_array($body) ? ($body['id'] ?? null) : null;
        $type = is_array($body) ? ($body['type'] ?? null) : null;

        if (! is_string($eventId) || $eventId === '' || strlen($eventId) > 64 || ! is_string($type) || $type === '' || strlen($type) > 64) {
            return $this->reject($request, 'Body has no usable event id or type.');
        }

        $pixelforgeId = $body['data']['object']['id'] ?? null;
        $attempt = filter_var($request->header('Pixelforge-Delivery-Attempt'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 65535],
        ]);

        // The unique index on event_id makes this the dedupe: a redelivery inserts nothing.
        WebhookEvent::query()->insertOrIgnore([
            'event_id' => $eventId,
            'type' => $type,
            'pixelforge_generation_id' => is_string($pixelforgeId) && strlen($pixelforgeId) <= 64 ? $pixelforgeId : null,
            'payload' => $raw,
            'delivery_attempt' => $attempt === false ? null : $attempt,
            'received_at' => now(),
        ]);

        $event = WebhookEvent::query()->where('event_id', $eventId)->firstOrFail();

        // A redelivery only ever raises the stored attempt; a late, lower one never lowers it.
        if ($attempt !== false && $attempt > (int) $event->delivery_attempt) {
            WebhookEvent::query()
                ->whereKey($event->getKey())
                ->where(fn ($query) => $query->whereNull('delivery_attempt')->orWhere('delivery_attempt', '<', $attempt))
                ->update(['delivery_attempt' => $attempt]);
        }

        // New, or stored earlier but never processed (its job failed): queue it.
        // A second job for the same event is harmless, the job locks and re-checks.
        if ($event->processed_at === null) {
            ProcessWebhookEventJob::dispatch($event);
        }

        return response()->noContent();
    }

    private function reject(Request $request, string $reason): Response
    {
        Log::warning('Rejected Pixelforge webhook.', [
            'reason' => $reason,
            'event_id' => $request->header('Pixelforge-Event-Id'),
            'delivery_attempt' => $request->header('Pixelforge-Delivery-Attempt'),
        ]);

        return response($reason, Response::HTTP_BAD_REQUEST);
    }
}

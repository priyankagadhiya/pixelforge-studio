<?php

namespace App\Http\Middleware;

use App\Services\Pixelforge\Exceptions\InvalidWebhookSignatureException;
use App\Services\Pixelforge\WebhookSignature;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rejects a Pixelforge webhook before anything reads or decodes its body,
 * unless its signature matches the raw body and its timestamp is recent.
 */
class VerifyPixelforgeSignature
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('services.pixelforge.webhook_secret');

        if ($secret === '') {
            // Our misconfiguration: a 5xx makes Pixelforge retry once it is fixed.
            Log::critical('Pixelforge webhook received but no signing secret is configured.', $this->context($request));

            return response('Webhook signing secret is not configured.', Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        try {
            (new WebhookSignature($secret))->verify(
                $request->header(WebhookSignature::HEADER),
                $request->getContent(),
                now()->getTimestamp(),
            );
        } catch (InvalidWebhookSignatureException $e) {
            Log::warning('Rejected Pixelforge webhook.', [...$this->context($request), 'reason' => $e->getMessage()]);

            return response('Invalid Pixelforge signature.', Response::HTTP_BAD_REQUEST);
        }

        return $next($request);
    }

    /**
     * Headers that identify the delivery. Never the body, the signature or the secret.
     *
     * @return array<string, mixed>
     */
    private function context(Request $request): array
    {
        return [
            'ip' => $request->ip(),
            'event_id' => $request->header('Pixelforge-Event-Id'),
            'event_type' => $request->header('Pixelforge-Event-Type'),
            'delivery_attempt' => $request->header('Pixelforge-Delivery-Attempt'),
        ];
    }
}

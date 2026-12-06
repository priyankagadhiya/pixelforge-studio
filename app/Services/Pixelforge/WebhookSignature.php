<?php

namespace App\Services\Pixelforge;

use App\Services\Pixelforge\Exceptions\InvalidWebhookSignatureException;
use LogicException;

/**
 * Verifies the Pixelforge-Signature header: "t=<unix time>,v1=<hex HMAC-SHA256>",
 * signed over "<t>.<raw body>" with the webhook signing secret.
 */
final readonly class WebhookSignature
{
    public const string HEADER = 'Pixelforge-Signature';

    /**
     * Largest accepted distance between the signed timestamp and now, either way.
     */
    public const int TOLERANCE_SECONDS = 300;

    public function __construct(#[\SensitiveParameter] private string $secret)
    {
        if ($secret === '') {
            throw new LogicException('The Pixelforge webhook signing secret is not configured.');
        }
    }

    /**
     * @throws InvalidWebhookSignatureException
     */
    public function verify(?string $header, string $payload, int $now): void
    {
        if ($header === null || trim($header) === '') {
            throw InvalidWebhookSignatureException::missing();
        }

        [$timestamp, $signatures] = $this->parse($header);

        $expected = $this->sign($timestamp, $payload);
        $matched = false;

        // Check every v1 so a secret rotation with two signatures still verifies.
        foreach ($signatures as $signature) {
            $matched = hash_equals($expected, $signature) || $matched;
        }

        if (! $matched) {
            throw InvalidWebhookSignatureException::mismatch();
        }

        if (abs($now - $timestamp) > self::TOLERANCE_SECONDS) {
            throw InvalidWebhookSignatureException::outsideTolerance($now - $timestamp);
        }
    }

    public function sign(int $timestamp, string $payload): string
    {
        return hash_hmac('sha256', "{$timestamp}.{$payload}", $this->secret);
    }

    /**
     * @return array{int, list<string>}
     */
    private function parse(string $header): array
    {
        $timestamp = null;
        $signatures = [];

        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');

            if ($key === 't') {
                if ($timestamp !== null || preg_match('/^\d{1,12}$/', $value) !== 1) {
                    throw InvalidWebhookSignatureException::malformed();
                }

                $timestamp = (int) $value;
            } elseif ($key === 'v1') {
                if (preg_match('/^[0-9a-f]{64}$/', $value) !== 1) {
                    throw InvalidWebhookSignatureException::malformed();
                }

                $signatures[] = $value;
            }
        }

        if ($timestamp === null || $signatures === []) {
            throw InvalidWebhookSignatureException::malformed();
        }

        return [$timestamp, $signatures];
    }
}

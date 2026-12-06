<?php

namespace App\Services\Pixelforge;

use App\Services\Pixelforge\Data\CreateGenerationRequest;
use App\Services\Pixelforge\Data\Generation;
use App\Services\Pixelforge\Data\Payload;
use App\Services\Pixelforge\Data\UsageReport;
use App\Services\Pixelforge\Exceptions\ApiException;
use App\Services\Pixelforge\Exceptions\AuthenticationException;
use App\Services\Pixelforge\Exceptions\ConcurrencyLimitException;
use App\Services\Pixelforge\Exceptions\ConnectionFailedException;
use App\Services\Pixelforge\Exceptions\ContentPolicyException;
use App\Services\Pixelforge\Exceptions\DailyLimitException;
use App\Services\Pixelforge\Exceptions\GenerationNotFoundException;
use App\Services\Pixelforge\Exceptions\IdempotencyKeyReusedException;
use App\Services\Pixelforge\Exceptions\OverloadedException;
use App\Services\Pixelforge\Exceptions\PixelforgeException;
use App\Services\Pixelforge\Exceptions\RateLimitedException;
use App\Services\Pixelforge\Exceptions\UnexpectedResponseException;
use App\Services\Pixelforge\Exceptions\ValidationFailedException;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use SensitiveParameter;
use Throwable;

/**
 * Thin client for the Pixelforge API. It never retries: callers decide what to
 * do with the exceptions (the queue job owns retry and backoff).
 */
class PixelforgeClient
{
    public function __construct(
        private readonly string $baseUrl,
        #[SensitiveParameter] private readonly string $apiKey,
        private readonly int $timeout = 15,
        private readonly int $connectTimeout = 5,
    ) {
        if ($baseUrl === '' || $apiKey === '') {
            throw new InvalidArgumentException('Pixelforge base URL and API key must be configured.');
        }
    }

    /**
     * @throws PixelforgeException
     */
    public function createGeneration(CreateGenerationRequest $request, ?string $idempotencyKey = null): Generation
    {
        $pending = $this->http();

        if ($idempotencyKey !== null) {
            $pending = $pending->withHeader('Idempotency-Key', $idempotencyKey);
        }

        return $this->send(
            fn () => $pending->post('/generations', $request->toArray()),
            Generation::fromPayload(...),
        );
    }

    /**
     * @throws PixelforgeException
     */
    public function getGeneration(string $id): Generation
    {
        return $this->send(
            fn () => $this->http()->get('/generations/'.rawurlencode($id)),
            Generation::fromPayload(...),
        );
    }

    /**
     * The generation object as sent, for callers that apply it through the same
     * lenient parsing as a webhook's data.object (see GenerationApplier).
     *
     * @throws PixelforgeException
     */
    public function getGenerationObject(string $id): Payload
    {
        return $this->send(
            fn () => $this->http()->get('/generations/'.rawurlencode($id)),
            fn (Payload $payload): Payload => $payload,
        );
    }

    /**
     * Dates are UTC `YYYY-MM-DD`, inclusive. Without them the API returns the last 30 days.
     *
     * @throws PixelforgeException
     */
    public function getUsage(?string $startDate = null, ?string $endDate = null): UsageReport
    {
        $query = array_filter(['start_date' => $startDate, 'end_date' => $endDate]);

        return $this->send(
            fn () => $this->http()->get('/usage', $query),
            UsageReport::fromPayload(...),
        );
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl(rtrim($this->baseUrl, '/'))
            ->withToken($this->apiKey)
            ->acceptJson()
            ->asJson()
            ->withoutRedirecting()
            ->timeout($this->timeout)
            ->connectTimeout($this->connectTimeout);
    }

    /**
     * @template T
     *
     * @param  callable(): Response  $call
     * @param  callable(Payload): T  $parse
     * @return T
     *
     * @throws PixelforgeException
     */
    private function send(callable $call, callable $parse): mixed
    {
        try {
            $response = $call();
        } catch (ConnectionException $e) {
            // Not chained: the previous exception carries the request, including the Authorization header.
            throw new ConnectionFailedException($this->redact($e->getMessage()));
        }

        // Redirects are not followed, so a 3xx lands here as an unexpected status.
        if (! $response->successful()) {
            throw $this->exceptionFor($response);
        }

        try {
            return $parse(Payload::from($response->json()));
        } catch (UnexpectedResponseException $e) {
            throw new UnexpectedResponseException($e->field, $this->redact($e->valueDescription), $response->status());
        } catch (Throwable $e) {
            throw UnexpectedResponseException::forValue('response', $e::class, $response->status());
        }
    }

    private function exceptionFor(Response $response): PixelforgeException
    {
        $error = $response->json('error');
        $error = is_array($error) ? $error : [];

        $status = $response->status();
        $code = is_string($error['code'] ?? null) ? $error['code'] : null;
        $type = is_string($error['type'] ?? null) ? $error['type'] : null;
        $message = is_string($error['message'] ?? null) ? $error['message'] : "Pixelforge request failed with status {$status}.";
        $param = is_string($error['param'] ?? null) ? $error['param'] : null;
        $errors = is_array($error['errors'] ?? null) ? $error['errors'] : [];

        $args = [$this->redact($message), $status, $type, $code, $param === null ? null : $this->redact($param), $this->redactAll($errors)];
        $retryAfter = $this->retryAfter($response);

        return match ($code) {
            'rate_limit_exceeded' => new RateLimitedException(...$args, retryAfter: $retryAfter),
            'concurrency_limit_exceeded' => new ConcurrencyLimitException(...$args, retryAfter: $retryAfter),
            'overloaded' => new OverloadedException(...$args, retryAfter: $retryAfter),
            'validation_failed' => new ValidationFailedException(...$args),
            'content_policy_violation' => new ContentPolicyException(...$args),
            'daily_limit_exceeded' => new DailyLimitException(...$args),
            'invalid_api_key' => new AuthenticationException(...$args),
            'not_found' => new GenerationNotFoundException(...$args),
            'idempotency_key_reused' => new IdempotencyKeyReusedException(...$args),
            default => new ApiException(...$args),
        };
    }

    /**
     * Strip the API key and any Authorization header from anything that came
     * from outside and may be echoed back.
     */
    private function redact(string $value): string
    {
        $value = str_replace($this->apiKey, '[redacted]', $value);

        return (string) preg_replace('/(Authorization\s*[:=]\s*)?Bearer\s+\S+|Authorization\s*[:=]\s*\S+/i', '[redacted]', $value);
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private function redactAll(array $values): array
    {
        return array_map(fn (mixed $item): mixed => match (true) {
            is_string($item) => $this->redact($item),
            is_array($item) => $this->redactAll($item),
            default => $item,
        }, $values);
    }

    /**
     * Retry-After is either delay-seconds or an HTTP date.
     */
    private function retryAfter(Response $response): ?int
    {
        $value = trim($response->header('Retry-After'));

        if ($value === '') {
            return null;
        }

        if (ctype_digit($value)) {
            return (int) $value;
        }

        $timestamp = strtotime($value);

        return $timestamp === false ? null : max(0, $timestamp - CarbonImmutable::now()->getTimestamp());
    }
}

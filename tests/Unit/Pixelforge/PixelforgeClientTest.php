<?php

use App\Providers\PixelforgeServiceProvider;
use App\Services\Pixelforge\Data\CreateGenerationRequest;
use App\Services\Pixelforge\Data\DecimalMoney;
use App\Services\Pixelforge\Enums\GenerationQuality;
use App\Services\Pixelforge\Enums\GenerationSize;
use App\Services\Pixelforge\Enums\GenerationStatus;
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
use App\Services\Pixelforge\Exceptions\RetryAfterException;
use App\Services\Pixelforge\Exceptions\UnexpectedResponseException;
use App\Services\Pixelforge\Exceptions\ValidationFailedException;
use App\Services\Pixelforge\PixelforgeClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

const PF_BASE = 'https://pixelforge.test/v1';

function pfRates(): array
{
    return [
        'input_text_tokens' => '5.00',
        'input_image_tokens' => '10.00',
        'output_tokens' => '40.00',
        'reasoning_tokens' => '12.50',
    ];
}

function pfGeneration(array $overrides = []): array
{
    return array_merge([
        'id' => 'gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K',
        'object' => 'generation',
        'status' => 'queued',
        'prompt' => 'A lighthouse on a cliff at dawn, oil painting',
        'size' => '1536x1024',
        'quality' => 'high',
        'reference_images' => ['https://example.com/style.png'],
        'metadata' => ['order_id' => '1042'],
        'image_url' => null,
        'image_url_expires_at' => null,
        'usage' => null,
        'rates' => pfRates(),
        'error' => null,
        'created_at' => '2026-11-04T14:03:11Z',
        'started_at' => null,
        'completed_at' => null,
    ], $overrides);
}

function pfError(string $type, string $code, string $message = 'Nope.', array $extra = []): array
{
    return ['error' => array_merge(['type' => $type, 'code' => $code, 'message' => $message], $extra)];
}

function pfClient(): PixelforgeClient
{
    return new PixelforgeClient(PF_BASE, 'test-key');
}

it('creates a generation and parses the response', function () {
    Http::fake([PF_BASE.'/generations' => Http::response(pfGeneration(), 202)]);

    $generation = pfClient()->createGeneration(new CreateGenerationRequest(
        prompt: 'A lighthouse on a cliff at dawn, oil painting',
        size: GenerationSize::Landscape,
        quality: GenerationQuality::High,
        referenceImages: ['https://example.com/style.png'],
        metadata: ['order_id' => '1042'],
    ), 'idem-1');

    expect($generation->id)->toBe('gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K')
        ->and($generation->status)->toBe(GenerationStatus::Queued)
        ->and($generation->size)->toBe(GenerationSize::Landscape)
        ->and($generation->quality)->toBe(GenerationQuality::High)
        ->and($generation->metadata)->toBe(['order_id' => '1042'])
        ->and($generation->usage)->toBeNull()
        ->and($generation->imageUrl)->toBeNull()
        ->and($generation->rates->outputTokens)->toBe('40.00')
        ->and($generation->createdAt->toIso8601ZuluString())->toBe('2026-11-04T14:03:11Z');

    Http::assertSent(function (Request $request) {
        return $request->method() === 'POST'
            && $request->url() === PF_BASE.'/generations'
            && $request->hasHeader('Authorization', 'Bearer test-key')
            && $request->hasHeader('Idempotency-Key', 'idem-1')
            && $request->data() === [
                'prompt' => 'A lighthouse on a cliff at dawn, oil painting',
                'size' => '1536x1024',
                'quality' => 'high',
                'reference_images' => ['https://example.com/style.png'],
                'metadata' => ['order_id' => '1042'],
            ];
    });
});

it('sends only the prompt when nothing else is set', function () {
    Http::fake([PF_BASE.'/generations' => Http::response(pfGeneration(), 202)]);

    pfClient()->createGeneration(new CreateGenerationRequest('hello'));

    Http::assertSent(fn (Request $request) => $request->data() === ['prompt' => 'hello']
        && ! $request->hasHeader('Idempotency-Key'));
});

it('fetches a succeeded generation with usage and image', function () {
    Http::fake([PF_BASE.'/generations/gen_1' => Http::response(pfGeneration([
        'id' => 'gen_1',
        'status' => 'succeeded',
        'image_url' => 'https://pixelforge.test/images/gen_1.png?signature=abc',
        'image_url_expires_at' => '2026-11-05T14:03:29Z',
        'usage' => [
            'input_text_tokens' => 12,
            'input_image_tokens' => 765,
            'output_tokens' => 6450,
            'reasoning_tokens' => 3184,
            'total_tokens' => 10411,
        ],
        'started_at' => '2026-11-04T14:03:13Z',
        'completed_at' => '2026-11-04T14:03:29Z',
    ]), 200)]);

    $generation = pfClient()->getGeneration('gen_1');

    expect($generation->status)->toBe(GenerationStatus::Succeeded)
        ->and($generation->status->isFinal())->toBeTrue()
        ->and($generation->imageUrl)->toContain('gen_1.png')
        ->and($generation->imageUrlExpiresAt->toIso8601ZuluString())->toBe('2026-11-05T14:03:29Z')
        ->and($generation->usage->totalTokens)->toBe(10411)
        ->and($generation->usage->reasoningTokens)->toBe(3184)
        ->and($generation->completedAt->toIso8601ZuluString())->toBe('2026-11-04T14:03:29Z');
});

it('parses a failed generation error', function () {
    Http::fake([PF_BASE.'/generations/gen_1' => Http::response(pfGeneration([
        'status' => 'failed',
        'error' => ['code' => 'internal_error', 'message' => 'Something went wrong.'],
    ]))]);

    $generation = pfClient()->getGeneration('gen_1');

    expect($generation->status)->toBe(GenerationStatus::Failed)
        ->and($generation->error->code)->toBe('internal_error')
        ->and($generation->error->message)->toBe('Something went wrong.');
});

it('fetches usage and keeps cost as an exact string', function () {
    $total = [
        'generations' => 3,
        'input_text_tokens' => 41,
        'input_image_tokens' => 0,
        'output_tokens' => 3300,
        'reasoning_tokens' => 2950,
        'cost_usd' => '0.169080000',
    ];

    Http::fake([PF_BASE.'/usage*' => Http::response([
        'object' => 'usage',
        'start_date' => '2026-11-01',
        'end_date' => '2026-11-02',
        'data' => [
            ['date' => '2026-11-01', ...$total],
            ['date' => '2026-11-02', 'generations' => 0, 'input_text_tokens' => 0, 'input_image_tokens' => 0, 'output_tokens' => 0, 'reasoning_tokens' => 0, 'cost_usd' => '0.000000000'],
        ],
        'total' => $total,
    ])]);

    $report = pfClient()->getUsage('2026-11-01', '2026-11-02');

    expect($report->startDate)->toBe('2026-11-01')
        ->and($report->days)->toHaveCount(2)
        ->and($report->days[0]->date)->toBe('2026-11-01')
        ->and($report->days[0]->costUsd)->toBe('0.169080000')
        ->and($report->days[1]->costNanodollars())->toBe(0)
        ->and($report->total->date)->toBeNull()
        ->and($report->total->generations)->toBe(3)
        ->and($report->total->costNanodollars())->toBe(169_080_000);

    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'start_date=2026-11-01')
        && str_contains($request->url(), 'end_date=2026-11-02'));
});

it('converts decimal dollars to nanodollars without floats', function (string $dollars, int $nano) {
    expect(DecimalMoney::toNanodollars($dollars))->toBe($nano);
})->with([
    ['0.046125000', 46_125_000],
    ['0.373875000', 373_875_000],
    ['1', 1_000_000_000],
    ['2.5', 2_500_000_000],
    ['0.000000001', 1],
]);

it('rejects malformed money strings', function () {
    DecimalMoney::toNanodollars('1.0000000001');
})->throws(InvalidArgumentException::class);

dataset('error responses', [
    'rate limited' => [429, 'rate_limit_error', 'rate_limit_exceeded', RateLimitedException::class],
    'concurrency limit' => [429, 'rate_limit_error', 'concurrency_limit_exceeded', ConcurrencyLimitException::class],
    'overloaded' => [503, 'api_error', 'overloaded', OverloadedException::class],
    'validation' => [422, 'invalid_request_error', 'validation_failed', ValidationFailedException::class],
    'content policy' => [400, 'invalid_request_error', 'content_policy_violation', ContentPolicyException::class],
    'daily limit' => [429, 'rate_limit_error', 'daily_limit_exceeded', DailyLimitException::class],
    'invalid key' => [401, 'authentication_error', 'invalid_api_key', AuthenticationException::class],
    'not found' => [404, 'invalid_request_error', 'not_found', GenerationNotFoundException::class],
    'idempotency reuse' => [409, 'idempotency_error', 'idempotency_key_reused', IdempotencyKeyReusedException::class],
    'date range' => [422, 'invalid_request_error', 'date_range_too_long', ApiException::class],
    'unknown code' => [500, 'api_error', 'something_new', ApiException::class],
]);

it('maps documented errors to their exception', function (int $status, string $type, string $code, string $class) {
    Http::fake(['*' => Http::response(pfError($type, $code, 'Boom.'), $status)]);

    try {
        pfClient()->createGeneration(new CreateGenerationRequest('x'));
        $this->fail('Expected an exception.');
    } catch (PixelforgeException $e) {
        expect($e)->toBeInstanceOf($class)
            ->and($e->status)->toBe($status)
            ->and($e->errorType)->toBe($type)
            ->and($e->errorCode)->toBe($code)
            ->and($e->getMessage())->toBe('Boom.');
    }
})->with('error responses');

it('applies the same mapping to get and usage calls', function () {
    Http::fake([
        PF_BASE.'/generations/*' => Http::response(pfError('invalid_request_error', 'not_found'), 404),
        PF_BASE.'/usage*' => Http::response(pfError('rate_limit_error', 'rate_limit_exceeded'), 429),
    ]);

    expect(fn () => pfClient()->getGeneration('gen_x'))->toThrow(GenerationNotFoundException::class)
        ->and(fn () => pfClient()->getUsage())->toThrow(RateLimitedException::class);
});

it('keeps validation details', function () {
    Http::fake(['*' => Http::response(pfError('invalid_request_error', 'validation_failed', 'The selected size is invalid.', [
        'param' => 'size',
        'errors' => ['size' => ['The size must be one of: 1024x1024, 1536x1024, 1024x1536.']],
    ]), 422)]);

    try {
        pfClient()->createGeneration(new CreateGenerationRequest('x'));
        $this->fail('Expected an exception.');
    } catch (ValidationFailedException $e) {
        expect($e->param)->toBe('size')
            ->and($e->errors)->toBe(['size' => ['The size must be one of: 1024x1024, 1536x1024, 1024x1536.']]);
    }
});

it('parses Retry-After seconds on retryable errors', function (int $status, string $code, string $class, string $header, int $seconds) {
    Http::fake(['*' => Http::response(pfError('x', $code), $status, ['Retry-After' => $header])]);

    try {
        pfClient()->getGeneration('gen_1');
        $this->fail('Expected an exception.');
    } catch (RetryAfterException $e) {
        expect($e)->toBeInstanceOf($class)->and($e->retryAfter)->toBe($seconds);
    }
})->with([
    'rate limit' => [429, 'rate_limit_exceeded', RateLimitedException::class, '37', 37],
    'concurrency' => [429, 'concurrency_limit_exceeded', ConcurrencyLimitException::class, '5', 5],
    'overloaded' => [503, 'overloaded', OverloadedException::class, '2', 2],
]);

it('parses an HTTP-date Retry-After', function () {
    $this->freezeTime();
    Http::fake(['*' => Http::response(pfError('x', 'rate_limit_exceeded'), 429, [
        'Retry-After' => gmdate('D, d M Y H:i:s', time() + 30).' GMT',
    ])]);

    try {
        pfClient()->getGeneration('gen_1');
        $this->fail('Expected an exception.');
    } catch (RateLimitedException $e) {
        expect($e->retryAfter)->toBe(30);
    }
});

it('leaves retryAfter null when the header is missing or unreadable', function (array $headers) {
    Http::fake(['*' => Http::response(pfError('x', 'rate_limit_exceeded'), 429, $headers)]);

    try {
        pfClient()->getGeneration('gen_1');
        $this->fail('Expected an exception.');
    } catch (RateLimitedException $e) {
        expect($e->retryAfter)->toBeNull();
    }
})->with([
    'missing' => [[]],
    'garbage' => [['Retry-After' => 'soon']],
]);

it('wraps connection failures', function () {
    Http::fake(fn () => throw new ConnectionException('timed out'));

    expect(fn () => pfClient()->getGeneration('gen_1'))->toThrow(ConnectionFailedException::class);
});

it('never retries a failed request', function () {
    Http::fake(['*' => Http::response(pfError('api_error', 'overloaded'), 503)]);

    try {
        pfClient()->createGeneration(new CreateGenerationRequest('x'));
    } catch (OverloadedException) {
    }

    Http::assertSentCount(1);
});

it('uses sensible timeouts', function () {
    Http::fake(['*' => Http::response(pfGeneration())]);

    $options = null;
    Http::globalMiddleware(function (callable $handler) use (&$options) {
        return function ($request, array $o) use ($handler, &$options) {
            $options = $o;

            return $handler($request, $o);
        };
    });

    pfClient()->getGeneration('gen_1');

    expect($options['timeout'])->toBe(15)->and($options['connect_timeout'])->toBe(5);
});

it('is bound as a singleton from config', function () {
    config([
        'services.pixelforge.base_url' => PF_BASE,
        'services.pixelforge.api_key' => 'cfg-key',
    ]);
    Http::fake([PF_BASE.'/generations/gen_1' => Http::response(pfGeneration())]);

    $client = app(PixelforgeClient::class);
    $client->getGeneration('gen_1');

    expect($client)->toBe(app(PixelforgeClient::class));
    Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer cfg-key'));
});

it('maps undocumented non-2xx responses to ApiException with the HTTP status', function (int $status, string $body) {
    Http::fake(['*' => Http::response($body, $status)]);

    try {
        pfClient()->getGeneration('gen_1');
        $this->fail('Expected an exception.');
    } catch (ApiException $e) {
        expect($e->status)->toBe($status)
            ->and($e->getCode())->toBe($status)
            ->and($e->errorCode)->toBeNull()
            ->and($e->getMessage())->toBe("Pixelforge request failed with status {$status}.");
    }
})->with([
    '502 html' => [502, '<html>Bad gateway</html>'],
    '500 empty' => [500, ''],
    '418 json without error' => [418, '{"oops":true}'],
    '504 error not an object' => [504, '{"error":"timeout"}'],
]);

it('does not follow redirects and reports them as ApiException', function () {
    Http::fake(['*' => Http::response('', 302, ['Location' => 'https://evil.test/'])]);

    try {
        pfClient()->getGeneration('gen_1');
        $this->fail('Expected an exception.');
    } catch (ApiException $e) {
        expect($e->status)->toBe(302);
    }

    Http::assertSentCount(1);
});

it('throws UnexpectedResponseException naming the field for an unknown enum value', function (string $field, string $value) {
    Http::fake(['*' => Http::response(pfGeneration([$field => $value]), 200)]);

    try {
        pfClient()->getGeneration('gen_1');
        $this->fail('Expected an exception.');
    } catch (UnexpectedResponseException $e) {
        expect($e->field)->toBe($field)
            ->and($e->status)->toBe(200)
            ->and($e->getMessage())->toContain("[{$field}]")->toContain($value);
    }
})->with([
    'status' => ['status', 'exploded'],
    'size' => ['size', '999x999'],
    'quality' => ['quality', 'ultra'],
]);

it('throws UnexpectedResponseException for malformed bodies', function (mixed $body, string $field) {
    Http::fake(['*' => Http::response($body instanceof Closure ? $body() : $body, 200)]);

    try {
        pfClient()->getGeneration('gen_1');
        $this->fail('Expected an exception.');
    } catch (UnexpectedResponseException $e) {
        expect($e->field)->toBe($field);
    }
})->with([
    'non-json' => ['ok', 'response'],
    'json scalar' => ['"hello"', 'response'],
    'missing id' => [fn () => array_diff_key(pfGeneration(), ['id' => 1]), 'id'],
    'wrong type' => [fn () => pfGeneration(['prompt' => 42]), 'prompt'],
    'bad date' => [fn () => pfGeneration(['created_at' => 'not a date']), 'created_at'],
    'nested usage field' => [fn () => pfGeneration(['usage' => ['input_text_tokens' => 'x']]), 'usage.input_text_tokens'],
    'metadata value' => [fn () => pfGeneration(['metadata' => ['a' => 1]]), 'metadata.a'],
    'reference list item' => [fn () => pfGeneration(['reference_images' => [1]]), 'reference_images[0]'],
    'missing rates' => [fn () => pfGeneration(['rates' => null]), 'rates'],
]);

it('throws UnexpectedResponseException for a malformed usage report', function () {
    Http::fake(['*' => Http::response(['start_date' => '2026-11-01', 'end_date' => '2026-11-02', 'data' => [['date' => 'x']], 'total' => []])]);

    try {
        pfClient()->getUsage();
        $this->fail('Expected an exception.');
    } catch (UnexpectedResponseException $e) {
        expect($e->field)->toBe('data[0].generations');
    }
});

it('never lets a raw ValueError or TypeError escape', function () {
    Http::fake(['*' => Http::response(pfGeneration(['status' => ['nested'], 'metadata' => 'x']))]);

    expect(fn () => pfClient()->getGeneration('gen_1'))->toThrow(UnexpectedResponseException::class);
});

it('resolves a Retry-After HTTP date in the past to zero', function () {
    $this->freezeTime();
    Http::fake(['*' => Http::response(pfError('x', 'rate_limit_exceeded'), 429, [
        'Retry-After' => gmdate('D, d M Y H:i:s', time() - 3600).' GMT',
    ])]);

    try {
        pfClient()->getGeneration('gen_1');
        $this->fail('Expected an exception.');
    } catch (RateLimitedException $e) {
        expect($e->retryAfter)->toBe(0);
    }
});

it('keeps credentials out of every exception', function (Closure $fake, Closure $call) {
    $key = 'sk-super-secret-key-123';
    Log::spy();
    Http::fake($fake);

    try {
        $call(new PixelforgeClient(PF_BASE, $key));
        $this->fail('Expected an exception.');
    } catch (PixelforgeException $e) {
        $dump = implode("\n", [
            $e->getMessage(),
            (string) $e,
            json_encode([$e->errorType, $e->errorCode, $e->param, $e->errors, $e->status]),
            print_r($e->errors, true),
        ]);

        expect($dump)->not->toContain($key)->not->toContain('Bearer')->not->toContain('Authorization')
            ->and($e->getPrevious())->toBeNull();
    }

    Log::shouldNotHaveReceived('error');
    Log::shouldNotHaveReceived('warning');
    Log::shouldNotHaveReceived('info');
    Log::shouldNotHaveReceived('debug');
})->with([
    'api error echoing the key' => [
        fn () => ['*' => Http::response(pfError('authentication_error', 'invalid_api_key', 'Bad key sk-super-secret-key-123', [
            'param' => 'sk-super-secret-key-123',
            'errors' => ['k' => ['sk-super-secret-key-123']],
        ]), 401)],
        fn (PixelforgeClient $c) => $c->getGeneration('gen_1'),
    ],
    'connection failure echoing the header' => [
        fn () => ['*' => fn () => throw new ConnectionException('cURL error 28 Authorization: Bearer sk-super-secret-key-123')],
        fn (PixelforgeClient $c) => $c->getGeneration('gen_1'),
    ],
    'unexpected value echoing the key' => [
        fn () => ['*' => Http::response(pfGeneration(['status' => 'sk-super-secret-key-123']))],
        fn (PixelforgeClient $c) => $c->getGeneration('gen_1'),
    ],
]);

it('refuses to be built without credentials', function () {
    new PixelforgeClient(PF_BASE, '');
})->throws(InvalidArgumentException::class);

it('registers the provider', function () {
    expect(app()->getProviders(PixelforgeServiceProvider::class))->not->toBeEmpty();
});

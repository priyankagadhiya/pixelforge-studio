<?php

use App\Jobs\CopyGenerationImageJob;
use App\Models\Generation;
use App\Services\Pixelforge\PixelforgeClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../Webhooks/WebhookHelpers.php';

const IMAGE_URL = 'https://pixelforge.test/files/old.png?signature=secret-signature';
const NEW_IMAGE_URL = 'https://pixelforge.test/files/new.png?signature=fresh-signature';
const PNG_BYTES = "\x89PNG\r\n\x1a\nimage-data";

beforeEach(function () {
    config([
        'services.pixelforge.base_url' => 'https://pixelforge.test/v1',
        'services.pixelforge.image_hosts' => ['pixelforge.test'],
    ]);
    app()->instance(PixelforgeClient::class, new PixelforgeClient('https://pixelforge.test/v1', 'pf_test_secret_key'));
    Log::spy();

    $this->generation = Generation::factory()->succeeded()->create();
    $this->generation->forceFill(['image_path' => null, 'image_url' => IMAGE_URL, 'image_url_expires_at' => now()->addHour()])->save();
    $this->path = "generations/{$this->generation->idempotency_key}.png";
});

function copyImage(Generation $generation): void
{
    (new CopyGenerationImageJob($generation))->handle(app(PixelforgeClient::class));
}

function expectNotStored(Generation $generation): void
{
    expect($generation->refresh()->image_path)->toBeNull();
    Storage::disk()->assertDirectoryEmpty('/');
}

function expectRefused(string $reason): void
{
    Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context) => $message === 'Generation image refused; not stored.'
        && str_contains($context['reason'], $reason)
        && ! str_contains(json_encode($context), 'signature'))->once();
}

/**
 * Pixelforge's answer to a refresh: the generation with a new link.
 *
 * @param  array<string, mixed>  $overrides
 */
function fakeRefresh(Generation $generation, array $overrides): void
{
    Http::fake(['pixelforge.test/v1/generations/*' => Http::response(pixelforgeObject($generation, 'succeeded', $overrides))]);
}

describe('copying', function () {
    it('copies the PNG into private storage and sets image_path', function () {
        Http::fake([IMAGE_URL => Http::response(PNG_BYTES)]);

        copyImage($this->generation);

        expect($this->generation->refresh()->image_path)->toBe($this->path);
        Storage::disk()->assertExists($this->path);
        expect(Storage::disk()->get($this->path))->toBe(PNG_BYTES)
            ->and(Storage::disk()->getVisibility($this->path))->toBe('private');
        Http::assertSent(fn (Request $request) => ! $request->hasHeader('Authorization'));
    });

    it('does nothing when the image is already stored', function () {
        $this->generation->forceFill(['image_path' => 'generations/existing.png'])->save();

        copyImage($this->generation);

        Http::assertNothingSent();
        expect($this->generation->refresh()->image_path)->toBe('generations/existing.png');
    });

    it('downloads from every configured host, and from the base_url host when none is configured', function () {
        config(['services.pixelforge.image_hosts' => ['cdn-a.example', 'cdn-b.example']]);
        $this->generation->forceFill(['image_url' => 'https://cdn-b.example/x.png'])->save();
        Http::fake(['cdn-b.example/*' => Http::response(PNG_BYTES)]);

        copyImage($this->generation);

        expect($this->generation->refresh()->image_path)->toBe($this->path);

        $this->generation->forceFill(['image_path' => null])->save();
        config(['services.pixelforge.image_hosts' => []]);
        $this->generation->forceFill(['image_url' => IMAGE_URL])->save();
        Http::fake([IMAGE_URL => Http::response(PNG_BYTES)]);

        copyImage($this->generation);

        expect($this->generation->refresh()->image_path)->toBe($this->path);
    });

    it('follows a redirect that stays on an allowed host', function () {
        Http::fake([
            'pixelforge.test/files/old.png*' => Http::response('', 302, ['Location' => '/files/moved.png?signature=2']),
            'pixelforge.test/files/moved.png*' => Http::response(PNG_BYTES),
        ]);

        copyImage($this->generation);

        expect($this->generation->refresh()->image_path)->toBe($this->path);
    });
});

describe('refusals', function () {
    it('refuses a link that is not https on an allowed host', function (string $url) {
        $this->generation->forceFill(['image_url' => $url])->save();

        copyImage($this->generation);

        Http::assertNothingSent();
        expectNotStored($this->generation);
        expectRefused('not https on an allowed image host');
    })->with([
        'other host' => 'https://evil.example/x.png',
        'plain http' => 'http://pixelforge.test/x.png',
        'userinfo trick' => 'https://pixelforge.test@evil.example/x.png',
        'lookalike host' => 'https://pixelforge.test.evil.example/x.png',
        'no host' => 'file:///etc/passwd',
    ]);

    it('does not follow a redirect to a host outside the list', function (string $location) {
        Http::fake(['pixelforge.test/files/old.png*' => Http::response('', 302, ['Location' => $location])]);

        copyImage($this->generation);

        Http::assertSentCount(1);
        expectNotStored($this->generation);
        expectRefused('redirect leaves the allowed image hosts');
    })->with([
        'other host' => 'https://evil.example/x.png',
        'downgrade to http' => 'http://pixelforge.test/x.png',
    ]);

    it('gives up after too many redirects', function () {
        Http::fake(['pixelforge.test/*' => Http::response('', 302, ['Location' => '/files/loop.png'])]);

        copyImage($this->generation);

        Http::assertSentCount(4);
        expectNotStored($this->generation);
        expectRefused('too many redirects');
    });

    it('refuses an image over the size cap, by body and by declared length', function (mixed $response) {
        config(['services.pixelforge.image_max_bytes' => 16]);
        Http::fake([IMAGE_URL => $response]);

        copyImage($this->generation);

        expectNotStored($this->generation);
        expectRefused('larger than 16 bytes');
    })->with([
        'body' => fn () => Http::response(PNG_BYTES.str_repeat('x', 100)),
        'content length' => fn () => Http::response(PNG_BYTES, 200, ['Content-Length' => '5000']),
    ]);

    it('stores an image exactly at the size cap', function () {
        config(['services.pixelforge.image_max_bytes' => strlen(PNG_BYTES)]);
        Http::fake([IMAGE_URL => Http::response(PNG_BYTES)]);

        copyImage($this->generation);

        expect($this->generation->refresh()->image_path)->toBe($this->path);
    });

    it('refuses a body without the PNG signature', function (string $body) {
        Http::fake([IMAGE_URL => Http::response($body)]);

        copyImage($this->generation);

        expectNotStored($this->generation);
        expectRefused('not a PNG');
    })->with([
        'html' => '<html>nope</html>',
        'jpeg' => "\xFF\xD8\xFF\xE0jfif",
        'empty' => '',
        'truncated signature' => "\x89PNG\r\n",
    ]);

    it('drops the link of a refused image, so it is not tried again', function (string $case) {
        match ($case) {
            'host not allowed' => $this->generation->forceFill(['image_url' => 'https://evil.example/x.png'])->save(),
            'not a PNG' => Http::fake([IMAGE_URL => Http::response('<html>nope</html>')]),
            'too many redirects' => Http::fake(['pixelforge.test/*' => Http::response('', 302, ['Location' => '/files/loop.png'])]),
        };

        copyImage($this->generation);

        expect($this->generation->refresh()->image_url)->toBeNull()
            ->and($this->generation->image_path)->toBeNull();
    })->with(['host not allowed', 'not a PNG', 'too many redirects']);

    it('keeps the link when a refusal raced a successful copy', function () {
        Http::fake([IMAGE_URL => Http::response('<html>nope</html>')]);
        $this->generation->forceFill(['image_path' => null])->save();
        Generation::query()->whereKey($this->generation->id)->update(['image_path' => $this->path]);

        copyImage($this->generation);

        expect($this->generation->refresh()->image_url)->toBe(IMAGE_URL);
    });

    it('refuses to store on a public disk', function (string $disk) {
        config(['filesystems.generation_image_disk' => $disk]);
        Storage::fake($disk);
        Http::fake([IMAGE_URL => Http::response(PNG_BYTES)]);

        copyImage($this->generation);

        Http::assertNothingSent();
        expect($this->generation->refresh()->image_path)->toBeNull();
        Log::shouldHaveReceived('critical')->once();
    })->with([
        'the public disk' => 'public',
    ]);

    it('refuses a disk configured with public visibility', function () {
        config(['filesystems.generation_image_disk' => 'open', 'filesystems.disks.open' => ['driver' => 'local', 'root' => storage_path('framework/testing/open'), 'visibility' => 'public']]);

        copyImage($this->generation);

        Http::assertNothingSent();
        Log::shouldHaveReceived('critical')->once();
    });
});

describe('retries', function () {
    it('throws on a server error or a failed connection so the queue retries', function (mixed $response) {
        Http::fake([IMAGE_URL => $response]);

        try {
            copyImage($this->generation);
        } catch (RuntimeException $e) {
            expect($e->getMessage())->not->toContain('signature')
                ->and($e->getPrevious())->toBeNull();
            expectNotStored($this->generation);

            return;
        }

        $this->fail('Expected the copy to throw.');
    })->with([
        'server error' => fn () => Http::response('', 503),
        'connection failure' => fn () => Http::failedConnection(),
    ]);

    it('logs once when it gives up after its retries', function () {
        (new CopyGenerationImageJob($this->generation))->failed(new RuntimeException('Image link answered with status 503.'));

        Log::shouldHaveReceived('error')->withArgs(fn (string $message) => $message === 'Gave up copying generation image.')->once();
    });
});

describe('a link that expired or was rejected', function () {
    it('takes a fresh link with a later expiry and downloads from it', function () {
        $this->generation->forceFill(['image_url_expires_at' => now()->subMinute()])->save();
        $newExpiry = now()->addDay();
        fakeRefresh($this->generation, ['image_url' => NEW_IMAGE_URL, 'image_url_expires_at' => $newExpiry->utc()->format('Y-m-d\TH:i:s\Z')]);
        Http::fake(['pixelforge.test/files/new.png*' => Http::response(PNG_BYTES)]);

        copyImage($this->generation);

        $generation = $this->generation->refresh();

        expect($generation->image_path)->toBe($this->path)
            ->and($generation->image_url)->toBe(NEW_IMAGE_URL)
            ->and($generation->image_url_expires_at?->equalTo($newExpiry->startOfSecond()))->toBeTrue();
        Storage::disk()->assertExists($this->path);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'old.png'));
    });

    it('logs an error and clears the link when Pixelforge has no later one', function (array $overrides) {
        $this->generation->forceFill(['image_url_expires_at' => now()->subMinute()])->save();
        fakeRefresh($this->generation, $overrides);

        copyImage($this->generation);

        $generation = $this->generation->refresh();

        expect($generation->image_path)->toBeNull()
            ->and($generation->image_url)->toBeNull();
        Http::assertSentCount(1);
        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context) => str_contains($message, 'the image is lost')
            && $context['generation_id'] === $this->generation->id)->once();
    })->with([
        'no link' => [['image_url' => null, 'image_url_expires_at' => null]],
        'link already expired' => [['image_url' => NEW_IMAGE_URL, 'image_url_expires_at' => '2020-01-01T00:00:00Z']],
        'link without expiry' => [['image_url' => NEW_IMAGE_URL, 'image_url_expires_at' => null]],
    ]);

    it('clears the link when the refresh itself fails', function () {
        $this->generation->forceFill(['image_url_expires_at' => now()->subMinute()])->save();
        Http::fake(['pixelforge.test/v1/generations/*' => Http::response(['error' => ['code' => 'not_found', 'message' => 'No such generation.']], 404)]);

        copyImage($this->generation);

        expect($this->generation->refresh()->image_url)->toBeNull();
    });

    it('refreshes once and retries when the link answers 403', function () {
        $newExpiry = now()->addDays(2);
        Http::fake(['pixelforge.test/files/old.png*' => Http::response('', 403)]);
        fakeRefresh($this->generation, ['image_url' => NEW_IMAGE_URL, 'image_url_expires_at' => $newExpiry->utc()->format('Y-m-d\TH:i:s\Z')]);
        Http::fake(['pixelforge.test/files/new.png*' => Http::response(PNG_BYTES)]);

        copyImage($this->generation);

        expect($this->generation->refresh()->image_path)->toBe($this->path)
            ->and($this->generation->image_url)->toBe(NEW_IMAGE_URL);
    });

    it('gives up on a 403 when the refreshed expiry is not later', function () {
        $expiry = $this->generation->image_url_expires_at;
        Http::fake(['pixelforge.test/files/old.png*' => Http::response('', 403)]);
        fakeRefresh($this->generation, ['image_url' => NEW_IMAGE_URL, 'image_url_expires_at' => $expiry->utc()->format('Y-m-d\TH:i:s\Z')]);

        copyImage($this->generation);

        expect($this->generation->refresh()->image_url)->toBeNull()
            ->and($this->generation->image_path)->toBeNull();
        Log::shouldHaveReceived('error')->withArgs(fn (string $message) => str_contains($message, 'the image is lost'))->once();
    });

    it('asks Pixelforge only once even when the fresh link is also rejected', function () {
        $this->generation->forceFill(['image_url_expires_at' => now()->subMinute()])->save();
        Http::fake(['pixelforge.test/files/*' => Http::response('', 403)]);
        fakeRefresh($this->generation, ['image_url' => NEW_IMAGE_URL, 'image_url_expires_at' => now()->addDay()->utc()->format('Y-m-d\TH:i:s\Z')]);

        copyImage($this->generation);

        Http::assertSentCount(2); // one generation fetch, one rejected download
        expect($this->generation->refresh()->image_url)->toBeNull();
    });
});

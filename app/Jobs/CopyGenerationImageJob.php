<?php

namespace App\Jobs;

use App\Models\Generation;
use App\Services\Pixelforge\Enums\GenerationStatus;
use App\Services\Pixelforge\Exceptions\ConnectionFailedException;
use App\Services\Pixelforge\Exceptions\RetryAfterException;
use App\Services\Pixelforge\PixelforgeClient;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

/**
 * Copies the result PNG of a succeeded generation into our storage.
 *
 * Pixelforge's image_url is a temporary signed link, so the copy has to happen
 * before image_url_expires_at. If the link has expired, or answers 403, the
 * generation is fetched once for a fresh link with a later expiry; without one the
 * image is lost, which is logged once and the dead link dropped.
 *
 * Downloads are limited to https links on the configured image hosts (redirects
 * included, each hop checked), capped in size and checked for the PNG signature.
 * Those refusals are logged and not retried. Server errors and connection
 * failures are retried with backoff. The API key is never sent to the link.
 */
class CopyGenerationImageJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    private const string PNG_SIGNATURE = "\x89PNG\r\n\x1a\n";

    private const int MAX_REDIRECTS = 3;

    public int $tries = 5;

    /**
     * @var list<int>
     */
    public array $backoff = [10, 30, 120, 300];

    public int $uniqueFor = 600;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public Generation $generation) {}

    public function uniqueId(): string
    {
        return (string) $this->generation->getKey();
    }

    public function handle(PixelforgeClient $client): void
    {
        $generation = $this->generation->refresh();

        if ($generation->status !== GenerationStatus::Succeeded || $generation->image_url === null || $generation->image_path !== null) {
            return;
        }

        $disk = $this->disk();

        if ($disk === null) {
            return;
        }

        $refreshed = false;

        if ($this->hasExpired($generation)) {
            $refreshed = true;

            if (! $this->refreshLink($client, $generation)) {
                $this->lost($generation);

                return;
            }
        }

        try {
            $body = $this->download((string) $generation->image_url, $generation);
        } catch (LinkRejected $e) {
            if ($refreshed || ! $this->refreshLink($client, $generation)) {
                $this->lost($generation);

                return;
            }

            try {
                $body = $this->download((string) $generation->image_url, $generation);
            } catch (LinkRejected) {
                $this->lost($generation);

                return;
            }
        } catch (ImageRefused $e) {
            Log::error('Generation image refused; not stored.', ['generation_id' => $generation->id, 'reason' => $e->getMessage()]);

            return;
        }

        $path = "generations/{$generation->idempotency_key}.png";

        Storage::disk($disk)->put($path, $body, 'private');

        // Conditional, so a copy that raced this one keeps its path.
        Generation::query()->whereKey($generation->id)->whereNull('image_path')->update(['image_path' => $path]);

        Log::info('Copied generation image.', ['generation_id' => $generation->id, 'image_path' => $path]);
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('Gave up copying generation image.', [
            'generation_id' => $this->generation->id,
            'expires_at' => $this->generation->image_url_expires_at?->toIso8601ZuluString(),
            'exception' => $exception === null ? null : $exception::class,
            'error' => $exception?->getMessage(),
        ]);
    }

    /**
     * Follows redirects by hand so every hop is checked against the host list.
     *
     * @throws LinkRejected the link is expired or Pixelforge answered 403
     * @throws ImageRefused host, size or content is not acceptable; retrying would not help
     * @throws RuntimeException a failure worth retrying
     */
    private function download(string $url, Generation $generation): string
    {
        $max = (int) config('services.pixelforge.image_max_bytes');

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            if (! $this->isAllowedUrl($url)) {
                throw new ImageRefused($hop === 0 ? 'link is not https on an allowed image host' : 'redirect leaves the allowed image hosts');
            }

            $response = $this->get($url, $max);

            if ($response->redirect()) {
                $location = $response->header('Location');

                if ($location === '') {
                    throw new ImageRefused('redirect without a location');
                }

                $url = $this->resolve($url, $location);

                continue;
            }

            if ($response->status() === 403) {
                throw new LinkRejected;
            }

            if (! $response->successful()) {
                throw new RuntimeException("Image link answered with status {$response->status()}.");
            }

            $declared = (int) $response->header('Content-Length');
            $body = $response->body();

            if ($declared > $max || strlen($body) > $max) {
                throw new ImageRefused("image is larger than {$max} bytes");
            }

            if (! str_starts_with($body, self::PNG_SIGNATURE)) {
                throw new ImageRefused('response is not a PNG');
            }

            return $body;
        }

        throw new ImageRefused('too many redirects');
    }

    private function get(string $url, int $max): Response
    {
        $abort = function () use ($max): void {
            throw new ImageRefused("image is larger than {$max} bytes");
        };

        try {
            return Http::timeout(30)
                ->connectTimeout(5)
                ->withoutRedirecting()
                ->withOptions([
                    'on_headers' => fn (ResponseInterface $response) => (int) $response->getHeaderLine('Content-Length') > $max ? $abort() : null,
                    'progress' => fn (int $total, int $downloaded) => $downloaded > $max ? $abort() : null,
                ])
                ->get($url);
        } catch (ConnectionException) {
            // Not chained: the exception carries the signed URL.
            throw new RuntimeException('Could not reach the image link.');
        } catch (RequestException $e) {
            // on_headers and progress aborts arrive wrapped.
            if ($e->getPrevious() instanceof ImageRefused) {
                throw $e->getPrevious();
            }

            throw new RuntimeException('Image download failed.');
        }
    }

    /**
     * Ask Pixelforge for the generation once; take its link only when it expires later.
     */
    private function refreshLink(PixelforgeClient $client, Generation $generation): bool
    {
        if ($generation->pixelforge_id === null) {
            return false;
        }

        try {
            $object = $client->getGenerationObject($generation->pixelforge_id);
            $url = $object->nullableString('image_url');
            $expires = $object->nullableDate('image_url_expires_at');
        } catch (RetryAfterException|ConnectionFailedException) {
            throw new RuntimeException('Could not ask Pixelforge for a fresh image link.');
        } catch (Throwable) {
            return false;
        }

        $current = $generation->image_url_expires_at;

        if ($url === null || $expires === null || $expires->lessThanOrEqualTo(now())
            || ($current !== null && $expires->lessThanOrEqualTo($current) && $current->greaterThan(now()))) {
            return false;
        }

        // An expired or rejected link is replaced by any live one; an unexpired one only by a later one.
        Generation::query()->whereKey($generation->id)->whereNull('image_path')->update([
            'image_url' => $url,
            'image_url_expires_at' => $expires,
        ]);

        $generation->refresh();

        Log::info('Got a fresh generation image link.', ['generation_id' => $generation->id, 'expires_at' => $expires->toIso8601ZuluString()]);

        return true;
    }

    private function lost(Generation $generation): void
    {
        Log::error('Generation image link expired or was refused and no fresh link was available; the image is lost.', [
            'generation_id' => $generation->id,
            'expired_at' => $generation->image_url_expires_at?->toIso8601ZuluString(),
        ]);

        Generation::query()->whereKey($generation->id)->whereNull('image_path')->update(['image_url' => null]);
    }

    private function hasExpired(Generation $generation): bool
    {
        return $generation->image_url_expires_at !== null && $generation->image_url_expires_at->lessThanOrEqualTo(now());
    }

    private function isAllowedUrl(string $url): bool
    {
        $parts = parse_url($url);

        if (($parts['scheme'] ?? null) !== 'https' || ! isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        foreach ($this->allowedHosts() as $host) {
            if (strcasecmp($host, $parts['host']) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function allowedHosts(): array
    {
        /** @var list<string> $hosts */
        $hosts = config('services.pixelforge.image_hosts');

        if ($hosts !== []) {
            return $hosts;
        }

        $base = parse_url((string) config('services.pixelforge.base_url'), PHP_URL_HOST);

        return is_string($base) ? [$base] : [];
    }

    private function resolve(string $current, string $location): string
    {
        if (parse_url($location, PHP_URL_SCHEME) !== null) {
            return $location;
        }

        $parts = parse_url($current);
        $origin = ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '');

        return str_starts_with($location, '/') ? $origin.$location : $origin.rtrim(dirname($parts['path'] ?? '/'), '/').'/'.$location;
    }

    /**
     * The configured private disk, or null (logged) when it must not be used.
     */
    private function disk(): ?string
    {
        $disk = (string) config('filesystems.generation_image_disk');

        if ($disk === 'public' || config("filesystems.disks.{$disk}.visibility") === 'public') {
            Log::critical('Generation images must not be stored on a public disk; not copying.', ['disk' => $disk, 'generation_id' => $this->generation->id]);

            return null;
        }

        return $disk;
    }
}

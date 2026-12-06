<?php

namespace App\Support;

/**
 * The hosts a generation image link may point at: https only, no credentials,
 * host listed in services.pixelforge.image_hosts (the base_url host when empty).
 */
final class ImageHosts
{
    public static function permits(string $url): bool
    {
        $parts = parse_url($url);

        if (($parts['scheme'] ?? null) !== 'https' || ! isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        foreach (self::allowed() as $host) {
            if (strcasecmp($host, $parts['host']) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    public static function allowed(): array
    {
        /** @var list<string> $hosts */
        $hosts = config('services.pixelforge.image_hosts');

        if ($hosts !== []) {
            return $hosts;
        }

        $base = parse_url((string) config('services.pixelforge.base_url'), PHP_URL_HOST);

        return is_string($base) ? [$base] : [];
    }
}

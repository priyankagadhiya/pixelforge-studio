<?php

/**
 * Settings read with env($key, $default) must agree with .env.example. A key that is present
 * but empty is read as an empty string, not as the default, so .env.example carries the real
 * values instead of blanks.
 */
const ENV_DEFAULTS = [
    'BILLING_STARTING_BALANCE' => ['billing', 'starting_balance'],
    'BILLING_DAILY_PURCHASE_CAP' => ['billing', 'purchase.daily_cap'],
    'GENERATION_IMAGE_DISK' => ['filesystems', 'generation_image_disk'],
    'PIXELFORGE_BASE_URL' => ['services', 'pixelforge.base_url'],
    'PIXELFORGE_RECONCILE_STALE_MINUTES' => ['services', 'pixelforge.reconcile.stale_after_minutes'],
];

/**
 * @return array<string, string>
 */
function envExampleValues(): array
{
    $values = [];

    foreach (file(base_path('.env.example'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        if (preg_match('/^([A-Z0-9_]+)=(.*)$/', $line, $match)) {
            $values[$match[1]] = $match[2];
        }
    }

    return $values;
}

/**
 * Loads a config file the way the framework reads it at boot, with one variable set to a
 * value or removed, then puts the environment back.
 *
 * @return array<string, mixed>
 */
function configFileWith(string $file, string $key, ?string $value): array
{
    $before = [$_ENV[$key] ?? null, $_SERVER[$key] ?? null, getenv($key)];

    unset($_ENV[$key], $_SERVER[$key]);
    putenv($key);

    if ($value !== null) {
        $_ENV[$key] = $_SERVER[$key] = $value;
        putenv("{$key}={$value}");
    }

    try {
        return require config_path("{$file}.php");
    } finally {
        unset($_ENV[$key], $_SERVER[$key]);
        putenv($key);

        if ($before[0] !== null) {
            $_ENV[$key] = $before[0];
        }

        if ($before[1] !== null) {
            $_SERVER[$key] = $before[1];
        }

        if ($before[2] !== false) {
            putenv("{$key}={$before[2]}");
        }
    }
}

it('lists every audited key in .env.example with a real value', function (string $key) {
    expect(envExampleValues())->toHaveKey($key)
        ->and(envExampleValues()[$key])->not->toBe('');
})->with([...array_keys(ENV_DEFAULTS), 'PIXELFORGE_IMAGE_HOSTS']);

it('has the same default in the config as in .env.example', function (string $key, string $file, string $path) {
    $default = data_get(configFileWith($file, $key, null), $path);

    expect((string) $default)->toBe(envExampleValues()[$key]);
})->with(collect(ENV_DEFAULTS)->map(fn (array $where, string $key) => [$key, ...$where])->all());

it('uses the value when the key is set', function (string $key, string $file, string $path) {
    $set = $key === 'PIXELFORGE_RECONCILE_STALE_MINUTES' ? '9' : 'custom-value';

    expect((string) data_get(configFileWith($file, $key, $set), $path))->toBe($set);
})->with(collect(ENV_DEFAULTS)->map(fn (array $where, string $key) => [$key, ...$where])->all());

it('reads the image hosts from .env.example as the Pixelforge host', function () {
    $hosts = data_get(configFileWith('services', 'PIXELFORGE_IMAGE_HOSTS', envExampleValues()['PIXELFORGE_IMAGE_HOSTS']), 'pixelforge.image_hosts');

    expect($hosts)->toBe(['pixelforge.promptedit.dev']);
});

it('does not use a ?: fallback after a single env() call', function () {
    // A chain to another env() is fine: it picks between two variables, it is not a default.
    foreach (glob(config_path('*.php')) as $file) {
        preg_match_all('/env\(\'[A-Z0-9_]+\'\)\s*\?:\s*+(?!env\()/', (string) file_get_contents($file), $matches);

        expect($matches[0])->toBe([], basename($file));
    }
});

it('leaves the environment as it found it', function () {
    // A .env may or may not define the key, so compare with what was there before.
    $before = [$_ENV['BILLING_STARTING_BALANCE'] ?? null, $_SERVER['BILLING_STARTING_BALANCE'] ?? null, getenv('BILLING_STARTING_BALANCE')];

    configFileWith('billing', 'BILLING_STARTING_BALANCE', '9.99');

    expect([$_ENV['BILLING_STARTING_BALANCE'] ?? null, $_SERVER['BILLING_STARTING_BALANCE'] ?? null, getenv('BILLING_STARTING_BALANCE')])->toBe($before);
});

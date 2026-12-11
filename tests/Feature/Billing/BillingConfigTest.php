<?php

/**
 * Loads config/billing.php afresh with the given environment value, the way the framework
 * reads it at boot, then restores the environment.
 */
function billingConfigWith(string $key, ?string $value): array
{
    $before = [$_ENV[$key] ?? null, $_SERVER[$key] ?? null];

    if ($value === null) {
        unset($_ENV[$key], $_SERVER[$key]);
    } else {
        $_ENV[$key] = $_SERVER[$key] = $value;
    }

    try {
        return require config_path('billing.php');
    } finally {
        foreach ([&$_ENV, &$_SERVER] as $i => &$bag) {
            $before[$i] === null ? $bag = array_diff_key($bag, [$key => 1]) : $bag[$key] = $before[$i];
        }
    }
}

it('falls back to the default when the starting balance is blank, as in .env.example', function (?string $value) {
    expect(billingConfigWith('BILLING_STARTING_BALANCE', $value)['starting_balance'])->toBe('0.10');
})->with(['empty' => '', 'unset' => null]);

it('falls back to the default when the daily purchase cap is blank', function (?string $value) {
    expect(billingConfigWith('BILLING_DAILY_PURCHASE_CAP', $value)['purchase']['daily_cap'])->toBe('0.50');
})->with(['empty' => '', 'unset' => null]);

it('uses a value that is set', function () {
    expect(billingConfigWith('BILLING_STARTING_BALANCE', '0.25')['starting_balance'])->toBe('0.25')
        ->and(billingConfigWith('BILLING_DAILY_PURCHASE_CAP', '1.00')['purchase']['daily_cap'])->toBe('1.00');
});

it('leaves the environment as it found it', function () {
    billingConfigWith('BILLING_STARTING_BALANCE', '9.99');

    expect($_ENV['BILLING_STARTING_BALANCE'] ?? null)->toBeNull();
});

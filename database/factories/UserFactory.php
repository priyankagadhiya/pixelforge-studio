<?php

namespace Database\Factories;

use App\Billing\BillingSettings;
use App\Billing\Ledger;
use App\Models\User;
use App\Support\Money;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Whether created users get the starting credit, like a registered account.
     */
    private bool $credited = true;

    /**
     * Created users get the starting credit like a registered account, unless withoutCredit().
     * Done here, not in configure(), so it sees the final state of the factory.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function create($attributes = [], ?Model $parent = null)
    {
        $created = parent::create($attributes, $parent);

        if ($this->credited) {
            foreach (Collection::wrap($created) as $user) {
                app(Ledger::class)->grant($user, app(BillingSettings::class)->startingBalance(), "signup-grant:{$user->id}");
            }
        }

        return $created;
    }

    /**
     * A user with no credit at all: no starting grant, balance zero.
     */
    public function withoutCredit(): static
    {
        $factory = $this->newInstance();
        $factory->credited = false;

        return $factory;
    }

    /**
     * Extra credit on top of whatever the user starts with.
     */
    public function withCredit(string $dollars): static
    {
        return $this->afterCreating(function (User $user) use ($dollars): void {
            app(Ledger::class)->grant($user, Money::fromDecimal($dollars), "test-credit:{$user->id}");
        });
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    protected function newInstance(array $arguments = [])
    {
        $factory = parent::newInstance($arguments);
        $factory->credited = $this->credited;

        return $factory;
    }

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ];
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }

    /**
     * Indicate that the model has two-factor authentication configured.
     */
    public function withTwoFactor(): static
    {
        return $this->state(fn (array $attributes) => [
            'two_factor_secret' => encrypt('secret'),
            'two_factor_recovery_codes' => encrypt(json_encode(['recovery-code-1'])),
            'two_factor_confirmed_at' => now(),
        ]);
    }
}

<?php

namespace App\Providers;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureRateLimiting();

        Gate::define('view-admin-report', fn (User $user): bool => $user->is_admin === true);
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }

    /**
     * Per-user limit on generation submissions, kept under Pixelforge's
     * 60 requests per minute for the whole account.
     *
     * The webhook limit is per IP and generous: it only stops floods, since a
     * burst of real deliveries (retries, duplicates) must never be turned away.
     */
    protected function configureRateLimiting(): void
    {
        RateLimiter::for('generations', fn (Request $request): Limit => Limit::perMinute(10)
            ->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));

        // Fake purchases hand out credit that is spent on a real Pixelforge account.
        RateLimiter::for('credit-purchases', fn (Request $request): Limit => Limit::perMinute((int) config('billing.purchase.per_minute'))
            ->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));

        RateLimiter::for('pixelforge-webhooks', fn (Request $request): Limit => Limit::perMinute(600)
            ->by((string) $request->ip()));
    }
}

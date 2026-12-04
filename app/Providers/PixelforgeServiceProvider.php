<?php

namespace App\Providers;

use App\Services\Pixelforge\PixelforgeClient;
use Illuminate\Support\ServiceProvider;

class PixelforgeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(PixelforgeClient::class, fn (): PixelforgeClient => new PixelforgeClient(
            baseUrl: (string) config('services.pixelforge.base_url'),
            apiKey: (string) config('services.pixelforge.api_key'),
            timeout: (int) config('services.pixelforge.timeout'),
            connectTimeout: (int) config('services.pixelforge.connect_timeout'),
        ));
    }
}

<?php

declare(strict_types=1);

namespace App\Providers;

use App\Clients\GeminiClient;
use Illuminate\Support\ServiceProvider;

final class GeminiServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap services.
     */
    public function boot(): void
    {
        //
    }

    /**
     * Register services.
     */
    public function register(): void
    {
        $this->app->singleton(GeminiClient::class, fn (): GeminiClient => new GeminiClient);
    }
}

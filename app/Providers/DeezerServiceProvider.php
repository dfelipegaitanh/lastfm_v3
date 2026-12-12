<?php

declare(strict_types=1);

namespace App\Providers;

use App\Clients\DeezerClient;
use Illuminate\Support\ServiceProvider;

final class DeezerServiceProvider extends ServiceProvider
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
        $this->app->singleton(DeezerClient::class, fn (): DeezerClient => new DeezerClient);
    }
}

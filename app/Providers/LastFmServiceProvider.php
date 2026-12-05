<?php

declare(strict_types=1);

namespace App\Providers;

use App\Clients\LastFmClient;
use Illuminate\Support\ServiceProvider;

final class LastFmServiceProvider extends ServiceProvider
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
        $this->app->singleton(LastFmClient::class, function (): LastFmClient {
            return new LastFmClient;
        });
    }
}

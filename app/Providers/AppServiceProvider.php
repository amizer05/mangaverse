<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // T2/T3: one configured instance of the safe image downloader.
        $this->app->singleton(\App\Services\SafeImageDownloader::class, fn () => new \App\Services\SafeImageDownloader(
            config('images.remote.allowed_hosts', []),
            (int) config('images.remote.max_bytes', 5 * 1024 * 1024),
            (int) config('images.remote.timeout', 10),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}

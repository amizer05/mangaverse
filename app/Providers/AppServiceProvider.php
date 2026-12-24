<?php

namespace App\Providers;

use App\Services\SecurityLog;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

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
        RateLimiter::for('api-login', fn (Request $request) => Limit::perMinute(5)->by($request->ip())
            ->response(function (Request $request, array $headers) {
                event(new Lockout($request));

                return response()->json(['message' => 'Too many login attempts. Please try again later.'], 429, $headers);
            }));

        // Attempted emails are cut off so a client cannot flood the log with one request.
        $email = fn ($value) => is_string($value) ? Str::limit($value, 100) : null;

        Event::listen(fn (Login $event) => SecurityLog::write('auth.login', ['user_id' => $event->user->getAuthIdentifier()]));
        Event::listen(fn (Failed $event) => SecurityLog::write('auth.failed', ['email' => $email($event->credentials['email'] ?? null)]));
        Event::listen(fn (Lockout $event) => SecurityLog::write('auth.lockout', ['email' => $email($event->request->input('email'))]));
    }
}

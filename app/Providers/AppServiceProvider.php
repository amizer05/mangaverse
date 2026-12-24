<?php

namespace App\Providers;

use App\Services\SecurityLog;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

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
        // Attempted emails are cut off so a client cannot flood the log with one request.
        $email = fn ($value) => is_string($value) ? Str::limit($value, 100) : null;

        Event::listen(fn (Login $event) => SecurityLog::write('auth.login', ['user_id' => $event->user->getAuthIdentifier()]));
        Event::listen(fn (Failed $event) => SecurityLog::write('auth.failed', ['email' => $email($event->credentials['email'] ?? null)]));
        Event::listen(fn (Lockout $event) => SecurityLog::write('auth.lockout', ['email' => $email($event->request->input('email'))]));
    }
}

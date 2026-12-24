<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;

class SecurityLog
{
    /**
     * Write a security event. Never pass passwords or tokens in the context.
     */
    public static function write(string $event, array $context = []): void
    {
        Log::channel('security')->info($event, $context + [
            'actor_id' => auth()->id(),
            'ip' => request()->ip(),
        ]);
    }
}

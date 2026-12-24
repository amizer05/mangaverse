<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * T13: security headers on every web and API response.
 *
 * Content-Security-Policy notes (why some sources are allowed):
 * - 'unsafe-inline' (scripts): the views still contain inline <script>
 *   blocks and about 60 inline event handlers (onclick, onerror, ...).
 *   Removing it needs a refactor of the views (nonces, no inline handlers).
 * - 'unsafe-eval' (scripts): Alpine.js (standard build) compiles its
 *   x-data / @click expressions with the Function constructor.
 * - https://cdn.jsdelivr.net: layouts/public.blade.php loads Alpine from it.
 * - https://fonts.bunny.net: web fonts (CSS + font files).
 * - img-src: own images, data:/blob: previews, ui-avatars.com (default
 *   profile pictures) and the image hosts from config/images.php (covers
 *   shown by the admin manga search).
 * Even with these exceptions the policy blocks scripts, frames, plugins,
 * form targets and connections to any other origin, and <base> injection.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $headers = [
            'Content-Security-Policy' => $this->contentSecurityPolicy(),
            'X-Frame-Options' => 'DENY',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=(), usb=()',
            'Cross-Origin-Opener-Policy' => 'same-origin',
        ];

        // HSTS only over HTTPS in production, so local http:// keeps working.
        if ($request->isSecure() && app()->isProduction()) {
            $headers['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
        }

        foreach ($headers as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        // Do not advertise the PHP version (added by PHP itself when expose_php is on).
        $response->headers->remove('X-Powered-By');
        if (! headers_sent()) {
            header_remove('X-Powered-By');
        }

        return $response;
    }

    private function contentSecurityPolicy(): string
    {
        $imageHosts = array_map(fn ($host) => "https://{$host}", config('images.remote.allowed_hosts', []));

        $script = ["'self'", "'unsafe-inline'", "'unsafe-eval'", 'https://cdn.jsdelivr.net'];
        $style = ["'self'", "'unsafe-inline'", 'https://fonts.bunny.net'];
        $connect = ["'self'"];

        // Local development with `npm run dev`: allow the Vite dev server.
        if (app()->environment('local') && Vite::isRunningHot()) {
            $hot = rtrim((string) @file_get_contents(Vite::hotFile()));
            $ws = preg_replace('#^http#', 'ws', $hot);
            array_push($script, $hot);
            array_push($style, $hot);
            array_push($connect, $hot, $ws);
        }

        $directives = [
            'default-src' => ["'self'"],
            'script-src' => $script,
            'style-src' => $style,
            // ui-avatars.com: default profile pictures (users/show, public layout)
            'img-src' => array_merge(["'self'", 'data:', 'blob:', 'https://ui-avatars.com'], $imageHosts),
            'font-src' => ["'self'", 'data:', 'https://fonts.bunny.net'],
            'connect-src' => $connect,
            'object-src' => ["'none'"],
            'base-uri' => ["'self'"],
            'form-action' => ["'self'"],
            'frame-ancestors' => ["'none'"],
        ];

        return implode('; ', array_map(
            fn ($name, $sources) => $name.' '.implode(' ', array_unique($sources)),
            array_keys($directives),
            $directives
        ));
    }
}

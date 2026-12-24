<?php

namespace Tests\Feature\Security;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * T13 - Information disclosure: debug enabled by default in .env.example
 * and no security headers (CSP, X-Frame-Options, X-Content-Type-Options).
 */
class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('urls')]
    public function test_security_headers_are_present(string $method, string $url, array $headers): void
    {
        $response = $this->call($method, $url, [], [], [], $headers);

        $response->assertHeader('X-Frame-Options', 'DENY');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->assertHeader('Permissions-Policy');
        $response->assertHeader('Content-Security-Policy');
        $response->assertHeaderMissing('X-Powered-By');
    }

    public static function urls(): array
    {
        $json = ['HTTP_ACCEPT' => 'application/json'];

        return [
            'login page' => ['GET', '/login', []],
            'news page' => ['GET', '/news', []],
            'api' => ['GET', '/api/v1/news', $json],
            'api 404' => ['GET', '/api/v1/does-not-exist', $json],
            'web 404' => ['GET', '/does-not-exist', []],
            'redirect' => ['GET', '/dashboard', []],
        ];
    }

    public function test_csp_blocks_framing_plugins_base_and_foreign_sources(): void
    {
        $csp = $this->get('/login')->headers->get('Content-Security-Policy');
        $directives = collect(explode(';', $csp))
            ->mapWithKeys(fn ($d) => [strtok(trim($d), ' ') => trim($d)]);

        $this->assertSame("default-src 'self'", $directives['default-src']);
        $this->assertStringNotContainsString('https:', $directives['script-src']); // no scripts from other sites
        $this->assertSame("frame-ancestors 'none'", $directives['frame-ancestors']);
        $this->assertSame("object-src 'none'", $directives['object-src']);
        $this->assertSame("base-uri 'self'", $directives['base-uri']);
        $this->assertSame("form-action 'self'", $directives['form-action']);
        $this->assertSame("connect-src 'self'", $directives['connect-src']);

        // No wildcard or plain-http sources anywhere.
        $this->assertDoesNotMatchRegularExpression('/(\s|^)(\*|https?:|http:\/\/)(\s|;|$)/', $csp);
        $this->assertStringNotContainsString('http://', $csp);
    }

    public function test_hsts_only_in_production_over_https(): void
    {
        $this->get('https://localhost/login')->assertHeaderMissing('Strict-Transport-Security'); // testing env

        $this->app['env'] = 'production';
        $this->get('http://localhost/login')->assertHeaderMissing('Strict-Transport-Security');
        $this->get('https://localhost/login')->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    }

    public function test_errors_do_not_leak_details_when_debug_is_off(): void
    {
        config(['app.debug' => false]);

        $response = $this->getJson('/api/v1/does-not-exist')->assertNotFound();

        $this->assertSame(['message'], array_keys($response->json()));
        $response->assertDontSee('vendor/laravel');
    }

    public function test_env_example_has_safe_defaults(): void
    {
        $env = file_get_contents(base_path('.env.example'));

        $this->assertMatchesRegularExpression('/^APP_DEBUG=false$/m', $env);
        $this->assertMatchesRegularExpression('/^APP_ENV=production$/m', $env);
        $this->assertMatchesRegularExpression('/^SESSION_ENCRYPT=true$/m', $env);
        $this->assertDoesNotMatchRegularExpression('/^APP_DEBUG=true$/m', $env);
    }

    public function test_session_cookie_is_secure_by_default_on_https(): void
    {
        $this->assertTrue($this->sessionConfigWith('https://mangaverse.example')['secure']);
        $this->assertFalse($this->sessionConfigWith('http://localhost')['secure']);
        $this->assertNull($this->sessionConfigWith('https://mangaverse.example')['domain']);
    }

    /** Load config/session.php again with another APP_URL. */
    private function sessionConfigWith(string $appUrl): array
    {
        $backup = [$_ENV, $_SERVER];
        unset($_ENV['SESSION_SECURE_COOKIE'], $_SERVER['SESSION_SECURE_COOKIE'], $_ENV['SESSION_DOMAIN'], $_SERVER['SESSION_DOMAIN']);
        $_ENV['APP_URL'] = $_SERVER['APP_URL'] = $appUrl;

        try {
            return require config_path('session.php');
        } finally {
            [$_ENV, $_SERVER] = $backup;
        }
    }
}

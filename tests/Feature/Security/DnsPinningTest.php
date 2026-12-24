<?php

namespace Tests\Feature\Security;

use App\Exceptions\UnsafeImageException;
use App\Services\SafeImageDownloader;
use Tests\TestCase;

/**
 * T3 - DNS rebinding: the connection must go to exactly the IP address that
 * was checked, not to a second DNS answer.
 *
 * This test uses the REAL curl transport. The host ends in ".invalid",
 * which never exists in real DNS (RFC 2606). The "checked" answer is
 * 127.0.0.1. If curl did its own DNS lookup it would fail with
 * CURLE_COULDNT_RESOLVE_HOST (6). Any other result (connection refused,
 * TLS error) proves that curl went to the pinned, checked IP.
 */
class DnsPinningTest extends TestCase
{
    public function test_curl_connects_to_the_checked_ip_and_not_to_its_own_dns_answer(): void
    {
        $downloader = new class(['pinning-test.invalid'], 1024, 3) extends SafeImageDownloader
        {
            protected function resolve(string $host): array
            {
                return ['127.0.0.1'];
            }

            // Allow loopback only in this test, to observe the connection.
            protected function isPublicIp(string $ip): bool
            {
                return true;
            }
        };

        try {
            $downloader->download('https://pinning-test.invalid/image.png');
        } catch (UnsafeImageException) {
            // Expected: nothing valid is served there (refused / TLS error).
        }

        $this->assertNotNull($downloader->lastCurlErrno, 'curl must have been called');
        $this->assertNotSame(
            CURLE_COULDNT_RESOLVE_HOST,
            $downloader->lastCurlErrno,
            'curl did its own DNS lookup: the checked IP was not used (DNS rebinding possible).'
        );
    }

    public function test_without_a_checked_ip_nothing_is_contacted(): void
    {
        $downloader = new class(['pinning-test.invalid'], 1024, 3) extends SafeImageDownloader
        {
            protected function resolve(string $host): array
            {
                return []; // DNS gives no answer
            }
        };

        try {
            $downloader->download('https://pinning-test.invalid/image.png');
            $this->fail('Download should have been refused.');
        } catch (UnsafeImageException $e) {
            $this->assertStringContainsString('could not be resolved', $e->getMessage());
        }

        $this->assertNull($downloader->lastCurlErrno, 'curl must not be called');
    }
}

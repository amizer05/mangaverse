<?php

namespace App\Services;

use App\Exceptions\UnsafeImageException;
use finfo;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The single place where the application downloads an image from a URL.
 *
 * T2 (Elevation of privilege): only real JPEG, PNG and WebP images are
 * accepted, and the file extension is chosen from the detected content,
 * never from the URL. A file named ".php" can therefore not be stored.
 *
 * T3 (Information disclosure, SSRF): the server only connects to
 * - https:// URLs (no file://, gopher://, ftp://, http://), port 443,
 *   without user:password in the URL;
 * - hosts on an allow-list (config/images.php);
 * - public IP addresses: a host that resolves to a private, loopback,
 *   link-local (169.254.x.x) or reserved address is refused;
 * - the IP that was checked: curl is pinned to it (CURLOPT_RESOLVE), so a
 *   second DNS answer cannot point the request somewhere else;
 * and it never follows redirects, stops after a timeout and refuses
 * responses larger than the maximum size.
 */
class SafeImageDownloader
{
    /** Allowed image types: PHP image type => [MIME type, extension]. */
    private const TYPES = [
        IMAGETYPE_JPEG => ['image/jpeg', 'jpg'],
        IMAGETYPE_PNG => ['image/png', 'png'],
        IMAGETYPE_WEBP => ['image/webp', 'webp'],
    ];

    /**
     * @param  string[]  $allowedHosts  exact, lower-case host names
     */
    public function __construct(
        private array $allowedHosts,
        private int $maxBytes = 5 * 1024 * 1024,
        private int $timeout = 10,
    ) {
    }

    /**
     * curl error number of the last fetch (0 = no error). Used by the DNS
     * pinning test: CURLE_COULDNT_RESOLVE_HOST (6) would mean that curl did
     * its own DNS lookup instead of using the checked IP.
     */
    public ?int $lastCurlErrno = null;

    /**
     * Download an image and store it on the public disk.
     *
     * @return string the stored path, e.g. "news-images/<uuid>.png"
     */
    public function storePublic(string $url, string $directory, ?string $basename = null): string
    {
        $image = $this->download($url);

        $basename = preg_replace('/[^A-Za-z0-9_-]/', '', $basename ?? '') ?: (string) Str::uuid();
        $path = trim($directory, '/').'/'.$basename.'.'.$image['extension'];

        Storage::disk('public')->put($path, $image['content']);

        return $path;
    }

    /**
     * @return array{content: string, mime: string, extension: string}
     */
    public function download(string $url): array
    {
        [$host, $ip] = $this->checkUrl($url);

        [$status, $content] = $this->fetch($url, $host, $ip);

        if ($status !== 200) {
            // 3xx is refused too: redirects are never followed.
            throw new UnsafeImageException("The image URL must return the image directly (got HTTP {$status}).");
        }

        if (strlen($content) > $this->maxBytes) {
            throw new UnsafeImageException('The image is larger than the allowed maximum size.');
        }

        return $this->checkImage($content);
    }

    /**
     * Check scheme, credentials, port, host allow-list and resolved IPs.
     *
     * @return array{0: string, 1: string} [host, checked public IP]
     */
    public function checkUrl(string $url): array
    {
        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            throw new UnsafeImageException('The image URL is not valid.');
        }

        if (strtolower($parts['scheme']) !== 'https') {
            throw new UnsafeImageException('Only https:// image URLs are allowed.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new UnsafeImageException('Image URLs with a user name or password are not allowed.');
        }

        if (isset($parts['port']) && (int) $parts['port'] !== 443) {
            throw new UnsafeImageException('Image URLs must use the default HTTPS port.');
        }

        $host = strtolower(rtrim($parts['host'], '.'));

        if (! in_array($host, $this->allowedHosts, true)) {
            throw new UnsafeImageException('This image host is not allowed.');
        }

        $ips = $this->resolve($host);

        if ($ips === []) {
            throw new UnsafeImageException('The image host could not be resolved.');
        }

        foreach ($ips as $ip) {
            if (! $this->isPublicIp($ip)) {
                throw new UnsafeImageException('The image host points to an internal address.');
            }
        }

        return [$host, $ips[0]];
    }

    /**
     * Check that the bytes are really a JPEG, PNG or WebP image and pick
     * the extension from the content.
     *
     * @return array{content: string, mime: string, extension: string}
     */
    public function checkImage(string $content): array
    {
        $info = $content === '' ? false : @getimagesizefromstring($content);
        $mime = $content === '' ? '' : (new finfo(FILEINFO_MIME_TYPE))->buffer($content);

        // Both checks must agree: the image header (getimagesize) and the
        // magic bytes (finfo).
        if ($info === false || ! isset(self::TYPES[$info[2]]) || $mime !== self::TYPES[$info[2]][0]) {
            throw new UnsafeImageException('Only real JPG, PNG or WebP images are allowed.');
        }

        [$mime, $extension] = self::TYPES[$info[2]];

        return ['content' => $content, 'mime' => $mime, 'extension' => $extension];
    }

    /**
     * Public (globally routable) IPv4 address only. FILTER_FLAG_GLOBAL_RANGE
     * rejects 127/8, 10/8, 172.16/12, 192.168/16, 169.254/16, 100.64/10,
     * 0/8 and other reserved ranges.
     */
    protected function isPublicIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE) !== false;
    }

    /**
     * IPv4 addresses of the host. The connection is pinned to IPv4.
     *
     * @return string[]
     */
    protected function resolve(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }

        return gethostbynamel($host) ?: [];
    }

    /**
     * Download over HTTPS, connected to the already checked IP address.
     *
     * @return array{0: int, 1: string} [HTTP status, body]
     */
    protected function fetch(string $url, string $host, string $ip): array
    {
        $body = '';
        $tooLarge = false;
        $maxBytes = $this->maxBytes;

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RESOLVE => ["{$host}:443:{$ip}"],   // no second DNS lookup
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,           // never follow redirects
            CURLOPT_CONNECTTIMEOUT => $this->timeout,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_NOPROXY => '*',
            CURLOPT_USERAGENT => 'MangaVerse-ImageFetcher/1.0',
            CURLOPT_WRITEFUNCTION => function ($ch, string $chunk) use (&$body, &$tooLarge, $maxBytes): int {
                if (strlen($body) + strlen($chunk) > $maxBytes) {
                    $tooLarge = true;

                    return 0; // abort the transfer
                }
                $body .= $chunk;

                return strlen($chunk);
            },
        ]);

        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $this->lastCurlErrno = curl_errno($ch);

        if ($tooLarge) {
            throw new UnsafeImageException('The image is larger than the allowed maximum size.');
        }

        if ($ok === false) {
            throw new UnsafeImageException('The image could not be downloaded.');
        }

        return [$status, $body];
    }
}

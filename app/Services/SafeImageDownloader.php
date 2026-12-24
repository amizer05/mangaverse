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
     * Download an image and store it on the public disk.
     *
     * @return string the stored path, e.g. "news-images/news-<uuid>.png"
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
        return $this->checkImage($this->fetch($url));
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
     * Download the raw bytes.
     */
    protected function fetch(string $url): string
    {
        $content = @file_get_contents($url);

        if ($content === false) {
            throw new UnsafeImageException('The image could not be downloaded.');
        }

        return $content;
    }
}

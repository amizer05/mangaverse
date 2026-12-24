<?php

/*
|--------------------------------------------------------------------------
| Remote image downloads (App\Services\SafeImageDownloader)
|--------------------------------------------------------------------------
|
| Security (T3, SSRF): the server only downloads images over HTTPS from the
| hosts listed here. Add a host only if you trust it to serve images.
|
*/

return [
    'remote' => [
        // Comma-separated list, exact host names (no wildcards).
        'allowed_hosts' => array_values(array_filter(array_map(
            fn ($host) => strtolower(trim($host)),
            explode(',', (string) env('IMAGE_ALLOWED_HOSTS', 'cdn.myanimelist.net,uploads.mangadex.org,media.kitsu.app,media.kitsu.io'))
        ))),

        // Maximum download size in bytes (default 5 MB, same as file uploads).
        'max_bytes' => (int) env('IMAGE_MAX_BYTES', 5 * 1024 * 1024),

        // Connect + transfer timeout in seconds.
        'timeout' => (int) env('IMAGE_DOWNLOAD_TIMEOUT', 10),
    ],
];

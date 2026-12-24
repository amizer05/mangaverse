<?php

namespace Tests\Feature\Security\Support;

use App\Services\SafeImageDownloader;

/**
 * SafeImageDownloader without real network access: tests decide what
 * the "server" returns. All security checks of the parent still run.
 */
class FakeTransportDownloader extends SafeImageDownloader
{
    /** Bytes returned by fetch(). */
    public string $body = '';

    /** URLs that actually reached the transport. */
    public array $fetched = [];

    public function __construct()
    {
    }

    protected function fetch(string $url): string
    {
        $this->fetched[] = $url;

        return $this->body;
    }
}

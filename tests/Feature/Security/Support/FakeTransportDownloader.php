<?php

namespace Tests\Feature\Security\Support;

use App\Services\SafeImageDownloader;

/**
 * SafeImageDownloader without real network access: tests decide what DNS
 * and the "server" return. All security checks of the parent still run.
 */
class FakeTransportDownloader extends SafeImageDownloader
{
    /** host => list of IPs returned by "DNS". */
    public array $dns = ['cdn.myanimelist.net' => ['93.184.216.34']];

    public int $status = 200;

    /** Bytes returned by the "server". */
    public string $body = '';

    /** Requests that actually reached the transport: [url, host, ip]. */
    public array $fetched = [];

    public function __construct(array $allowedHosts = ['cdn.myanimelist.net'], int $maxBytes = 5 * 1024 * 1024)
    {
        parent::__construct($allowedHosts, $maxBytes, 5);
    }

    protected function resolve(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }

        return $this->dns[$host] ?? [];
    }

    protected function fetch(string $url, string $host, string $ip): array
    {
        $this->fetched[] = [$url, $host, $ip];

        return [$this->status, $this->body];
    }
}

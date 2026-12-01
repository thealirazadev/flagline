<?php

declare(strict_types=1);

namespace Flagline\Http;

/**
 * The one network operation the SDK needs. The default is StreamTransport (no extensions
 * beyond what PHP ships); pass your own to reuse an HTTP client, a proxy, or in tests.
 */
interface Transport
{
    /**
     * @param  array<string, string>  $headers
     *
     * @throws TransportException when no HTTP response was received (DNS, connect, timeout, TLS)
     */
    public function get(string $url, array $headers, float $timeoutSeconds): Response;
}

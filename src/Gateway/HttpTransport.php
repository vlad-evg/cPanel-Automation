<?php

declare(strict_types=1);

namespace SslPlugin\Gateway;

/** The one place a request leaves the server; tests replace it with a recorded answer */
interface HttpTransport
{
    /**
     * @param string[] $headers "Name: value" lines
     * @throws TransportException when no HTTP answer arrived (DNS, TLS, timeout)
     */
    public function send(string $method, string $url, array $headers, ?string $body, int $timeout): HttpResponse;
}

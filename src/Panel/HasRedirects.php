<?php

declare(strict_types=1);

namespace SslPlugin\Panel;

/**
 * A panel whose websites have an HTTP-to-HTTPS redirect switch the certificate page can offer.
 */
interface HasRedirects
{
    public function redirects(): Redirects;
}

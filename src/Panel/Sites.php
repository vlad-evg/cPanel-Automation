<?php

declare(strict_types=1);

namespace SslPlugin\Panel;

/**
 * The certificates the panel's web server uses for each website.
 */
interface Sites
{
    /** What the website uses now (certificate, key and chain to put back, plus its fingerprint), or null. */
    public function current(string $domain): ?array;

    /** SHA-256 fingerprint of the certificate the website uses now, '' when none. */
    public function fingerprint(string $domain): string;

    /** @throws PanelException */
    public function install(string $domain, string $certificate, string $key, string $chain): void;

    /** Puts back what current() returned. */
    public function restore(string $domain, array $previous): bool;
}

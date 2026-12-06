<?php

declare(strict_types=1);

namespace SslPlugin\Panel;

/**
 * The websites of the account (cPanel) or subscription (Plesk) the code is working for. An adapter must
 * never return a domain the current owner has no right to.
 */
interface Domains
{
    /** @return array<int,array<string,mixed>> */
    public function all(): array;

    /** @return string[] */
    public function names(): array;

    /** The website a certificate name belongs to, or null when it is not one of the owner's. */
    public function owner(string $certificateName): ?array;

    public function contactEmail(): string;
}

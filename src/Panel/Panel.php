<?php

declare(strict_types=1);

namespace SslPlugin\Panel;

/**
 * Everything the shared core needs from a hosting panel, for ONE owner (a cPanel account, a Plesk customer).
 * A panel adapter builds this for the logged-in user or for the owner a background run is working for.
 */
interface Panel
{
    /** @param string $label name the panel shows next to keys the plugin creates, '' for the default */
    public function keys(string $label = ''): Keys;

    public function domains(): Domains;

    public function sites(): Sites;

    public function proofFiles(): ProofFiles;

    public function proofZones(): ProofZones;
}

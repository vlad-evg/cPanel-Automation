<?php

declare(strict_types=1);

namespace SslPlugin\Panel;

/**
 * The panel's own switch that sends visitors from http:// to https:// for a website. Optional: a panel offers it by
 * implementing HasRedirects. The plugin never switches it by itself; the customer does, per website.
 */
interface Redirects
{
    /** The server can redirect websites of this owner at all (the web server set-up allows it). */
    public function available(): bool;

    /**
     * @param string[] $domains websites of this owner
     * @return array<string,bool> per website: redirect on or off
     */
    public function states(array $domains): array;

    /** @throws PanelException when the panel refuses */
    public function set(string $domain, bool $on): void;
}

<?php

declare(strict_types=1);

namespace SslPlugin\Cpanel;

/**
 * Kept for the cPanel page file: the look itself is the same in every panel and lives in SslPlugin\Panel\WebLook.
 */
final class WebLook
{
    public static function fetch(string $url): ?string
    {
        return \SslPlugin\Panel\WebLook::fetch($url);
    }
}

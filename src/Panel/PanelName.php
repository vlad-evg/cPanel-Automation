<?php

declare(strict_types=1);

namespace SslPlugin\Panel;

/**
 * The name of the hosting panel as customers know it, for messages written by the shared core.
 * Set once by the panel's bootstrap; cPanel is the default because the core started there.
 */
final class PanelName
{
    private static string $name = 'cPanel';
    private static string $keyPlace = 'under SSL/TLS → Private Keys';

    public static function set(string $name): void
    {
        self::$name = $name;
    }

    public static function get(): string
    {
        return self::$name;
    }

    /** Where a customer finds private keys in the panel, e.g. "under SSL/TLS → Private Keys". */
    public static function keyPlace(): string
    {
        return self::$keyPlace;
    }

    public static function setKeyPlace(string $place): void
    {
        self::$keyPlace = $place;
    }

    /** For reference codes shown next to an error, e.g. "CPANEL · <trace>". */
    public static function tag(): string
    {
        return strtoupper(self::$name);
    }
}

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

    public static function set(string $name): void
    {
        self::$name = $name;
    }

    public static function get(): string
    {
        return self::$name;
    }

    /** For reference codes shown next to an error, e.g. "CPANEL · <trace>". */
    public static function tag(): string
    {
        return strtoupper(self::$name);
    }
}

<?php

declare(strict_types=1);

namespace SslPlugin;

final class Version
{
    /** The installed version, read from the VERSION file next to src/ */
    public static function current(): string
    {
        $file = dirname(__DIR__) . '/VERSION';

        return is_file($file) ? trim((string)file_get_contents($file)) : 'unknown';
    }
}

<?php

declare(strict_types=1);

namespace SslPlugin\Panel;

/**
 * Where the certificate authority looks for a proof. Panel-independent.
 */
final class ProofNames
{
    public const FOLDER = '.well-known/pki-validation';

    public static function url(string $name, string $fileName): string
    {
        return 'http://' . $name . '/' . self::FOLDER . '/' . $fileName;
    }

    public static function safeName(string $fileName): bool
    {
        return (bool)preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/', $fileName) && !str_contains($fileName, '..');
    }

    /** The full record name for a host the Gateway reported ("_abc", "_abc.example.com", "@" or ""). */
    public static function fullHost(string $host, string $name): string
    {
        $host = self::plain($host);
        $name = self::plain(str_starts_with($name, '*.') ? substr($name, 2) : $name);
        if ($host === '' || $host === '@') {
            return $name;
        }

        return $host === $name || str_ends_with($host, '.' . $name) ? $host : $host . '.' . $name;
    }

    private static function plain(string $name): string
    {
        return rtrim(strtolower(trim($name)), '.');
    }
}

<?php

declare(strict_types=1);

namespace SslPlugin\Panel;

/**
 * Domain names as typed by a customer. Panel-independent.
 */
final class Names
{
    /**
     * Lower-cased, checked list of names for a request: host names and wildcards only.
     *
     * @param string[] $names
     * @return string[]
     */
    public static function clean(array $names): array
    {
        $clean = [];
        foreach ($names as $name) {
            $name = strtolower(trim((string)$name));
            if ($name === '') {
                continue;
            }
            $host = str_starts_with($name, '*.') ? substr($name, 2) : $name;
            if (strlen($name) > 253 || !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9][a-z0-9-]{0,61}[a-z0-9]$/', $host)) {
                throw new \InvalidArgumentException('This is not a valid domain name: ' . $name);
            }
            $clean[$name] = $name;
        }
        if ($clean === []) {
            throw new \InvalidArgumentException('Please enter at least one domain name.');
        }

        return array_values($clean);
    }
}

<?php

declare(strict_types=1);

namespace SslPlugin\Store;

/**
 * Tells one server from another without revealing anything about it.
 *
 * The store remembers the ID of the server it was written on. After an account is moved or restored
 * elsewhere the IDs differ, and the plugin pauses instead of reissuing and installing from two places.
 */
final class ServerId
{
    public static function current(string $machineIdFile = '/etc/machine-id'): string
    {
        $source = '';
        if (is_readable($machineIdFile)) {
            $source = trim((string)@file_get_contents($machineIdFile));
        }
        if ($source === '') {
            // not visible inside some jailed shells: the host name still tells servers apart
            $source = 'host:' . strtolower((string)gethostname());
        }

        return substr(hash('sha256', 'sslplugin-server:' . $source), 0, 32);
    }
}

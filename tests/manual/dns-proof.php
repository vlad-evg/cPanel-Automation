<?php

declare(strict_types=1);

/**
 * Manual check, run as a cPanel account on the test server: adds two validation-style records to a zone of
 * the account, shows them, and removes them again.
 *   php dns-proof.php ZONE
 */

require dirname(__DIR__, 2) . '/src/Autoload.php';

use SslPlugin\Cpanel\ProofDns;
use SslPlugin\Cpanel\UapiCli;

$zone = strtolower((string)($argv[1] ?? ''));
$uapi = new UapiCli();
$dns  = new ProofDns($uapi);

$ours = static function () use ($uapi, $zone): array {
    $found = [];
    foreach ((array)$uapi->call('DNS', 'parse_zone', ['zone' => $zone]) as $row) {
        $name = (string)base64_decode((string)($row['dname_b64'] ?? ''));
        if (str_contains($name, '_sptest')) {
            $found[] = $name . ' ' . $row['record_type'] . ' ' . implode(',', array_map('base64_decode', (array)$row['data_b64']));
        }
    }

    return $found;
};

echo 'authority: ', json_encode($dns->authority($zone)), "\n";
$dns->place($zone, '_sptest1.' . $zone, 'CNAME', 'abc.validation.example.com');
$dns->place($zone, '_sptest1.' . $zone, 'CNAME', 'abc.validation.example.com');
$dns->place($zone, '_sptest2.' . $zone, 'TXT', 'token-value-123');
echo "after add (expected 2):\n  ", implode("\n  ", $ours()), "\n";
$dns->remove($zone, '_sptest1.' . $zone, 'CNAME', 'abc.validation.example.com');
$dns->remove($zone, '_sptest2.' . $zone, 'TXT', 'token-value-123');
echo 'after remove (expected 0): ', count($ours()), "\n";

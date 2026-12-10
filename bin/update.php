#!/usr/local/cpanel/3rdparty/bin/php
<?php

declare(strict_types=1);

/**
 * The signed self-update (CP-21), root only.
 *
 *   update.php status          what is installed, the newest release, the last result (JSON)
 *   update.php check           look for a newer signed release
 *   update.php check --auto    the same from the daily cron line; installs it when WHM > Settings allows it
 *   update.php install         install the newest release, if it is newer and its signature checks out
 *   update.php rollback        go back to the version kept before the last update (one step)
 *
 * For a test release only (never on a customer server): SSLPLUGIN_UPDATE_SOURCE (an https folder) and
 * SSLPLUGIN_UPDATE_TEST_KEY (a base64 public key trusted next to the release keys).
 */

use SslPlugin\Config;
use SslPlugin\Update\TrustedKeys;
use SslPlugin\Update\Updater;

if (PHP_SAPI !== 'cli' || !function_exists('posix_geteuid') || posix_geteuid() !== 0) {
    fwrite(STDERR, "Run as root from the command line.\n");
    exit(1);
}
require dirname(__DIR__) . '/src/Autoload.php';

// classes the updater needs after the new version replaced these files are loaded before that
class_exists(\SslPlugin\Update\Release::class);
class_exists(\SslPlugin\Update\UpdateException::class);
class_exists(\SslPlugin\Update\Signature::class);
class_exists(\SslPlugin\Update\SignatureUnavailableException::class);
class_exists(\SslPlugin\Version::class);

$https = static function (string $url, ?string $file = null): bool|string|null {
    if (!str_starts_with($url, 'https://')) {
        return $file === null ? null : false;
    }
    $curl = curl_init($url);
    $out  = $file !== null ? @fopen($file, 'wb') : null;
    curl_setopt_array($curl, [
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT        => $file !== null ? 300 : 30,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT      => 'sslplugin-cpanel-updater',
        CURLOPT_FAILONERROR    => true,
    ] + ($out !== null ? [CURLOPT_FILE => $out] : [CURLOPT_RETURNTRANSFER => true]));
    $body = curl_exec($curl);
    $code = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    if ($out !== null) {
        fclose($out);

        return $body !== false && $code === 200;
    }

    return is_string($body) && $code === 200 && strlen($body) <= 1024 * 1024 ? $body : null;
};
$run = static function (array $command): array {
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
    if (!is_resource($process)) {
        return [127, 'could not start ' . $command[0]];
    }
    $output = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    return [proc_close($process), $output];
};

$source = getenv('SSLPLUGIN_UPDATE_SOURCE');
$test   = getenv('SSLPLUGIN_UPDATE_TEST_KEY');
$keys   = TrustedKeys::KEYS;
if (is_string($test) && $test !== '') {
    $keys[] = $test;
}
$updater = new Updater(
    static fn (string $url): ?string => $https($url),
    static fn (string $url, string $file): bool => $https($url, $file) === true,
    $run,
    $keys,
    is_string($source) && str_starts_with($source, 'https://') ? rtrim($source, '/') . '/' : Updater::SOURCE,
);

$print = static function (array $data): void {
    echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
};

switch ($argv[1] ?? '') {
    case 'status':
        $print($updater->state());
        exit(0);
    case 'check':
        $state = $updater->check();
        if (in_array('--auto', $argv, true) && ($state['available'] ?? false) && Config::load()->updatesAutomatic()) {
            $result = $updater->install();
            $print($result);
            exit($result['ok'] ? 0 : 1);
        }
        $print($state);
        exit(($state['check_error'] ?? '') === '' ? 0 : 1);
    case 'install':
        $result = $updater->install();
        $print($result);
        exit($result['ok'] ? 0 : 1);
    case 'rollback':
        $result = $updater->rollback();
        $print($result);
        exit($result['ok'] ? 0 : 1);
    default:
        fwrite(STDERR, "Usage: update.php status | check [--auto] | install | rollback\n");
        exit(2);
}

<?php

declare(strict_types=1);

use SslPlugin\Update\Release;
use SslPlugin\Update\Signature;
use SslPlugin\Update\UpdateException;
use SslPlugin\Update\Updater;

// CP-21: the signed self-update, with throwaway keys, packages and folders; the real installer is never run here
$canSign = PHP_VERSION_ID >= 80400 && Signature::available();
$keyPair = static function (): array {
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_ED25519]);

    return [$key, (string)Signature::rawKey(openssl_pkey_get_details($key)['key'])];
};
$tmp = static function (): string {
    $dir = sys_get_temp_dir() . '/sslplugin-update-' . bin2hex(random_bytes(5));
    mkdir($dir, 0700);

    return $dir;
};
/** a tiny plugin of the given version; its installer copies it into $core like the real one does */
$plugin = static function (string $version, string $core, string $says = ''): array {
    $php = '/usr/local/cpanel/3rdparty/bin/php';

    return [
        'VERSION'              => $version . "\n",
        'src/Autoload.php'     => "<?php\n",
        'bin/update.php'       => "<?php\n",
        'bin/scheduler.php'    => "<?php\necho 'scheduler';\n",
        'bin/sslplugin.php'    => "<?php\necho " . var_export($says !== '' ? $says : $version . ' (PHP 8.4.28)', true) . ", \"\\n\";\n",
        'pages/cpanel/assets/sslplugin.css' => ".sp{}\n",
        'packaging/install.sh' => "#!/bin/bash\nset -e\nSRC=\"\$(cd \"\$(dirname \"\$0\")/..\" && pwd)\"\nrm -rf " . $core . ".new && mkdir -p " . $core . ".new\n"
            . "cp -r \"\$SRC\"/src \"\$SRC\"/bin \"\$SRC\"/pages \"\$SRC\"/packaging \"\$SRC\"/VERSION " . $core . ".new/\n"
            . "mkdir " . $core . ".new/assets && cp \"\$SRC\"/pages/cpanel/assets/sslplugin.css " . $core . ".new/assets/\n"
            . "rm -rf " . $core . ".old; [ -d " . $core . " ] && mv " . $core . " " . $core . ".old\nmv " . $core . ".new " . $core . " && rm -rf " . $core . ".old\n"
            . "[ -x " . $php . " ] || exit 0\n",
    ];
};
$run = static function (array $command): array {
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
    $out     = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    return [proc_close($process), $out];
};
/** a published release in $cdn: the ZIP of $files, release.json listing $listed (default: the same files), signed */
$publish = static function (string $cdn, $key, string $version, array $files, ?array $listed = null, array $more = []): void {
    @mkdir($cdn . '/' . $version, 0700, true);
    $asset = 'sslplugin-cpanel-' . $version . '.zip';
    $zip   = new ZipArchive();
    $zip->open($cdn . '/' . $version . '/' . $asset, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach ($files as $name => $body) {
        $zip->addFromString($name, $body);
    }
    $zip->close();
    $data = (string)file_get_contents($cdn . '/' . $version . '/' . $asset);
    $json = (string)json_encode($more + [
        'format' => 1, 'product' => 'sslplugin-cpanel', 'version' => $version, 'released' => '2026-12-10T10:00:00Z', 'notes' => '## ' . $version . "\n- Better.",
        'min_php' => '8.4', 'asset' => $asset, 'size' => strlen($data), 'sha256' => hash('sha256', $data),
        'files' => array_map(static fn (string $b): string => hash('sha256', $b), $listed ?? $files),
    ]);
    openssl_sign($json, $sig, $key, 0);
    file_put_contents($cdn . '/release.json', $json);
    file_put_contents($cdn . '/release.json.sig', json_encode(['key' => 'test', 'sig' => base64_encode($sig)]));
};
/** an installed plugin of $version in $core, put there by its own installer */
$installed = static function (string $core, string $version) use ($plugin, $run, $tmp): void {
    $src = $tmp();
    foreach ($plugin($version, $core) as $name => $body) {
        @mkdir(dirname($src . '/' . $name), 0755, true);
        file_put_contents($src . '/' . $name, $body);
    }
    $run(['bash', $src . '/packaging/install.sh']);
};
$updater = static function (string $cdn, string $core, string $work, array $keys, ?Closure $runner = null) use ($run): Updater {
    $local = static fn (string $url): string => $cdn . '/' . substr($url, strlen('https://cdn.test/'));

    return new Updater(
        static fn (string $url): ?string => is_file($local($url)) ? (string)file_get_contents($local($url)) : null,
        static fn (string $url, string $file): bool => is_file($local($url)) && copy($local($url), $file),
        $runner ?? $run,
        $keys,
        'https://cdn.test/',
        $core,
        $work,
        $work . '/state.json',
    );
};
$version = static fn (string $core): string => trim((string)@file_get_contents($core . '/VERSION'));

return [
    'update: a signed release description is believed only when it is complete and for this product' => static function () use ($canSign, $keyPair): void {
        if (!$canSign) {
            return;
        }
        [$key, $public] = $keyPair();
        $sign = static function (array $data) use ($key): array {
            $json = (string)json_encode($data);
            openssl_sign($json, $sig, $key, 0);

            return [$json, (string)json_encode(['key' => 'test', 'sig' => base64_encode($sig)])];
        };
        $good = ['format' => 1, 'product' => 'sslplugin-cpanel', 'version' => '1.2.0', 'asset' => 'sslplugin-cpanel-1.2.0.zip', 'size' => 10, 'sha256' => str_repeat('a', 64),
            'files' => ['VERSION' => str_repeat('b', 64), 'packaging/install.sh' => str_repeat('c', 64), 'src/Autoload.php' => str_repeat('d', 64), 'bin/update.php' => str_repeat('e', 64)]];
        [$json, $sig] = $sign($good);
        $release = Release::verified($json, $sig, [$public]);
        same('1.2.0', $release->version());
        check($release->newerThan('1.1.9') && $release->newerThan('1.2.0-dev'), 'newer');
        check(!$release->newerThan('1.2.0') && !$release->newerThan('1.3.0') && !$release->newerThan('unknown'), 'never the same, older or unknown');

        throws(UpdateException::class, static fn () => Release::verified($json . ' ', $sig, [$public]), 'changed after signing');
        [, $other] = (static function () {
            $k = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_ED25519]);

            return [$k, (string)Signature::rawKey(openssl_pkey_get_details($k)['key'])];
        })();
        throws(UpdateException::class, static fn () => Release::verified($json, $sig, [$other]), 'key not trusted');
        foreach ([
            'the WHMCS module signed with the same key' => ['product' => 'tssggs-module'],
            'path out of the folder' => ['files' => $good['files'] + ['../etc/cron.d/x' => str_repeat('f', 64)]],
            'absolute path' => ['files' => $good['files'] + ['/etc/passwd' => str_repeat('f', 64)]],
            'no installer' => ['files' => array_diff_key($good['files'], ['packaging/install.sh' => 1])],
            'asset with a path' => ['asset' => '../x.zip'],
            'unknown format' => ['format' => 2],
        ] as $what => $change) {
            [$j, $s] = $sign($change + $good);
            throws(UpdateException::class, static fn () => Release::verified($j, $s, [$public]), $what);
        }
    },
    'update: with sodium (DirectAdmin PHP) a release of another panel is checked by product, package type and its own files' => static function (): void {
        if (!function_exists('sodium_crypto_sign_keypair')) {
            return;
        }
        $pair   = sodium_crypto_sign_keypair();
        $public = base64_encode(sodium_crypto_sign_publickey($pair));
        $sign   = static function (array $data) use ($pair): array {
            $json = (string)json_encode($data);

            return [$json, (string)json_encode(['key' => 'test', 'sig' => base64_encode(sodium_crypto_sign_detached($json, sodium_crypto_sign_secretkey($pair)))])];
        };
        $needed = ['plugin.conf', 'scripts/update.sh', 'core/src/Autoload.php', 'bin/update.php'];
        $good   = ['format' => 1, 'product' => 'sslplugin-directadmin', 'version' => '0.11.0', 'asset' => 'sslplugin.tar.gz', 'size' => 10, 'sha256' => str_repeat('a', 64),
            'files' => array_fill_keys($needed, str_repeat('b', 64))];
        [$json, $sig] = $sign($good);
        check(Signature::available(), 'sodium makes the check available below PHP 8.4');
        same('0.11.0', Release::verified($json, $sig, [$public], 'sslplugin-directadmin', 'tar.gz', $needed)->version());
        throws(UpdateException::class, static fn () => Release::verified($json, $sig, [$public]), 'a DirectAdmin release is refused by the cPanel plugin');
        throws(UpdateException::class, static fn () => Release::verified($json . ' ', $sig, [$public], 'sslplugin-directadmin', 'tar.gz', $needed), 'changed after signing');
        $other = base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair()));
        throws(UpdateException::class, static fn () => Release::verified($json, $sig, [$other], 'sslplugin-directadmin', 'tar.gz', $needed), 'key not trusted');
        foreach ([
            'a ZIP where a tar.gz is expected' => ['asset' => 'sslplugin.zip'],
            'cPanel plugin signed with the same key' => ['product' => 'sslplugin-cpanel'],
            'no update script' => ['files' => array_diff_key($good['files'], ['scripts/update.sh' => 1])],
        ] as $what => $change) {
            [$j, $s] = $sign($change + $good);
            throws(UpdateException::class, static fn () => Release::verified($j, $s, [$public], 'sslplugin-directadmin', 'tar.gz', $needed), $what);
        }
    },
    'update: a newer signed release is installed, the old one kept, and going back works once' => static function () use ($canSign, $keyPair, $tmp, $plugin, $publish, $installed, $updater, $version): void {
        if (!$canSign) {
            return;
        }
        [$key, $public] = $keyPair();
        $dir  = $tmp();
        $core = $dir . '/core';
        $installed($core, '1.0.0');
        $publish($dir . '/cdn', $key, '1.1.0', $plugin('1.1.0', $core));
        $up = $updater($dir . '/cdn', $core, $dir . '/work', [$public]);

        $state = $up->check(1000);
        check($state['available'] && $state['latest'] === '1.1.0' && $state['check_error'] === '', 'found');
        same(['ok' => true, 'message' => 'Version 1.1.0 is installed.', 'from' => '1.0.0', 'to' => '1.1.0'], $up->install(2000));
        same('1.1.0', $version($core));
        $state = $up->state();
        check(!$state['available'] && $state['backup'] === '1.0.0' && $state['last']['ok'] && !$state['running'], 'kept 1.0.0, nothing waiting');
        check(!is_dir($dir . '/work/stage') && glob($dir . '/work/*.zip') === [], 'no leftovers');
        same(false, $up->install(3000)['ok'], 'the same release is not installed twice');
        same('1.1.0', $version($core));

        same(true, $up->rollback(4000)['ok']);
        same('1.0.0', $version($core));
        same(false, $up->rollback(5000)['ok'], 'one step back only');
        same('Version 1.0.0 is installed again.', $up->state()['last']['message'], 'the refusal does not hide the last real result');
        same('1.0.0', $version($core));
    },
    'update: a changed package, a file outside the list or a missing file changes nothing' => static function () use ($canSign, $keyPair, $tmp, $plugin, $publish, $installed, $updater, $version): void {
        if (!$canSign) {
            return;
        }
        [$key, $public] = $keyPair();
        $dir  = $tmp();
        $core = $dir . '/core';
        $installed($core, '1.0.0');
        $up    = $updater($dir . '/cdn', $core, $dir . '/work', [$public]);
        $files = $plugin('1.1.0', $core);

        $publish($dir . '/cdn', $key, '1.1.0', $files);
        file_put_contents($dir . '/cdn/1.1.0/sslplugin-cpanel-1.1.0.zip', 'x', FILE_APPEND);
        $result = $up->install();
        check(!$result['ok'] && str_contains($result['message'], 'not the signed one'), 'changed after signing: ' . $result['message']);

        $publish($dir . '/cdn', $key, '1.1.0', $files + ['bin/extra.php' => '<?php'], $files);
        $result = $up->install();
        check(!$result['ok'] && str_contains($result['message'], 'not in the signed list'), 'extra file: ' . $result['message']);

        $publish($dir . '/cdn', $key, '1.1.0', array_diff_key($files, ['bin/scheduler.php' => 1]), $files);
        $result = $up->install();
        check(!$result['ok'] && str_contains($result['message'], 'misses signed files'), 'missing file: ' . $result['message']);

        $changed = $files;
        $changed['bin/update.php'] = "<?php // changed\n";
        $publish($dir . '/cdn', $key, '1.1.0', $changed, $files);
        $result = $up->install();
        check(!$result['ok'] && str_contains($result['message'], 'differs from the signed list'), 'changed file: ' . $result['message']);

        $publish($dir . '/cdn', $key, '0.9.0', $plugin('0.9.0', $core));
        $result = $up->install();
        check(!$result['ok'] && str_contains($result['message'], 'not newer'), 'no downgrade: ' . $result['message']);

        [$stranger] = $keyPair();
        $publish($dir . '/cdn', $stranger, '1.2.0', $plugin('1.2.0', $core));
        $result = $up->install();
        check(!$result['ok'] && str_contains($result['message'], 'not signed with a trusted key'), 'unknown key: ' . $result['message']);

        same('1.0.0', $version($core), 'still the old version');
        same('', $up->state()['backup'], 'nothing was even kept: the live folder was never touched');
    },
    'update: a new version that does not start is replaced by the kept one' => static function () use ($canSign, $keyPair, $tmp, $plugin, $publish, $installed, $updater, $version): void {
        if (!$canSign || !is_executable('/usr/local/cpanel/3rdparty/bin/php')) {
            return; // the health check runs cPanel's PHP
        }
        [$key, $public] = $keyPair();
        $dir  = $tmp();
        $core = $dir . '/core';
        $installed($core, '1.0.0');
        $publish($dir . '/cdn', $key, '1.1.0', $plugin('1.1.0', $core, 'Fatal error'));
        $result = $updater($dir . '/cdn', $core, $dir . '/work', [$public])->install();
        check(!$result['ok'] && str_contains($result['message'], 'did not start') && str_contains($result['message'], 'Version 1.0.0 was put back'), $result['message']);
        same('1.0.0', $version($core));
    },
    'update: no update server, two at once, and the state for the WHM page' => static function () use ($canSign, $keyPair, $tmp, $installed, $updater): void {
        if (!$canSign) {
            return;
        }
        [, $public] = $keyPair();
        $dir  = $tmp();
        $core = $dir . '/core';
        $installed($core, '1.0.0');
        $up    = $updater($dir . '/nothing', $core, $dir . '/work', [$public]);
        $state = $up->check(1000);
        check(!$state['available'] && str_contains($state['check_error'], 'could not be reached') && $state['checked_at'] === 1000, 'unreachable');

        @mkdir($dir . '/work', 0700, true);
        $lock = fopen($dir . '/work/lock', 'c');
        flock($lock, LOCK_EX);
        check($up->state()['running'], 'another update holds the lock');
        $result = $up->install();
        check(!$result['ok'] && str_contains($result['message'], 'already running'), $result['message']);
        flock($lock, LOCK_UN);
        fclose($lock);
        check(!$up->state()['running'], 'free again');
    },
];

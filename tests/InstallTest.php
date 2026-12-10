<?php

declare(strict_types=1);

use SslPlugin\Cpanel\AccountDomains;
use SslPlugin\Cpanel\KeyService;
use SslPlugin\Cpanel\SiteCertificates;
use SslPlugin\Cpanel\UapiException;
use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\Environment;
use SslPlugin\Gateway\HttpResponse;
use SslPlugin\Gateway\TransportException;
use SslPlugin\Order\CertBundle;
use SslPlugin\Order\InstallException;
use SslPlugin\Order\Installer;
use SslPlugin\Order\Snapshot;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\Record;
use SslPlugin\Store\StoreData;

$token = rtrim(base64_encode(str_repeat('Ab3#', 10)), '=');
$home  = static function (): string {
    $dir = sys_get_temp_dir() . '/sslplugin-install-' . bin2hex(random_bytes(5));
    mkdir($dir, 0700);

    return $dir;
};

// a small certificate authority made on the spot: root -> issuing CA -> certificate for our key
$newKey = static fn () => openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
$pem    = static function ($key): string {
    openssl_pkey_export($key, $out);

    return $out;
};
$conf = tempnam(sys_get_temp_dir(), 'spc');
file_put_contents($conf, "[req]\ndistinguished_name=dn\n[dn]\n[ca]\nbasicConstraints=critical,CA:TRUE\n[leaf]\nsubjectAltName=DNS:example.tld,DNS:www.example.tld,DNS:shop.example.tld\n");
$sign = static function (string $cn, $key, ?string $issuerPem, $issuerKey, string $ext) use ($conf): string {
    $csr  = openssl_csr_new(['commonName' => $cn], $key, ['config' => $conf, 'digest_alg' => 'sha256']);
    $cert = openssl_csr_sign($csr, $issuerPem, $issuerKey ?? $key, 30, ['config' => $conf, 'x509_extensions' => $ext, 'digest_alg' => 'sha256'], random_int(1000, 999999));
    openssl_x509_export($cert, $out);

    return trim($out);
};
$rootKey = $newKey();
$caKey   = $newKey();
$ourKey  = $newKey();
$root    = $sign('Test Root', $rootKey, null, null, 'ca');
$ca      = $sign('Test Issuing CA', $caKey, $root, $rootKey, 'ca');
$leaf    = $sign('example.tld', $ourKey, $ca, $caKey, 'leaf');
$old     = $sign('example.tld', $newKey(), null, null, 'leaf');
$oldKey  = $pem($newKey());
$files   = [['name' => 'ca-bundle.crt', 'content' => $root . "\n" . $ca . "\n"], ['name' => 'example_tld.crt', 'content' => $leaf]];

/** cPanel with one website and a certificate store that behaves: install_ssl changes what the site serves */
$cpanel = static function (array $more = []) use ($pem, $ourKey, $old, $oldKey): FakeUapi {
    $state = new ArrayObject(['served' => $old, 'key' => $oldKey, 'chain' => null, 'installs' => 0]);
    $fake  = new FakeUapi($more + [
        'DomainInfo::domains_data' => [
            ['domain' => 'example.tld', 'type' => 'main_domain', 'documentroot' => '/home/a/public_html'],
            ['domain' => 'shop.example.tld', 'type' => 'sub_domain', 'documentroot' => '/home/a/shop'],
        ],
        'SSL::show_key'        => ['key' => $pem($ourKey)],
        'SSL::installed_host'  => static fn (array $a): array => ['certificate' => ['id' => 'cert-of-' . $a['domain']]],
        'SSL::fetch_cert_info' => static fn (array $a): array => ['certificate' => $state['served'], 'key' => $state['key'], 'cabundle' => $state['chain']],
        'SSL::install_ssl'     => static function (array $a) use ($state): array {
            $state['installs']++;
            $state['served'] = $a['cert'];
            $state['key']    = $a['key'];
            $state['chain']  = $a['cabundle'] ?? null;

            return ['domain' => $a['domain']];
        },
    ]);
    $fake->state = $state;

    return $fake;
};
$make = static function (string $dir, FakeUapi $uapi, FakeTransport $transport) use ($token): array {
    $store  = new AccountStore($dir, 'server-a');
    $record = Record::create();
    $record->token = $token;
    $record->stage = Snapshot::STAGE_ISSUED;
    $record->names = ['example.tld'];
    $record->keyId = 'key-1';
    $store->update(static fn (StoreData $d) => $d->put($record));

    return [new Installer(new Client($transport, new Environment(Environment::SANDBOX)), $store, new KeyService($uapi), new AccountDomains($uapi), new SiteCertificates($uapi)), $store, $record->id];
};
$answer = static fn (array $files): FakeTransport => new FakeTransport(new HttpResponse(200, (string)json_encode(['validity' => ['begin' => 'x', 'end' => 'y'], 'files' => $files])));

return [
    'bundle: finds our certificate among the files and orders the chain' => static function () use ($files, $pem, $ourKey, $leaf, $ca, $root): void {
        $bundle = CertBundle::fromFiles($files, $pem($ourKey));
        same($leaf, $bundle->certificate);
        same($ca . "\n" . $root, $bundle->chain, 'issuer first, then its issuer');
        same(['example.tld', 'www.example.tld', 'shop.example.tld'], $bundle->names);
        check($bundle->notAfter > time() && $bundle->serial !== '' && strlen($bundle->fingerprint) === 64, 'dates, serial, fingerprint');
        check($bundle->covers('www.example.tld') && !$bundle->covers('other.tld'), 'covers');
    },
    'bundle: a certificate for another key, or no certificate at all, is refused' => static function () use ($files, $pem, $newKey): void {
        $e = throws(InstallException::class, static fn () => CertBundle::fromFiles($files, $pem($newKey())));
        check(str_contains($e->getMessage(), 'another private key'), 'says why');
        throws(InstallException::class, static fn () => CertBundle::fromFiles([['name' => 'x', 'content' => 'not a certificate']], $pem($newKey())));
    },
    'install: goes on every website the certificate covers, with the chain, and is recorded' => static function () use ($home, $cpanel, $make, $answer, $files, $leaf, $ca, $pem, $ourKey): void {
        $uapi = $cpanel();
        [$installer, $store, $id] = $make($home(), $uapi, $answer($files));
        $result = $installer->install($id);
        same(['example.tld' => '', 'shop.example.tld' => ''], $result['sites']);
        $sent = $uapi->argumentsOf('SSL::install_ssl');
        same('example.tld', $sent[0]['domain']);
        same($leaf, $sent[0]['cert']);
        check(str_starts_with($sent[0]['cabundle'], $ca), 'chain goes along');

        $record = $store->read()->get($id);
        same(['example.tld', 'shop.example.tld'], $record->installed['sites']);
        same('key-1', $record->installed['key_id']);
        check($record->operation === null && $record->lastError === '', 'finished cleanly');
        $saved = (string)file_get_contents($store->directory() . '/store.json');
        check(!str_contains($saved, 'PRIVATE KEY') && !str_contains($saved, 'BEGIN CERTIFICATE'), 'neither key nor certificate text is kept in the store');
        check(!Installer::due($record), 'nothing left to do');
    },
    'install: a website that already serves it is left alone' => static function () use ($home, $cpanel, $make, $answer, $files): void {
        $uapi = $cpanel();
        [$installer, , $id] = $make($home(), $uapi, $answer($files));
        $installer->install($id);
        $count = $uapi->state['installs'];
        [$again, , $id2] = $make($home(), $uapi, $answer($files));
        $again->install($id2);
        same($count, $uapi->state['installs'], 'no second install');
    },
    'install: the same certificate without its chain (pasted by hand) is installed again with the chain' => static function () use ($home, $cpanel, $make, $answer, $files, $leaf, $pem, $ourKey): void {
        $uapi = $cpanel();
        $uapi->state['served'] = $leaf;
        $uapi->state['key']    = $pem($ourKey);
        [$installer, $store, $id] = $make($home(), $uapi, $answer($files));
        $installer->install($id);
        same(1, $uapi->state['installs'], 'installed once more');
        check(str_contains((string)$uapi->state['chain'], 'BEGIN CERTIFICATE'), 'now with the chain');
        check(in_array('example.tld', $store->read()->get($id)->installed['sites'], true), 'recorded as installed');
    },
    'install: when cPanel refuses, the old certificate stays and the reason is kept' => static function () use ($home, $cpanel, $make, $answer, $files, $old): void {
        $uapi = $cpanel(['SSL::install_ssl' => new UapiException('SSL::install_ssl', ['The certificate does not match the domain'])]);
        [$installer, $store, $id] = $make($home(), $uapi, $answer($files));
        $e = throws(InstallException::class, static fn () => $installer->install($id));
        check(str_contains($e->getMessage(), 'does not match the domain'), 'cPanel\'s reason reaches the customer');
        same($old, $uapi->state['served'], 'the site still serves the old certificate');
        $record = $store->read()->get($id);
        check($record->installed === null && $record->operation === null && $record->lastError !== '', 'recorded as failed, not stuck');
    },
    'install: accepted but not served = the previous certificate is put back' => static function () use ($home, $cpanel, $make, $answer, $files, $old, $oldKey): void {
        $uapi  = $cpanel();
        $state = $uapi->state;
        $calls = new ArrayObject();
        $uapi  = $cpanel([
            'SSL::fetch_cert_info' => static fn (array $a): array => ['certificate' => $old, 'key' => $oldKey, 'cabundle' => null],
            'SSL::install_ssl'     => static function (array $a) use ($calls): array {
                $calls[] = $a;

                return [];
            },
        ]);
        [$installer, $store, $id] = $make($home(), $uapi, $answer($files));
        $e = throws(InstallException::class, static fn () => $installer->install($id));
        check(str_contains($e->getMessage(), 'previous certificate was put back'), 'explained');
        same($old, $calls[1]['cert'], 'second call restores the old certificate');
        same(trim($oldKey), $calls[1]['key']);
        same(null, $store->read()->get($id)->installed);
    },
    'install: download trouble, a foreign key and a running install each stop before cPanel is touched' => static function () use ($home, $cpanel, $make, $answer, $files, $pem, $newKey): void {
        $uapi = $cpanel();
        [$down, $store, $id] = $make($home(), $uapi, new FakeTransport(new TransportException('down', false)));
        $e = throws(InstallException::class, static fn () => $down->install($id));
        check(str_contains($e->getMessage(), 'could not be downloaded'), 'download');
        check($store->read()->get($id)->lastError !== '', 'kept for the list');

        $other = $cpanel(['SSL::show_key' => ['key' => $pem($newKey())]]);
        [$foreign, , $id2] = $make($home(), $other, $answer($files));
        throws(InstallException::class, static fn () => $foreign->install($id2), 'another key');

        [$busy, $store3, $id3] = $make($home(), $uapi, $answer($files));
        $store3->update(static function (StoreData $d) use ($id3): void {
            $r = $d->get($id3);
            $r->begin(Installer::OPERATION, 't');
            $d->put($r);
        });
        throws(InstallException::class, static fn () => $busy->install($id3), 'already running');
        same(0, $uapi->state['installs'] + $other->state['installs']);

        $store3->update(static function (StoreData $d) use ($id3): void {
            $r = $d->get($id3);
            $r->operation['started_at'] = time() - 600;
            $d->put($r);
        });
        $busy->install($id3);
        check($store3->read()->get($id3)->installed !== null, 'an install that died is simply done again');
    },
    'install: a certificate for names of another account is not installed' => static function () use ($home, $cpanel, $make, $answer, $files): void {
        $uapi = $cpanel(['DomainInfo::domains_data' => [['domain' => 'unrelated.tld', 'type' => 'main_domain', 'documentroot' => '/home/a/public_html']]]);
        [$installer, , $id] = $make($home(), $uapi, $answer($files));
        $e = throws(InstallException::class, static fn () => $installer->install($id));
        check(str_contains($e->getMessage(), 'None of the names'), 'explained');
        same(0, $uapi->state['installs']);
    },
];

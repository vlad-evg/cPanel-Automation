<?php

declare(strict_types=1);

use SslPlugin\Config;
use SslPlugin\Cpanel\KeyService;
use SslPlugin\Cpanel\SiteCertificates;
use SslPlugin\Cpanel\UapiException;
use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\Environment;
use SslPlugin\Gateway\HttpResponse;
use SslPlugin\Gateway\TransportException;
use SslPlugin\Order\CertBundle;
use SslPlugin\Order\DownloadException;
use SslPlugin\Order\Downloads;
use SslPlugin\Order\Snapshot;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\Record;
use SslPlugin\Store\StoreData;
use SslPlugin\View\View;
use SslPlugin\Web\CpanelApp;
use SslPlugin\Web\FormGuard;

// an issuer, and a certificate for example.tld signed by it
$conf = tempnam(sys_get_temp_dir(), 'spd');
file_put_contents($conf, "[req]\ndistinguished_name=dn\n[dn]\n[ca]\nbasicConstraints=CA:TRUE\n[leaf]\nsubjectAltName=DNS:example.tld\n");
$pair = static function () {
    return openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
};
$caKey = $pair();
$caCsr = openssl_csr_new(['commonName' => 'Test Issuer'], $caKey, ['config' => $conf, 'digest_alg' => 'sha256']);
openssl_x509_export(openssl_csr_sign($caCsr, null, $caKey, 30, ['config' => $conf, 'x509_extensions' => 'ca', 'digest_alg' => 'sha256'], 1), $caPem);
$key = $pair();
openssl_pkey_export($key, $keyPem);
openssl_x509_export(openssl_csr_sign(openssl_csr_new(['commonName' => 'example.tld'], $key, ['config' => $conf, 'digest_alg' => 'sha256']), $caPem, $caKey, 30, ['config' => $conf, 'x509_extensions' => 'leaf', 'digest_alg' => 'sha256'], 77), $cert);
$other = $pair();
openssl_pkey_export($other, $otherPem);
[$cert, $caPem, $keyPem, $otherPem] = [trim($cert), trim($caPem), trim($keyPem), trim($otherPem)];

$record = static function (string $certificate, array $sites = ['example.tld']): Record {
    $record            = Record::create();
    $record->token     = rtrim(base64_encode(str_repeat('Ab3#', 9) . '0001'), '=');
    $record->stage     = Snapshot::STAGE_ISSUED;
    $record->names     = ['example.tld', 'www.example.tld'];
    $record->keyId     = 'key-1';
    $record->checkedAt = time();
    $record->installed = ['fingerprint' => CertBundle::fingerprintOf($certificate), 'not_before' => time() - 86400, 'not_after' => time() + 29 * 86400, 'key_id' => 'key-1', 'sites' => $sites, 'installed_at' => time()];

    return $record;
};
$uapi = static fn (string $served, string $key, string $chain): FakeUapi => new FakeUapi([
    'SSL::installed_host'  => ['certificate' => ['id' => 'c1']],
    'SSL::fetch_cert_info' => ['certificate' => $served, 'key' => $key, 'cabundle' => $chain],
    'SSL::show_key'        => ['key' => $key],
]);
$downloads = static fn (FakeUapi $u): Downloads => new Downloads(new SiteCertificates($u), new KeyService($u));

$guard = new FormGuard('/cpsess1234567890', 'alice');
$home  = static function (): string {
    $dir = sys_get_temp_dir() . '/sslplugin-dl-' . bin2hex(random_bytes(5));
    mkdir($dir, 0700);

    return $dir;
};
$app = static function (string $dir, FakeUapi $u) use ($guard): CpanelApp {
    $view = new View(dirname(__DIR__) . '/templates', ['self' => CpanelApp::SELF, 'guard' => $guard]);

    return new CpanelApp(new AccountStore($dir, 'server-a'), new Client(new FakeTransport(new TransportException('down', false)), new Environment(Environment::SANDBOX)), new Config(['environment' => 'sandbox']), $guard, $view, $u);
};

return [
    'download: certificate, intermediates and both together come from what the website serves' => static function () use ($downloads, $uapi, $record, $cert, $caPem, $keyPem): void {
        $d = $downloads($uapi($cert, $keyPem, $caPem));
        $r = $record($cert);
        same(['name' => 'example.tld.crt', 'type' => 'application/octet-stream', 'body' => $cert . "\n"], $d->file($r, 'certificate'));
        same(['example.tld.ca-bundle', $caPem . "\n"], [$d->file($r, 'chain')['name'], $d->file($r, 'chain')['body']]);
        same(['example.tld.fullchain.pem', $cert . "\n" . $caPem . "\n"], [$d->file($r, 'fullchain')['name'], $d->file($r, 'fullchain')['body']]);
        check(!str_contains($d->file($r, 'fullchain')['body'], 'PRIVATE KEY'), 'no key in the public files');
    },
    'download: the private key is handed out only when it belongs to the certificate' => static function () use ($downloads, $uapi, $record, $cert, $caPem, $keyPem, $otherPem): void {
        $r = $record($cert);
        same(['name' => 'example.tld.key', 'type' => 'application/octet-stream', 'body' => $keyPem . "\n"], $downloads($uapi($cert, $keyPem, $caPem))->file($r, 'key'));
        check(str_contains(throws(DownloadException::class, static fn () => $downloads($uapi($cert, $otherPem, $caPem))->file($r, 'key'))->getMessage(), 'private key'), 'another key is refused');
        throws(DownloadException::class, static fn () => $downloads($uapi($cert, '', $caPem))->file($r, 'key'), 'no key in cPanel');
        throws(DownloadException::class, static fn () => $downloads($uapi($cert, $otherPem, $caPem))->file($r, 'pfx', 'long enough password'), 'no PFX with a wrong key');
    },
    'download: the PFX opens with the chosen password and holds certificate, key and intermediates' => static function () use ($downloads, $uapi, $record, $cert, $caPem, $keyPem): void {
        $file = $downloads($uapi($cert, $keyPem, $caPem))->file($record($cert), 'pfx', 'correct horse 1');
        same(['example.tld.pfx', 'application/x-pkcs12'], [$file['name'], $file['type']]);
        check(openssl_pkcs12_read($file['body'], $parts, 'correct horse 1'), 'opens with the password');
        check(!@openssl_pkcs12_read($file['body'], $none, 'wrong password'), 'not with another');
        same(CertBundle::fingerprintOf($cert), CertBundle::fingerprintOf($parts['cert']));
        check(openssl_x509_check_private_key($parts['cert'], $parts['pkey']), 'the key inside fits');
        same(1, count($parts['extracerts'] ?? []), 'intermediate inside');
        check(!str_contains($file['body'], 'PRIVATE KEY'), 'the key is not readable without the password');
    },
    'download: a PFX needs a real password' => static function () use ($downloads, $uapi, $record, $cert, $caPem, $keyPem): void {
        $d = $downloads($uapi($cert, $keyPem, $caPem));
        foreach (['', 'short', str_repeat('x', 129), "eight\nchars"] as $bad) {
            check(str_contains(throws(DownloadException::class, static fn () => $d->file($record($cert), 'pfx', $bad))->getMessage(), 'password'), 'refused: ' . strlen($bad));
        }
    },
    'download: nothing is handed out for a certificate the website does not use' => static function () use ($downloads, $uapi, $record, $cert, $caPem, $keyPem): void {
        // the website serves the issuer's certificate, not ours
        check(str_contains(throws(DownloadException::class, static fn () => $downloads($uapi($caPem, $keyPem, ''))->file($record($cert), 'certificate'))->getMessage(), 'does not use this certificate'), 'another certificate is served');
        $none = $record($cert);
        $none->installed = null;
        throws(DownloadException::class, static fn () => $downloads($uapi($cert, $keyPem, $caPem))->file($none, 'certificate'), 'not installed');
        throws(DownloadException::class, static fn () => $downloads($uapi($cert, $keyPem, $caPem))->file($record($cert), 'everything'), 'unknown file');
        throws(DownloadException::class, static fn () => $downloads($uapi($cert, $keyPem, ''))->file($record($cert), 'chain'), 'no intermediates');
        $down = new FakeUapi(['SSL::installed_host' => new UapiException('SSL::installed_host', ['down'])]);
        throws(DownloadException::class, static fn () => $downloads($down)->file($record($cert), 'certificate'), 'cPanel not answering');
    },
    'download: an issued certificate no website here uses comes from the certificate service' => static function () use ($uapi, $record, $cert, $caPem, $keyPem, $otherPem): void {
        $files  = json_encode(['files' => [['name' => 'example.tld.ca-bundle', 'content' => $caPem], ['name' => 'example.tld.crt', 'content' => $cert]]]);
        $client = static fn (): Client => new Client(new FakeTransport(new HttpResponse(200, $files)), new Environment(Environment::SANDBOX));
        $d      = static fn (FakeUapi $u): Downloads => new Downloads(new SiteCertificates($u), new KeyService($u), $client());
        // not installed yet (ready to install): files from the service, the order's own key from cPanel
        $ready = $record($cert);
        $ready->installed = null;
        $none  = new FakeUapi(['SSL::show_key' => ['key' => $keyPem]]);
        same($cert . "\n", $d($none)->file($ready, 'certificate')['body'], 'the certificate, not the issuer');
        same($cert . "\n" . $caPem . "\n", $d($none)->file($ready, 'fullchain')['body']);
        same($keyPem . "\n", $d($none)->file($ready, 'key')['body'], 'the order\'s key');
        // not in use: the website serves another certificate now
        $away = $uapi($caPem, $otherPem, '');
        same($cert . "\n", $d($away)->file($record($cert), 'certificate')['body']);
        // its key is not here (managed elsewhere): the public files only
        $gone = new FakeUapi(['SSL::show_key' => new UapiException('SSL::show_key', ['no key'])]);
        same($cert . "\n", $d($gone)->file($ready, 'certificate')['body']);
        check(str_contains(throws(DownloadException::class, static fn () => $d($gone)->file($ready, 'key'))->getMessage(), 'private key'), 'no key: said so');
        // not issued: nothing; the service refusing: said so
        $pending = $record($cert);
        $pending->installed = null;
        $pending->stage = Snapshot::STAGE_PENDING;
        check(str_contains(throws(DownloadException::class, static fn () => $d($none)->file($pending, 'certificate'))->getMessage(), 'not issued yet'), 'pending');
        $refusing = new Downloads(new SiteCertificates($none), new KeyService($none), new Client(new FakeTransport(new HttpResponse(400, '{"message":"Order is not active"}')), new Environment(Environment::SANDBOX)));
        check(str_contains(throws(DownloadException::class, static fn () => $refusing->file($ready, 'certificate'))->getMessage(), 'could not be fetched'), 'refused');
    },
    'download: cPanel\'s sentence for "no intermediates" is not taken for a certificate' => static function () use ($downloads, $uapi, $record, $cert, $keyPem): void {
        $d = $downloads($uapi($cert, $keyPem, "Sorry, no certificate authority bundle was found; however, you probably don\u{2019}t need one for this certificate."));
        same($cert . "\n", $d->file($record($cert), 'fullchain')['body'], 'the certificate alone');
        check(str_contains(throws(DownloadException::class, static fn () => $d->file($record($cert), 'chain'))->getMessage(), 'no intermediate'), 'no intermediates: said so');
    },
    'download: intermediates cPanel does not keep come from the order when they belong to the same certificate' => static function () use ($uapi, $record, $cert, $caPem, $keyPem): void {
        $files = static fn (string $leaf): Client => new Client(new FakeTransport(new HttpResponse(200, (string)json_encode(['files' => [['name' => 'a.crt', 'content' => $leaf], ['name' => 'a.ca-bundle', 'content' => $caPem]]]))), new Environment(Environment::SANDBOX));
        $u     = $uapi($cert, $keyPem, '');
        $d     = new Downloads(new SiteCertificates($u), new KeyService($u), $files($cert));
        same($caPem . "\n", $d->file($record($cert), 'chain')['body']);
        same($cert . "\n" . $caPem . "\n", $d->file($record($cert), 'fullchain')['body']);
        // the order holds another certificate now (replaced since): its intermediates are not mixed in
        $other = new Downloads(new SiteCertificates($u), new KeyService($u), $files($caPem));
        throws(DownloadException::class, static fn () => $other->file($record($cert), 'chain'), 'not mixed');
    },
    'download: file names are safe whatever the certificate is called' => static function (): void {
        same('wildcard.example.tld', Downloads::baseName('*.Example.TLD'));
        same('example.tld', Downloads::baseName("../../example.tld\"\r\n"));
        same('a.b', Downloads::baseName('a..b'));
        same('certificate', Downloads::baseName(''));
        same('certificate', Downloads::baseName('/\\'));
    },
    'download: the page hands out a file only for its own form, and says why when it cannot' => static function () use ($home, $app, $uapi, $record, $guard, $cert, $caPem, $keyPem, $otherPem): void {
        $dir = $home();
        $r   = $record($cert);
        (new AccountStore($dir, 'server-a'))->update(static fn (StoreData $d) => $d->put($r));
        $query = ['page' => 'download', 'id' => $r->id];
        $form  = static fn (array $fields): array => $fields + [FormGuard::FIELD => $guard->token('download:' . $r->id)];
        $good  = $app($dir, $uapi($cert, $keyPem, $caPem));

        same('example.tld.crt', $good->download('POST', $query, $form(['format' => 'certificate']))['name']);
        same(null, $good->download('GET', $query, $form(['format' => 'key'])), 'never by a link');
        same(null, $good->download('POST', $query, ['format' => 'key', FormGuard::FIELD => $guard->token('download:0000000000000000')]), 'not with another certificate\'s form');
        check(str_contains($good->handle('POST', $query, ['format' => 'key']), 'Nothing was downloaded'), 'the page says so');
        same(null, $good->download('POST', ['page' => 'view', 'id' => $r->id], $form(['format' => 'key'])), 'only on the download address');
        same(null, $good->download('POST', ['page' => 'download', 'id' => 'ffffffffffffffff'], $form(['format' => 'key'])), 'unknown certificate');
        same(null, $good->download('POST', ['page' => 'download', 'id' => ['x']], $form(['format' => 'key'])));

        $bad = $app($dir, $uapi($cert, $otherPem, $caPem));
        same(null, $bad->download('POST', $query, $form(['format' => 'key'])));
        $html = $bad->handle('POST', $query, $form(['format' => 'key']));
        check(str_contains($html, 'The file could not be made') && str_contains($html, 'private key'), 'reason shown on the certificate page');
        check(!str_contains($html, 'BEGIN'), 'and no key or certificate text on it');

        // the certificate page offers the files
        $html = $good->handle('GET', ['page' => 'view', 'id' => $r->id], []);
        check(str_contains($html, 'page=download') && str_contains($html, 'PFX file'), 'download card shown');
    },
    'download: an account moved from another server gets no files until it is confirmed' => static function () use ($home, $guard, $uapi, $record, $cert, $caPem, $keyPem): void {
        $dir = $home();
        $r   = $record($cert);
        (new AccountStore($dir, 'server-b'))->update(static fn (StoreData $d) => $d->put($r));
        $view = new View(dirname(__DIR__) . '/templates', ['self' => CpanelApp::SELF, 'guard' => $guard]);
        $app  = new CpanelApp(new AccountStore($dir, 'server-a'), new Client(new FakeTransport(new TransportException('down', false)), new Environment(Environment::SANDBOX)), new Config(), $guard, $view, $uapi($cert, $keyPem, $caPem));
        same(null, $app->download('POST', ['page' => 'download', 'id' => $r->id], ['format' => 'key', FormGuard::FIELD => $guard->token('download:' . $r->id)]));
    },
];

<?php

declare(strict_types=1);

use SslPlugin\Cpanel\AccountDomains;
use SslPlugin\Cpanel\KeyService;
use SslPlugin\Cpanel\SiteCertificates;
use SslPlugin\Cpanel\UapiException;
use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\Environment;
use SslPlugin\Gateway\HttpResponse;
use SslPlugin\Order\CertBundle;
use SslPlugin\Order\Installer;
use SslPlugin\Order\Snapshot;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\Record;
use SslPlugin\Store\StoreData;
use SslPlugin\View\View;
use SslPlugin\Web\FormGuard;
use SslPlugin\Web\WhmApp;

// a website whose name was removed on a replacement is given back to the panel's free certificates (AutoSSL)
$cert = static function (array $names, $key): string {
    $conf = tempnam(sys_get_temp_dir(), 'sph');
    file_put_contents($conf, "[req]\ndistinguished_name=dn\n[dn]\n[leaf]\nsubjectAltName=" . implode(',', array_map(static fn (string $n): string => 'DNS:' . $n, $names)) . "\n");
    openssl_x509_export(openssl_csr_sign(openssl_csr_new(['commonName' => $names[0]], $key, ['config' => $conf, 'digest_alg' => 'sha256']), null, $key, 90, ['config' => $conf, 'x509_extensions' => 'leaf', 'digest_alg' => 'sha256'], random_int(1000, 99999)), $out);
    @unlink($conf);

    return trim($out);
};
$pem = static function ($key): string {
    openssl_pkey_export($key, $out);

    return $out;
};
$ourKey   = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
$oldKey   = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
$new      = $cert(['example.tld'], $ourKey);                         // the replacement: the main name only
$old      = $cert(['example.tld', 'blog.example.tld'], $oldKey);     // what was installed: main name + blog
$elseKey  = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
$else     = $cert(['blog.example.tld'], $elseKey);

/** cPanel where every website has its own certificate; $more overrides answers */
$cpanel = static function (array $more = []) use ($pem, $ourKey, $oldKey, $old): FakeUapi {
    $served = new ArrayObject(['example.tld' => [$old, $pem($oldKey)], 'blog.example.tld' => [$old, $pem($oldKey)]]);
    $fake   = new FakeUapi($more + [
        'DomainInfo::domains_data'          => [
            ['domain' => 'example.tld', 'type' => 'main_domain', 'documentroot' => '/home/a/public_html'],
            ['domain' => 'blog.example.tld', 'type' => 'sub_domain', 'documentroot' => '/home/a/blog'],
        ],
        'SSL::show_key'                     => ['key' => $pem($ourKey)],
        'SSL::installed_host'               => static fn (array $a): array => ['certificate' => ['id' => isset($served[$a['domain']]) ? 'cert-of-' . $a['domain'] : '']],
        'SSL::fetch_cert_info'              => static function (array $a) use ($served): array {
            $site = substr($a['id'], 8);

            return ['certificate' => $served[$site][0] ?? '', 'key' => $served[$site][1] ?? '', 'cabundle' => null];
        },
        'SSL::install_ssl'                  => static function (array $a) use ($served): array {
            $served[$a['domain']] = [$a['cert'], $a['key']];

            return [];
        },
        'SSL::delete_ssl'                   => static function (array $a) use ($served): array {
            unset($served[$a['domain']]);

            return [];
        },
        'Features::has_feature'             => [],
        'SSL::get_autossl_excluded_domains' => [],
        'SSL::start_autossl_check'          => ['pid' => 1],
    ]);
    $fake->served = $served;

    return $fake;
};
$install = static function (FakeUapi $uapi) use ($new, $old): array {
    $dir = sys_get_temp_dir() . '/sslplugin-handback-' . bin2hex(random_bytes(5));
    mkdir($dir, 0700);
    $store            = new AccountStore($dir, 's');
    $record           = Record::create();
    $record->token    = rtrim(base64_encode(str_repeat('Hb5#', 10)), '=');
    $record->stage    = Snapshot::STAGE_ISSUED;
    $record->names    = ['example.tld'];
    $record->keyId    = 'key-1';
    $record->installed = ['fingerprint' => CertBundle::fingerprintOf($old), 'serial' => '01', 'not_before' => time() - 86400, 'not_after' => time() + 80 * 86400,
        'names' => ['example.tld', 'blog.example.tld'], 'sites' => ['example.tld', 'blog.example.tld'], 'key_id' => 'key-0', 'installed_at' => time() - 86400];
    $store->update(static fn (StoreData $d) => $d->put($record));
    $transport = new FakeTransport(new HttpResponse(200, (string)json_encode(['files' => [['name' => 'example_tld.crt', 'content' => $new]]])));
    $result    = (new Installer(new Client($transport, new Environment(Environment::SANDBOX)), $store, new KeyService($uapi), new AccountDomains($uapi), new SiteCertificates($uapi)))->install($record->id);

    return [$result, $store->read()->get($record->id)];
};
$serves = static fn (FakeUapi $u, string $site): string => isset($u->served[$site]) ? CertBundle::fingerprintOf($u->served[$site][0]) : '';

return [
    'hand back: the website of a removed name goes to AutoSSL once the new certificate is in place' => static function () use ($cpanel, $install, $serves, $new): void {
        $uapi = $cpanel();
        [$result, $record] = $install($uapi);
        same(['example.tld' => ''], $result['sites']);
        same(CertBundle::fingerprintOf($new), $serves($uapi, 'example.tld'), 'the main site has the new certificate');
        same('', $serves($uapi, 'blog.example.tld'), 'the old certificate is taken off the removed name\'s site');
        same([['domain' => 'blog.example.tld']], $uapi->argumentsOf('SSL::delete_ssl'), 'only that site');
        same(1, count($uapi->argumentsOf('SSL::start_autossl_check')), 'and AutoSSL is asked to cover it');
        same(['example.tld'], $record->installed['sites']);
    },
    'hand back: not when the website is excluded from AutoSSL or the account has no AutoSSL' => static function () use ($cpanel, $install, $serves, $old): void {
        $excluded = $cpanel(['SSL::get_autossl_excluded_domains' => [['excluded_domain' => 'Blog.example.tld']]]);
        $install($excluded);
        same(CertBundle::fingerprintOf($old), $serves($excluded, 'blog.example.tld'), 'excluded: the old certificate stays');
        same([], $excluded->argumentsOf('SSL::delete_ssl'));

        $none = $cpanel(['Features::has_feature' => new UapiException('Features::has_feature', ['The feature "autossl" is not enabled.'])]);
        $install($none);
        same(CertBundle::fingerprintOf($old), $serves($none, 'blog.example.tld'), 'no AutoSSL: the old certificate stays');
        same([], $none->argumentsOf('SSL::delete_ssl'));
    },
    'hand back: when AutoSSL cannot be started the old certificate goes straight back' => static function () use ($cpanel, $install, $serves, $old): void {
        $uapi = $cpanel(['SSL::start_autossl_check' => new UapiException('SSL::start_autossl_check', ['AutoSSL is not enabled.'])]);
        $install($uapi);
        same(1, count($uapi->argumentsOf('SSL::delete_ssl')), 'it was taken off');
        same(CertBundle::fingerprintOf($old), $serves($uapi, 'blog.example.tld'), 'and put back');
    },
    'hand back: a website that serves another certificate by now is left alone' => static function () use ($cpanel, $install, $serves, $pem, $else, $elseKey): void {
        $uapi = $cpanel();
        $uapi->served['blog.example.tld'] = [$else, $pem($elseKey)];
        $install($uapi);
        same(CertBundle::fingerprintOf($else), $serves($uapi, 'blog.example.tld'));
        same([], $uapi->argumentsOf('SSL::delete_ssl'));
        same([], $uapi->argumentsOf('SSL::start_autossl_check'));
    },
    'whm: a note when AutoSSL may replace certificates it did not issue' => static function (): void {
        $dir = sys_get_temp_dir() . '/sslplugin-autossl-' . bin2hex(random_bytes(5));
        mkdir($dir, 0700);
        $file = $dir . '/autossl.json';
        check(!WhmApp::autosslReplaces($file), 'no file: no note');
        file_put_contents($file, json_encode(['provider' => 'LetsEncrypt', 'metadata' => ['clobber_externally_signed' => '0']]));
        check(!WhmApp::autosslReplaces($file), 'option off');
        file_put_contents($file, json_encode(['provider' => 'LetsEncrypt', 'metadata' => ['clobber_externally_signed' => '1']]));
        check(WhmApp::autosslReplaces($file), 'option on');
        file_put_contents($file, json_encode(['provider' => '', 'metadata' => ['clobber_externally_signed' => 1]]));
        check(!WhmApp::autosslReplaces($file), 'AutoSSL switched off on the server');

        $guard = new FormGuard('/cpsess1', 'root');
        $view  = new View(dirname(__DIR__) . '/templates', ['self' => 'index.php', 'guard' => $guard]);
        file_put_contents($file, json_encode(['provider' => 'LetsEncrypt', 'metadata' => ['clobber_externally_signed' => '1']]));
        $html = (new WhmApp($guard, $view, static fn (): bool => true, $dir . '/config.json', $dir . '/index.json', $dir . '/cron', $file))->handle('GET', [], []);
        check(str_contains($html, 'AutoSSL may replace certificates it did not issue'), 'shown on the overview');
    },
];

<?php

declare(strict_types=1);

use SslPlugin\Cpanel\AccountDomains;
use SslPlugin\Cpanel\KeyService;
use SslPlugin\Cpanel\SiteCertificates;
use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\Environment;
use SslPlugin\Gateway\HttpResponse;
use SslPlugin\Order\CertBundle;
use SslPlugin\Order\Installer;
use SslPlugin\Order\Snapshot;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\Record;
use SslPlugin\Store\StoreData;

/*
 * A wildcard certificate and the account's websites one level below it.
 */

$home = static function (): string {
    $dir = sys_get_temp_dir() . '/sslplugin-wild-' . bin2hex(random_bytes(5));
    mkdir($dir, 0700);

    return (string)realpath($dir);
};
$conf = tempnam(sys_get_temp_dir(), 'spw');
file_put_contents($conf, "[req]\ndistinguished_name=dn\n[dn]\n[wild]\nsubjectAltName=DNS:*.example.tld,DNS:example.tld\n[shop]\nsubjectAltName=DNS:shop.example.tld\n");
$pair = static function (string $cn, string $ext) use ($conf): array {
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    openssl_pkey_export($key, $pem);
    openssl_x509_export(openssl_csr_sign(openssl_csr_new(['commonName' => $cn], $key, ['config' => $conf, 'digest_alg' => 'sha256']), null, $key, 200, ['config' => $conf, 'x509_extensions' => $ext, 'digest_alg' => 'sha256'], random_int(1000, 999999)), $cert);

    return ['key' => $pem, 'cert' => trim($cert)];
};
$wild  = $pair('*.example.tld', 'wild');
$other = $pair('shop.example.tld', 'shop');

/** cPanel with the given websites; $served = website => certificate it has now ('' = none) */
$cpanel = static function (array $served) use ($wild, $other): FakeUapi {
    $state = new ArrayObject(['served' => $served, 'installs' => [], 'wild' => $wild['cert']]);
    $rows  = [];
    foreach (array_keys($served) as $i => $name) {
        $rows[] = ['domain' => $name, 'type' => $i === 0 ? 'main_domain' : 'sub_domain', 'documentroot' => '/home/a/' . $name];
    }
    $fake = new FakeUapi([
        'DomainInfo::domains_data' => $rows,
        'SSL::show_key'            => static fn (array $a): array => ['key' => $a['id'] === 'key-wild' ? $wild['key'] : $other['key']],
        'SSL::installed_host'      => static fn (array $a): array => ['certificate' => ['id' => ($state['served'][$a['domain']] ?? '') === '' ? '' : $a['domain']]],
        'SSL::fetch_cert_info'     => static fn (array $a): array => ['certificate' => $state['served'][$a['id']], 'key' => '', 'cabundle' => null],
        'SSL::install_ssl'         => static function (array $a) use ($state): array {
            $served               = $state['served'];
            $served[$a['domain']] = $a['cert'];
            $state['served']      = $served;
            $state['installs']    = array_merge($state['installs'], [$a['domain']]);

            return [];
        },
        'SSL::list_keys'           => [['id' => 'key-wild'], ['id' => 'key-other']],
        'SSL::list_certs'          => [],
        'SSL::list_csrs'           => [],
    ]);
    $fake->state = $state;

    return $fake;
};
$record = static function (string $dir, ?array $installedOn = null) use ($wild): string {
    $r            = Record::create();
    $r->token     = rtrim(base64_encode(str_repeat('Ab3#', 9) . '0002'), '=');
    $r->stage     = Snapshot::STAGE_ISSUED;
    $r->names     = ['*.example.tld'];
    $r->keyId     = 'key-wild';
    $r->ownKeyIds = ['key-wild'];
    $r->checkedAt = time();
    if ($installedOn !== null) {
        $r->installed   = ['fingerprint' => CertBundle::fingerprintOf($wild['cert']), 'serial' => '01', 'not_before' => time() - 86400, 'not_after' => time() + 100 * 86400,
            'names' => ['*.example.tld', 'example.tld'], 'sites' => $installedOn, 'key_id' => 'key-wild', 'installed_at' => time() - 3600];
        $r->unseenSince = time(); // its daily look is due
    }
    (new AccountStore($dir, 's'))->update(static fn (StoreData $d) => $d->put($r));

    return $r->id;
};
$installer = static function (string $dir, FakeUapi $uapi) use ($wild): Installer {
    $files  = new HttpResponse(200, (string)json_encode(['files' => [['name' => 'cert.crt', 'content' => $wild['cert']]]]));
    $client = new Client(new FakeTransport($files), new Environment(Environment::SANDBOX));

    return new Installer($client, new AccountStore($dir, 's'), new KeyService($uapi), new AccountDomains($uapi), new SiteCertificates($uapi));
};

return [
    'wildcard: also installed on the websites one level below that have no certificate' => static function () use ($home, $cpanel, $record, $installer, $wild): void {
        $dir  = $home();
        $uapi = $cpanel(['example.tld' => '', 'shop.example.tld' => '', 'a.b.example.tld' => '', 'other.tld' => '']);
        $done = $installer($dir, $uapi)->install($record($dir));
        same(['example.tld', 'shop.example.tld'], array_keys($done['sites']), 'the domain and the website right below it');
        same($wild['cert'], $uapi->state['served']['shop.example.tld']);
        same('', $uapi->state['served']['a.b.example.tld'], 'two levels below is not covered');
        same('', $uapi->state['served']['other.tld'], 'another domain is not touched');
        same(['example.tld', 'shop.example.tld'], $done['record']->installed['sites']);
    },
    'wildcard: a website below that has its own certificate keeps it' => static function () use ($home, $cpanel, $record, $installer, $other): void {
        $dir  = $home();
        $uapi = $cpanel(['example.tld' => '', 'shop.example.tld' => $other['cert']]);
        $done = $installer($dir, $uapi)->install($record($dir));
        same(['example.tld'], array_keys($done['sites']));
        same($other['cert'], $uapi->state['served']['shop.example.tld'], 'left alone');
    },
    'wildcard: a website below that already has this order\'s certificate is looked after, a new one is picked up' => static function () use ($home, $cpanel, $record, $installer, $wild, $other): void {
        $dir  = $home();
        // shop lost the certificate (somebody put another one there), blog is new and has none
        $uapi = $cpanel(['example.tld' => $wild['cert'], 'shop.example.tld' => $other['cert'], 'blog.example.tld' => '']);
        $done = $installer($dir, $uapi)->install($record($dir, ['example.tld', 'shop.example.tld']));
        same($wild['cert'], $uapi->state['served']['shop.example.tld'], 'put back where this order was installed before');
        same($wild['cert'], $uapi->state['served']['blog.example.tld'], 'the new website gets it');
        $installs = $uapi->state['installs'];
        sort($installs);
        same(['blog.example.tld', 'shop.example.tld'], $installs, 'the main website already had it');
        $on = $done['record']->installed['sites'];
        sort($on);
        same(['blog.example.tld', 'example.tld', 'shop.example.tld'], $on);
    },
    'a name that only belongs to a website does not put the certificate on a website it does not name' => static function () use ($home, $cpanel, $record, $installer): void {
        $dir   = $home();
        $uapi  = $cpanel(['example.tld' => '', 'other.tld' => '']);
        $inner = new AccountDomains($uapi);
        // a panel where alias.tld is an alias of other.tld: the certificate (*.example.tld, example.tld) would name neither
        $domains = new class ($inner) implements \SslPlugin\Panel\Domains {
            public function __construct(private \SslPlugin\Panel\Domains $inner)
            {
            }

            public function all(): array
            {
                return $this->inner->all();
            }

            public function names(): array
            {
                return $this->inner->names();
            }

            public function owner(string $certificateName): ?array
            {
                return $certificateName === 'example.tld' ? $this->inner->owner('other.tld') : $this->inner->owner($certificateName);
            }

            public function contactEmail(): string
            {
                return '';
            }
        };
        $files  = new HttpResponse(200, (string)json_encode(['files' => [['name' => 'cert.crt', 'content' => (string)$uapi->state['wild']]]]));
        $client = new Client(new FakeTransport($files), new Environment(Environment::SANDBOX));
        $done   = (new Installer($client, new AccountStore($dir, 's'), new KeyService($uapi), $domains, new SiteCertificates($uapi)))->install($record($dir));
        same(['example.tld'], array_keys($done['sites']), 'other.tld is not named on the certificate, so it is left alone');
        same('', $uapi->state['served']['other.tld']);
    },
];

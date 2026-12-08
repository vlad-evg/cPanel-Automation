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
use SslPlugin\View\Status;

/*
 * A website that uses another certificate now: left alone on a panel that asks for it, put back when asked.
 */

$home = static function (): string {
    $dir = sys_get_temp_dir() . '/sslplugin-away-' . bin2hex(random_bytes(5));
    mkdir($dir, 0700);

    return (string)realpath($dir);
};
$conf = tempnam(sys_get_temp_dir(), 'spa');
file_put_contents($conf, "[req]\ndistinguished_name=dn\n[dn]\n[site]\nsubjectAltName=DNS:example.tld\n[ca]\nbasicConstraints=CA:TRUE\n");
$opts = ['config' => $conf, 'digest_alg' => 'sha256'];
$new  = static function (): array {
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    openssl_pkey_export($key, $pem);

    return [$key, $pem];
};
[$caKey] = $new();
$caCert  = openssl_csr_sign(openssl_csr_new(['commonName' => 'Test CA', 'organizationName' => 'Other Authority'], $caKey, $opts), null, $caKey, 300, $opts + ['x509_extensions' => 'ca'], 7);
$pair    = static function (bool $selfSigned) use ($new, $caKey, $caCert, $opts): array {
    [$key, $pem] = $new();
    $csr = openssl_csr_new(['commonName' => 'example.tld'], $key, $opts);
    openssl_x509_export(openssl_csr_sign($csr, $selfSigned ? null : $caCert, $selfSigned ? $key : $caKey, 200, $opts + ['x509_extensions' => 'site'], random_int(1000, 999999)), $cert);

    return ['key' => $pem, 'cert' => trim($cert)];
};
$ours  = $pair(false);
$other = $pair(false);
$self  = $pair(true);

$cpanel = static function (string $served) use ($ours): FakeUapi {
    $state = new ArrayObject(['served' => ['example.tld' => $served], 'installs' => []]);
    $fake  = new FakeUapi([
        'DomainInfo::domains_data' => [['domain' => 'example.tld', 'type' => 'main_domain', 'documentroot' => '/home/a/example.tld']],
        'SSL::show_key'            => static fn (array $a): array => ['key' => $ours['key']],
        'SSL::installed_host'      => static fn (array $a): array => ['certificate' => ['id' => ($state['served'][$a['domain']] ?? '') === '' ? '' : $a['domain']]],
        'SSL::fetch_cert_info'     => static fn (array $a): array => ['certificate' => $state['served'][$a['id']], 'key' => '', 'cabundle' => null],
        'SSL::install_ssl'         => static function (array $a) use ($state): array {
            $served               = $state['served'];
            $served[$a['domain']] = $a['cert'];
            $state['served']      = $served;
            $state['installs']    = array_merge($state['installs'], [$a['domain']]);

            return [];
        },
        'SSL::list_keys'           => [['id' => 'key-ours']],
        'SSL::list_certs'          => [],
        'SSL::list_csrs'           => [],
    ]);
    $fake->state = $state;

    return $fake;
};
$record = static function (string $dir, bool $installed = true) use ($ours): string {
    $r            = Record::create();
    $r->token     = rtrim(base64_encode(str_repeat('Ab3#', 9) . '0003'), '=');
    $r->stage     = Snapshot::STAGE_ISSUED;
    $r->names     = ['example.tld'];
    $r->keyId     = 'key-ours';
    $r->ownKeyIds = ['key-ours'];
    $r->checkedAt = time();
    if ($installed) {
        $r->installed   = ['fingerprint' => CertBundle::fingerprintOf($ours['cert']), 'serial' => '01', 'not_before' => time() - 86400, 'not_after' => time() + 100 * 86400,
            'names' => ['example.tld'], 'sites' => ['example.tld'], 'key_id' => 'key-ours', 'installed_at' => time() - 3600];
        $r->unseenSince = time(); // its daily look is due
    }
    (new AccountStore($dir, 's'))->update(static fn (StoreData $d) => $d->put($r));

    return $r->id;
};
$due = static function (string $dir, string $id): void {
    (new AccountStore($dir, 's'))->update(static function (StoreData $d) use ($id): void {
        $r              = $d->get($id);
        $r->unseenSince = time();
        $d->put($r);
    });
};
/** $leaves: the panel asks to leave another valid certificate alone (Plesk); without it the panel is cPanel as it was */
$installer = static function (string $dir, FakeUapi $uapi, bool $leaves = true) use ($ours): Installer {
    $files  = new HttpResponse(200, (string)json_encode(['files' => [['name' => 'cert.crt', 'content' => $ours['cert']]]]));
    $client = new Client(new FakeTransport($files), new Environment(Environment::SANDBOX));
    $inner  = new SiteCertificates($uapi);
    $sites  = !$leaves ? $inner : new class ($inner) implements \SslPlugin\Panel\Sites {
        public function __construct(private \SslPlugin\Panel\Sites $inner)
        {
        }

        public function current(string $domain): ?array
        {
            return $this->inner->current($domain);
        }

        public function fingerprint(string $domain): string
        {
            return $this->inner->fingerprint($domain);
        }

        public function install(string $domain, string $certificate, string $key, string $chain): void
        {
            $this->inner->install($domain, $certificate, $key, $chain);
        }

        public function restore(string $domain, array $previous): bool
        {
            return $this->inner->restore($domain, $previous);
        }

        public function leavesOtherCertificates(): bool
        {
            return true;
        }
    };

    return new Installer($client, new AccountStore($dir, 's'), new KeyService($uapi), new AccountDomains($uapi), $sites);
};

return [
    'another valid certificate on the website is left alone and the order shows as not in use' => static function () use ($home, $cpanel, $record, $installer, $due, $other): void {
        $dir  = $home();
        $uapi = $cpanel($other['cert']);
        $done = $installer($dir, $uapi)->install($record($dir));
        same([], $done['sites']);
        same($other['cert'], $uapi->state['served']['example.tld'], 'nothing was installed');
        same(['example.tld'], array_keys((array)$done['record']->away));
        same('Other Authority', $done['record']->away['example.tld']['issuer']);
        same([], $done['record']->installed['sites']);
        same(0, $done['record']->unseenSince, 'the daily look is done');
        same('Not in use', Status::of($done['record'])->label);
        // the next daily look leaves it alone again
        $due($dir, $done['record']->id);
        $again = $installer($dir, $uapi)->install($done['record']->id);
        same([], $uapi->state['installs']);
        same(['example.tld'], array_keys((array)$again['record']->away));
    },
    'the owner asks for it: the certificate is put back' => static function () use ($home, $cpanel, $record, $installer, $other, $ours): void {
        $dir  = $home();
        $uapi = $cpanel($other['cert']);
        $id   = $record($dir);
        $installer($dir, $uapi)->install($id);
        $done = $installer($dir, $uapi)->install($id, true);
        same(['example.tld'], array_keys($done['sites']));
        same($ours['cert'], $uapi->state['served']['example.tld']);
        same(null, $done['record']->away);
        same(['example.tld'], $done['record']->installed['sites']);
        same('Active', Status::of($done['record'])->label);
    },
    'a self-signed certificate is no choice: the website lost its certificate and gets it back' => static function () use ($home, $cpanel, $record, $installer, $self, $ours): void {
        $dir  = $home();
        $uapi = $cpanel($self['cert']);
        $done = $installer($dir, $uapi)->install($record($dir));
        same($ours['cert'], $uapi->state['served']['example.tld']);
        same(null, $done['record']->away);
    },
    'a first install takes the website over, whatever is there' => static function () use ($home, $cpanel, $record, $installer, $other, $ours): void {
        $dir  = $home();
        $uapi = $cpanel($other['cert']);
        $done = $installer($dir, $uapi)->install($record($dir, false));
        same($ours['cert'], $uapi->state['served']['example.tld']);
        same(null, $done['record']->away);
    },
    'a panel that does not ask for it keeps putting the certificate back' => static function () use ($home, $cpanel, $record, $installer, $other, $ours): void {
        $dir  = $home();
        $uapi = $cpanel($other['cert']);
        $done = $installer($dir, $uapi, false)->install($record($dir));
        same($ours['cert'], $uapi->state['served']['example.tld']);
        same(null, $done['record']->away);
    },
    'the website has this certificate again: no longer away' => static function () use ($home, $cpanel, $record, $installer, $due, $other, $ours): void {
        $dir  = $home();
        $uapi = $cpanel($other['cert']);
        $id   = $record($dir);
        $installer($dir, $uapi)->install($id);
        $uapi->state['served'] = ['example.tld' => $ours['cert']]; // bound again by hand in the panel
        $due($dir, $id);
        $done = $installer($dir, $uapi)->install($id);
        same(null, $done['record']->away);
        same(['example.tld'], $done['record']->installed['sites']);
        same([], $uapi->state['installs'], 'nothing had to be installed');
    },
];

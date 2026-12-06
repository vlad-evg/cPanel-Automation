<?php

declare(strict_types=1);

use SslPlugin\Cpanel\AccountDomains;
use SslPlugin\Cpanel\KeyService;
use SslPlugin\Cpanel\ProofDns;
use SslPlugin\Cpanel\ProofFile;
use SslPlugin\Cpanel\SiteCertificates;
use SslPlugin\Cpanel\UapiException;
use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\Environment;
use SslPlugin\Gateway\HttpResponse;
use SslPlugin\Gateway\TransportException;
use SslPlugin\Order\Enroller;
use SslPlugin\Order\Installer;
use SslPlugin\Order\Prover;
use SslPlugin\Order\Reissuer;
use SslPlugin\Order\Snapshot;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\Record;
use SslPlugin\Store\StoreData;
use SslPlugin\Worker\AccountJob;
use SslPlugin\Worker\Index;

$token = static fn (int $n = 0): string => rtrim(base64_encode(str_repeat('Ab3#', 9) . sprintf('%04d', $n)), '=');
$home  = static function (): string {
    $dir = sys_get_temp_dir() . '/sslplugin-job-' . bin2hex(random_bytes(5));
    mkdir($dir . '/public_html', 0755, true);

    return (string)realpath($dir);
};

// our key and a self-made certificate for it
$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
openssl_pkey_export($key, $keyPem);
$conf = tempnam(sys_get_temp_dir(), 'spj');
file_put_contents($conf, "[req]\ndistinguished_name=dn\n[dn]\n[leaf]\nsubjectAltName=DNS:example.tld\n");
openssl_x509_export(openssl_csr_sign(openssl_csr_new(['commonName' => 'example.tld'], $key, ['config' => $conf, 'digest_alg' => 'sha256']), null, $key, 30, ['config' => $conf, 'x509_extensions' => 'leaf', 'digest_alg' => 'sha256'], 77), $cert);
$cert = trim($cert);

$cpanel = static function (string $dir, array $more = []) use ($keyPem): FakeUapi {
    $state = new ArrayObject(['served' => '', 'installs' => 0, 'deleted' => []]);
    $fake  = new FakeUapi($more + [
        'DomainInfo::domains_data' => [['domain' => 'example.tld', 'type' => 'main_domain', 'documentroot' => $dir . '/public_html']],
        'SSL::show_key'            => ['key' => $keyPem],
        'SSL::installed_host'      => static fn (array $a): array => ['certificate' => ['id' => $state['served'] === '' ? '' : 'c1']],
        'SSL::fetch_cert_info'     => static fn (array $a): array => ['certificate' => $state['served'], 'key' => $keyPem, 'cabundle' => null],
        'SSL::install_ssl'         => static function (array $a) use ($state): array {
            $state['installs']++;
            $state['served'] = $a['cert'];

            return [];
        },
        'SSL::list_keys'           => [],
        'SSL::list_certs'          => [],
        'SSL::list_csrs'           => [],
    ]);
    $fake->state = $state;

    return $fake;
};
$order = static function (string $status, array $domains): HttpResponse {
    return new HttpResponse(200, (string)json_encode(['order' => ['id' => 7, 'status' => $status, 'total_amount' => 41.73],
        'items' => [['type' => 'certificate', 'product_id' => 'p', 'vendor' => ['status' => $status === 'active' ? 'valid' : 'awaiting validation'], 'domains' => $domains]]]));
};
$waiting = [['name' => 'example.tld', 'method' => 'https', 'approved' => false, 'validation' => ['file_name' => 'ABC.txt', 'value' => 'proof']]];
$proven  = [['name' => 'example.tld', 'method' => 'https', 'approved' => true]];
$files   = new HttpResponse(200, (string)json_encode(['files' => [['name' => 'cert.crt', 'content' => $cert]]]));

$job = static function (string $dir, FakeUapi $uapi, FakeTransport $transport): AccountJob {
    $store  = new AccountStore($dir, 'server-a');
    $client = new Client($transport, new Environment(Environment::SANDBOX));
    $keys   = new KeyService($uapi);
    $sites  = new AccountDomains($uapi);

    return new AccountJob($store, $client, new Enroller($client, $store, $keys), new Prover($client, $store, $sites, new ProofFile($dir), new ProofDns($uapi)),
        new Installer($client, $store, $keys, $sites, new SiteCertificates($uapi)), $keys, new Reissuer($client, $store, $keys));
};
$add = static function (string $dir, string $stage, callable $more = null) use ($token): string {
    static $n = 0;
    $record = Record::create();
    $record->token = $token(++$n);
    $record->stage = $stage;
    $record->names = ['example.tld'];
    $record->keyId = 'key-1';
    if ($more !== null) {
        $more($record);
    }
    (new AccountStore($dir, 'server-a'))->update(static fn (StoreData $d) => $d->put($record));

    return $record->id;
};

return [
    'job: an account without certificates is left alone, nothing is written' => static function () use ($home, $cpanel, $job): void {
        $dir       = $home();
        $transport = new FakeTransport(new TransportException('must not be called', false));
        same(['ran' => false, 'certificates' => []], $job($dir, $cpanel($dir), $transport)->run());
        check(!file_exists($dir . '/.sslplugin') && $transport->sent === [], 'no folder, no calls');
    },
    'job: a waiting order gets its proof placed and the authority asked, without a page' => static function () use ($home, $cpanel, $job, $add, $order, $waiting): void {
        $dir       = $home();
        $id        = $add($dir, Snapshot::STAGE_PENDING);
        $transport = new FakeTransport([$order('pending', $waiting), new HttpResponse(204, '')]);
        $report    = $job($dir, $cpanel($dir), $transport)->run();
        check($report['ran'], 'ran');
        same('proof', file_get_contents($dir . '/public_html/.well-known/pki-validation/ABC.txt'));
        check(str_ends_with($transport->sent[1]['url'], '/validation/recheck'), 'recheck asked');
        same(['name' => 'example.tld', 'names' => 1, 'stage' => 'pending', 'installed' => false], array_intersect_key($report['certificates'][0], ['name' => 1, 'names' => 1, 'stage' => 1, 'installed' => 1]));
        check(!str_contains((string)json_encode($report), 'Ab3'), 'the report carries no token');
        check(!str_contains((string)json_encode($report), '41.73'), 'and no cost');
    },
    'job: an issued certificate is installed and the proof taken away' => static function () use ($home, $cpanel, $job, $add, $order, $proven, $files, $cert): void {
        $dir  = $home();
        mkdir($dir . '/public_html/.well-known/pki-validation', 0755, true);
        $path = $dir . '/public_html/.well-known/pki-validation/ABC.txt';
        file_put_contents($path, 'proof');
        $id   = $add($dir, Snapshot::STAGE_PENDING, static function (Record $r) use ($path): void {
            $r->proofs = ['example.tld' => ['kind' => 'file', 'path' => $path, 'placed_at' => 1]];
        });
        $uapi   = $cpanel($dir);
        $report = $job($dir, $uapi, new FakeTransport([$order('active', $proven), $files]))->run();
        same($cert, $uapi->state['served'], 'installed');
        check(!file_exists($path), 'proof removed');
        check($report['certificates'][0]['installed'] === true && $report['certificates'][0]['sites'] === ['example.tld'], 'reported');

        // the next run has nothing to do for a day
        $quiet = new FakeTransport(new TransportException('must not be called', false));
        $job($dir, $uapi, $quiet)->run();
        same([], $quiet->sent, 'an installed certificate is not polled every run');
        same(1, $uapi->state['installs']);
    },
    'job: a failed install is recorded and not hammered; it is tried again after an hour' => static function () use ($home, $cpanel, $job, $add, $order, $proven, $files): void {
        $dir   = $home();
        $id    = $add($dir, Snapshot::STAGE_ISSUED);
        $store = new AccountStore($dir, 'server-a');
        $bad   = $cpanel($dir, ['SSL::install_ssl' => new UapiException('SSL::install_ssl', ['The web server refused it'])]);
        $job($dir, $bad, new FakeTransport([$order('active', $proven), $files]))->run();
        $record = $store->read()->get($id);
        check($record->installed === null && str_contains($record->lastError, 'refused') && $record->operation === null, 'failure kept in customer wording');

        $soon = new FakeTransport([$order('active', $proven), $files]);
        $job($dir, $bad, $soon)->run();
        same(1, count($soon->sent), 'looked at the order, did not download or install again');

        $store->update(static function (StoreData $d) use ($id): void {
            $r = $d->get($id);
            $r->installTriedAt = time() - 4000;
            $d->put($r);
        });
        $good = $cpanel($dir);
        $job($dir, $good, new FakeTransport([$order('active', $proven), $files]))->run();
        $record = $store->read()->get($id);
        check($record->installed !== null && $record->lastError === '', 'second try an hour later succeeds and clears the problem');
    },
    'job: one certificate in trouble does not stop the next; a second run at the same time steps aside' => static function () use ($home, $cpanel, $job, $add, $order, $waiting): void {
        $dir = $home();
        $add($dir, Snapshot::STAGE_PENDING);
        $add($dir, Snapshot::STAGE_PENDING);
        $transport = new FakeTransport([new TransportException('down', false), $order('pending', $waiting), new HttpResponse(204, '')]);
        $report    = $job($dir, $cpanel($dir), $transport)->run();
        same(2, count($report['certificates']));
        check(is_file($dir . '/public_html/.well-known/pki-validation/ABC.txt'), 'the second certificate was still handled');

        $held = fopen($dir . '/.sslplugin/job.lock', 'c');
        flock($held, LOCK_EX);
        $second = new FakeTransport(new TransportException('must not be called', false));
        check($job($dir, $cpanel($dir), $second)->run()['ran'] === false && $second->sent === [], 'second run does nothing');
        flock($held, LOCK_UN);
    },
    'job: a certificate the customer has not set up yet is not touched' => static function () use ($home, $cpanel, $job, $add): void {
        $dir = $home();
        $add($dir, Snapshot::STAGE_NEW, static function (Record $r): void {
            $r->names = [];
            $r->keyId = '';
        });
        $transport = new FakeTransport(new TransportException('must not be called', false));
        check($job($dir, $cpanel($dir), $transport)->run()['ran'], 'ran');
        same([], $transport->sent);
    },
    'index: what an account reports is cut down to known, harmless values' => static function (): void {
        $rows = Index::clean(['certificates' => [
            ['name' => 'Example.tld', 'names' => 2, 'stage' => 'issued', 'installed' => true, 'not_after' => 1900000000, 'sites' => ['example.tld', '<script>', 5], 'problem' => "line\nbreak " . str_repeat('x', 500), 'checked_at' => 5, 'token' => 'secret'],
            ['name' => '<img src=x>', 'stage' => 'made-up', 'installed' => 'yes', 'not_after' => -5],
            'not a row',
        ]]);
        same(2, count($rows));
        same('example.tld', $rows[0]['name']);
        same(['example.tld'], $rows[0]['sites']);
        check(!isset($rows[0]['token']) && strlen($rows[0]['problem']) === 300 && !str_contains($rows[0]['problem'], "\n"), 'unknown fields dropped, text capped');
        same(['name' => '', 'stage' => 'unknown', 'installed' => false, 'not_after' => 0], array_intersect_key($rows[1], ['name' => 1, 'stage' => 1, 'installed' => 1, 'not_after' => 1]));
        same([], Index::clean('garbage'));
        same(200, count(Index::clean(['certificates' => array_fill(0, 500, ['name' => 'a.tld'])])));

        $file = sys_get_temp_dir() . '/sslplugin-index-' . bin2hex(random_bytes(4)) . '.json';
        check(Index::write(['alice' => $rows], $file), 'written');
        same('0600', substr(sprintf('%o', fileperms($file)), -4));
        same('example.tld', json_decode((string)file_get_contents($file), true)['accounts']['alice'][0]['name']);
    },
];

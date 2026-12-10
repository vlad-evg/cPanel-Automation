<?php

declare(strict_types=1);

use SslPlugin\Config;
use SslPlugin\Cpanel\AccountDomains;
use SslPlugin\Cpanel\KeyService;
use SslPlugin\Cpanel\ProofDns;
use SslPlugin\Cpanel\ProofFile;
use SslPlugin\Cpanel\SiteCertificates;
use SslPlugin\Cpanel\Uapi;
use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\Environment;
use SslPlugin\Gateway\HttpResponse;
use SslPlugin\Gateway\TransportException;
use SslPlugin\Order\CertBundle;
use SslPlugin\Order\Enroller;
use SslPlugin\Order\Installer;
use SslPlugin\Order\Prover;
use SslPlugin\Order\Redeemer;
use SslPlugin\Order\Reissuer;
use SslPlugin\Order\Snapshot;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\Record;
use SslPlugin\Store\StoreData;
use SslPlugin\View\Status;
use SslPlugin\View\View;
use SslPlugin\Web\CpanelApp;
use SslPlugin\Web\FormGuard;
use SslPlugin\Worker\AccountJob;

$token = rtrim(base64_encode(str_repeat('Tk9#', 10)), '=');
$home  = static function (): string {
    $dir = sys_get_temp_dir() . '/sslplugin-takeover-' . bin2hex(random_bytes(5));
    mkdir($dir . '/public_html', 0755, true);

    return (string)realpath($dir);
};
$day = 86400;

$conf = tempnam(sys_get_temp_dir(), 'spt');
file_put_contents($conf, "[req]\ndistinguished_name=dn\n[dn]\n[leaf]\nsubjectAltName=DNS:example.tld\n");
$pair = static function (int $serial) use ($conf): array {
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    openssl_pkey_export($key, $pem);
    openssl_x509_export(openssl_csr_sign(openssl_csr_new(['commonName' => 'example.tld'], $key, ['config' => $conf, 'digest_alg' => 'sha256']), null, $key, 200, ['config' => $conf, 'x509_extensions' => 'leaf', 'digest_alg' => 'sha256'], $serial), $cert);

    return ['key' => $pem, 'cert' => trim($cert)];
};
$ours  = $pair(1); // installed here, key "key-old"
$other = $pair(2); // made somewhere else
$fresh = $pair(3); // the key cPanel hands out next, "key-new"

/** @param array<string,string> $uploaded keys in cPanel besides our own: id => PEM */
$cpanel = static function (string $dir, array $uploaded = []) use ($ours, $fresh): FakeUapi {
    $state = new ArrayObject(['served' => $ours['cert'], 'keys' => ['key-old' => $ours['key'], 'key-new' => $fresh['key']] + $uploaded]);
    $fake  = new FakeUapi([
        'DomainInfo::domains_data' => [['domain' => 'example.tld', 'type' => 'main_domain', 'documentroot' => $dir . '/public_html']],
        'SSL::generate_key'        => ['id' => 'key-new', 'created' => 1],
        'SSL::show_key'            => static fn (array $a): array => ['key' => $state['keys'][$a['id']] ?? ''],
        'SSL::installed_host'      => static fn (array $a): array => ['certificate' => ['id' => 'c1']],
        'SSL::fetch_cert_info'     => static fn (array $a): array => ['certificate' => $state['served'], 'key' => $ours['key'], 'cabundle' => null],
        'SSL::install_ssl'         => static function (array $a) use ($state): array {
            $state['served'] = $a['cert'];

            return [];
        },
        'SSL::list_keys'           => static fn (array $a): array => array_map(static fn (string $id): array => ['id' => $id], array_keys($state['keys'])),
        'SSL::list_certs'          => [],
        'SSL::list_csrs'           => [],
    ]);
    $fake->state = $state;

    return $fake;
};
$order = static function (string $status, bool $approved = true): HttpResponse {
    return new HttpResponse(200, (string)json_encode(['order' => ['id' => 7, 'status' => $status],
        'items' => [['type' => 'certificate', 'product_id' => 'p', 'vendor' => ['status' => null],
            'domains' => [['name' => 'example.tld', 'method' => 'http', 'approved' => $approved, 'validation' => ['file_name' => 'T.txt', 'value' => 'proof']]]]]]));
};
$issued  = $order('active');
$waiting = $order('pending', false);
$files   = static fn (array $which): HttpResponse => new HttpResponse(200, (string)json_encode(['files' => [['name' => 'cert.crt', 'content' => $which['cert']]]]));
$never   = new TransportException('must not be called', false);

$add = static function (string $dir, string $server = 's', ?callable $more = null) use ($token, $ours, $day): string {
    $record            = Record::create();
    $record->token     = $token;
    $record->stage     = Snapshot::STAGE_ISSUED;
    $record->names     = ['example.tld'];
    $record->keyId     = 'key-old';
    $record->keyType   = 'ecdsa-prime256v1';
    $record->ownKeyIds = ['key-old'];
    $record->checkedAt = time();
    $record->filesSeenAt = time();
    $record->installed = ['fingerprint' => CertBundle::fingerprintOf($ours['cert']), 'serial' => '01', 'not_before' => time() - 100 * $day, 'not_after' => time() + 100 * $day,
        'names' => ['example.tld'], 'sites' => ['example.tld'], 'key_id' => 'key-old', 'installed_at' => time() - $day];
    if ($more !== null) {
        $more($record);
    }
    (new AccountStore($dir, $server))->update(static fn (StoreData $d) => $d->put($record));

    return $record->id;
};
$read = static fn (string $dir, string $id, string $server = 's'): Record => (new AccountStore($dir, $server))->read()->get($id);
$job  = static function (string $dir, Uapi $uapi, FakeTransport $transport, string $server = 's'): AccountJob {
    $store  = new AccountStore($dir, $server);
    $client = new Client($transport, new Environment(Environment::SANDBOX));
    $keys   = new KeyService($uapi);
    $sites  = new AccountDomains($uapi);

    return new AccountJob($store, $client, new Enroller($client, $store, $keys), new Prover($client, $store, $sites, new ProofFile($dir), new ProofDns($uapi)),
        new Installer($client, $store, $keys, $sites, new SiteCertificates($uapi)), $keys, new Reissuer($client, $store, $keys));
};
$guard = new FormGuard('/cpsess1234567890', 'alice');
$app   = static function (string $dir, FakeUapi $uapi, FakeTransport $transport, string $server = 's') use ($guard): CpanelApp {
    $view = new View(dirname(__DIR__) . '/templates', ['self' => CpanelApp::SELF, 'guard' => $guard]);

    return new CpanelApp(new AccountStore($dir, $server), new Client($transport, new Environment(Environment::SANDBOX)), new Config(['environment' => 'sandbox']), $guard, $view, $uapi);
};
$form = static fn (string $action, array $fields = []): array => $fields + [FormGuard::FIELD => $guard->token($action)];
/** the order was reissued somewhere else: this server saw it waiting, and now it is issued again */
$elsewhere = static function (string $dir, string $id): void {
    (new AccountStore($dir, 's'))->update(static function (StoreData $d) use ($id): void {
        $r        = $d->get($id);
        $r->stage = Snapshot::STAGE_PENDING;
        $d->put($r);
    });
};

return [
    'unseen: an order that issues again without a request from here is marked for a look' => static function () use ($home, $add, $read, $issued): void {
        $dir    = $home();
        $record = $read($dir, $add($dir));
        $record->stage = Snapshot::STAGE_PENDING;
        Redeemer::apply($record, Snapshot::fromGateway(json_decode($issued->body, true)));
        check($record->unseenSince > 0 && Installer::due($record), 'a look is due');
        check(!Reissuer::due($record, time() + 300 * 86400), 'and nothing is requested before it was looked at');

        $own = $read($dir, $add($dir));
        $own->stage = Snapshot::STAGE_PENDING;
        $own->keyId = 'key-new'; // our own replacement is on its way
        Redeemer::apply($own, Snapshot::fromGateway(json_decode($issued->body, true)));
        same(0, $own->unseenSince, 'our own replacement is not a surprise');
    },
    'takeover: a certificate made elsewhere is noticed, the website is left alone, and nothing happens on its own' => static function () use ($home, $add, $read, $cpanel, $job, $elsewhere, $issued, $files, $ours, $other, $never): void {
        $dir  = $home();
        $id   = $add($dir);
        $uapi = $cpanel($dir);
        $elsewhere($dir, $id);

        $transport = new FakeTransport([$issued, $files($other)]);
        $report    = $job($dir, $uapi, $transport)->run();
        $record    = $read($dir, $id);
        check($record->foreign !== null && $record->unseenSince === 0, 'noted as made for another key');
        same($ours['cert'], $uapi->state['served'], 'the website keeps its certificate');
        same('key-old', $record->installed['key_id']);
        same('Needs your decision', Status::of($record)->label);
        check(str_contains($report['certificates'][0]['problem'], 'somewhere else'), 'the hosting provider sees it too');
        check(!Installer::due($record) && !Reissuer::due($record, time() + 300 * 86400), 'no install attempts, no automatic reissue, even near the end');
        check(Reissuer::possible($record), 'but the owner can take over');

        $record->checkedAt = 0;
        (new AccountStore($dir, 's'))->update(static fn (StoreData $d) => $d->put($record));
        $transport = new FakeTransport([$issued, $never]);
        $job($dir, $uapi, $transport)->run();
        same(1, count($transport->sent), 'the next run reads the status only');
    },
    'daily look: a certificate replaced elsewhere is found even when the order was never seen waiting' => static function () use ($home, $add, $read, $cpanel, $job, $issued, $files, $ours, $other, $day): void {
        $dir  = $home();
        $id   = $add($dir, 's', static function (Record $r) use ($day): void {
            $r->checkedAt   = time() - 2 * $day;
            $r->filesSeenAt = time() - 2 * $day;
        });
        $uapi = $cpanel($dir);
        $job($dir, $uapi, new FakeTransport([$issued, $files($other)]))->run();
        $record = $read($dir, $id);
        check($record->foreign !== null, 'noticed by comparing the certificate itself');
        same($ours['cert'], $uapi->state['served'], 'website untouched');

        // the usual day: same certificate, nothing changes, and a website that lost it gets it back
        $dir  = $home();
        $id   = $add($dir, 's', static function (Record $r) use ($day): void {
            $r->checkedAt   = time() - 2 * $day;
            $r->filesSeenAt = time() - 2 * $day;
        });
        $uapi = $cpanel($dir);
        $was  = $read($dir, $id)->installed['installed_at'];
        $job($dir, $uapi, new FakeTransport([$issued, $files($ours)]))->run();
        $record = $read($dir, $id);
        same(0, count($uapi->argumentsOf('SSL::install_ssl')), 'nothing reinstalled');
        check($record->foreign === null && $record->lastError === '' && $record->installed['installed_at'] === $was, 'and the record is as it was');
    },
    'takeover: a token added for an order that is already issued gets its names from the certificate' => static function () use ($home, $add, $read, $cpanel, $job, $files, $ours): void {
        $dir = $home();
        $id  = $add($dir, 's', static function (Record $r): void {
            $r->names       = [];
            $r->keyId       = '';
            $r->ownKeyIds   = [];
            $r->installed   = null;
            $r->unseenSince = time();
        });
        // the Gateway names no domains for an order that is issued
        $plain = new HttpResponse(200, (string)json_encode(['order' => ['id' => 7, 'status' => 'active'], 'items' => [['type' => 'certificate', 'product_id' => 'p', 'vendor' => ['status' => null], 'domains' => []]]]));
        $job($dir, $cpanel($dir), new FakeTransport([$plain, $files($ours)]))->run();
        $record = $read($dir, $id);
        check($record->installed !== null, 'installed with the key that was found here');
        same(['example.tld'], $record->names);
    },
    'website gone: a key that left with its website is not "replaced somewhere else", and the certificate returns with the website' => static function () use ($home, $add, $read, $cpanel, $job, $issued, $files, $other): void {
        $dir = $home();
        $id  = $add($dir, 's', static function (Record $r): void {
            $r->installed = null; // the look at the websites found it gone
        });
        // the website belongs to somebody else now, and the panel kept the key with it
        $gone = new class($cpanel($dir)) implements Uapi {
            public function __construct(private Uapi $inner)
            {
            }

            public function call(string $module, string $function, array $arguments = []): mixed
            {
                return $module . '::' . $function === 'DomainInfo::domains_data'
                    ? [['domain' => 'other.tld', 'type' => 'main_domain', 'documentroot' => '/nowhere']]
                    : $this->inner->call($module, $function, $arguments);
            }
        };
        $job($dir, $gone, new FakeTransport([$issued, $files($other)]))->run();
        $record = $read($dir, $id);
        check($record->foreign === null, 'no decision is asked for');
        check(str_contains($record->lastError, 'not part of this account'), 'it says why: ' . $record->lastError);
        check($record->installed === null && Installer::due($record), 'and it is tried again');

        // the website is back, with its key
        (new AccountStore($dir, 's'))->update(static function (StoreData $d) use ($id): void {
            $r                 = $d->get($id);
            $r->installTriedAt = 0;
            $d->put($r);
        });
        $uapi = $cpanel($dir, ['key-back' => $other['key']]);
        $job($dir, $uapi, new FakeTransport([$issued, $files($other)]))->run();
        $record = $read($dir, $id);
        same($other['cert'], $uapi->state['served']);
        check($record->installed !== null && $record->lastError === '', 'installed again by itself');
    },
    'website gone: an order that lost its websites does not take a website back from the order that holds it now' => static function () use ($home, $add, $read, $cpanel, $job, $issued, $files, $ours, $other): void {
        $dir  = $home();
        // this order's websites left the account; meanwhile another order of the account protects example.tld
        $lost = $add($dir, 's', static function (Record $r): void {
            $r->installed   = null;
            $r->lostSitesAt = time() - 3600;
            $r->keyId       = 'key-back';
            $r->ownKeyIds   = ['key-back'];
        });
        $holder = $add($dir, 's', static function (Record $r): void {
            $r->token = rtrim(base64_encode(str_repeat('Hd7#', 10)), '=');
        });
        $uapi = $cpanel($dir, ['key-back' => $other['key']]);
        $job($dir, $uapi, new FakeTransport([$issued, $files($other), $issued, $files($ours)]))->run();
        same($ours['cert'], $uapi->state['served'], 'the website keeps the certificate of the order that holds it');
        $record = $read($dir, $lost);
        same(null, $record->installed);
        same($holder, $record->replacedBy, 'and this order steps back');

        // without that history (a first install) the same order takes the website, as before
        $dir2  = $home();
        $first = $add($dir2, 's', static function (Record $r): void {
            $r->installed = null;
            $r->keyId     = 'key-back';
            $r->ownKeyIds = ['key-back'];
        });
        $add($dir2, 's', static function (Record $r): void {
            $r->token = rtrim(base64_encode(str_repeat('Hd7#', 10)), '=');
        });
        $uapi2 = $cpanel($dir2, ['key-back' => $other['key']]);
        $job($dir2, $uapi2, new FakeTransport([$issued, $files($other), $issued, $files($ours)]))->run();
        same($other['cert'], $uapi2->state['served'], 'a first install still takes the website over');
        check($read($dir2, $first)->installed !== null && $read($dir2, $first)->lostSitesAt === 0, 'installed');
    },
    'takeover: once the private key is uploaded to cPanel the certificate is installed with it' => static function () use ($home, $add, $read, $cpanel, $app, $form, $elsewhere, $issued, $files, $other, $job): void {
        $dir = $home();
        $id  = $add($dir);
        $elsewhere($dir, $id);
        $job($dir, $cpanel($dir), new FakeTransport([$issued, $files($other)]))->run();
        check($read($dir, $id)->foreign !== null, 'waiting for a decision');

        // still not there: says so, changes nothing
        $html = $app($dir, $cpanel($dir), new FakeTransport([$issued, $files($other)]))->handle('POST', ['page' => 'view', 'id' => $id], $form('install:' . $id, ['do' => 'install']));
        check(str_contains($html, 'still not on this server') && str_contains($html, 'Take over here'), 'looked again, no key');

        $uapi = $cpanel($dir, ['key-uploaded' => $other['key']]);
        $html = $app($dir, $uapi, new FakeTransport([$issued, $files($other)]))->handle('POST', ['page' => 'view', 'id' => $id], $form('install:' . $id, ['do' => 'install']));
        check(str_contains($html, 'Certificate installed'), 'installed');
        $record = $read($dir, $id);
        same($other['cert'], $uapi->state['served']);
        same('key-uploaded', $record->keyId);
        same('key-uploaded', $record->installed['key_id']);
        check($record->foreign === null && $record->lastError === '', 'settled');
        check(!in_array('key-uploaded', $record->ownKeyIds, true), 'the uploaded key is the customer\'s: cleanup never deletes it');
        same('Active', Status::of($record)->label);
    },
    'takeover: "take over here" asks first, then requests a certificate for a key of this server' => static function () use ($home, $add, $read, $cpanel, $app, $form, $elsewhere, $issued, $waiting, $files, $other, $job): void {
        $dir  = $home();
        $id   = $add($dir);
        $uapi = $cpanel($dir);
        $elsewhere($dir, $id);
        $job($dir, $uapi, new FakeTransport([$issued, $files($other)]))->run();

        $page = $app($dir, $uapi, new FakeTransport($issued))->handle('GET', ['page' => 'reissue', 'id' => $id], []);
        check(str_contains($page, 'Take over this certificate') && str_contains($page, 'name="confirm"'), 'the confirmation page speaks of taking over');

        $transport = new FakeTransport([$issued, new HttpResponse(200, '{}'), $waiting, $waiting, new HttpResponse(204, '')]);
        $html      = $app($dir, $uapi, $transport)->handle('POST', ['page' => 'reissue', 'id' => $id], $form('reissue:' . $id, ['confirm' => '1']));
        check(str_contains($html, 'A new certificate was requested'), 'requested');
        $record = $read($dir, $id);
        check($record->foreign === null && $record->manage === '' && $record->keyId === 'key-new', 'this server owns the next certificate');
        same('Replacing', Status::of($record)->label);
    },
    'elsewhere: left to the other system, this server stops replacing and only looks once a day' => static function () use ($home, $add, $read, $cpanel, $app, $form, $job, $elsewhere, $issued, $files, $other, $day): void {
        $dir = $home();
        $id  = $add($dir, 's', static function (Record $r) use ($day): void {
            $r->installed['not_after'] = time() + 3 * $day; // would be replaced by now
        });
        $elsewhere($dir, $id);
        $job($dir, $cpanel($dir), new FakeTransport([$issued, $files($other)]))->run();

        $html = $app($dir, $cpanel($dir), new FakeTransport($issued))->handle('POST', ['page' => 'view', 'id' => $id], $form('elsewhere:' . $id, ['do' => 'elsewhere']));
        check(str_contains($html, 'Left to the other system') && str_contains($html, 'Managed elsewhere'), 'confirmed on the page');
        $record = $read($dir, $id);
        check($record->manage === 'elsewhere' && $record->lastError === '', 'no longer reported as a problem');
        check(!Reissuer::due($record), 'never replaced from here, even three days before the end');

        // the same day: status only. A day later: one look at the files; with the key uploaded it is installed.
        $transport = new FakeTransport([$issued, $files($other)]);
        $record->checkedAt = 0;
        (new AccountStore($dir, 's'))->update(static fn (StoreData $d) => $d->put($record));
        $job($dir, $cpanel($dir), $transport)->run();
        same(1, count($transport->sent), 'not looked at twice a day');

        $record = $read($dir, $id);
        $record->checkedAt = 0;
        $record->filesSeenAt = time() - 2 * $day;
        (new AccountStore($dir, 's'))->update(static fn (StoreData $d) => $d->put($record));
        $uapi = $cpanel($dir, ['key-uploaded' => $other['key']]);
        $job($dir, $uapi, new FakeTransport([$issued, $files($other)]))->run();
        $record = $read($dir, $id);
        same($other['cert'], $uapi->state['served'], 'the new version is installed once its key is here');
        check($record->manage === 'elsewhere' && $record->foreign === null, 'and it stays managed elsewhere');

        $html = $app($dir, $uapi, new FakeTransport($issued))->handle('POST', ['page' => 'view', 'id' => $id], ['do' => 'here']);
        check(str_contains($html, 'Nothing was changed') && $read($dir, $id)->manage === 'elsewhere', 'switching back needs our form');
        $app($dir, $uapi, new FakeTransport($issued))->handle('POST', ['page' => 'view', 'id' => $id], $form('here:' . $id, ['do' => 'here']));
        same('', $read($dir, $id)->manage);
    },
    'server move: everything waits until the owner confirms, then each certificate is checked' => static function () use ($home, $add, $read, $cpanel, $app, $form, $job, $issued, $files, $ours, $never): void {
        $dir = $home();
        $id  = $add($dir, 'old-server', static function (Record $r): void {
            $r->installed['not_after'] = time() + 86400; // overdue for replacement
        });
        $uapi = $cpanel($dir);
        $uapi->state['served'] = ''; // the new server's website has no certificate yet

        $transport = new FakeTransport($never);
        $report    = $job($dir, $uapi, $transport, 'new-server')->run();
        check(!$report['ran'] && $transport->sent === [] && $uapi->calls === [], 'the job touches nothing');
        check(str_contains($report['certificates'][0]['problem'], 'Moved from another server'), 'and says why');

        $list = $app($dir, $uapi, $transport, 'new-server')->handle('GET', ['page' => 'view', 'id' => $id], []);
        check(str_contains($list, 'moved from another server') && str_contains($list, 'Manage them on this server'), 'every page leads to the question');
        $app($dir, $uapi, $transport, 'new-server')->handle('POST', ['page' => 'reissue', 'id' => $id], $form('reissue:' . $id, ['confirm' => '1']));
        $app($dir, $uapi, $transport, 'new-server')->handle('POST', [], ['do' => 'claim']);
        check($transport->sent === [] && (new AccountStore($dir, 'new-server'))->isFromAnotherServer((new AccountStore($dir, 'new-server'))->read()), 'nothing starts without the confirmation form');

        $done = $app($dir, $uapi, $transport, 'new-server')->handle('POST', [], $form('claim', ['do' => 'claim']));
        check(str_contains($done, 'now managed on this server') && !str_contains($done, 'Manage them on this server'), 'confirmed');
        check($read($dir, $id, 'new-server')->unseenSince > 0, 'the certificate is due for a look');

        // the key came along with the account: the website gets its certificate back
        $job($dir, $uapi, new FakeTransport([$issued, $files($ours)]), 'new-server')->run();
        same($ours['cert'], $uapi->state['served'], 'installed on the new server');
        $record = $read($dir, $id, 'new-server');
        check($record->unseenSince === 0 && $record->foreign === null && $record->lastError === '', 'and the certificate is in normal care again');
        same('Active', Status::of($record)->label);
    },
    'server move: a key that did not come along leads to the take-over question, not to an error loop' => static function () use ($home, $add, $read, $cpanel, $job, $issued, $files, $ours): void {
        $dir  = $home();
        $id   = $add($dir, 'old-server');
        $uapi = $cpanel($dir);
        unset($uapi->state['keys']['key-old']);
        (new AccountStore($dir, 'new-server'))->claim();

        $job($dir, $uapi, new FakeTransport([$issued, $files($ours)]), 'new-server')->run();
        $record = $read($dir, $id, 'new-server');
        check($record->foreign !== null && Reissuer::possible($record), 'the owner is asked');
        same('Needs your decision', Status::of($record)->label);
    },
];

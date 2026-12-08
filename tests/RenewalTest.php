<?php

declare(strict_types=1);

use SslPlugin\Config;
use SslPlugin\Cpanel\AccountDomains;
use SslPlugin\Cpanel\KeyService;
use SslPlugin\Cpanel\ProofDns;
use SslPlugin\Cpanel\ProofFile;
use SslPlugin\Cpanel\SiteCertificates;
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
use SslPlugin\Order\Renewal;
use SslPlugin\Order\Snapshot;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\Record;
use SslPlugin\Store\StoreData;
use SslPlugin\View\Status;
use SslPlugin\View\View;
use SslPlugin\Web\CpanelApp;
use SslPlugin\Web\FormGuard;
use SslPlugin\Whm\Overview;
use SslPlugin\Worker\AccountJob;
use SslPlugin\Worker\Index;

$tokenOld = rtrim(base64_encode(str_repeat('Tk9#', 10)), '=');
$tokenNew = rtrim(base64_encode(str_repeat('Rn7#', 10)), '=');
$home     = static function (): string {
    $dir = sys_get_temp_dir() . '/sslplugin-renewal-' . bin2hex(random_bytes(5));
    mkdir($dir . '/public_html', 0755, true);

    return (string)realpath($dir);
};
$day = 86400;

$conf = tempnam(sys_get_temp_dir(), 'spr');
file_put_contents($conf, "[req]\ndistinguished_name=dn\n[dn]\n[leaf]\nsubjectAltName=DNS:example.tld\n");
$pair = static function (int $serial) use ($conf): array {
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    openssl_pkey_export($key, $pem);
    openssl_x509_export(openssl_csr_sign(openssl_csr_new(['commonName' => 'example.tld'], $key, ['config' => $conf, 'digest_alg' => 'sha256']), null, $key, 200, ['config' => $conf, 'x509_extensions' => 'leaf', 'digest_alg' => 'sha256'], $serial), $cert);

    return ['key' => $pem, 'cert' => trim($cert)];
};
$ours  = $pair(1); // the old order's certificate, key "key-old"
$fresh = $pair(2); // the renewed order's certificate, key "key-new"

$cpanel = static function (string $dir) use ($ours, $fresh): FakeUapi {
    $state = new ArrayObject(['served' => $ours['cert'], 'keys' => ['key-old' => $ours['key'], 'key-new' => $fresh['key']]]);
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
/** @param int|null $ends when the order ends; null = the Gateway does not say */
$order = static function (string $status, ?int $ends = null, bool $names = true): HttpResponse {
    $item = ['type' => 'certificate', 'product_id' => 'p', 'vendor' => ['status' => null],
        'domains' => $names ? [['name' => 'example.tld', 'method' => 'http', 'approved' => true]] : []];
    if ($ends !== null) {
        $item['subscription'] = ['begin' => gmdate('c', $ends - 365 * 86400), 'end' => gmdate('c', $ends)];
    }

    return new HttpResponse(200, (string)json_encode(['order' => ['id' => 7, 'status' => $status, 'total_amount' => 41.73], 'items' => [$item]]));
};
$files = static fn (array $which): HttpResponse => new HttpResponse(200, (string)json_encode(['files' => [['name' => 'cert.crt', 'content' => $which['cert']]]]));
$never = new TransportException('must not be called', false);

/** an installed certificate of the old order; $endsIn = days until the order ends, $certLeft = days until the certificate does */
$old = static function (string $dir, int $endsIn = 20, int $certLeft = 20, ?callable $more = null) use ($tokenOld, $ours, $day): string {
    $record              = Record::create();
    $record->token       = $tokenOld;
    $record->stage       = Snapshot::STAGE_ISSUED;
    $record->names       = ['example.tld', 'www.example.tld'];
    $record->keyId       = 'key-old';
    $record->keyType     = 'ecdsa-prime256v1';
    $record->ownKeyIds   = ['key-old'];
    $record->checkedAt   = time();
    $record->filesSeenAt = time();
    $record->orderEndsAt = time() + $endsIn * $day + 3600;
    $record->installed   = ['fingerprint' => CertBundle::fingerprintOf($ours['cert']), 'serial' => '01', 'not_before' => time() - 180 * $day, 'not_after' => time() + $certLeft * $day,
        'names' => ['example.tld'], 'sites' => ['example.tld'], 'key_id' => 'key-old', 'installed_at' => time() - $day];
    if ($more !== null) {
        $more($record);
    }
    (new AccountStore($dir, 's'))->update(static fn (StoreData $d) => $d->put($record));

    return $record->id;
};
/** the renewed order's record, as far as $stage */
$next = static function (string $dir, string $stage = Snapshot::STAGE_NEW, string $renews = '') use ($tokenNew): string {
    $record            = Record::create();
    $record->token     = $tokenNew;
    $record->stage     = $stage;
    $record->renews    = $renews;
    $record->checkedAt = time();
    if ($stage !== Snapshot::STAGE_NEW) {
        $record->names     = ['example.tld'];
        $record->keyId     = 'key-new';
        $record->keyType   = 'ecdsa-prime256v1';
        $record->ownKeyIds = ['key-new'];
    }
    (new AccountStore($dir, 's'))->update(static fn (StoreData $d) => $d->put($record));

    return $record->id;
};
$read = static fn (string $dir, string $id): ?Record => (new AccountStore($dir, 's'))->read()->get($id);
$job  = static function (string $dir, FakeUapi $uapi, FakeTransport $transport): AccountJob {
    $store  = new AccountStore($dir, 's');
    $client = new Client($transport, new Environment(Environment::SANDBOX));
    $keys   = new KeyService($uapi);
    $sites  = new AccountDomains($uapi);

    return new AccountJob($store, $client, new Enroller($client, $store, $keys), new Prover($client, $store, $sites, new ProofFile($dir), new ProofDns($uapi)),
        new Installer($client, $store, $keys, $sites, new SiteCertificates($uapi)), $keys, new Reissuer($client, $store, $keys));
};
$guard = new FormGuard('/cpsess1234567890', 'alice');
$app   = static function (string $dir, FakeUapi $uapi, FakeTransport $transport, string $renewalUrl = 'https://host.tld/renew') use ($guard): CpanelApp {
    $view = new View(dirname(__DIR__) . '/templates', ['self' => CpanelApp::SELF, 'guard' => $guard]);

    return new CpanelApp(new AccountStore($dir, 's'), new Client($transport, new Environment(Environment::SANDBOX)), new Config(['environment' => 'sandbox', 'renewal_url' => $renewalUrl]), $guard, $view, $uapi);
};
$form = static fn (string $action, array $fields = []): array => $fields + [FormGuard::FIELD => $guard->token($action)];

return [
    'order end: read from the Gateway answer once it is there, and never forgotten again' => static function () use ($order, $day): void {
        $ends   = time() + 300 * $day;
        $record = Record::create();
        Redeemer::apply($record, Snapshot::fromGateway(json_decode($order('active', $ends)->body, true)));
        same($ends, $record->orderEndsAt);
        Redeemer::apply($record, Snapshot::fromGateway(json_decode($order('active')->body, true)));
        same($ends, $record->orderEndsAt, 'an answer without the date keeps the known one');
        same(0, Snapshot::fromGateway(json_decode($order('pending', null, false)->body, true))->orderEnds, 'a new order has no end yet');
        same($ends, Record::fromArray($record->toArray())->orderEndsAt, 'kept in the store');
    },
    'warnings: 30, 14 and 7 days before the order ends, then ended; nothing for an unknown end or a retired record' => static function () use ($day): void {
        $record        = Record::create();
        $record->stage = Snapshot::STAGE_ISSUED;
        $now           = 1_800_000_000;
        same('', Renewal::level($record, $now), 'end not known');
        same(null, Renewal::daysLeft($record, $now));
        $record->orderEndsAt = $now + 31 * $day;
        same('', Renewal::level($record, $now));
        $record->orderEndsAt = $now + 30 * $day + 100;
        same(Renewal::LEVEL_NOTICE, Renewal::level($record, $now));
        same(30, Renewal::daysLeft($record, $now));
        $record->orderEndsAt = $now + 14 * $day + 100;
        same(Renewal::LEVEL_WARNING, Renewal::level($record, $now));
        $record->orderEndsAt = $now + 7 * $day + 100;
        same(Renewal::LEVEL_URGENT, Renewal::level($record, $now));
        $record->orderEndsAt = $now + 100;
        same(Renewal::LEVEL_URGENT, Renewal::level($record, $now), 'the last day');
        $record->orderEndsAt = $now - 100;
        same(Renewal::LEVEL_ENDED, Renewal::level($record, $now));
        $record->replacedBy = 'abc';
        same('', Renewal::level($record, $now), 'a retired record warns about nothing');
    },
    'reissue: the last certificate of an order is not replaced again, an earlier one is' => static function () use ($home, $old, $read): void {
        $dir  = $home();
        $last = $read($dir, $old($dir, 20, 20));
        check(Renewal::lastCertificate($last), 'runs to the end of the order');
        check(!Reissuer::due($last), 'no reissue: it could not last longer');
        check(Reissuer::possible($last), 'by hand it still can be replaced, for a key that leaked');

        $dir2    = $home();
        $earlier = $read($dir2, $old($dir2, 200, 20));
        check(!Renewal::lastCertificate($earlier), 'the order runs on');
        check(Reissuer::due($earlier), 'close to its end and the order goes on: replaced as usual');

        $dir3    = $home();
        $unknown = $read($dir3, $old($dir3, 20, 20, static function (Record $r): void {
            $r->orderEndsAt = 0;
        }));
        check(Reissuer::due($unknown), 'order end unknown: behaves as before');
    },
    'link: one renewal per certificate, only for a token that is not in use yet' => static function () use ($home, $old, $next, $read): void {
        $dir   = $home();
        $store = new AccountStore($dir, 's');
        $a     = $old($dir);
        $b     = $next($dir);
        check(!Renewal::link($store, $a, $a), 'not with itself');
        check(Renewal::link($store, $a, $b), 'linked');
        same($a, $read($dir, $b)->renews);
        same($b, Renewal::successor($store->read(), $read($dir, $a))->id);
        check(Renewal::link($store, $a, $b), 'asking again is fine');

        $c = Record::create();
        $c->token = 'x';
        $store->update(static fn (StoreData $d) => $d->put($c));
        check(!Renewal::link($store, $a, $c->id), 'a second renewal of the same certificate is refused');
        check(!Renewal::link($store, $b, $c->id), 'a record with nothing installed cannot be renewed');
    },
    'prefill: from what was chosen at set-up, or from the names of an older record' => static function (): void {
        $record          = Record::create();
        $record->names   = ['example.tld', 'www.example.tld', 'shop.example.tld'];
        $record->keyType = 'rsa-4096';
        same(['domain' => 'example.tld', 'more' => ['shop.example.tld'], 'key_type' => 'rsa-4096'], Renewal::prefill($record));

        $record->names = ['*.example.tld'];
        same('1', Renewal::prefill($record)['wildcard']);
        same('example.tld', Renewal::prefill($record)['domain']);

        $record->choices = ['domain' => 'example.tld', 'wildcard' => false, 'more' => ['a.example.tld'], 'key_type' => 'ecdsa-prime256v1', 'proof' => 'dns',
            'contact' => ['first_name' => 'Ann', 'last_name' => 'Lee', 'email' => 'ann@example.tld', 'phone' => '+37120000000']];
        $values = Renewal::prefill($record);
        same('dns', $values['proof']);
        same(['a.example.tld'], $values['more']);
        same('Ann', $values['first_name']);
        same('ann@example.tld', $values['email']);
        check(!isset($values['wildcard']), 'not a wildcard any more');
        same($record->choices, Record::fromArray($record->toArray())->choices, 'choices survive the store');
    },
    'job: the renewed order installs, the old one is retired and never put back' => static function () use ($home, $old, $next, $read, $job, $cpanel, $order, $files, $fresh, $never): void {
        $dir  = $home();
        $a    = $old($dir);
        $b    = $next($dir, Snapshot::STAGE_ISSUED, $a);
        $uapi = $cpanel($dir);

        $out = $job($dir, $uapi, new FakeTransport([$order('active', time() + 365 * 86400), $files($fresh)]))->run();
        same(true, $out['ran']);
        same($fresh['cert'], $uapi->state['served'], 'the website serves the renewed order\'s certificate');
        same($b, $read($dir, $a)->replacedBy, 'the old record is retired');
        check($read($dir, $b)->installed !== null, 'the new record is installed');
        same(1, count($out['certificates']), 'the overview lists the website once');
        check($out['certificates'][0]['order_ends'] > time(), 'with the new order\'s end');
        same('Replaced', Status::of($read($dir, $a))->label);
        check(!Installer::due($read($dir, $a)) && !Reissuer::due($read($dir, $a)) && !Reissuer::possible($read($dir, $a)), 'nothing is done for a retired record');

        // a day later: the retired record is not looked at, even though the website no longer serves its certificate
        (new AccountStore($dir, 's'))->update(static function (StoreData $d) use ($a): void {
            $r = $d->get($a);
            $r->checkedAt = $r->filesSeenAt = time() - 2 * 86400;
            $d->put($r);
        });
        $job($dir, $uapi, new FakeTransport($never))->run();
        same($fresh['cert'], $uapi->state['served'], 'still the new certificate');
    },
    'job: another order for the same website (not a renewal) takes it over, the first one steps back' => static function () use ($home, $old, $next, $read, $job, $cpanel, $order, $files, $fresh, $never): void {
        $dir  = $home();
        $a    = $old($dir, 300, 150);
        $b    = $next($dir, Snapshot::STAGE_ISSUED); // not linked as a renewal
        (new AccountStore($dir, 's'))->update(static function (StoreData $d) use ($b): void {
            $r = $d->get($b);
            $r->names = ['*.example.tld']; // another main name, so it is not taken for a renewal either
            $d->put($r);
        });
        $uapi = $cpanel($dir);

        $job($dir, $uapi, new FakeTransport([$order('active', time() + 365 * 86400), $files($fresh)]))->run();
        same($fresh['cert'], $uapi->state['served'], 'the website serves the certificate of the newer order');
        same($b, $read($dir, $a)->replacedBy, 'the first order stepped back');
        same('', $read($dir, $b)->renews, 'without becoming a renewal');
        same('Replaced', Status::of($read($dir, $a))->label);

        // its daily look never comes: the first certificate is not put back
        (new AccountStore($dir, 's'))->update(static function (StoreData $d) use ($a): void {
            $r = $d->get($a);
            $r->checkedAt = $r->filesSeenAt = time() - 2 * 86400;
            $d->put($r);
        });
        $job($dir, $uapi, new FakeTransport($never))->run();
        same($fresh['cert'], $uapi->state['served'], 'still the newer certificate');
    },
    'job: two orders both marked as installed on one website: the one not served steps back at its daily look' => static function () use ($home, $old, $next, $read, $job, $cpanel, $order, $files, $ours, $fresh): void {
        $dir  = $home();
        $a    = $old($dir, 300, 150);
        $b    = $next($dir, Snapshot::STAGE_ISSUED);
        (new AccountStore($dir, 's'))->update(static function (StoreData $d) use ($a, $b, $fresh): void {
            $r = $d->get($b);
            $r->names       = ['*.example.tld'];
            $r->filesSeenAt = time();
            $r->installed   = ['fingerprint' => CertBundle::fingerprintOf($fresh['cert']), 'serial' => '02', 'not_before' => time() - 86400, 'not_after' => time() + 150 * 86400,
                'names' => ['*.example.tld', 'example.tld'], 'sites' => ['example.tld'], 'key_id' => 'key-new', 'installed_at' => time() - 3600];
            $d->put($r);
            $r = $d->get($a);
            $r->checkedAt = $r->filesSeenAt = time() - 2 * 86400; // its daily look is due
            $d->put($r);
        });
        $uapi = $cpanel($dir);
        $uapi->state['served'] = $fresh['cert'];

        $job($dir, $uapi, new FakeTransport([$order('active', time() + 300 * 86400), $files($ours)]))->run();
        same($fresh['cert'], $uapi->state['served'], 'the older certificate was not put back over the newer one');
        same($b, $read($dir, $a)->replacedBy, 'the older order stepped back');
        same('', $read($dir, $b)->replacedBy, 'the newer one stays');
        same('', $read($dir, $a)->lastError);
    },
    'job: a renewal that is not installed yet leaves the old certificate fully alone' => static function () use ($home, $old, $next, $read, $job, $cpanel, $order, $ours): void {
        $dir  = $home();
        $a    = $old($dir);
        $b    = $next($dir, Snapshot::STAGE_PENDING, $a);
        $uapi = $cpanel($dir);
        $job($dir, $uapi, new FakeTransport($order('pending')))->run();
        same('', $read($dir, $a)->replacedBy);
        same($ours['cert'], $uapi->state['served']);
        same('Renewing', Status::of($read($dir, $a), true)->label);
        same('Renew soon', Status::of($read($dir, $a))->label);
    },
    'page: the certificate says when the order ends and offers Renew and "I have a new token"' => static function () use ($home, $old, $app, $cpanel, $order): void {
        $dir  = $home();
        $a    = $old($dir, 10, 10);
        $html = $app($dir, $cpanel($dir), new FakeTransport($order('active')))->handle('GET', ['page' => 'view', 'id' => $a], []);
        check(str_contains($html, 'This order ends on') && str_contains($html, '(in 10 days)'), 'the end and the days left');
        check(str_contains($html, 'href="https://host.tld/renew"') && str_contains($html, 'rel="noopener noreferrer"'), 'the provider\'s renewal link');
        check(str_contains($html, 'page=renew&amp;id=' . $a), 'link to the new-token page');
        check(str_contains($html, 'Renew soon'), 'status');
        check(str_contains($html, 'it is the last one of this order'), 'no automatic replacement promised');
        check(str_contains($html, 'Order ends'), 'in the details');

        $plain = $app($dir, $cpanel($dir), new FakeTransport($order('active')), '')->handle('GET', ['page' => 'view', 'id' => $a], []);
        check(!str_contains($plain, 'target="_blank"') && str_contains($plain, 'I have a new token'), 'without a link from the provider only the token button');

        $list = $app($dir, $cpanel($dir), new FakeTransport($order('active')))->handle('GET', [], []);
        check(str_contains($list, 'Order ends ') && str_contains($list, 'Renew soon'), 'the list says it too');

        $far  = $home();
        $c    = $old($far, 200, 100);
        $calm = $app($far, $cpanel($far), new FakeTransport($order('active')))->handle('GET', ['page' => 'view', 'id' => $c], []);
        check(!str_contains($calm, 'This order ends on') && !str_contains($calm, 'page=renew'), 'nothing while the end is far away');
    },
    'page: a new token is tied to the certificate and its form comes filled in' => static function () use ($home, $old, $app, $cpanel, $order, $form, $read, $tokenOld, $tokenNew): void {
        $dir = $home();
        $a   = $old($dir, 10, 10, static function (Record $r): void {
            $r->choices = ['domain' => 'example.tld', 'wildcard' => false, 'more' => [], 'key_type' => 'ecdsa-prime256v1', 'proof' => 'http',
                'contact' => ['first_name' => 'Ann', 'last_name' => 'Lee', 'email' => 'ann@example.tld', 'phone' => '+37120000000']];
        });
        $get = $app($dir, $cpanel($dir), new FakeTransport(new TransportException('no call for a form', false)))->handle('GET', ['page' => 'renew', 'id' => $a], []);
        check(str_contains($get, 'Paste your new token') && str_contains($get, 'https://host.tld/renew'), 'the form');

        $forged = $app($dir, $cpanel($dir), new FakeTransport($order('pending', null, false)))->handle('POST', ['page' => 'renew', 'id' => $a], ['token' => $tokenNew]);
        check(str_contains($forged, 'open for too long'), 'not without our own form');
        same(1, count((new AccountStore($dir, 's'))->read()->all()), 'nothing added');

        $same = $app($dir, $cpanel($dir), new FakeTransport($order('active')))->handle('POST', ['page' => 'renew', 'id' => $a], $form('renew:' . $a, ['token' => $tokenOld]));
        check(str_contains($same, 'already uses'), 'the current token is not a renewal');
        same('', $read($dir, $a)->renews);

        $html = $app($dir, $cpanel($dir), new FakeTransport($order('pending', null, false)))->handle('POST', ['page' => 'renew', 'id' => $a], $form('renew:' . $a, ['token' => $tokenNew]));
        check(str_contains($html, 'Check the settings') && str_contains($html, 'Renew certificate'), 'straight to the filled-in form');
        check(str_contains($html, 'value="Ann"') && str_contains($html, 'value="ann@example.tld"'), 'contact filled in');
        check(preg_match('/value="ecdsa-prime256v1" selected/', $html) === 1, 'key type filled in');
        check(!str_contains($html, $tokenNew) && !str_contains($html, '41.73'), 'no token and no cost in the page');
        $all = (new AccountStore($dir, 's'))->read()->all();
        same(2, count($all));
        $b = array_values(array_filter($all, static fn (Record $r): bool => $r->id !== $a))[0];
        same($a, $b->renews, 'tied to the certificate it renews');

        $again = $app($dir, $cpanel($dir), new FakeTransport($order('pending', null, false)))->handle('GET', ['page' => 'renew', 'id' => $a], []);
        check(str_contains($again, 'Check the settings'), 'coming back carries on with the new order');
        $view = $app($dir, $cpanel($dir), new FakeTransport($order('active')))->handle('GET', ['page' => 'view', 'id' => $a], []);
        check(str_contains($view, 'The renewal is on its way') && str_contains($view, 'Renewing'), 'the old certificate says a renewal is under way');
    },
    'page: a retired certificate is only shown, and can be removed' => static function () use ($home, $old, $next, $app, $cpanel, $form, $read, $never): void {
        $dir = $home();
        $b   = $next($dir, Snapshot::STAGE_ISSUED);
        $a   = $old($dir, -5, -5, static function (Record $r) use ($b): void {
            $r->replacedBy = $b;
        });
        $html = $app($dir, $cpanel($dir), new FakeTransport($never))->handle('GET', ['page' => 'view', 'id' => $a], []);
        check(str_contains($html, 'A newer order has taken over') && str_contains($html, 'page=view&amp;id=' . $b), 'points at the current one');
        check(!str_contains($html, 'page=reissue') && !str_contains($html, 'page=renew'), 'no actions on it');
        check(str_contains($html, 'value="remove"'), 'it can be removed');

        $gone = $app($dir, $cpanel($dir), new FakeTransport($never))->handle('POST', ['page' => 'view', 'id' => $a], $form('remove:' . $a, ['do' => 'remove']));
        check(str_contains($gone, 'Removed from your list'), 'removed');
        same(null, $read($dir, $a));
        check($read($dir, $b) !== null, 'the current one stays');
    },
    'set-up for a website that already has a certificate renews it, also through "Add certificate"' => static function () use ($home, $old, $next, $read): void {
        $dir   = $home();
        $a     = $old($dir);
        $b     = $next($dir, Snapshot::STAGE_PENDING);
        $store = new AccountStore($dir, 's');
        same($a, Renewal::linkByName($store, $b));
        same($a, $read($dir, $b)->renews);

        $dir2 = $home();
        $a2   = $old($dir2, 20, 20, static function (Record $r): void {
            $r->names = ['other.tld'];
        });
        $b2 = $next($dir2, Snapshot::STAGE_PENDING);
        same('', Renewal::linkByName(new AccountStore($dir2, 's'), $b2), 'another website: an order of its own');
    },
    'WHM: orders that end soon are counted and marked for the hosting provider' => static function () use ($home, $day): void {
        $dir  = $home();
        $now  = time();
        $rows = Index::clean(['certificates' => [
            ['name' => 'a.tld', 'names' => 1, 'stage' => 'issued', 'installed' => true, 'not_after' => $now + 12 * $day, 'order_ends' => $now + 12 * $day + 60, 'checked_at' => $now],
            ['name' => 'b.tld', 'names' => 1, 'stage' => 'issued', 'installed' => true, 'not_after' => $now + 12 * $day, 'order_ends' => $now + 200 * $day, 'checked_at' => $now],
            ['name' => 'c.tld', 'names' => 1, 'stage' => 'issued', 'installed' => true, 'not_after' => $now + 90 * $day, 'order_ends' => 'x', 'checked_at' => $now],
        ]]);
        same(0, $rows[2]['order_ends'], 'only a number is kept');
        Index::write(['alice' => $rows], $dir . '/index.json');
        $o = Overview::load($dir . '/index.json', $now);
        same(1, $o->counts['renewals']);
        same(2, $o->counts['expiring']);
        same(12, array_values(array_filter($o->rows, static fn (array $r): bool => $r['name'] === 'a.tld'))[0]['order_days']);
    },
];

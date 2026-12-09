<?php

declare(strict_types=1);

use SslPlugin\Cpanel\AccountDomains;
use SslPlugin\Cpanel\KeyService;
use SslPlugin\Panel\LocalCsr;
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
use SslPlugin\Order\ReissueException;
use SslPlugin\Order\Reissuer;
use SslPlugin\Order\Snapshot;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\Record;
use SslPlugin\Store\StoreData;
use SslPlugin\Config;
use SslPlugin\View\Status;
use SslPlugin\View\View;
use SslPlugin\Web\CpanelApp;
use SslPlugin\Web\FormGuard;
use SslPlugin\Worker\AccountJob;

$token = rtrim(base64_encode(str_repeat('Rb7#', 10)), '=');
$home  = static function (): string {
    $dir = sys_get_temp_dir() . '/sslplugin-reissue-' . bin2hex(random_bytes(5));
    mkdir($dir . '/public_html', 0755, true);

    return (string)realpath($dir);
};
$day = 86400;

// the key in use with its certificate, and the key cPanel hands out next with the certificate issued for it
$conf = tempnam(sys_get_temp_dir(), 'spr');
file_put_contents($conf, "[req]\ndistinguished_name=dn\n[dn]\n[leaf]\nsubjectAltName=DNS:example.tld,DNS:shop.example.tld\n");
$pair = static function (int $serial) use ($conf): array {
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    openssl_pkey_export($key, $pem);
    openssl_x509_export(openssl_csr_sign(openssl_csr_new(['commonName' => 'example.tld'], $key, ['config' => $conf, 'digest_alg' => 'sha256']), null, $key, 200, ['config' => $conf, 'x509_extensions' => 'leaf', 'digest_alg' => 'sha256'], $serial), $cert);

    return ['key' => $pem, 'cert' => trim($cert)];
};
$old = $pair(1);
$new = $pair(2);

$cpanel = static function (string $dir) use ($old, $new): FakeUapi {
    $state = new ArrayObject(['served' => $old['cert'], 'deleted' => []]);
    $fake  = new FakeUapi([
        'DomainInfo::domains_data' => [
            ['domain' => 'example.tld', 'type' => 'main_domain', 'documentroot' => $dir . '/public_html'],
            ['domain' => 'shop.example.tld', 'type' => 'sub_domain', 'documentroot' => $dir . '/public_html/shop'],
        ],
        'SSL::generate_key'        => ['id' => 'key-new', 'created' => 1],
        'SSL::show_key'            => static fn (array $a): array => ['key' => $a['id'] === 'key-new' ? $new['key'] : $old['key']],
        'SSL::installed_host'      => static fn (array $a): array => ['certificate' => ['id' => 'c1']],
        'SSL::fetch_cert_info'     => static fn (array $a): array => ['certificate' => $state['served'], 'key' => $old['key'], 'cabundle' => null],
        'SSL::install_ssl'         => static function (array $a) use ($state): array {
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
$order = static function (string $status, string $vendor, bool $approved = true): HttpResponse {
    $domain = static fn (string $name, string $method): array => ['name' => $name, 'method' => $method, 'approved' => $approved, 'validation' => ['file_name' => 'R.txt', 'value' => 'proof']];

    return new HttpResponse(200, (string)json_encode(['order' => ['id' => 7, 'status' => $status],
        'items' => [['type' => 'certificate', 'product_id' => 'p', 'vendor' => ['status' => $vendor], 'domains' => [$domain('example.tld', 'https'), $domain('shop.example.tld', 'http')]]]]));
};
$issued  = $order('active', 'valid');
$running = $order('active', 'ReissuePending', false);
$files   = static fn (array $which): HttpResponse => new HttpResponse(200, (string)json_encode(['files' => [['name' => 'cert.crt', 'content' => $which['cert']]]]));
$lost    = new TransportException('timed out', true);

/** an installed certificate; $left = days until it ends, out of $life */
$add = static function (string $dir, int $left = 10, int $life = 200, ?callable $more = null) use ($token, $old, $day): string {
    $record            = Record::create();
    $record->token     = $token;
    $record->stage     = Snapshot::STAGE_ISSUED;
    $record->names     = ['example.tld', 'shop.example.tld'];
    $record->keyId     = 'key-old';
    $record->keyType   = 'ecdsa-prime256v1';
    $record->ownKeyIds = ['key-old'];
    $record->checkedAt = time();
    $record->filesSeenAt = time();
    $record->installed = ['fingerprint' => CertBundle::fingerprintOf($old['cert']), 'serial' => '01', 'not_before' => time() - ($life - $left) * $day, 'not_after' => time() + $left * $day,
        'names' => $record->names, 'sites' => ['example.tld'], 'key_id' => 'key-old', 'installed_at' => time() - $day];
    if ($more !== null) {
        $more($record);
    }
    (new AccountStore($dir, 's'))->update(static fn (StoreData $d) => $d->put($record));

    return $record->id;
};
$reissuer = static function (string $dir, FakeTransport $transport, FakeUapi $uapi): Reissuer {
    return new Reissuer(new Client($transport, new Environment(Environment::SANDBOX)), new AccountStore($dir, 's'), new KeyService($uapi));
};
$read = static fn (string $dir, string $id): Record => (new AccountStore($dir, 's'))->read()->get($id);
$posts = static fn (FakeTransport $t): array => array_values(array_filter($t->sent, static fn (array $s): bool => $s['method'] === 'POST'));

return [
    'reissue rule: a third of the lifetime left, at most 30 days before the end' => static function () use ($home, $add, $read, $day): void {
        $dir = $home();
        $at  = static fn (int $left, int $life) => $read($dir, $add($dir, $left, $life));
        check(!Reissuer::due($at(31, 200)), '200-day certificate, 31 days left: not yet');
        check(Reissuer::due($at(29, 200)), '200-day certificate, 29 days left: now');
        check(!Reissuer::due($at(17, 47)), '47-day certificate, 17 days left: not yet');
        check(Reissuer::due($at(15, 47)), '47-day certificate, 15 days left: now');
        check(Reissuer::due($at(-2, 200)), 'already ended: still replaced');

        $record = $at(10, 200);
        $record->keyId = 'key-new';
        check(!Reissuer::due($record) && Installer::due($record), 'a newer certificate is waiting: install it, do not ask for another');
        $record = $at(10, 200);
        $record->begin(Reissuer::OPERATION, 't');
        check(!Reissuer::due($record) && !Installer::due($record), 'an open replacement is settled first');
        $record = $at(10, 200);
        $record->stage = Snapshot::STAGE_PENDING;
        check(!Reissuer::due($record), 'not while one is being issued');
        $record = Record::create();
        $record->stage = Snapshot::STAGE_ISSUED;
        check(!Reissuer::due($record), 'nothing installed: nothing to replace');
    },
    'reissue rule: failed attempts wait longer each time' => static function () use ($home, $add, $read): void {
        $dir    = $home();
        $record = $read($dir, $add($dir));
        $record->reissueTriedAt  = time() - 1800;
        $record->reissueFailures = 1;
        check(!Reissuer::due($record), 'half an hour after the first failure: wait');
        $record->reissueTriedAt = time() - 3700;
        check(Reissuer::due($record), 'an hour later: again');
        $record->reissueFailures = 2;
        check(!Reissuer::due($record), 'second failure: four hours');
        $record->reissueFailures = 9;
        $record->reissueTriedAt  = time() - 90000;
        check(Reissuer::due($record), 'never more than a day between attempts');
    },
    'reissue: a new key and request, the full name list, and the old certificate stays in charge' => static function () use ($home, $add, $read, $cpanel, $reissuer, $issued, $running, $new, $posts): void {
        $dir       = $home();
        $id        = $add($dir);
        $transport = new FakeTransport([$issued, new HttpResponse(200, '{}'), $running]);
        $uapi      = $cpanel($dir);
        $record    = $reissuer($dir, $transport, $uapi)->reissue($id);

        $body = json_decode((string)$posts($transport)[0]['body'], true);
        check(LocalCsr::matchesKey($body['csr'], $new['key']), 'the request is made for the NEW key');
        same(['name' => 'example.tld', 'validation_method' => 'https'], $body['common_name'], 'the method each name already uses');
        same([['name' => 'shop.example.tld', 'validation_method' => 'http']], $body['submitted_alternative_names']);
        same($body['existing_alternative_names'], $body['submitted_alternative_names'], 'on the certificate now = afterwards');

        same('key-new', $record->keyId);
        same('key-old', $record->installed['key_id'], 'what is installed is untouched');
        same(Snapshot::STAGE_PENDING, $record->stage);
        check($record->operation === null && $record->reissueFailures === 0 && $record->lastError === '', 'step closed cleanly');
        same(['key-new', 'key-old'], $record->keysInUse(), 'both keys are protected from cleanup');
        same('Replacing', Status::of($record)->label);
        same(0, count($uapi->argumentsOf('SSL::install_ssl')), 'nothing was installed or removed');
    },
    'reissue: main name first, and the automatic www twin of a single-name order is not sent as an extra name' => static function (): void {
        same(['example.tld'], Reissuer::ordered(['www.example.tld', 'example.tld'], 'example.tld'));
        same(['www.example.tld'], Reissuer::ordered(['example.tld', 'www.example.tld'], 'www.example.tld'));
        same(['example.tld'], Reissuer::ordered(['www.example.tld', 'example.tld'], ''), 'unknown main name: the bare domain');
        same(['example.tld', 'shop.example.tld'], Reissuer::ordered(['shop.example.tld', 'Example.tld'], 'example.tld'));
        same(['example.tld', 'www.example.tld', 'shop.example.tld'], Reissuer::ordered(['www.example.tld', 'example.tld', 'shop.example.tld'], 'example.tld'), 'a multi-name order keeps every name');
    },
    'reissue: a refusal is counted, the new key is given up, nothing changes for the website' => static function () use ($home, $add, $read, $cpanel, $reissuer, $issued): void {
        $dir       = $home();
        $id        = $add($dir);
        $transport = new FakeTransport([$issued, new HttpResponse(400, '{"code":"x","message":"Reissue is not possible."}')]);
        throws(ReissueException::class, static fn () => $reissuer($dir, $transport, $cpanel($dir))->reissue($id));
        $record = $read($dir, $id);
        same('key-old', $record->keyId);
        same(1, $record->reissueFailures);
        check($record->operation === null && str_contains($record->lastError, 'could not be requested'), 'closed, with a reason');
        same(['key-old'], $record->keysInUse(), 'the unused new key is free for cleanup');
        check(in_array('key-new', $record->ownKeyIds, true), 'and is known as ours');
        check(!Reissuer::due($record), 'not tried again at once');
    },
    'reissue: a Gateway that is down costs nothing' => static function () use ($home, $add, $read, $cpanel, $reissuer): void {
        $dir  = $home();
        $id   = $add($dir);
        $uapi = $cpanel($dir);
        throws(ReissueException::class, static fn () => $reissuer($dir, new FakeTransport(new TransportException('down', false)), $uapi)->reissue($id));
        same(0, count($uapi->argumentsOf('SSL::generate_key')), 'no key was created');
        same(0, $read($dir, $id)->reissueFailures);
    },
    'reissue: sent without an answer is never sent twice' => static function () use ($home, $add, $read, $cpanel, $reissuer, $issued, $running, $files, $old, $lost, $posts): void {
        $dir       = $home();
        $id        = $add($dir);
        // details, the lost request, then: still the old certificate, as far as anyone can tell
        $transport = new FakeTransport([$issued, $lost, $issued, $files($old)]);
        $uapi      = $cpanel($dir);
        $e         = null;
        try {
            $reissuer($dir, $transport, $uapi)->reissue($id);
        } catch (ReissueException $e) {
        }
        check($e !== null && $e->open, 'reported as not confirmed');
        $record = $read($dir, $id);
        check(($record->operation['name'] ?? '') === Reissuer::OPERATION && $record->operation['data']['key_id'] === 'key-new', 'the step and its key are on record');
        same('key-old', $record->keyId);
        check(!Reissuer::due($record), 'no automatic second attempt');

        // asked again while it is open: looked at, not sent
        try {
            $reissuer($dir, $transport, $uapi)->reissue($id);
        } catch (ReissueException $again) {
        }
        same(1, count($posts($transport)), 'one request in total');

        // the authority turns out to have it
        $record = $reissuer($dir, new FakeTransport($running), $uapi)->settle($id);
        check($record->operation === null && $record->keyId === 'key-new' && $record->stage === Snapshot::STAGE_PENDING, 'the new key takes over');
    },
    'reissue: an unconfirmed request that was issued at once is recognised by its key' => static function () use ($home, $add, $cpanel, $reissuer, $issued, $files, $new, $lost): void {
        $dir    = $home();
        $id     = $add($dir);
        $record = $reissuer($dir, new FakeTransport([$issued, $lost, $issued, $files($new)]), $cpanel($dir))->reissue($id);
        check($record->operation === null && $record->keyId === 'key-new', 'placed');
        check(Installer::due($record), 'and ready to be installed');
    },
    'reissue: a seller that reports the order as plainly pending again counts as placed' => static function () use ($home, $add, $cpanel, $reissuer, $issued, $order, $lost): void {
        $dir    = $home();
        $id     = $add($dir);
        $record = $reissuer($dir, new FakeTransport([$issued, $lost, $order('pending', '', false)]), $cpanel($dir))->reissue($id);
        check($record->operation === null && $record->keyId === 'key-new' && $record->stage === Snapshot::STAGE_PENDING, 'the new key takes over');
        same('Replacing', Status::of($record)->label);
    },
    'reissue: an unconfirmed request that never arrived is closed after a while' => static function () use ($home, $add, $read, $cpanel, $reissuer, $issued, $files, $old): void {
        $dir = $home();
        $id  = $add($dir, 10, 200, static function (Record $r): void {
            $r->begin(Reissuer::OPERATION, 't', ['key_id' => 'key-new', 'key_type' => 'ecdsa-prime256v1']);
            $r->operation['started_at'] = time() - 600;
            $r->ownsKey('key-new');
        });
        $record = $reissuer($dir, new FakeTransport([$issued, $files($old)]), $cpanel($dir))->settle($id);
        check($record->operation === null && $record->keyId === 'key-old' && $record->reissueFailures === 1, 'closed and counted');
    },
    'page: "replace now" explains, needs our form and the ticked box, then starts exactly one request' => static function () use ($home, $add, $read, $cpanel, $issued, $running, $posts): void {
        $dir   = $home();
        $id    = $add($dir, 100);
        $guard = new FormGuard('/cpsess1234567890', 'alice');
        $view  = new View(dirname(__DIR__) . '/templates', ['self' => CpanelApp::SELF, 'guard' => $guard]);
        $uapi  = $cpanel($dir);
        $app   = static fn (FakeTransport $t): CpanelApp => new CpanelApp(new AccountStore($dir, 's'), new Client($t, new Environment(Environment::SANDBOX)), new Config(['environment' => 'sandbox']), $guard, $view, $uapi);
        $form  = [FormGuard::FIELD => $guard->token('reissue:' . $id)];
        $where = ['page' => 'reissue', 'id' => $id];

        $shown = $app(new FakeTransport($issued))->handle('GET', ['page' => 'view', 'id' => $id], []);
        check(str_contains($shown, 'page=reissue&amp;id=' . $id) && str_contains($shown, 'Replaced automatically'), 'the certificate page offers it and says when it happens by itself');

        $transport = new FakeTransport($issued);
        $page      = $app($transport)->handle('GET', $where, []);
        check(str_contains($page, 'You usually do not need this') && str_contains($page, 'name="confirm"') && str_contains($page, 'example.tld, shop.example.tld'), 'the confirmation page');
        same([], $transport->sent, 'looking at it calls nothing');

        check(str_contains($app($transport)->handle('POST', $where, ['confirm' => '1']), 'open for too long'), 'a foreign form');
        check(str_contains($app($transport)->handle('POST', $where, $form), 'tick the box'), 'no tick');
        check(str_contains($app($transport)->handle('POST', $where, [FormGuard::FIELD => $guard->token('install:' . $id), 'confirm' => '1']), 'open for too long'), 'the form of another action');
        same([], $transport->sent, 'none of these reached the Gateway');
        same(0, count($uapi->argumentsOf('SSL::generate_key')), 'and no key was made');

        $transport = new FakeTransport([$issued, new HttpResponse(200, '{}'), $running, $running, new HttpResponse(204, '')]);
        $done      = $app($transport)->handle('POST', $where, $form + ['confirm' => '1']);
        check(str_contains($done, 'A new certificate was requested') && str_contains($done, 'Replacing'), 'started, and the page says the current one stays');
        same(1, count(array_filter($posts($transport), static fn (array $s): bool => !str_contains($s['url'], '/validation/'))), 'one reissue request');
        same('key-new', $read($dir, $id)->keyId);

        $again = $app(new FakeTransport($running))->handle('POST', $where, $form + ['confirm' => '1']);
        check(str_contains($again, 'Nothing was started'), 'a second click while it runs starts nothing');
        check(!str_contains($app(new FakeTransport($running))->handle('GET', ['page' => 'view', 'id' => $id], []), 'page=reissue'), 'and the offer is gone meanwhile');
    },
    'page: a refused replacement stays on the confirmation page with the reason' => static function () use ($home, $add, $read, $cpanel, $issued): void {
        $dir   = $home();
        $id    = $add($dir, 100);
        $guard = new FormGuard('/cpsess1234567890', 'alice');
        $view  = new View(dirname(__DIR__) . '/templates', ['self' => CpanelApp::SELF, 'guard' => $guard]);
        $app   = new CpanelApp(new AccountStore($dir, 's'), new Client(new FakeTransport([$issued, new HttpResponse(400, '{"code":"x","message":"Reissue is <b>not</b> possible."}')]), new Environment(Environment::SANDBOX)), new Config(['environment' => 'sandbox']), $guard, $view, $cpanel($dir));
        $html  = $app->handle('POST', ['page' => 'reissue', 'id' => $id], [FormGuard::FIELD => $guard->token('reissue:' . $id), 'confirm' => '1']);
        check(str_contains($html, 'could not be replaced') && str_contains($html, 'keeps using the current certificate'), 'reason and reassurance');
        check(!str_contains($html, '<b>not</b>'), 'the reason is escaped');
        same('key-old', $read($dir, $id)->keyId);

        // busy (429): nothing was taken, no promise of an automatic retry
        $app  = new CpanelApp(new AccountStore($dir, 's'), new Client(new FakeTransport([$issued, new HttpResponse(429, '{"code":"x","message":"Too many requests"}')]), new Environment(Environment::SANDBOX)), new Config(['environment' => 'sandbox']), $guard, $view, $cpanel($dir));
        $html = $app->handle('POST', ['page' => 'reissue', 'id' => $id], [FormGuard::FIELD => $guard->token('reissue:' . $id), 'confirm' => '1']);
        check(str_contains($html, 'did not accept the request right now') && !str_contains($html, 'tried again automatically'), 'try again later, by hand');
        same('key-old', $read($dir, $id)->keyId);
    },
    'a server error after the replacement request is an unknown outcome, settled before anything is sent again' => static function () use ($home, $add, $read, $cpanel, $issued, $running, $files, $old, $posts): void {
        // TSS 2026-12-09: the seller carried the reissue out, the Gateway then failed on its answer (502 GEX-4)
        $gex4  = new HttpResponse(502, '{"code":"GEX-4","message":"Unexpected validation method: pre-validated (recent dcv reuse)"}');
        $guard = new FormGuard('/cpsess1234567890', 'alice');
        $view  = new View(dirname(__DIR__) . '/templates', ['self' => CpanelApp::SELF, 'guard' => $guard]);
        $app   = static fn (string $dir, FakeTransport $t): CpanelApp => new CpanelApp(new AccountStore($dir, 's'), new Client($t, new Environment(Environment::SANDBOX)), new Config(['environment' => 'sandbox']), $guard, $view, $cpanel($dir));
        $form  = static fn (string $id): array => [FormGuard::FIELD => $guard->token('reissue:' . $id), 'confirm' => '1'];

        // the order shows the replacement running: it was placed, the new key takes over
        $dir  = $home();
        $id   = $add($dir, 100);
        $html = $app($dir, new FakeTransport([$issued, $gex4, $running]))->handle('POST', ['page' => 'reissue', 'id' => $id], $form($id));
        check(str_contains($html, 'A new certificate was requested'), 'reported as started');
        same(['key-new', null], [$read($dir, $id)->keyId, $read($dir, $id)->operation]);

        // still the old certificate: the step stays open, the page promises no second request
        $dir       = $home();
        $id        = $add($dir, 100);
        $transport = new FakeTransport([$issued, $gex4, $issued, $files($old)]);
        $html      = $app($dir, $transport)->handle('POST', ['page' => 'reissue', 'id' => $id], $form($id));
        check(str_contains($html, 'no confirmation came back') && str_contains($html, 'nothing is sent twice'), 'unknown, checked again');
        check(!str_contains($html, 'nothing was changed'), 'no claim that nothing happened');
        same('key-old', $read($dir, $id)->keyId);
        same('reissue', $read($dir, $id)->operation['name'] ?? null, 'the step stays open');
        $page = $app($dir, new FakeTransport([$issued, $files($old), $issued]))->handle('GET', ['page' => 'view', 'id' => $id], []);
        check(str_contains($page, 'The replacement is still being confirmed') && !str_contains($page, 'Set-up is still'), 'the view names a replacement, not a new order');
        same(1, count(array_filter($posts($transport), static fn (array $s): bool => !str_contains($s['url'], '/validation/'))), 'one request');
        $again = new FakeTransport([$issued, $files($old), $issued, $files($old)]);
        $app($dir, $again)->handle('POST', ['page' => 'reissue', 'id' => $id], $form($id));
        same([], $posts($again), 'a second click sends nothing');
    },
    'job: replaces a certificate near its end and swaps it in only when the new one is issued' => static function () use ($home, $add, $read, $cpanel, $issued, $running, $files, $old, $new, $posts): void {
        $dir  = $home();
        $id   = $add($dir);
        $uapi = $cpanel($dir);
        $job  = static function (FakeTransport $transport) use ($dir, $uapi): AccountJob {
            $store  = new AccountStore($dir, 's');
            $client = new Client($transport, new Environment(Environment::SANDBOX));
            $keys   = new KeyService($uapi);
            $sites  = new AccountDomains($uapi);

            return new AccountJob($store, $client, new Enroller($client, $store, $keys), new Prover($client, $store, $sites, new ProofFile($dir), new ProofDns($uapi)),
                new Installer($client, $store, $keys, $sites, new SiteCertificates($uapi)), $keys, new Reissuer($client, $store, $keys));
        };

        // run 1: the request goes out
        $transport = new FakeTransport([$issued, $issued, new HttpResponse(200, '{}'), $running]);
        $job($transport)->run();
        same(1, count($posts($transport)));
        $record = $read($dir, $id);
        check($record->stage === Snapshot::STAGE_PENDING && $record->keyId === 'key-new', 'waiting for the new certificate');
        same($old['cert'], $uapi->state['served'], 'the website still serves the old certificate');

        // run 2: validation again, by file, while the old certificate keeps working
        $transport = new FakeTransport([$running, new HttpResponse(204, '')]);
        $job($transport)->run();
        same('proof', file_get_contents($dir . '/public_html/.well-known/pki-validation/R.txt'));
        same($old['cert'], $uapi->state['served']);

        // run 3: issued -> installed, and it is not asked for again
        $transport = new FakeTransport([$issued, $files($new)]);
        $job($transport)->run();
        $record = $read($dir, $id);
        same($new['cert'], $uapi->state['served'], 'the website serves the new certificate');
        same('key-new', $record->installed['key_id']);
        same(CertBundle::fingerprintOf($new['cert']), $record->installed['fingerprint']);
        check($record->lastError === '' && !Reissuer::due($record) && !Installer::due($record), 'at rest');
        same('Active', Status::of($record)->label);
        same(0, count($posts($transport)), 'no second reissue');
        check(!file_exists($dir . '/public_html/.well-known/pki-validation/R.txt'), 'the proof file is gone');
    },
];

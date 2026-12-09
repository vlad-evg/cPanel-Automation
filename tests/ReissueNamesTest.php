<?php

declare(strict_types=1);

use SslPlugin\Config;
use SslPlugin\Cpanel\KeyService;
use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\Environment;
use SslPlugin\Gateway\HttpResponse;
use SslPlugin\Order\CertBundle;
use SslPlugin\Order\EnrollInputException;
use SslPlugin\Order\EnrollRequest;
use SslPlugin\Order\Reissuer;
use SslPlugin\Order\Snapshot;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\Record;
use SslPlugin\Store\StoreData;
use SslPlugin\View\View;
use SslPlugin\Web\CpanelApp;
use SslPlugin\Web\FormGuard;

// changing the extra names when a certificate is replaced (CP-13)
$token = rtrim(base64_encode(str_repeat('Nm4#', 10)), '=');
$home  = static function (): string {
    $dir = sys_get_temp_dir() . '/sslplugin-rnames-' . bin2hex(random_bytes(5));
    foreach (['public_html/shop', 'public_html/blog', 'other'] as $sub) {
        mkdir($dir . '/' . $sub, 0755, true);
    }

    return (string)realpath($dir);
};
$conf = tempnam(sys_get_temp_dir(), 'spn');
file_put_contents($conf, "[req]\ndistinguished_name=dn\n[dn]\n[leaf]\nsubjectAltName=DNS:example.tld,DNS:shop.example.tld\n");
$pair = static function () use ($conf): array {
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    openssl_pkey_export($key, $pem);
    openssl_x509_export(openssl_csr_sign(openssl_csr_new(['commonName' => 'example.tld'], $key, ['config' => $conf, 'digest_alg' => 'sha256']), null, $key, 200, ['config' => $conf, 'x509_extensions' => 'leaf', 'digest_alg' => 'sha256'], 1), $cert);

    return ['key' => $pem, 'cert' => trim($cert)];
};
$old  = $pair();
$new  = $pair();
$uapi = static function (string $dir) use ($old, $new): FakeUapi {
    return new FakeUapi([
        'DomainInfo::domains_data'        => [
            ['domain' => 'example.tld', 'type' => 'main_domain', 'documentroot' => $dir . '/public_html'],
            ['domain' => 'shop.example.tld', 'type' => 'sub_domain', 'documentroot' => $dir . '/public_html/shop'],
            ['domain' => 'blog.example.tld', 'type' => 'sub_domain', 'documentroot' => $dir . '/public_html/blog'],
            ['domain' => 'other.tld', 'type' => 'addon_domain', 'documentroot' => $dir . '/other'],
        ],
        'Variables::get_user_information' => ['contact_email' => 'owner@example.tld'],
        'DNS::has_local_authority'        => static fn (array $a): array => [['zone' => 'example.tld', 'local_authority' => 0, 'nameservers' => []]],
        'SSL::generate_key'               => ['id' => 'key-new', 'created' => 1],
        'SSL::show_key'                   => static fn (array $a): array => ['key' => $a['id'] === 'key-new' ? $new['key'] : $old['key']],
        'SSL::list_keys'                  => [],
        'SSL::list_certs'                 => [],
        'SSL::list_csrs'                  => [],
    ]);
};
$answer = static function (string $status, string $vendor, array $names): HttpResponse {
    $domains = array_map(static fn (string $n): array => ['name' => $n, 'method' => 'http', 'approved' => $vendor === 'valid', 'validation' => ['file_name' => 'R.txt', 'value' => 'p']], $names);

    return new HttpResponse(200, (string)json_encode(['order' => ['id' => 7, 'status' => $status],
        'items' => [['type' => 'certificate', 'product_id' => 77, 'san' => ['single' => 2, 'wildcard' => 0], 'vendor' => ['status' => $vendor], 'domains' => $domains]]]));
};
$issued = $answer('active', 'valid', ['example.tld', 'shop.example.tld']);
$add    = static function (string $dir, ?array $san = ['single' => 2, 'wildcard' => 0]) use ($token, $old): string {
    $r            = Record::create();
    $r->token     = $token;
    $r->stage     = Snapshot::STAGE_ISSUED;
    $r->names     = ['example.tld', 'shop.example.tld'];
    $r->keyId     = 'key-old';
    $r->ownKeyIds = ['key-old'];
    $r->san       = $san;
    $r->choices   = ['domain' => 'example.tld', 'wildcard' => false, 'more' => ['shop.example.tld'], 'key_type' => 'rsa-2048', 'proof' => 'auto'];
    $r->checkedAt = $r->filesSeenAt = time();
    $r->installed = ['fingerprint' => CertBundle::fingerprintOf($old['cert']), 'serial' => '01', 'not_before' => time() - 10 * 86400, 'not_after' => time() + 300 * 86400,
        'names' => $r->names, 'sites' => ['example.tld'], 'key_id' => 'key-old', 'installed_at' => time()];
    (new AccountStore($dir, 's'))->update(static fn (StoreData $d) => $d->put($r));

    return $r->id;
};
$sent = static function (FakeTransport $t): ?array {
    foreach ($t->sent as $s) {
        if ($s['method'] === 'POST' && !str_contains($s['url'], '/validation')) {
            return json_decode((string)$s['body'], true);
        }
    }

    return null;
};
$reissuer = static fn (string $dir, FakeTransport $t): Reissuer => new Reissuer(new Client($t, new Environment(Environment::SANDBOX)), new AccountStore($dir, 's'), new KeyService($uapi($dir)));
$guard    = new FormGuard('/cpsess1', 'alice');
$app      = static function (string $dir, FakeTransport $t, ?Closure $fetch = null, ?Closure $lookup = null) use ($guard, $uapi): CpanelApp {
    return new CpanelApp(new AccountStore($dir, 's'), new Client($t, new Environment(Environment::SANDBOX)), new Config(['environment' => 'sandbox']), $guard,
        new View(dirname(__DIR__) . '/templates', ['self' => CpanelApp::SELF, 'guard' => $guard]), $uapi($dir), $fetch, $lookup);
};
$form = static fn (string $id, array $more): array => [FormGuard::FIELD => $guard->token('reissue:' . $id), 'confirm' => '1', 'names_shown' => '1', 'more' => $more];
// the answers of a replacement started from the page: details, the reissue, a look, the page's own look, a recheck
$flow = static fn (array $names): array => [$issued, new HttpResponse(200, '{}'), $answer('active', 'ReissuePending', $names), $answer('active', 'ReissuePending', $names), new HttpResponse(204, '')];

return [
    'reissue names: a name removed and one added; the request tells both lists' => static function () use ($home, $add, $reissuer, $issued, $answer, $sent): void {
        $dir    = $home();
        $id     = $add($dir);
        $t      = new FakeTransport([$issued, new HttpResponse(200, '{}'), $answer('active', 'ReissuePending', ['example.tld', 'blog.example.tld'])]);
        $record = $reissuer($dir, $t)->reissue($id, ['blog.example.tld'], ['blog.example.tld']);
        $body   = $sent($t);
        same([['name' => 'shop.example.tld', 'validation_method' => 'http']], $body['existing_alternative_names'], 'what is on the certificate now');
        same([['name' => 'blog.example.tld', 'validation_method' => 'dns']], $body['submitted_alternative_names'], 'the new list; a new name gets the method asked for');
        same('example.tld', $body['common_name']['name'], 'the main name stays');
        same(['example.tld', 'blog.example.tld'], $record->names);
        same(['blog.example.tld'], $record->choices['more'], 'a later renewal form starts from the new names');
    },
    'reissue names: a new name without a DNS wish is proven with a file; the same names change nothing' => static function () use ($home, $add, $reissuer, $issued, $answer, $sent): void {
        $dir = $home();
        $id  = $add($dir);
        $t   = new FakeTransport([$issued, new HttpResponse(200, '{}'), $answer('active', 'ReissuePending', ['example.tld', 'shop.example.tld', 'blog.example.tld'])]);
        $reissuer($dir, $t)->reissue($id, ['shop.example.tld', 'blog.example.tld']);
        same([['name' => 'shop.example.tld', 'validation_method' => 'http'], ['name' => 'blog.example.tld', 'validation_method' => 'http']], $sent($t)['submitted_alternative_names']);

        $dir2 = $home();
        $id2  = $add($dir2);
        $t2   = new FakeTransport([$issued, new HttpResponse(200, '{}'), $answer('active', 'ReissuePending', ['example.tld', 'shop.example.tld'])]);
        $reissuer($dir2, $t2)->reissue($id2, ['SHOP.example.tld']);
        $body = $sent($t2);
        same($body['existing_alternative_names'], $body['submitted_alternative_names']);
    },
    'reissue names: picking extra names checks ownership and the order\'s limits' => static function (): void {
        $ok = static fn (string $n): bool => in_array($n, ['a.tld', 'b.tld', 'c.tld'], true);
        same(['a.tld', 'b.tld'], EnrollRequest::pickExtras(['A.tld', 'b.tld', 'main.tld', ''], 'main.tld', $ok, ['single' => 2, 'wildcard' => 0]));
        same(['a.tld', 'b.tld', 'c.tld'], EnrollRequest::pickExtras(['a.tld', 'b.tld', 'c.tld'], 'main.tld', $ok, null), 'limits not known: not checked');
        $e = throws(EnrollInputException::class, static fn () => EnrollRequest::pickExtras(['a.tld', 'b.tld', 'c.tld'], 'main.tld', $ok, ['single' => 2, 'wildcard' => 0]));
        same('Your certificate includes 2 extra names. Please choose no more than 2.', $e->errors['more']);
        $e = throws(EnrollInputException::class, static fn () => EnrollRequest::pickExtras(['evil.tld'], 'main.tld', $ok, null));
        check(str_contains($e->errors['more'], 'not a domain of this account'), 'a name of another account');
    },
    'reissue names: the page offers the names only when the order\'s limits are known' => static function () use ($home, $add, $app): void {
        $dir  = $home();
        $page = $app($dir, new FakeTransport([]))->handle('GET', ['page' => 'reissue', 'id' => $add($dir)], []);
        check(str_contains($page, 'Names on the new certificate') && str_contains($page, 'includes 2 extra names'), 'the card and the limit');
        check(str_contains($page, 'value="shop.example.tld" checked') && str_contains($page, 'on the certificate now'), 'the current name is ticked');
        check(str_contains($page, 'value="blog.example.tld">') && str_contains($page, 'value="other.tld">'), 'the account\'s other domains can be ticked');
        check(!str_contains($page, 'value="example.tld"'), 'the main name is not a choice');
        check(str_contains($page, 'for the names above'), 'the steps say so');

        $dir2    = $home();
        $unknown = $app($dir2, new FakeTransport([]))->handle('GET', ['page' => 'reissue', 'id' => $add($dir2, null)], []);
        check(!str_contains($unknown, 'Names on the new certificate') && str_contains($unknown, 'for the same names'), 'limits not known: as before');
    },
    'reissue names: too many or foreign names are refused on the page, before anything is sent' => static function () use ($home, $add, $app, $form): void {
        $dir  = $home();
        $id   = $add($dir, ['single' => 1, 'wildcard' => 0]);
        $t    = new FakeTransport([]);
        $html = $app($dir, $t)->handle('POST', ['page' => 'reissue', 'id' => $id], $form($id, ['shop.example.tld', 'blog.example.tld']));
        check(str_contains($html, 'Please choose no more than 1.') && str_contains($html, 'value="blog.example.tld" checked'), 'reason, choice kept');
        $html = $app($dir, $t)->handle('POST', ['page' => 'reissue', 'id' => $id], $form($id, ['evil.tld']));
        check(str_contains($html, 'not a domain of this account'), 'a name of another account');
        same([], $t->sent, 'nothing reached the Gateway');
    },
    'reissue names: the page sends the new list' => static function () use ($home, $add, $app, $form, $flow, $sent): void {
        $dir  = $home();
        $id   = $add($dir);
        $t    = new FakeTransport($flow(['example.tld', 'shop.example.tld', 'other.tld']));
        $html = $app($dir, $t)->handle('POST', ['page' => 'reissue', 'id' => $id], $form($id, ['shop.example.tld', 'other.tld']));
        check(str_contains($html, 'A new certificate was requested'), 'started');
        same(['shop.example.tld', 'other.tld'], array_column($sent($t)['submitted_alternative_names'], 'name'));
    },
    'reissue names: a new name that cannot be proven stops the page; "anyway" sends it' => static function () use ($home, $add, $app, $form, $flow, $sent): void {
        $dir    = $home();
        $id     = $add($dir);
        $fetch  = static fn (string $url): ?string => '';      // the website answers, never with the test file
        $lookup = static fn (string $name, int $type): array => $type === DNS_A ? [['ip' => '192.0.2.10']] : [];
        $t      = new FakeTransport([]);
        $html   = $app($dir, $t, $fetch, $lookup)->handle('POST', ['page' => 'reissue', 'id' => $id], $form($id, ['shop.example.tld', 'blog.example.tld']));
        check(str_contains($html, 'Nothing was sent yet') && str_contains($html, 'blog.example.tld could not be seen') && str_contains($html, 'name="anyway"'), 'warning for the new name');
        check(!str_contains($html, 'placed on shop.example.tld') && !str_contains($html, 'placed on example.tld'), 'names already on the certificate are not reported');
        same([], $t->sent);
        same([], glob($dir . '/public_html/blog/.well-known/pki-validation/check-*') ?: [], 'test file removed');

        $t2   = new FakeTransport($flow(['example.tld', 'shop.example.tld', 'blog.example.tld']));
        $html = $app($dir, $t2, $fetch, $lookup)->handle('POST', ['page' => 'reissue', 'id' => $id], $form($id, ['shop.example.tld', 'blog.example.tld']) + ['anyway' => '1']);
        check(str_contains($html, 'A new certificate was requested'), 'sent after the confirmation');
        same(['shop.example.tld', 'blog.example.tld'], array_column($sent($t2)['submitted_alternative_names'], 'name'));
    },
    'reissue names: on a multi-name order the www. address is offered first and can be added' => static function () use ($home, $add, $app, $form, $flow, $sent): void {
        $dir  = $home();
        $page = $app($dir, new FakeTransport([]))->handle('GET', ['page' => 'reissue', 'id' => $add($dir)], []);
        check(str_contains($page, 'value="www.example.tld"'), 'offered');
        check(strpos($page, 'value="www.example.tld"') < strpos($page, 'value="blog.example.tld"'), 'first');
        $one = $app($dir, new FakeTransport([]))->handle('GET', ['page' => 'reissue', 'id' => $add($dir, ['single' => 0, 'wildcard' => 0])], []);
        check(!str_contains($one, 'value="www.example.tld"'), 'not on a single-name order');

        $id = $add($dir);
        $t  = new FakeTransport($flow(['example.tld', 'shop.example.tld', 'www.example.tld']));
        $app($dir, $t)->handle('POST', ['page' => 'reissue', 'id' => $id], $form($id, ['shop.example.tld', 'www.example.tld']));
        same(['shop.example.tld', 'www.example.tld'], array_column((array)($sent($t)['submitted_alternative_names'] ?? []), 'name'), 'sent as an extra name');
    },
];

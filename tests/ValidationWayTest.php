<?php

declare(strict_types=1);

use SslPlugin\Config;
use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\Environment;
use SslPlugin\Gateway\HttpResponse;
use SslPlugin\Order\Approvers;
use SslPlugin\Order\Snapshot;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\Record;
use SslPlugin\Store\StoreData;
use SslPlugin\View\View;
use SslPlugin\Web\CpanelApp;
use SslPlugin\Web\FormGuard;

// proving a name another way while the order waits (CP-09): file, DNS record, approval e-mail; e-mail sent again
$token = rtrim(base64_encode(str_repeat('Vw2#', 10)), '=');
$home  = static function (): string {
    $dir = sys_get_temp_dir() . '/sslplugin-way-' . bin2hex(random_bytes(5));
    mkdir($dir . '/public_html', 0755, true);

    return (string)realpath($dir);
};
$uapi = static fn (string $dir, int $local = 0): FakeUapi => new FakeUapi([
    'DomainInfo::domains_data' => [
        ['domain' => 'example.tld', 'type' => 'main_domain', 'documentroot' => $dir . '/public_html'],
        ['domain' => 'shop.example.tld', 'type' => 'sub_domain', 'documentroot' => $dir . '/public_html/shop'],
    ],
    'DNS::has_local_authority' => [['zone' => 'example.tld', 'domain' => 'example.tld', 'local_authority' => $local]],
]);
/** the order as the Gateway shows it: $rows = name => [method, approved, extra validation fields] */
$order = static function (array $rows, string $status = 'pending'): HttpResponse {
    $domains = [];
    foreach ($rows as $name => [$method, $approved]) {
        $domains[] = ['name' => $name, 'method' => $method, 'approved' => $approved, 'validation' => $method === 'dns'
            ? ['host' => '_abc', 'type' => 'CNAME', 'value' => 'xyz.ca-validation.tld']
            : ($method === 'http' ? ['file_name' => 'ABC.txt', 'value' => 'proof'] : ['email' => $method])];
    }

    return new HttpResponse(200, (string)json_encode(['order' => ['id' => 7, 'status' => $status],
        'items' => [['type' => 'certificate', 'product_id' => 77, 'vendor' => ['status' => 'awaiting validation'], 'domains' => $domains]]]));
};
$add = static function (string $dir, array $names = ['example.tld', 'shop.example.tld']) use ($token): string {
    $r        = Record::create();
    $r->token = $token;
    $r->stage = Snapshot::STAGE_PENDING;
    $r->names = $names;
    (new AccountStore($dir, 's'))->update(static fn (StoreData $d) => $d->put($r));

    return $r->id;
};
$guard = new FormGuard('/cpsess1', 'alice');
$app   = static fn (string $dir, FakeTransport $t, int $local = 0): CpanelApp => new CpanelApp(new AccountStore($dir, 's'), new Client($t, new Environment(Environment::SANDBOX)),
    new Config(['environment' => 'sandbox']), $guard, new View(dirname(__DIR__) . '/templates', ['self' => CpanelApp::SELF, 'guard' => $guard]), $uapi($dir, $local));
$sentWith = static fn (FakeTransport $t, string $method): array => array_values(array_filter($t->sent, static fn (array $s): bool => $s['method'] === $method));

return [
    'approvers: the five owner addresses at the name and each parent, down to the registered domain' => static function (): void {
        $list = Approvers::of('shop.example.com');
        same(10, count($list));
        same(['admin@shop.example.com', 'administrator@shop.example.com', 'hostmaster@shop.example.com', 'postmaster@shop.example.com', 'webmaster@shop.example.com'], array_slice($list, 0, 5));
        same('webmaster@example.com', $list[9]);
        same(['admin@example.co.uk'], array_slice(Approvers::of('*.example.co.uk'), 0, 1), 'a wildcard: its base; co.uk is not a domain of its own');
        same(5, count(Approvers::of('example.co.uk')));
        same(10, count(Approvers::of('a.b.example.com', 'b.example.com')), 'the panel\'s zone sets where the parents stop');
        same([], Approvers::of('localhost'));
    },
    'another way: the page offers file, DNS record and the owner addresses' => static function () use ($home, $add, $app, $order): void {
        $dir  = $home();
        $id   = $add($dir);
        $view = $app($dir, new FakeTransport([$order(['example.tld' => ['http', false], 'shop.example.tld' => ['http', false]])]))->handle('GET', ['page' => 'view', 'id' => $id], []);
        check(str_contains($view, 'page=proof&amp;id=' . $id . '&amp;name=shop.example.tld'), 'each waiting name links to it');

        $page = $app($dir, new FakeTransport([$order(['example.tld' => ['http', false], 'shop.example.tld' => ['http', false]])]))->handle('GET', ['page' => 'proof', 'id' => $id, 'name' => 'shop.example.tld'], []);
        check(str_contains($page, 'value="http" checked') && str_contains($page, 'value="dns"') && str_contains($page, 'value="email"'), 'the three ways, the current one chosen');
        check(str_contains($page, 'admin@shop.example.tld') && str_contains($page, 'webmaster@example.tld'), 'the addresses');
        check(str_contains($page, 'You add it where the DNS'), 'DNS not kept here: the customer adds the record');
    },
    'another way: an approval e-mail to a listed address is sent to the Gateway' => static function () use ($home, $add, $app, $order, $guard, $sentWith): void {
        $dir  = $home();
        $id   = $add($dir);
        $form = [FormGuard::FIELD => $guard->token('proof:' . $id . ':shop.example.tld'), 'method' => 'email'];
        $t    = new FakeTransport([$order(['example.tld' => ['http', false], 'shop.example.tld' => ['http', false]])]);
        $html = $app($dir, $t)->handle('POST', ['page' => 'proof', 'id' => $id, 'name' => 'shop.example.tld'], $form + ['email' => 'someone@evil.tld']);
        check(str_contains($html, 'Choose one of the listed addresses'), 'an address off the list is refused');
        same([], $sentWith($t, 'PATCH'), 'nothing changed at the Gateway');

        $t2   = new FakeTransport([$order(['example.tld' => ['http', false], 'shop.example.tld' => ['http', false]]), new HttpResponse(200, '{}'),
            $order(['example.tld' => ['http', false], 'shop.example.tld' => ['admin@example.tld', false]]), new HttpResponse(204, '')]);
        $html = $app($dir, $t2)->handle('POST', ['page' => 'proof', 'id' => $id, 'name' => 'shop.example.tld'], $form + ['email' => 'Admin@example.tld']);
        $patch = $sentWith($t2, 'PATCH');
        same(1, count($patch));
        check(str_ends_with($patch[0]['url'], '/validation/change'), 'the change call');
        same(['domain' => ['name' => 'shop.example.tld', 'validation_method' => 'admin@example.tld']], json_decode((string)$patch[0]['body'], true));
        check(str_contains($html, 'An approval e-mail goes to admin@example.tld') && str_contains($html, 'Check your e-mail'), 'said, and the name now waits for the e-mail');
        check(str_contains($html, 'Send the approval e-mail again'), 'the resend button is there');
    },
    'another way: a DNS record; a wildcard cannot use a file' => static function () use ($home, $add, $app, $order, $guard, $sentWith): void {
        $dir = $home();
        $id  = $add($dir);
        $t   = new FakeTransport([$order(['example.tld' => ['http', false], 'shop.example.tld' => ['http', false]]), new HttpResponse(200, '{}'), $order(['example.tld' => ['dns', false], 'shop.example.tld' => ['http', false]]), new HttpResponse(204, '')]);
        $html = $app($dir, $t, 1)->handle('POST', ['page' => 'proof', 'id' => $id, 'name' => 'example.tld'], [FormGuard::FIELD => $guard->token('proof:' . $id . ':example.tld'), 'method' => 'dns']);
        same('dns', json_decode((string)$sentWith($t, 'PATCH')[0]['body'], true)['domain']['validation_method']);
        check(str_contains($html, 'We add the DNS record for you'), 'zone kept here: added for the customer');

        $dir2 = $home();
        $id2  = $add($dir2, ['*.example.tld']);
        $page = $app($dir2, new FakeTransport([$order(['*.example.tld' => ['dns', false]])]))->handle('GET', ['page' => 'proof', 'id' => $id2, 'name' => '*.example.tld'], []);
        check(!str_contains($page, 'value="http"') && str_contains($page, 'admin@example.tld'), 'no file for a wildcard; addresses of its base');
        $t2   = new FakeTransport([$order(['*.example.tld' => ['dns', false]])]);
        $html = $app($dir2, $t2)->handle('POST', ['page' => 'proof', 'id' => $id2, 'name' => '*.example.tld'], [FormGuard::FIELD => $guard->token('proof:' . $id2 . ':*.example.tld'), 'method' => 'http']);
        check(str_contains($html, 'Please choose one of the ways'), 'a file is refused');
        same([], $sentWith($t2, 'PATCH'));
    },
    'another way: a foreign form, a proven name or a name of another order changes nothing' => static function () use ($home, $add, $app, $order, $guard, $sentWith): void {
        $dir  = $home();
        $id   = $add($dir);
        $t    = new FakeTransport([$order(['example.tld' => ['http', true], 'shop.example.tld' => ['http', false]])]);
        $html = $app($dir, $t)->handle('POST', ['page' => 'proof', 'id' => $id, 'name' => 'shop.example.tld'], [FormGuard::FIELD => 'forged', 'method' => 'dns']);
        check(str_contains($html, 'open for too long'), 'forged form');
        check(str_contains($app($dir, $t)->handle('GET', ['page' => 'proof', 'id' => $id, 'name' => 'example.tld'], []), 'already proven'), 'proven name');
        check(str_contains($app($dir, $t)->handle('GET', ['page' => 'proof', 'id' => $id, 'name' => 'other.tld'], []), 'not waiting for a proof'), 'unknown name');
        same([], $sentWith($t, 'PATCH'));
    },
    'resend: the approval e-mail is sent again only from our form' => static function () use ($home, $add, $app, $order, $guard, $sentWith): void {
        $dir  = $home();
        $id   = $add($dir, ['example.tld']);
        $t    = new FakeTransport([new HttpResponse(204, ''), $order(['example.tld' => ['admin@example.tld', false]])]);
        $html = $app($dir, $t)->handle('POST', ['page' => 'view', 'id' => $id], [FormGuard::FIELD => $guard->token('resend:' . $id), 'do' => 'resend']);
        check(str_contains($html, 'The approval e-mail was sent again'), 'said');
        check(str_ends_with($sentWith($t, 'POST')[0]['url'] ?? '', '/validation/resend'), 'the resend call');

        $t2 = new FakeTransport([$order(['example.tld' => ['admin@example.tld', false]])]);
        $app($dir, $t2)->handle('POST', ['page' => 'view', 'id' => $id], [FormGuard::FIELD => 'forged', 'do' => 'resend']);
        same([], $sentWith($t2, 'POST'), 'a forged form sends nothing');
    },
];

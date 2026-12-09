<?php

declare(strict_types=1);

use SslPlugin\Config;
use SslPlugin\Cpanel\AccountDomains;
use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\Environment;
use SslPlugin\Gateway\HttpResponse;
use SslPlugin\Order\EnrollInputException;
use SslPlugin\Order\EnrollRequest;
use SslPlugin\Order\Redeemer;
use SslPlugin\Order\Snapshot;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\Record;
use SslPlugin\Store\StoreData;
use SslPlugin\View\View;
use SslPlugin\Web\CpanelApp;
use SslPlugin\Web\FormGuard;

// shapes as the Gateway sent them on 2026-12-08 for both sellers: only multi-name products carry a "san" block
$answer = static function (?array $san): array {
    $item = ['id' => 1, 'type' => 'certificate', 'category' => 'tls', 'product_id' => 77, 'vendor' => ['id' => null, 'status' => null], 'domains' => [], 'contacts' => []];
    if ($san !== null) {
        $item['san'] = $san;
    }

    return ['order' => ['id' => 9, 'status' => 'incomplete', 'currency' => 'USD', 'total_amount' => 23.89], 'items' => [$item]];
};
$uapi = static fn (): FakeUapi => new FakeUapi([
    'DomainInfo::domains_data'         => [
        ['domain' => 'example.tld', 'type' => 'main_domain', 'documentroot' => '/home/a/public_html'],
        ['domain' => 'other.tld', 'type' => 'addon_domain', 'documentroot' => '/home/a/other'],
        ['domain' => 'third.tld', 'type' => 'addon_domain', 'documentroot' => '/home/a/third'],
        ['domain' => 'fourth.tld', 'type' => 'addon_domain', 'documentroot' => '/home/a/fourth'],
    ],
    'Variables::get_user_information' => ['contact_email' => 'owner@example.tld'],
]);
$form = ['domain' => 'example.tld', 'proof' => 'auto', 'first_name' => 'Anna', 'last_name' => 'Ozola', 'email' => 'anna@example.tld', 'phone' => '+37120000000'];
$home = static function (): string {
    $dir = sys_get_temp_dir() . '/sslplugin-limit-' . bin2hex(random_bytes(5));
    mkdir($dir, 0700);

    return $dir;
};
$tss   = rtrim(base64_encode(str_repeat('Ab3#', 10)), '=');
$guard = new FormGuard('/cpsess1', 'alice');
$page  = static function (string $dir, FakeTransport $t) use ($guard, $uapi): CpanelApp {
    return new CpanelApp(new AccountStore($dir, 's'), new Client($t, new Environment(Environment::SANDBOX)), new Config(), $guard,
        new View(dirname(__DIR__) . '/templates', ['self' => CpanelApp::SELF, 'guard' => $guard]), $uapi());
};
$put = static function (string $dir, ?array $san, ?Record $old = null) use ($tss): string {
    $r        = Record::create();
    $r->token = $tss;
    $r->stage = Snapshot::STAGE_NEW;
    $r->san   = $san;
    if ($old !== null) {
        $r->renews = $old->id;
    }
    (new AccountStore($dir, 's'))->update(static function (StoreData $d) use ($r, $old): void {
        $d->put($r);
        if ($old !== null) {
            $d->put($old);
        }
    });

    return $r->id;
};

return [
    'limits: the token answer tells how many extra names the order includes' => static function () use ($answer): void {
        same(['single' => 2, 'wildcard' => 0], Snapshot::fromGateway($answer(['single' => 2, 'wildcard' => 0]))->san);
        same(['single' => 0, 'wildcard' => 0], Snapshot::fromGateway($answer(null))->san, 'no block = a single-name product');
        same(['single' => 0, 'wildcard' => 3], Snapshot::fromGateway($answer(['single' => -4, 'wildcard' => '3']))->san, 'odd values are made safe');
        same(['single' => 1000, 'wildcard' => 0], Snapshot::fromGateway($answer(['single' => 99999]))->san);
        same(['single' => 0, 'wildcard' => 0], Snapshot::fromGateway($answer(null) + ['x' => 1])->san);
        same(null, Snapshot::fromGateway(['order' => ['id' => 1, 'status' => 'incomplete']])->san, 'no order item: not known');
    },
    'limits: kept on the record, and older records stay "not known"' => static function () use ($answer): void {
        $r = Record::create();
        Redeemer::apply($r, Snapshot::fromGateway($answer(['single' => 2, 'wildcard' => 1])));
        same(['single' => 2, 'wildcard' => 1], $r->san);
        same(['single' => 2, 'wildcard' => 1], Record::fromArray($r->toArray())->san);
        $old = $r->toArray();
        unset($old['san']);
        same(null, Record::fromArray($old)->san);
        Redeemer::apply($r, Snapshot::fromGateway(['order' => ['id' => 1, 'status' => 'incomplete']]));
        same(['single' => 2, 'wildcard' => 1], $r->san, 'an answer without an order item does not wipe what is known');
    },
    'limits: the form refuses more extra names than the order includes' => static function () use ($uapi, $form): void {
        $d = new AccountDomains($uapi());
        same(['example.tld', 'other.tld', 'third.tld', 'fourth.tld'], EnrollRequest::fromForm(['more' => ['other.tld', 'third.tld', 'fourth.tld']] + $form, $d)->names(), 'not known: not checked');
        same(['example.tld', 'other.tld', 'third.tld'], EnrollRequest::fromForm(['more' => ['other.tld', 'third.tld']] + $form, $d, ['single' => 2, 'wildcard' => 0])->names());
        $e = throws(EnrollInputException::class, static fn () => EnrollRequest::fromForm(['more' => ['other.tld', 'third.tld', 'fourth.tld']] + $form, $d, ['single' => 2, 'wildcard' => 0]));
        same('Your certificate includes 2 extra names. Please choose no more than 2.', $e->errors['more']);
        $e = throws(EnrollInputException::class, static fn () => EnrollRequest::fromForm(['more' => ['other.tld']] + $form, $d, ['single' => 0, 'wildcard' => 0]));
        check(str_contains($e->errors['more'], 'protects one domain'), 'single-name product');
        same(['example.tld'], EnrollRequest::fromForm($form, $d, ['single' => 0, 'wildcard' => 0])->names(), 'one name is always fine');
        same('Your certificate includes 1 extra name. Please choose no more than 1.', EnrollRequest::overLimit(['a.tld', 'b.tld'], ['single' => 1, 'wildcard' => 0]));
        check(str_contains(EnrollRequest::overLimit(['*.a.tld'], ['single' => 2, 'wildcard' => 0]), 'wildcard'), 'wildcard extra names count apart');
        same('', EnrollRequest::overLimit(['*.a.tld', 'b.tld'], ['single' => 1, 'wildcard' => 1]));
    },
    'limits: the configure page offers extra names only when the order includes some' => static function () use ($home, $put, $page): void {
        $dir  = $home();
        $none = $page($dir, new FakeTransport([]))->handle('GET', ['page' => 'configure', 'id' => $put($dir, ['single' => 0, 'wildcard' => 0])], []);
        check(!str_contains($none, 'Extra names') && !str_contains($none, 'name="more[]"'), 'no extra names on a single-name order');
        check(str_contains($none, 'Wildcard, key type') && str_contains($none, 'protects this one domain'), 'and the page says so');

        $two = $page($dir, new FakeTransport([]))->handle('GET', ['page' => 'configure', 'id' => $put($dir, ['single' => 2, 'wildcard' => 0])], []);
        check(str_contains($two, 'Extra names (up to 2)') && str_contains($two, 'includes 2 extra names'), 'the number is shown');

        $unknown = $page($dir, new FakeTransport([]))->handle('GET', ['page' => 'configure', 'id' => $put($dir, null)], []);
        check(str_contains($unknown, 'Only if your certificate covers more than one name.'), 'not known: as before');
    },
    'limits: too many names are refused on the form, before anything is sent' => static function () use ($home, $put, $page, $guard, $form): void {
        $dir       = $home();
        $id        = $put($dir, ['single' => 1, 'wildcard' => 0]);
        $transport = new FakeTransport([new HttpResponse(500, '{}')]);
        $html      = $page($dir, $transport)->handle('POST', ['page' => 'configure', 'id' => $id], ['more' => ['other.tld', 'third.tld']] + $form + [FormGuard::FIELD => $guard->token('configure:' . $id)]);
        check(str_contains($html, 'Please choose no more than 1.'), 'the reason is on the field');
        check(str_contains($html, 'value="other.tld" checked'), 'the choice is kept so one can be unticked');
        same([], $transport->sent, 'nothing reached the Gateway');
        same(Snapshot::STAGE_NEW, (new AccountStore($dir, 's'))->read()->get($id)->stage);
    },
    'limits: a renewal with fewer extra names than the old certificate says so up front' => static function () use ($home, $put, $page): void {
        $dir          = $home();
        $old          = Record::create();
        $old->stage   = Snapshot::STAGE_ISSUED;
        $old->names   = ['example.tld', 'other.tld', 'third.tld'];
        $old->choices = ['domain' => 'example.tld', 'wildcard' => false, 'more' => ['other.tld', 'third.tld'], 'key_type' => 'rsa-2048', 'proof' => 'auto'];
        $html = $page($dir, new FakeTransport([]))->handle('GET', ['page' => 'configure', 'id' => $put($dir, ['single' => 1, 'wildcard' => 0], $old)], []);
        check(str_contains($html, 'Fewer extra names in this order') && str_contains($html, 'includes 1 extra name, the current certificate has 2'), 'warning shown');
        check(str_contains($html, 'value="third.tld" checked'), 'the names are there to untick');

        $dir2  = $home();
        $old2  = clone $old;
        $html2 = $page($dir2, new FakeTransport([]))->handle('GET', ['page' => 'configure', 'id' => $put($dir2, ['single' => 0, 'wildcard' => 0], $old2)], []);
        check(str_contains($html2, 'This order protects one domain, the current certificate has 2'), 'single-name renewal of a multi-name certificate');
        check(str_contains($html2, 'name="more[]"'), 'tick boxes shown so the names can be removed');
    },
    'www: multi-name orders do not include it on their own, so the form offers it ticked and sends it as an extra name' => static function () use ($uapi, $form, $home, $put, $page): void {
        $d = new AccountDomains($uapi());
        same(['example.tld', 'www.example.tld', 'other.tld'], EnrollRequest::fromForm(['www' => '1', 'more' => ['other.tld']] + $form, $d, ['single' => 2, 'wildcard' => 0])->names());
        same(['example.tld'], EnrollRequest::fromForm(['www' => '1'] + $form, $d, ['single' => 0, 'wildcard' => 0])->names(), 'never on a single-name order');
        same(['example.tld'], EnrollRequest::fromForm(['www' => '1'] + $form, $d, null)->names(), 'not when the limits are not known');
        same(['*.example.tld'], EnrollRequest::fromForm(['www' => '1', 'wildcard' => '1', 'proof' => 'dns'] + $form, $d, ['single' => 2, 'wildcard' => 0])->names(), 'a wildcard covers it');
        $e = throws(EnrollInputException::class, static fn () => EnrollRequest::fromForm(['www' => '1', 'more' => ['other.tld', 'third.tld']] + $form, $d, ['single' => 2, 'wildcard' => 0]));
        check(str_contains($e->errors['more'], 'no more than 2'), 'it counts as one of the extra names');

        $dir = $home();
        $two = $page($dir, new FakeTransport([]))->handle('GET', ['page' => 'configure', 'id' => $put($dir, ['single' => 2, 'wildcard' => 0])], []);
        check(str_contains($two, 'name="www" value="1" checked') && str_contains($two, 'the www. address uses one of them'), 'ticked on a multi-name order');
        check(!str_contains($two, 'included automatically'), 'no promise that is not kept');
        $one = $page($dir, new FakeTransport([]))->handle('GET', ['page' => 'configure', 'id' => $put($dir, ['single' => 0, 'wildcard' => 0])], []);
        check(!str_contains($one, 'name="www"') && str_contains($one, 'included automatically'), 'single-name: included by the authority');
    },
];

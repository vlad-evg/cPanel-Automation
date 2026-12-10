<?php

declare(strict_types=1);

use SslPlugin\Config;
use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\Environment;
use SslPlugin\Gateway\HttpResponse;
use SslPlugin\Gateway\TransportException;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\Record;
use SslPlugin\Store\StoreData;
use SslPlugin\View\View;
use SslPlugin\Web\CpanelApp;
use SslPlugin\Web\FormGuard;

$tss  = rtrim(base64_encode(str_repeat('Ab3#', 10)), '=');
$home = static function (): string {
    $dir = sys_get_temp_dir() . '/sslplugin-test-' . bin2hex(random_bytes(5));
    mkdir($dir, 0700);

    return $dir;
};
$new = ['order' => ['id' => 1001, 'status' => 'pending', 'total_amount' => 41.73],
    'items' => [['type' => 'certificate', 'product_id' => 'sectigossl', 'vendor' => ['status' => 'enrollment link is not claim.'], 'domains' => []]]];
$pending = $new;
$pending['items'][0]['domains'] = [['name' => 'example.tld', 'method' => 'https', 'approved' => false, 'validation' => ['file_name' => 'A.txt', 'value' => 'x']]];

$guard = new FormGuard('/cpsess1234567890', 'alice');
$app   = static function (string $dir, array|HttpResponse|TransportException $answer, ?FakeUapi $uapi = null) use ($guard): CpanelApp {
    $answer = is_array($answer) ? new HttpResponse(200, (string)json_encode($answer)) : $answer;
    $view   = new View(dirname(__DIR__) . '/templates', ['self' => CpanelApp::SELF, 'guard' => $guard]);

    return new CpanelApp(new AccountStore($dir, 'server-a'), new Client(new FakeTransport($answer), new Environment(Environment::SANDBOX)), new Config(['environment' => 'sandbox']), $guard, $view, $uapi ?? new FakeUapi([]));
};
$post = static fn (string $action, array $fields = []): array => $fields + [FormGuard::FIELD => $guard->token($action)];

return [
    'guard: bound to session, account and action; POST only' => static function () use ($guard): void {
        $token = $guard->token('add');
        check($guard->accepts('add', 'POST', [FormGuard::FIELD => $token]), 'own form is accepted');
        check(!$guard->accepts('add', 'GET', [FormGuard::FIELD => $token]), 'GET never changes anything');
        check(!$guard->accepts('remove:x', 'POST', [FormGuard::FIELD => $token]), 'another action');
        check(!(new FormGuard('/cpsess999', 'alice'))->accepts('add', 'POST', [FormGuard::FIELD => $token]), 'another session');
        check(!(new FormGuard('/cpsess1234567890', 'bob'))->accepts('add', 'POST', [FormGuard::FIELD => $token]), 'another account');
        check(!(new FormGuard('', ''))->accepts('add', 'POST', [FormGuard::FIELD => (new FormGuard('', ''))->token('add')]), 'no session, no valid form');
        check(!$guard->accepts('add', 'POST', [FormGuard::FIELD => ['x']]), 'an array in the field is refused');
    },
    'config: defaults, and only safe values pass' => static function (): void {
        same(Environment::PRODUCTION, (new Config())->environment()->mode());
        same(Environment::SANDBOX, (new Config(['environment' => 'sandbox']))->environment()->mode());
        same('#12ab9f', (new Config(['accent_colour' => '#12AB9F']))->accentColour());
        same('', (new Config(['accent_colour' => 'red;background:url(x)']))->accentColour());
        same('', (new Config(['support_url' => 'javascript:alert(1)']))->supportUrl());
        same('https://host.tld/help', (new Config(['support_url' => 'https://host.tld/help']))->supportUrl());
        same(Environment::PRODUCTION, Config::load('/nonexistent/config.json')->environment()->mode());
    },
    'list: first use shows the three steps and creates nothing' => static function () use ($home, $app, $new): void {
        $dir  = $home();
        $html = $app($dir, $new)->handle('GET', [], []);
        check(str_contains($html, 'Secure your first website'), 'first-use text');
        check(str_contains($html, 'index.live.php?page=add'), 'link to add');
        check(!file_exists($dir . '/.sslplugin'), 'looking at the page writes nothing');
    },
    'add: a good token is accepted, saved, and the token is not printed back' => static function () use ($home, $app, $new, $post, $tss): void {
        $dir  = $home();
        $html = $app($dir, $new)->handle('POST', ['page' => 'add'], $post('add', ['token' => " $tss "]));
        check(str_contains($html, 'Token accepted'), 'accepted');
        check(!str_contains($html, $tss), 'the token is not in the page');
        check(!str_contains($html, '41.73'), 'no cost in the page');
        same(1, count((new AccountStore($dir, 'server-a'))->read()->all()));

        $list = $app($dir, $new)->handle('GET', [], []);
        check(str_contains($list, 'New certificate') && str_contains($list, 'Not set up'), 'listed as not set up');

        $again = $app($dir, $new)->handle('POST', ['page' => 'add'], $post('add', ['token' => $tss]));
        check(str_contains($again, 'already used on this account'), 'second paste is recognised');
        same(1, count((new AccountStore($dir, 'server-a'))->read()->all()));
    },
    'add: without our form field nothing is checked or saved' => static function () use ($home, $app, $new, $tss): void {
        $dir  = $home();
        $html = $app($dir, $new)->handle('POST', ['page' => 'add'], ['token' => $tss]);
        check(str_contains($html, 'open for too long'), 'refused');
        check(!file_exists($dir . '/.sslplugin'), 'nothing saved');
    },
    'add: bad text, refused token and network trouble each get their own message' => static function () use ($home, $app, $new, $post, $tss): void {
        $dir = $home();
        $bad = $app($dir, $new)->handle('POST', ['page' => 'add'], $post('add', ['token' => '<script>alert(1)</script>']));
        check(str_contains($bad, 'couldn&apos;t recognise this token') || str_contains($bad, 'couldn&#039;t recognise this token'), 'format message');
        check(!str_contains($bad, '<script>alert'), 'pasted text is escaped');
        check(str_contains($bad, '&lt;script&gt;'), 'and shown back for correction');

        $refused = $app($dir, new HttpResponse(401, '{"code":"AUX-1","message":"Authentication failed"}'))->handle('POST', ['page' => 'add'], $post('add', ['token' => $tss]));
        check(str_contains($refused, 'TOKEN-401'), 'refusal carries a code');

        $down = $app($dir, new TransportException('timeout', false))->handle('POST', ['page' => 'add'], $post('add', ['token' => $tss]));
        check(str_contains($down, 'could not be checked right now') && str_contains($down, 'try again'), 'temporary trouble says so');
        check(!file_exists($dir . '/.sslplugin'), 'nothing saved in any of the three');
    },
    'view: shows names with their proof state and refreshes the record' => static function () use ($home, $app, $new, $pending, $post, $tss): void {
        $dir = $home();
        $app($dir, $new)->handle('POST', ['page' => 'add'], $post('add', ['token' => $tss]));
        $id   = (new AccountStore($dir, 'server-a'))->read()->all()[0]->id;
        $html = $app($dir, $pending)->handle('GET', ['page' => 'view', 'id' => $id], []);
        check(str_contains($html, 'example.tld') && (str_contains($html, 'Needs your action') || str_contains($html, 'Waiting for proof')) && str_contains($html, 'Check again'), 'name and proof state');
        check(str_contains($html, 'In progress'), 'status follows the Gateway');
        same(['example.tld'], (new AccountStore($dir, 'server-a'))->read()->get($id)->names);
    },
    'view: when the Gateway is down the last known state is shown' => static function () use ($home, $app, $new, $post, $tss): void {
        $dir = $home();
        $app($dir, $new)->handle('POST', ['page' => 'add'], $post('add', ['token' => $tss]));
        $id   = (new AccountStore($dir, 'server-a'))->read()->all()[0]->id;
        $html = $app($dir, new TransportException('down', false))->handle('GET', ['page' => 'view', 'id' => $id], []);
        check(str_contains($html, 'what we knew at the last check') && str_contains($html, 'Not set up'), 'stale notice and old state');
    },
    'view: remove needs the right form; an installed certificate cannot be removed this way' => static function () use ($home, $app, $new, $post, $tss): void {
        $dir = $home();
        $app($dir, $new)->handle('POST', ['page' => 'add'], $post('add', ['token' => $tss]));
        $store = new AccountStore($dir, 'server-a');
        $id    = $store->read()->all()[0]->id;

        $app($dir, $new)->handle('POST', ['page' => 'view', 'id' => $id], $post('remove:other', ['do' => 'remove']));
        same(1, count($store->read()->all()), 'a form for another certificate does nothing');

        $store->update(static function (StoreData $d) use ($id): void {
            $r = $d->get($id);
            $r->installed = ['serial' => '0A'];
            $d->put($r);
        });
        $app($dir, $new)->handle('POST', ['page' => 'view', 'id' => $id], $post('remove:' . $id, ['do' => 'remove']));
        same(1, count($store->read()->all()), 'installed: not removable here');

        $store->update(static function (StoreData $d) use ($id): void {
            $r = $d->get($id);
            $r->installed = null;
            $d->put($r);
        });
        $html = $app($dir, $new)->handle('POST', ['page' => 'view', 'id' => $id], $post('remove:' . $id, ['do' => 'remove']));
        same(0, count($store->read()->all()));
        check(str_contains($html, 'Removed from your list'), 'confirmation is shown');
    },
    'view: an unknown or odd id falls back to the list' => static function () use ($home, $app, $new): void {
        $html = $app($home(), $new)->handle('GET', ['page' => 'view', 'id' => '../../etc/passwd'], []);
        check(str_contains($html, 'not on your list'), 'polite fallback');
        check(str_contains($app($home(), $new)->handle('GET', ['page' => ['x']], []), 'Certificates'), 'odd page value is harmless');
    },
    'list: a problem row and names from the store are escaped' => static function () use ($home, $app, $new): void {
        $dir = $home();
        $r   = Record::create();
        $r->token = 't';
        $r->names = ['<b>x</b>.tld', 'www.x.tld'];
        $r->stage = 'pending';
        $r->lastError = 'We could not prove you own <b>x</b>.tld.';
        (new AccountStore($dir, 'server-a'))->update(static fn (StoreData $d) => $d->put($r));
        $html = $app($dir, $new)->handle('GET', [], []);
        check(!str_contains($html, '<b>x</b>'), 'escaped');
        check(str_contains($html, 'Needs attention') && str_contains($html, '+1 more name'), 'problem badge and name count');
    },
    'page: e-mail alerts are switched off or sent elsewhere by the owner' => static function () use ($home, $app, $post, $new): void {
        $dir  = $home();
        $uapi = new FakeUapi(['Variables::get_user_information' => ['contact_email' => 'owner@example.tld']]);
        $page = $app($dir, $new, $uapi)->handle('GET', ['page' => 'alerts'], []);
        check(str_contains($page, 'E-mail alerts') && str_contains($page, 'owner@example.tld') && str_contains($page, ' checked'), 'on by default, contact address named');
        check(str_contains($app($dir, $new, $uapi)->handle('GET', [], []), '?page=alerts'), 'linked from the list');

        $bad = $app($dir, $new, $uapi)->handle('POST', ['page' => 'alerts'], $post('alerts', ['on' => '1', 'to' => 'no address']));
        check(str_contains($bad, 'does not look like an e-mail address'), 'bad address refused');
        same('', (new AccountStore($dir, 'server-a'))->read()->mailTo);

        $ok = $app($dir, $new, $uapi)->handle('POST', ['page' => 'alerts'], $post('alerts', ['on' => '1', 'to' => ' me@other.tld ']));
        check(str_contains($ok, 'Alert e-mails go to me@other.tld'), 'saved');
        same('me@other.tld', (new AccountStore($dir, 'server-a'))->read()->mailTo);

        $off = $app($dir, $new, $uapi)->handle('POST', ['page' => 'alerts'], $post('alerts', ['to' => '']));
        check(str_contains($off, 'You get no alert e-mails'), 'off');
        same(true, (new AccountStore($dir, 'server-a'))->read()->mailsOff);

        $forged = $app($dir, $new, $uapi)->handle('POST', ['page' => 'alerts'], ['on' => '1']);
        check(str_contains($forged, 'Nothing was changed'), 'no form token');
        same(true, (new AccountStore($dir, 'server-a'))->read()->mailsOff);

        $none = new FakeUapi(['Variables::get_user_information' => ['contact_email' => '']]);
        check(str_contains($app($dir, $new, $none)->handle('POST', ['page' => 'alerts'], $post('alerts', ['on' => '1'])), 'no alert e-mails can be sent'), 'on without any address: saved with a warning');
        same(false, (new AccountStore($dir, 'server-a'))->read()->mailsOff);
    },
    'view: the order period comes from the Gateway, shown in words, and stays when an answer has none' => static function () use ($home, $app, $new, $pending, $post, $tss): void {
        $dir = $home();
        $app($dir, $new)->handle('POST', ['page' => 'add'], $post('add', ['token' => $tss]));
        $id = (new AccountStore($dir, 'server-a'))->read()->all()[0]->id;
        check(!str_contains($app($dir, $pending)->handle('GET', ['page' => 'view', 'id' => $id], []), 'Order period'), 'no term: nothing shown');

        $withTerm = $pending;
        $withTerm['items'][0]['term'] = 24;
        check(str_contains($app($dir, $withTerm)->handle('GET', ['page' => 'view', 'id' => $id], []), '<dt>Order period</dt>' . "\n" . '                <dd>2 years</dd>'), 'shown');
        same(24, (new AccountStore($dir, 'server-a'))->read()->get($id)->termMonths, 'kept in the record');
        same(24, (new AccountStore($dir, 'server-a'))->read()->get($id)->toArray()['term_months']);

        $nullTerm = $pending;
        $nullTerm['items'][0]['term'] = null; // the vendor does not report it
        check(str_contains($app($dir, $nullTerm)->handle('GET', ['page' => 'view', 'id' => $id], []), '2 years'), 'a later answer without it keeps what was known');

        same('1 year', \SslPlugin\View\View::term(12));
        same('5 years', \SslPlugin\View\View::term(60));
        same('18 months', \SslPlugin\View\View::term(18));
        same('', \SslPlugin\View\View::term(0));
        foreach ([0, -12, '12', 12.0, 999, null] as $odd) {
            $answer = $pending;
            $answer['items'][0]['term'] = $odd;
            same(0, \SslPlugin\Order\Snapshot::fromGateway($answer)->term, 'not a usable term: ' . var_export($odd, true));
        }
    },
];

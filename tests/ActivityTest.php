<?php

declare(strict_types=1);

use SslPlugin\Config;
use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\Environment;
use SslPlugin\Gateway\HttpResponse;
use SslPlugin\Gateway\Token;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\Record;
use SslPlugin\Store\StoreData;
use SslPlugin\Support\ActivityLog;
use SslPlugin\View\Activity;
use SslPlugin\View\View;
use SslPlugin\Web\CpanelApp;
use SslPlugin\Web\FormGuard;

// the account's own activity screen: the log in words, routine checks folded, one certificate or all
$tokenA = rtrim(base64_encode(str_repeat('Ac7$', 10)), '=');
$tokenB = rtrim(base64_encode(str_repeat('Bd8%', 10)), '=');
$call   = static fn (string $method, string $token, string $suffix = '', string $level = 'info', int $t = 1000, string $text = ''): array
    => ['id' => bin2hex(random_bytes(6)), 't' => $t, 'kind' => 'gateway', 'level' => $level, 'what' => $method . ' certificates/tls/' . Token::parse($token)->masked() . $suffix,
        'status' => $level === 'info' ? 200 : 422, 'seconds' => 0.3, 'trace' => 'trace-' . $t, 'text' => $text];
$guard = new FormGuard('/cpsess1234567890', 'alice');
$setup = static function () use ($guard, $tokenA, $tokenB): array {
    $dir = sys_get_temp_dir() . '/sslplugin-activity-' . bin2hex(random_bytes(5));
    mkdir($dir, 0700);
    $store = new AccountStore($dir, 'server-a');
    $ids   = [];
    foreach (['shop.example.tld' => $tokenA, 'blog.example.tld' => $tokenB] as $name => $token) {
        $r        = Record::create();
        $r->token = $token;
        $r->names = [$name];
        $ids[]    = $r->id;
        $store->update(static fn (StoreData $d) => $d->put($r));
    }
    $view = new View(dirname(__DIR__) . '/templates', ['self' => CpanelApp::SELF, 'guard' => $guard]);
    $app  = new CpanelApp($store, new Client(new FakeTransport(new HttpResponse(200, '{}')), new Environment(Environment::SANDBOX)), new Config(['environment' => 'sandbox']), $guard, $view, new FakeUapi([]));

    return [$store, $app, $ids];
};

return [
    'activity words: each call in plain words, linked to its certificate; routine checks in a row become one line' => static function () use ($call, $tokenA, $tokenB): void {
        $certs = [Token::parse($tokenA)->masked() => ['id' => 'a', 'name' => 'shop.example.tld'], Token::parse($tokenB)->masked() => ['id' => 'b', 'name' => 'blog.example.tld']];
        $newestFirst = [
            $call('GET', $tokenA, '', 'info', 900),
            $call('GET', $tokenA, '', 'info', 600),
            $call('GET', $tokenA, '', 'info', 300),
            $call('GET', $tokenA, '/files', 'info', 250),
            $call('PATCH', $tokenB, '/validation/change', 'warning', 200, 'The method is not allowed'),
            $call('PUT', $tokenA, '', 'info', 100),
            ['id' => 'n1', 't' => 50, 'kind' => 'note', 'level' => 'error', 'what' => 'A page could not be shown', 'status' => 0, 'seconds' => 0.0, 'trace' => 'tr-n', 'text' => ''],
        ];
        $rows = Activity::rows($newestFirst, $certs);
        same(['Checked the order', 'Fetched the certificate', 'Changed how a name is proved', 'Placed the order', 'A page could not be shown'], array_column($rows, 'what'));
        same(3, $rows[0]['times']);
        same(900, $rows[0]['t']);
        same(300, $rows[0]['first']);
        same(['a', 'a', 'b', 'a', ''], array_column($rows, 'id'));
        same(['Done', 'Done', 'Refused', 'Done', 'Problem'], array_column($rows, 'result'));
        same('The method is not allowed', $rows[2]['text']);

        same(['Changed how a name is proved', 'A page could not be shown'], array_column(Activity::rows($newestFirst, $certs, true), 'what'), 'only problems');
        same(['Checked the order', 'Fetched the certificate', 'Placed the order'], array_column(Activity::rows($newestFirst, $certs, false, 'a'), 'what'), 'one certificate');
        same(2, count(Activity::rows($newestFirst, $certs, false, '', 2)), 'at most max lines');
        same('Contacted the certificate service', Activity::describe(['kind' => 'gateway', 'what' => 'DELETE certificates/tls/x/other'])[0]);
    },

    'activity page: the account sees its own steps, refusals with their code, no token and no service address' => static function () use ($setup, $call, $tokenA, $tokenB): void {
        [$store, $app, $ids] = $setup();
        $log = new ActivityLog($store->directory());
        $log->gateway(['method' => 'PUT', 'path' => 'certificates/tls/' . Token::parse($tokenA)->masked(), 'status' => 200, 'seconds' => 0.5, 'trace_id' => 'tr-ok']);
        $log->gateway(['method' => 'PATCH', 'path' => 'certificates/tls/' . Token::parse($tokenB)->masked() . '/validation/change', 'status' => 422, 'seconds' => 0.2, 'trace_id' => 'tr-refused', 'response' => ['message' => 'The method is <b>not</b> allowed']]);

        $html = $app->handle('GET', ['page' => 'activity'], []);
        check(str_contains($html, 'Placed the order') && str_contains($html, 'Changed how a name is proved'), 'both steps in words');
        check(str_contains($html, 'shop.example.tld') && str_contains($html, 'blog.example.tld'), 'certificate names');
        check(str_contains($html, 'tr-refused') && !str_contains($html, 'tr-ok'), 'the code only where something went wrong');
        check(str_contains($html, 'The method is &lt;b&gt;not&lt;/b&gt; allowed'), 'escaped');
        check(!str_contains($html, $tokenA) && !str_contains($html, 'certificates/tls'), 'no token, no service address');

        $one = $app->handle('GET', ['page' => 'activity', 'id' => $ids[0]], []);
        check(str_contains($one, 'Placed the order') && !str_contains($one, 'Changed how a name is proved'), 'one certificate only');
        check(str_contains($one, 'Back to the certificate'), 'back to its page');

        $problems = $app->handle('GET', ['page' => 'activity', 'problems' => '1'], []);
        check(!str_contains($problems, 'Placed the order') && str_contains($problems, 'Changed how a name is proved'), 'only problems');

        $unknown = $app->handle('GET', ['page' => 'activity', 'id' => '../../etc'], []);
        check(str_contains($unknown, 'Placed the order') && str_contains($unknown, 'Changed how a name is proved'), 'an unknown id shows everything');
    },

    'activity page: empty log and links from the list and the certificate page' => static function () use ($setup): void {
        [, $app, $ids] = $setup();
        check(str_contains($app->handle('GET', ['page' => 'activity'], []), 'Nothing yet'), 'empty');
        check(str_contains($app->handle('GET', [], []), '?page=activity'), 'link on the list');
        check(str_contains($app->handle('GET', ['page' => 'view', 'id' => $ids[0]], []), '?page=activity&amp;id=' . $ids[0]), 'link on the certificate page');
    },
    'attention: the list names what needs the owner, whether an e-mail went out or not; nothing when all is well' => static function () use ($setup): void {
        [$store, $app, $ids] = $setup();
        check(!str_contains($app->handle('GET', [], []), 'Needs your attention'), 'all well: no banner');
        $store->update(static function (StoreData $d) use ($ids): void {
            $r               = $d->get($ids[0]);
            $r->stage        = \SslPlugin\Order\Snapshot::STAGE_PENDING;
            $r->pendingSince = time() - 2 * 86400;
            $r->alerts       = ['stuck:' . $r->pendingSince => time() - 3600]; // the e-mail went out already
            $d->put($r);
        });
        $html = $app->handle('GET', [], []);
        check(str_contains($html, 'Needs your attention') && str_contains($html, 'The certificate for shop.example.tld is still waiting for validation'), 'the occasion');
        check(str_contains($html, '?page=view&amp;id=' . $ids[0]), 'links to the certificate');
        same(1, substr_count($html, 'still waiting for validation'), 'once');
    },
];

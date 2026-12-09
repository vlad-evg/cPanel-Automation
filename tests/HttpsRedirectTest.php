<?php

declare(strict_types=1);

use SslPlugin\Config;
use SslPlugin\Cpanel\HttpsRedirects;
use SslPlugin\Cpanel\UapiException;
use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\Environment;
use SslPlugin\Gateway\TransportException;
use SslPlugin\Order\Snapshot;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\Record;
use SslPlugin\Store\StoreData;
use SslPlugin\View\View;
use SslPlugin\Web\CpanelApp;
use SslPlugin\Web\FormGuard;

$guard = new FormGuard('/cpsess1234567890', 'alice');
$home  = static function (): string {
    $dir = sys_get_temp_dir() . '/sslplugin-https-' . bin2hex(random_bytes(5));
    mkdir($dir, 0700);

    return $dir;
};
/** an installed certificate for example.tld (and www), $sites = where it is installed */
$add = static function (string $dir, array $sites = ['example.tld']): string {
    $record            = Record::create();
    $record->token     = rtrim(base64_encode(str_repeat('Ab3#', 9) . '0001'), '=');
    $record->stage     = Snapshot::STAGE_ISSUED;
    $record->names     = ['example.tld', 'www.example.tld'];
    $record->keyId     = 'key-1';
    $record->checkedAt = time();
    $record->installed = $sites === [] ? null : ['fingerprint' => 'ab', 'not_before' => time() - 86400, 'not_after' => time() + 29 * 86400, 'key_id' => 'key-1', 'sites' => $sites, 'installed_at' => time()];
    (new AccountStore($dir, 'server-a'))->update(static fn (StoreData $d) => $d->put($record));

    return $record->id;
};
/** cPanel with the redirect switch; $on = domains redirected now; toggles are applied to $on */
$cpanel = static function (array &$on, int $can = 1, ?UapiException $refuse = null): FakeUapi {
    return new FakeUapi([
        'SSL::can_ssl_redirect'                => $can,
        'DomainInfo::domains_data'             => static function () use (&$on): array {
            return array_map(static fn (string $d): array => ['domain' => $d, 'type' => 'main_domain', 'documentroot' => '/x'] + (in_array($d, $on, true) ? ['ssl_redirect' => '1'] : []), ['example.tld', 'shop.example.tld']);
        },
        'SSL::toggle_ssl_redirect_for_domains' => static function (array $a) use (&$on, $refuse): array {
            if ($refuse !== null) {
                throw $refuse;
            }
            $on = (int)$a['state'] === 1 ? array_values(array_unique(array_merge($on, [$a['domains']]))) : array_values(array_diff($on, [$a['domains']]));

            return [1];
        },
    ]);
};
$app = static function (string $dir, FakeUapi $u) use ($guard): CpanelApp {
    $view = new View(dirname(__DIR__) . '/templates', ['self' => CpanelApp::SELF, 'guard' => $guard]);

    return new CpanelApp(new AccountStore($dir, 'server-a'), new Client(new FakeTransport(new TransportException('down', false)), new Environment(Environment::SANDBOX)), new Config(['environment' => 'sandbox']), $guard, $view, $u);
};

return [
    'redirect: the states come from cPanel per domain' => static function () use ($cpanel): void {
        $on = ['shop.example.tld'];
        $r  = new HttpsRedirects($cpanel($on));
        check($r->available(), 'the server can redirect');
        same(['example.tld' => false, 'shop.example.tld' => true], $r->states(['Example.tld', 'shop.example.tld']));
        $none = [];
        check(!(new HttpsRedirects($cpanel($none, 0)))->available(), 'the server cannot redirect');
    },
    'redirect: the card lists the websites the certificate is on and switches one' => static function () use ($home, $add, $cpanel, $app, $guard): void {
        $dir  = $home();
        $id   = $add($dir);
        $on   = [];
        $u    = $cpanel($on);
        $page = $app($dir, $u)->handle('GET', ['page' => 'view', 'id' => $id], []);
        check(str_contains($page, 'HTTPS for visitors') && str_contains($page, 'Redirect visitors to HTTPS'), 'offered');
        check(!str_contains($page, 'shop.example.tld'), 'only the websites the certificate is installed on');

        $form = [FormGuard::FIELD => $guard->token('redirect:' . $id), 'do' => 'redirect', 'site' => 'example.tld', 'to' => 'on'];
        $page = $app($dir, $u)->handle('POST', ['page' => 'view', 'id' => $id], $form);
        check(str_contains($page, 'Visitors are sent to HTTPS') && str_contains($page, 'Switch the redirect off'), 'switched on, the button turns around');
        same([['domains' => 'example.tld', 'state' => 1]], $u->argumentsOf('SSL::toggle_ssl_redirect_for_domains'));

        $page = $app($dir, $u)->handle('POST', ['page' => 'view', 'id' => $id], ['to' => 'off'] + $form);
        check(str_contains($page, 'The redirect is off'), 'and off again');
        same([], $on);
    },
    'redirect: never for a website the certificate is not on, a stale form or a server that cannot' => static function () use ($home, $add, $cpanel, $app, $guard): void {
        $dir = $home();
        $id  = $add($dir);
        $on  = [];
        $u   = $cpanel($on);
        $page = $app($dir, $u)->handle('POST', ['page' => 'view', 'id' => $id], [FormGuard::FIELD => $guard->token('redirect:' . $id), 'do' => 'redirect', 'site' => 'shop.example.tld', 'to' => 'on']);
        check(str_contains($page, 'does not use this certificate'), 'another website');
        $app($dir, $u)->handle('POST', ['page' => 'view', 'id' => $id], [FormGuard::FIELD => $guard->token('install:' . $id), 'do' => 'redirect', 'site' => 'example.tld', 'to' => 'on']);
        same([], $u->argumentsOf('SSL::toggle_ssl_redirect_for_domains'), 'nothing switched');

        $cannot = $cpanel($on, 0);
        check(!str_contains($app($dir, $cannot)->handle('GET', ['page' => 'view', 'id' => $id], []), 'HTTPS for visitors'), 'no card when the server cannot redirect');
        $dir2 = $home();
        $id2  = $add($dir2, []);
        check(!str_contains($app($dir2, $u)->handle('GET', ['page' => 'view', 'id' => $id2], []), 'HTTPS for visitors'), 'no card before it is installed');
    },
    'redirect: cPanel refusing is shown, nothing else changes' => static function () use ($home, $add, $cpanel, $app, $guard): void {
        $dir  = $home();
        $id   = $add($dir);
        $on   = [];
        $u    = $cpanel($on, 1, new UapiException('SSL::toggle_ssl_redirect_for_domains', ['One or more domains passed failed to validate.']));
        $page = $app($dir, $u)->handle('POST', ['page' => 'view', 'id' => $id], [FormGuard::FIELD => $guard->token('redirect:' . $id), 'do' => 'redirect', 'site' => 'example.tld', 'to' => 'on']);
        check(str_contains($page, 'The redirect could not be changed'), 'reason shown');
        same([], $on);
    },
];

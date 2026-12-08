<?php

declare(strict_types=1);

use SslPlugin\Config;
use SslPlugin\Cpanel\CpanelPanel;
use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\Environment;
use SslPlugin\Gateway\HttpResponse;
use SslPlugin\Order\EnrollRequest;
use SslPlugin\Order\PreFlight;
use SslPlugin\Order\Snapshot;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\Record;
use SslPlugin\Store\StoreData;
use SslPlugin\View\View;
use SslPlugin\Web\CpanelApp;
use SslPlugin\Web\FormGuard;

/*
 * A made-up world: a home with two websites, a DNS table, and an "outside" that reads the website folders
 * the way a visitor would ('good' sites show their files, 'elsewhere' sites answer without them).
 */
$world = static function (array $dns = [], array $sites = [], array $localZones = []): array {
    $home = sys_get_temp_dir() . '/sslplugin-pf-' . bin2hex(random_bytes(5));
    foreach (['public_html', 'other'] as $folder) {
        mkdir($home . '/' . $folder, 0700, true);
    }
    $home = (string)realpath($home);
    $rsa  = '';
    openssl_pkey_export(openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]), $rsa);
    $uapi = new FakeUapi([
        'DomainInfo::domains_data'         => [
            ['domain' => 'example.tld', 'type' => 'main_domain', 'documentroot' => $home . '/public_html'],
            ['domain' => 'other.tld', 'type' => 'addon_domain', 'documentroot' => $home . '/other'],
        ],
        'Variables::get_user_information' => ['contact_email' => 'owner@example.tld'],
        'DNS::has_local_authority'         => static function (array $a) use ($localZones): array {
            $zone = str_ends_with($a['domain'], 'other.tld') ? 'other.tld' : 'example.tld';

            return [['zone' => $zone, 'local_authority' => in_array($zone, $localZones, true) ? 1 : 0]];
        },
        'SSL::generate_key'                => ['id' => 'key-1', 'created' => 1],
        'SSL::show_key'                    => ['key' => $rsa],
    ]);
    $folders = ['example.tld' => 'public_html', 'www.example.tld' => 'public_html', 'other.tld' => 'other'];
    $fetch   = static function (string $url) use ($home, $sites, $folders): ?string {
        preg_match('#^http://([^/]+)/\.well-known/pki-validation/(.+)$#', $url, $m);
        $how = $sites[$m[1]] ?? 'good';
        if ($how === 'unknown') {
            return null;
        }
        $file = $home . '/' . ($folders[$m[1]] ?? 'none') . '/.well-known/pki-validation/' . $m[2];

        return $how === 'good' && is_file($file) ? (string)file_get_contents($file) : '';
    };
    $lookup = static function (string $name, int $type) use ($dns): array {
        $key = ['1' => 'A', (string)DNS_AAAA => 'AAAA', (string)DNS_CAA => 'CAA'][(string)$type] ?? '?';

        return $dns[$name][$key] ?? [];
    };

    return ['home' => $home, 'uapi' => $uapi, 'fetch' => $fetch, 'lookup' => $lookup];
};
$a    = static fn (string $ip): array => ['A' => [['ip' => $ip]]];
$form = ['domain' => 'example.tld', 'proof' => 'auto', 'first_name' => 'Anna', 'last_name' => 'Ozola', 'email' => 'anna@example.tld', 'phone' => '+37120000000'];
$check = static function (array $w, array $post) use ($form): array {
    $panel   = new CpanelPanel($w['uapi'], $w['home']);
    $request = EnrollRequest::fromForm($post + $form, $panel->domains());

    return [(new PreFlight($panel->domains(), $panel->proofFiles(), $panel->proofZones(), $w['fetch'], $w['lookup']))->check($request), $request];
};
$leftovers = static fn (string $home): array => array_merge(
    glob($home . '/public_html/.well-known/pki-validation/check-*') ?: [],
    glob($home . '/other/.well-known/pki-validation/check-*') ?: [],
);

return [
    'pre-flight: a domain that points here and shows its files passes without a word, and the test file is gone' => static function () use ($world, $a, $check, $leftovers): void {
        $w = $world(['example.tld' => $a('198.51.100.7'), 'other.tld' => $a('198.51.100.7')]);
        [$result] = $check($w, ['more' => ['other.tld']]);
        same(['warnings' => [], 'notes' => [], 'dns' => []], $result);
        same([], $leftovers($w['home']), 'no test file left behind');
    },
    'pre-flight: a CAA record without the commercial authorities is a warning, once per record set' => static function () use ($world, $a, $check): void {
        $caa = static fn (string ...$v): array => ['CAA' => array_map(static fn (string $x): array => ['flags' => 0, 'tag' => 'issue', 'value' => $x], $v)];
        $w   = $world(['www.example.tld' => $a('198.51.100.7'), 'example.tld' => $a('198.51.100.7') + $caa('letsencrypt.org', 'pki.goog; cansignhttpexchanges=yes')]);
        [$r] = $check($w, ['domain' => 'example.tld']);
        same(1, count($r['warnings']));
        check(str_contains($r['warnings'][0]['text'], 'allows only letsencrypt.org, pki.goog'), 'the allowed list is named');

        $ok  = $world(['example.tld' => $a('198.51.100.7') + $caa('letsencrypt.org', 'sectigo.com')]);
        same([], $check($ok, [])[0]['warnings'], 'a list with a known authority is fine');

        // found on the parent: the closest record set up the name decides
        $up  = $world(['other.tld' => $a('198.51.100.7') + $caa(';')]);
        $r   = $check($up, ['domain' => 'other.tld'])[0];
        check(str_contains($r['warnings'][0]['text'] ?? '', 'allows no certificate authority'), '";" forbids every authority');
    },
    'pre-flight: wildcard names follow issuewild, plain names ignore it' => static function () use ($world, $a, $check): void {
        $wild = ['CAA' => [['flags' => 0, 'tag' => 'issuewild', 'value' => ';'], ['flags' => 0, 'tag' => 'issue', 'value' => 'digicert.com']]];
        $w    = $world(['example.tld' => $a('198.51.100.7') + $wild]);
        same([], $check($w, [])[0]['warnings'], 'plain name: issue allows digicert.com');
        $r = $check($w, ['wildcard' => '1'])[0];
        check(str_contains($r['warnings'][0]['text'] ?? '', 'allows no certificate authority'), 'wildcard: issuewild ";" forbids it');
        $onlyWild = $world(['example.tld' => $a('198.51.100.7') + ['CAA' => [['flags' => 0, 'tag' => 'issuewild', 'value' => ';']]]]);
        same([], $check($onlyWild, [])[0]['warnings'], 'only issuewild records do not restrict plain names');
    },
    'pre-flight: a name with no address, or whose file is not seen, is switched to DNS when the zone is here' => static function () use ($world, $a, $check, $leftovers): void {
        $w = $world(['example.tld' => $a('198.51.100.7')], ['other.tld' => 'elsewhere'], ['other.tld']);
        [$r, $request] = $check($w, ['more' => ['other.tld']]);
        same([], $r['warnings']);
        same(['other.tld'], $r['dns']);
        check(str_contains($r['notes'][0]['text'], 'proven with a DNS record instead'), 'the customer is told');
        same('dns', $request->withDns($r['dns'])->methodFor('other.tld'));
        same('http', $request->withDns($r['dns'])->methodFor('example.tld'));
        same([], $leftovers($w['home']));

        $none = $world([], [], ['example.tld']);
        same(['example.tld'], $check($none, [])[0]['dns'], 'no address at all: DNS when the zone is here');
    },
    'pre-flight: when the plugin cannot switch, the customer gets a warning instead' => static function () use ($world, $a, $check): void {
        $w = $world(['example.tld' => $a('198.51.100.7')], ['example.tld' => 'elsewhere']);
        $r = $check($w, [])[0];
        same([], $r['dns'], 'zone kept elsewhere');
        check(str_contains($r['warnings'][0]['text'], 'could not be seen from outside'), 'file not seen');

        $chosen = $world(['example.tld' => $a('198.51.100.7')], ['example.tld' => 'elsewhere'], ['example.tld']);
        [$r, $request] = $check($chosen, ['proof' => 'http']);
        same([], $r['dns'], 'a file chosen by the customer is never switched');
        same(1, count($r['warnings']));
        same('http', $request->withDns(['example.tld'])->methodFor('example.tld'));

        $empty = $world([], []);
        check(str_contains($check($empty, [])[0]['warnings'][0]['text'], 'does not point to any server yet'), 'no address, zone elsewhere');
    },
    'pre-flight: a look that cannot tell says nothing; DNS-proven names are not looked at' => static function () use ($world, $a, $check): void {
        $w = $world(['example.tld' => $a('198.51.100.7')], ['example.tld' => 'unknown']);
        same(['warnings' => [], 'notes' => [], 'dns' => []], $check($w, [])[0]);
        $dns = $world([], ['example.tld' => 'elsewhere']);
        same([], $check($dns, ['proof' => 'dns'])[0]['warnings'], 'DNS proof: no address needed');
    },
    'pre-flight: Cloudflare in front is told, not warned about' => static function () use ($world, $a, $check): void {
        check(PreFlight::isProxy('104.16.1.1') && PreFlight::isProxy('172.71.0.9') && PreFlight::isProxy('2606:4700::6810:1'), 'Cloudflare addresses');
        check(!PreFlight::isProxy('8.8.8.8') && !PreFlight::isProxy('2001:db8::1') && !PreFlight::isProxy('not an address'), 'others');
        $r = $check($world(['example.tld' => $a('104.21.5.5')]), [])[0];
        same([], $r['warnings']);
        check(str_contains($r['notes'][0]['text'], 'served through Cloudflare'), 'told');
    },
    'pre-flight: the page shows the warnings, sends nothing, and places the order when the customer confirms' => static function () use ($world, $a, $form): void {
        $w     = $world(['example.tld' => $a('198.51.100.7')], ['example.tld' => 'elsewhere']);
        $store = new AccountStore($w['home'], 's');
        $r     = Record::create();
        $r->token = rtrim(base64_encode(str_repeat('Ab3#', 10)), '=');
        $r->stage = Snapshot::STAGE_NEW;
        $store->update(static fn (StoreData $d) => $d->put($r));
        $guard  = new FormGuard('/cpsess1', 'alice');
        $placed = ['order' => ['id' => 7, 'status' => 'pending'], 'items' => [['type' => 'certificate', 'product_id' => 'p', 'vendor' => ['status' => 'awaiting validation'],
            'domains' => [['name' => 'example.tld', 'method' => 'http', 'approved' => false]]]]];
        $app = static fn (FakeTransport $t): CpanelApp => new CpanelApp($store, new Client($t, new Environment(Environment::SANDBOX)), new Config(), $guard,
            new View(dirname(__DIR__) . '/templates', ['self' => CpanelApp::SELF, 'guard' => $guard]), $w['uapi'], $w['fetch'], $w['lookup']);
        $post = $form + [FormGuard::FIELD => $guard->token('configure:' . $r->id)];

        $first = new FakeTransport([new HttpResponse(200, (string)json_encode($placed))]);
        $html  = $app($first)->handle('POST', ['page' => 'configure', 'id' => $r->id], $post);
        check(str_contains($html, 'Nothing was sent yet') && str_contains($html, 'could not be seen from outside') && str_contains($html, 'name="anyway"'), 'warning and the confirm box');
        same([], $first->sent, 'nothing reached the Gateway');
        same(Snapshot::STAGE_NEW, $store->read()->get($r->id)->stage);

        $second = new FakeTransport([new HttpResponse(200, (string)json_encode($placed))]);
        $done   = $app($second)->handle('POST', ['page' => 'configure', 'id' => $r->id], $post + ['anyway' => '1']);
        check(str_contains($done, 'Order placed'), 'confirmed: the order goes out');
        same('PUT', $second->sent[0]['method'] ?? '', 'the order itself was sent');
    },
    'pre-flight: an automatic switch to DNS reaches the Gateway and is told on the next page' => static function () use ($world, $a, $form): void {
        $w     = $world(['example.tld' => $a('198.51.100.7')], ['example.tld' => 'elsewhere'], ['example.tld']);
        $store = new AccountStore($w['home'], 's');
        $r     = Record::create();
        $r->token = rtrim(base64_encode(str_repeat('Ab3#', 10)), '=');
        $r->stage = Snapshot::STAGE_NEW;
        $store->update(static fn (StoreData $d) => $d->put($r));
        $guard  = new FormGuard('/cpsess1', 'alice');
        $placed = ['order' => ['id' => 7, 'status' => 'pending'], 'items' => [['type' => 'certificate', 'product_id' => 'p', 'vendor' => ['status' => 'awaiting validation'],
            'domains' => [['name' => 'example.tld', 'method' => 'dns', 'approved' => false]]]]];
        $t    = new FakeTransport([new HttpResponse(200, (string)json_encode($placed))]);
        $app  = new CpanelApp($store, new Client($t, new Environment(Environment::SANDBOX)), new Config(), $guard,
            new View(dirname(__DIR__) . '/templates', ['self' => CpanelApp::SELF, 'guard' => $guard]), $w['uapi'], $w['fetch'], $w['lookup']);
        $html = $app->handle('POST', ['page' => 'configure', 'id' => $r->id], $form + [FormGuard::FIELD => $guard->token('configure:' . $r->id)]);
        check(str_contains($html, 'Order placed') && str_contains($html, 'proven with a DNS record instead'), 'placed, and the switch is told');
        same('dns', json_decode($t->sent[0]['body'] ?? '{}', true)['common_name']['validation_method'] ?? '', 'the Gateway is asked for a DNS record');
    },
];

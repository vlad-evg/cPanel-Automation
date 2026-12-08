<?php

declare(strict_types=1);

use SslPlugin\Cpanel\AccountDomains;
use SslPlugin\Cpanel\KeyService;
use SslPlugin\Cpanel\ProofDns;
use SslPlugin\Cpanel\ProofFile;
use SslPlugin\Cpanel\SiteCertificates;
use SslPlugin\Cpanel\UapiException;
use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\Environment;
use SslPlugin\Gateway\TransportException;
use SslPlugin\Order\Enroller;
use SslPlugin\Order\Installer;
use SslPlugin\Order\Prover;
use SslPlugin\Order\Reissuer;
use SslPlugin\Order\Snapshot;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\Record;
use SslPlugin\Store\StoreData;
use SslPlugin\Worker\AccountJob;
use SslPlugin\Worker\HookEvent;

$event = static fn (string $category, string $name, array $data, string $stage = 'post'): array
    => ['context' => ['category' => $category, 'event' => $name, 'stage' => $stage], 'data' => $data];

$home = static function (): string {
    $dir = sys_get_temp_dir() . '/sslplugin-hook-' . bin2hex(random_bytes(5));
    mkdir($dir . '/public_html', 0755, true);

    return (string)realpath($dir);
};
// a job whose Gateway must stay silent: the website check is local
$job = static function (string $dir, mixed $domains): AccountJob {
    $uapi   = new FakeUapi(['DomainInfo::domains_data' => $domains, 'SSL::list_keys' => [], 'SSL::list_certs' => [], 'SSL::list_csrs' => []]);
    $store  = new AccountStore($dir, 'server-a');
    $client = new Client(new FakeTransport(new TransportException('must not be called', false)), new Environment(Environment::SANDBOX));
    $keys   = new KeyService($uapi);
    $sites  = new AccountDomains($uapi);

    return new AccountJob($store, $client, new Enroller($client, $store, $keys), new Prover($client, $store, $sites, new ProofFile($dir), new ProofDns($uapi)),
        new Installer($client, $store, $keys, $sites, new SiteCertificates($uapi)), $keys, new Reissuer($client, $store, $keys), null, $sites);
};
$installed = static function (string $dir, array $sites): string {
    $record              = Record::create();
    $record->token       = rtrim(base64_encode(str_repeat('Ab3#', 9) . '0001'), '=');
    $record->stage       = Snapshot::STAGE_ISSUED;
    $record->names       = $sites;
    $record->keyId       = 'key-1';
    $record->checkedAt   = time();
    $record->filesSeenAt = time();
    $record->installed   = ['fingerprint' => 'f', 'not_before' => time() - 86400, 'not_after' => time() + 200 * 86400, 'key_id' => 'key-1', 'sites' => $sites, 'installed_at' => time() - 3600];
    (new AccountStore($dir, 'server-a'))->update(static fn (StoreData $d) => $d->put($record));

    return $record->id;
};
$main = static fn (string $dir): array => [['domain' => 'example.tld', 'type' => 'main_domain', 'documentroot' => $dir . '/public_html']];

return [
    'hook: a removed account only leaves the overview' => static function () use ($event): void {
        same(['--gone=alice'], HookEvent::plan($event('Whostmgr', 'Accounts::Remove', ['user' => 'alice', 'killdns' => 1])));
    },
    'hook: a renamed account drops the old name and runs under the new one' => static function () use ($event): void {
        same(['--gone=alice', '--only=alicia', '--sites'], HookEvent::plan($event('Whostmgr', 'Accounts::Modify', ['user' => 'alice', 'newuser' => 'alicia'])));
        same(['--only=alice', '--sites'], HookEvent::plan($event('Whostmgr', 'Accounts::Modify', ['user' => 'alice', 'newuser' => 'alice'])));
        same(['--only=alice', '--sites'], HookEvent::plan($event('Whostmgr', 'Accounts::Modify', ['user' => 'alice'])));
    },
    'hook: a removed domain or subdomain runs the account with the website check, a little later' => static function () use ($event): void {
        same(['--only=alice', '--sites', '--delay=15'], HookEvent::plan($event('Whostmgr', 'Domain::unpark', ['user' => 'alice', 'domain' => 'shop.tld'])));
        same(['--only=alice', '--sites', '--delay=15'], HookEvent::plan($event('Whostmgr', 'Domain::delsubdomain', ['user' => 'alice', 'subdomain' => 'blog', 'rootdomain' => 'example.tld'])));
    },
    'hook: a restored account is run; without a usable name every account is' => static function () use ($event): void {
        same(['--only=alicia', '--delay=5'], HookEvent::plan($event('PkgAcct', 'Restore', ['user' => 'alice', 'newuser' => 'alicia'])));
        same(['--only=alice', '--delay=5'], HookEvent::plan($event('PkgAcct', 'Restore', ['user' => 'alice'])));
        same(['--now'], HookEvent::plan($event('PkgAcct', 'Restore', ['extract_dir' => '/x'])));
    },
    'hook: anything else, and names that are not account names, do nothing' => static function () use ($event): void {
        same(null, HookEvent::plan($event('Whostmgr', 'Accounts::Remove', ['user' => 'alice'], 'pre')), 'only after the fact');
        same(null, HookEvent::plan($event('Whostmgr', 'Accounts::Create', ['user' => 'alice'])));
        same(null, HookEvent::plan($event('Whostmgr', 'Accounts::Remove', ['user' => 'a; rm -rf /'])));
        same(null, HookEvent::plan($event('Whostmgr', 'Accounts::Remove', ['user' => '--only=bob'])));
        same(null, HookEvent::plan($event('Whostmgr', 'Domain::unpark', ['user' => 'root'])));
        same(null, HookEvent::plan($event('Whostmgr', 'Domain::unpark', ['user' => ['x']])));
        same(['--only=alice', '--sites'], HookEvent::plan($event('Whostmgr', 'Accounts::Modify', ['user' => 'alice', 'newuser' => '../etc'])), 'a bad new name is ignored');
        same(null, HookEvent::plan('not json'));
        same(null, HookEvent::plan(null));
    },
    'hook: the script describes every event it handles, all after the fact' => static function (): void {
        $rows = HookEvent::describe('/x/hook.php');
        same(count(HookEvent::EVENTS), count($rows));
        foreach ($rows as $row) {
            same(['post', '/x/hook.php --run', 'script'], [$row['stage'], $row['hook'], $row['exectype']]);
        }
    },
    'hook: a certificate whose only website was removed is no longer shown as installed, and says why' => static function () use ($home, $job, $installed, $main): void {
        $dir = $home();
        $id  = $installed($dir, ['shop.tld']);
        $report = $job($dir, $main($dir))->run(true);
        $record = (new AccountStore($dir, 'server-a'))->read()->get($id);
        same(null, $record->installed);
        check(str_contains($record->lastError, 'The website shop.tld is no longer part of this hosting account'), $record->lastError);
        check($report['certificates'][0]['installed'] === false && $report['certificates'][0]['problem'] !== '', 'reported to the overview');
    },
    'hook: with one website left the certificate stays, only the list of websites shrinks' => static function () use ($home, $job, $installed, $main): void {
        $dir = $home();
        $id  = $installed($dir, ['example.tld', 'shop.tld']);
        $job($dir, $main($dir))->run(true);
        $record = (new AccountStore($dir, 'server-a'))->read()->get($id);
        same(['example.tld'], $record->installed['sites']);
        same('', $record->lastError);
    },
    'hook: nothing changes while the websites are all there, on a normal run, or when cPanel gives no answer' => static function () use ($home, $job, $installed, $main): void {
        $dir   = $home();
        $id    = $installed($dir, ['example.tld']);
        $store = new AccountStore($dir, 'server-a');
        $job($dir, $main($dir))->run(true);
        same(['example.tld'], $store->read()->get($id)->installed['sites'], 'still there');

        $dir = $home();
        $id  = $installed($dir, ['shop.tld']);
        $store = new AccountStore($dir, 'server-a');
        $job($dir, $main($dir))->run();
        same(['shop.tld'], $store->read()->get($id)->installed['sites'], 'a normal run does not look');
        $job($dir, [])->run(true);
        same(['shop.tld'], $store->read()->get($id)->installed['sites'], 'an empty list is no answer');
        $job($dir, new UapiException('DomainInfo::domains_data', ['down']))->run(true);
        same(['shop.tld'], $store->read()->get($id)->installed['sites'], 'cPanel not answering changes nothing');
    },
];
